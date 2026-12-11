<?php
// Deployment check for the ImmGen API. Run on the server, from the php/ folder:
//
//     php tools/check_deployment.php
//
// It uses config.php, connects to the real database, and checks every assumption the
// API makes about it, comparing Cd28 with the live browser (reference population set).
// Read-only: it runs only SELECT statements. Exit code 0 = no failures.

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/expected_cd28.php';

use ImmGen\Api\Constellation\Catalog;
use ImmGen\Api\Constellation\Render;
use ImmGen\Api\Constellation\Store;
use ImmGen\Api\Genes;
use ImmGen\Api\Problem;

$fails = 0;
$warns = 0;

function report(string $status, string $what, string $detail = ''): void
{
    global $fails, $warns;
    if ($status === 'FAIL') {
        $fails++;
    } elseif ($status === 'WARN') {
        $warns++;
    }
    printf("%-4s  %s%s\n", $status, $what, $detail !== '' ? " - $detail" : '');
}

function attempt(string $what, callable $fn): mixed
{
    try {
        return $fn();
    } catch (Problem $p) {
        report('FAIL', $what, "{$p->type}: {$p->detail} (the PHP error log has the database message)");
    } catch (\Throwable $e) {
        report('FAIL', $what, get_class($e) . ': ' . $e->getMessage());
    }
    return null;
}

echo "ImmGen API deployment check\n===========================\n";

// 1. PHP
report(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'OK' : 'FAIL', 'PHP version', PHP_VERSION);
foreach (['pdo', 'pdo_mysql', 'json'] as $ext) {
    report(extension_loaded($ext) ? 'OK' : 'FAIL', "extension $ext");
}
$gd = extension_loaded('gd');
$ft = $gd && function_exists('imagettftext');
report($ft ? 'OK' : 'WARN', 'extension gd with FreeType', $ft ? 'PNG figures' : ($gd ? 'GD has no FreeType: no PNG figures' : 'not loaded: no PNG figures'));
$fonts = \ImmGen\Api\Figure::fonts();
report($fonts ? 'OK' : 'WARN', 'TrueType fonts for PNG text', $fonts ? implode(', ', $fonts) : "none found; set 'figure_fonts' in config.php");

// 2. Configuration
$cfg = attempt('config.php', fn() => immgen_config());
if ($cfg === null) {
    exit(1);
}
report('OK', 'config.php loaded', 'base_path ' . $cfg['base_path'] . ', base_url ' . ($cfg['base_url'] ?: '(from request)'));
foreach (array_merge([Genes::CATALOGUE_FILE], array_column(Catalog::datasets(), 'genes_file')) as $f) {
    $p = rtrim((string) $cfg['resources_dir'], '/') . '/' . $f;
    report(is_file($p) ? 'OK' : 'FAIL', "gene catalogue $f", is_file($p) ? '' : "missing at $p");
}
$cache = (string) $cfg['cache_dir'];
report(is_dir($cache) && is_writable($cache) ? 'OK' : 'WARN', 'cache_dir writable by this user', $cache . (is_dir($cache) ? '' : ' (does not exist)')
    . ' - the web server user must also be able to write it');

// 3. Database
$store = Store::get();
$driver = attempt('database connection', fn() => $store->name());
if ($driver === null) {
    exit(1);
}
report('OK', 'database connection', (string) $driver);
$cfgDb = $cfg['db'];
$pdo = new PDO((string) $cfgDb['dsn'], $cfgDb['user'] ?? null, $cfgDb['password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$tables = [Store::META, Store::KEGG, Store::ORTHOLOGY, Store::GO, Store::BIOLEGEND, Store::POPULATIONS];
foreach (Catalog::datasets() as $ds) {
    $tables[] = $ds['correlation_table'];
    $tables[] = $ds['expression_table'];
}
foreach ($tables as $t) {
    try {
        $pdo->query("SELECT 1 FROM `$t` LIMIT 1");
        report('OK', "table $t");
    } catch (\Throwable $e) {
        report('FAIL', "table $t", $e->getMessage());
    }
}

// 4. Correlation table layout: get_data.php reads columns by position (2 = target, 3 = r).
foreach (Catalog::datasets() as $ds) {
    $t = $ds['correlation_table'];
    try {
        $st = $pdo->query("SELECT * FROM `$t` LIMIT 1");
        $row = $st->fetch(PDO::FETCH_NUM);
        $names = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $names[] = $st->getColumnMeta($i)['name'] ?? "#$i";
        }
        $ok = $row && count($row) >= 4 && is_string($row[2]) && is_numeric($row[3]);
        report($ok ? 'OK' : 'FAIL', "columns of $t", implode(', ', $names));
        if ($driver === 'mysql') {
            $cols = array_values(array_unique(array_column($pdo->query("SHOW INDEX FROM `$t`")->fetchAll(PDO::FETCH_ASSOC), 'Column_name')));
            report($cols ? 'INFO' : 'WARN', "indexes on $t", $cols ? implode(', ', $cols)
                : 'none - every lookup scans the whole table; an index on (primary_gene, `group`, sign) would make it fast');
        }
    } catch (\Throwable $e) {
        report('FAIL', "columns of $t", $e->getMessage());
    }
}

// 5. Cd28 constellation equals the live browser, in the same (secondary-correlation) order.
$uli = Catalog::dataset('immgen-uli-rnaseq');
$ref = Catalog::populationSet($uli, 'reference');
foreach (['positive' => [1, CD28_POSITIVE], 'negative' => [-1, CD28_NEGATIVE]] as $label => [$sign, $expected]) {
    $t0 = microtime(true);
    $got = attempt("Cd28 $label constellation", fn() => $store->constellation($uli, $ref, 'Cd28', $sign));
    $ms = (int) round((microtime(true) - $t0) * 1000);
    if ($got === null) {
        continue;
    }
    $gotSyms = array_column($got, 'symbol');
    $expSyms = array_column($expected, 0);
    if ($gotSyms === $expSyms) {
        $maxDiff = 0.0;
        foreach ($got as $i => $n) {
            $maxDiff = max($maxDiff, abs($n['correlation'] - $expected[$i][1]));
        }
        report($maxDiff < 2e-6 ? 'OK' : 'FAIL', "Cd28 $label constellation",
            sprintf('50 partners in browser order, max |dr| %.1e, query %d ms', $maxDiff, $ms));
    } elseif (count($gotSyms) === count($expSyms) && !array_diff($gotSyms, $expSyms)) {
        report('FAIL', "Cd28 $label constellation",
            'same 50 partners but a different ORDER: the database does not return rows in stored order, so the secondary-correlation order needs an explicit ORDER BY column');
    } else {
        report('FAIL', "Cd28 $label constellation", count($gotSyms) . ' partners; first: ' . implode(', ', array_slice($gotSyms, 0, 5)));
    }
    $loci = count(array_filter($got, fn($n) => $n['locus'] !== null));
    report($loci === count($got) ? 'OK' : 'WARN', "Cd28 $label loci", "$loci of " . count($got) . ' partners have a locus');
}

// 6. Every population column the API selects exists in the expression tables.
foreach (Catalog::datasets() as $ds) {
    $gene = $ds['id'] === 'immgen-uli-rnaseq' ? 'Cd28' : 'Adgre1';
    foreach ($ds['population_sets'] as $ps) {
        $vals = attempt("expression {$ds['id']}/{$ps['id']}", fn() => $store->expression($ds, $ps, [$gene]));
        if ($vals !== null) {
            $n = count($vals[$gene] ?? []);
            report($n === count($ps['populations']) ? 'OK' : 'FAIL', "expression {$ds['id']}/{$ps['id']}", "$gene: $n of " . count($ps['populations']) . ' populations');
        }
        $pops = attempt("population metadata {$ds['id']}/{$ps['id']}", fn() => $store->populations($ds, $ps));
        if ($pops !== null) {
            $withMeta = count(array_filter($pops, fn($p) => array_key_exists('long_name', $p)));
            report($withMeta === count($pops) ? 'OK' : 'WARN', "population metadata {$ds['id']}/{$ps['id']}", "$withMeta of " . count($pops) . ' have names/colours');
        }
    }
}

// 7. Annotation for Cd28 equals the live gene card.
$ann = attempt('Cd28 annotation', fn() => $store->annotation('Cd28'));
if ($ann !== null) {
    $e = CD28_ANNOTATION;
    $checks = [
        'name' => [$ann['name'], $e['name']],
        'entrez' => [$ann['ids']['entrez'] ?? null, $e['entrez']],
        'mgi' => [$ann['ids']['mgi'] ?? null, $e['mgi']],
        'ensembl' => [$ann['ids']['ensembl'] ?? null, $e['ensembl']],
        'locus' => [($ann['locus']['chr'] ?? '') . ':' . ($ann['locus']['start'] ?? '') . '-' . ($ann['locus']['end'] ?? ''), "{$e['chr']}:{$e['start']}-{$e['end']}"],
        'GO terms' => [count($ann['go']), $e['go']],
        'KEGG pathways' => [count($ann['kegg']), $e['kegg']],
        'human ortholog' => [$ann['ortholog']['symbol'] ?? null, $e['ortholog']],
        'BioLegend' => [$ann['biolegend_pathway'], $e['biolegend']],
    ];
    foreach ($checks as $what => [$got, $want]) {
        report($got == $want ? 'OK' : 'WARN', "Cd28 annotation: $what",
            $got == $want ? (string) $got : 'got ' . var_export($got, true) . ', live site shows ' . var_export($want, true));
    }
}

// 8. Gene catalogue.
$n = attempt('gene catalogue', fn() => Genes::get()->countInDataset('immgen-uli-rnaseq'));
if ($n !== null) {
    report($n === 18785 ? 'OK' : 'WARN', 'gene catalogue', "$n genes with a ULI constellation (expected 18785)");
}

// 9. Figures.
$svg = Render::svg('Cd28', $store->constellation($uli, $ref, 'Cd28', 1), 'secondary_correlation', 0.6, 'check');
foreach (['png' => "\x89PNG", 'pdf' => '%PDF'] as $fmt => $magic) {
    try {
        $out = Render::convert($svg, $fmt, 72);
        report(str_starts_with($out, $magic) ? 'OK' : 'FAIL', ".$fmt figures");
    } catch (Problem $p) {
        report('WARN', ".$fmt figures", 'unavailable (see the gd / font lines above); .svg works regardless');
    }
}

// 10. ImmGen Datasets catalogue: the DataPage table (read by position) and the build manifest.
$dsTable = \ImmGen\Api\Datasets\Catalog::TABLE;
try {
    $st = $pdo->query("SELECT * FROM `$dsTable` LIMIT 1");
    $row = $st->fetch(PDO::FETCH_NUM);
    $names = [];
    for ($i = 0; $i < $st->columnCount(); $i++) {
        $names[] = $st->getColumnMeta($i)['name'] ?? "#$i";
    }
    $ok = $row && count($row) >= 19 && preg_match('/^\s*GSE\d+\s*$/i', (string) $row[1]);
    report($ok ? 'OK' : 'FAIL', "columns of $dsTable", count($names) . ': ' . implode(', ', $names) . ($ok ? '' : ' - expected 19, GeoAccession second'));
} catch (\Throwable $e) {
    report('FAIL', "table $dsTable", $e->getMessage());
}
$series = attempt('datasets catalogue', fn() => \ImmGen\Api\Datasets\Store::get()->all());
if ($series !== null) {
    $manifest = \ImmGen\Api\Datasets\Catalog::manifest();
    $missing = array_values(array_diff(array_keys($series), array_keys($manifest['series'])));
    report(count($series) > 0 ? 'OK' : 'FAIL', 'datasets catalogue', count($series) . ' series; manifest built ' . ($manifest['generated_at'] ?? 'never'));
    report($missing ? 'WARN' : 'OK', 'datasets manifest covers every series',
        $missing ? 'not in the manifest: ' . implode(', ', $missing) . ' - run tools/build_datasets_manifest.py and redeploy' : '');
}

// 11. RNA-seq Skyline: resource files, tables, populations and expression columns.
$skyDir = \ImmGen\Api\Skyline\Catalog::resourcesDir();
report($skyDir !== null && is_dir($skyDir) ? 'OK' : 'FAIL', 'skyline_resources_dir', $skyDir ?? "not set in config.php (e.g. the live Skyline/resources folder)");
foreach (\ImmGen\Api\Skyline\Catalog::datasets() as $sds) {
    $label = "skyline {$sds['id']}";
    foreach (array_merge([$sds['genes_file']], array_values($sds['trees'])) as $f) {
        $path = ($skyDir ?? '') . '/' . $f;
        report(is_file($path) ? 'OK' : 'FAIL', "$label file $f", is_file($path) ? '' : "missing at $path");
    }
    foreach ([$sds['population_table'], $sds['maximum_table'], $sds['expression_table']] as $t) {
        try {
            $pdo->query("SELECT 1 FROM `$t` LIMIT 1");
        } catch (\Throwable $e) {
            report('FAIL', "$label table $t", $e->getMessage());
        }
    }
    $pops = attempt("$label populations", fn() => \ImmGen\Api\Skyline\Store::populations($sds));
    if (!$pops) {
        continue;
    }
    $sets = attempt("$label population sets", fn() => \ImmGen\Api\Skyline\Catalog::populationSets($sds));
    if ($sets === null) {
        continue;
    }
    $selectable = \ImmGen\Api\Skyline\Store::selectable($sds);
    $ref = \ImmGen\Api\Skyline\Store::members($sds, $sets[0]);
    $treeIds = [];
    foreach ($sets as $ps) {
        $treeIds = array_merge($treeIds, $ps['populations'] ?? []);
    }
    $known = array_map('strtolower', array_merge(array_keys($pops), $sds['excluded']));
    $notInDb = array_values(array_filter(array_unique($treeIds), fn($id) => !in_array(strtolower($id), $known, true)));
    report($notInDb ? 'WARN' : 'OK', "$label populations", count($pops) . ' in the table, ' . count($selectable) . ' selectable, ' . count($ref) . ' reference'
        . ($notInDb ? '; in the page trees but not in the table: ' . implode(', ', array_slice($notInDb, 0, 10)) : ''));
    if ($sds['reference'] !== null && count($ref) !== count($sds['reference'])) {
        report('FAIL', "$label reference set", 'missing from the table: ' . implode(', ', array_diff($sds['reference'], $ref)));
    }
    $max = attempt("$label global max", fn() => \ImmGen\Api\Skyline\Store::globalMax($sds));
    report($max > 0 ? 'OK' : 'FAIL', "$label global max", (string) $max);
    try {
        $st = $pdo->query("SELECT * FROM `{$sds['expression_table']}` LIMIT 1");
        $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $cols[] = $st->getColumnMeta($i)['name'] ?? '';
        }
        $missingCols = array_values(array_diff($selectable, $cols));
        report(in_array('Gene_Symbol', $cols, true) && !$missingCols ? 'OK' : 'FAIL', "$label expression columns",
            count($cols) . ' columns' . ($missingCols ? '; populations without a column (served as null): ' . implode(', ', array_slice($missingCols, 0, 10)) : ''));
        if ($driver === 'mysql') {
            $idx = array_column($pdo->query("SHOW INDEX FROM `{$sds['expression_table']}`")->fetchAll(PDO::FETCH_ASSOC), 'Column_name');
            report(in_array('Gene_Symbol', $idx, true) ? 'OK' : 'INFO', "$label index on Gene_Symbol", in_array('Gene_Symbol', $idx, true) ? '' : 'none - each lookup scans the table');
        }
    } catch (\Throwable $e) {
        report('FAIL', "$label expression columns", $e->getMessage());
    }
    $gene = $sds['id'] === 'immgent-pseudobulk' ? 'Cd4' : 'Cd19';
    $t0 = microtime(true);
    $row = attempt("$label $gene expression", fn() => \ImmGen\Api\Skyline\Store::expression($sds, [$gene], $ref));
    if ($row !== null) {
        report(isset($row[$gene]) ? 'OK' : 'FAIL', "$label $gene expression", isset($row[$gene])
            ? sprintf('%d values, max %s, %d ms', count($row[$gene]), $row[$gene] ? max(array_map('floatval', $row[$gene])) : 'n/a', (int) round((microtime(true) - $t0) * 1000)) : 'no row');
    }
}

echo "\n" . ($fails ? "$fails FAILED, " : 'No failures, ') . "$warns warning(s).\n";
exit($fails ? 1 : 0);
