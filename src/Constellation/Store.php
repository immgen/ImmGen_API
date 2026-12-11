<?php
// Reads the browser's tables (the same ones get_data.php uses) with prepared
// statements. Production uses MySQL; the tests use a SQLite copy with the same
// table layout. Table and population-column names come only from Catalog.

declare(strict_types=1);

namespace ImmGen\Api\Constellation;

use ImmGen\Api\Genes;
use ImmGen\Api\Problem;
use PDO;
use PDOException;

final class Store
{
    public const META = 'ImmGen_RNAseq_meta_info_20200610';
    public const KEGG = 'ImmGen_RNAseq_meta_info_Entrez2KEGG';
    public const ORTHOLOGY = 'ImmGen_RNAseq_meta_info_Human_Ortholog_20220121';
    public const GO = 'ImmGen_RNAseq_meta_info_GO_20200610';
    public const BIOLEGEND = 'ImmGen_RNAseq_meta_info_BioLegend';
    public const POPULATIONS = 'ImmGen_data_group_20191122';

    private static ?Store $instance = null;
    private ?PDO $pdo = null;
    private array $memo = [];

    public static function get(): Store
    {
        return self::$instance ??= new Store();
    }

    public function name(): string
    {
        return $this->db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function db(): PDO
    {
        if ($this->pdo === null) {
            $cfg = immgen_config()['db'] ?? [];
            try {
                $this->pdo = new PDO((string) ($cfg['dsn'] ?? ''), $cfg['user'] ?? null, $cfg['password'] ?? null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                error_log('ImmGen API database connection failed: ' . $e->getMessage());
                throw new Problem(503, 'backend-unavailable', 'Cannot reach the ImmGen database.');
            }
        }
        return $this->pdo;
    }

    private function rows(string $sql, array $args = [], int $mode = PDO::FETCH_ASSOC): array
    {
        try {
            $st = $this->db()->prepare($sql);
            $st->execute(array_values($args));
            return $st->fetchAll($mode);
        } catch (PDOException $e) {
            error_log('ImmGen API query failed: ' . $e->getMessage());
            throw new Problem(503, 'backend-unavailable', 'A database query failed.');
        }
    }

    private static function col(string $name): string
    {
        if (str_contains($name, '`')) {
            throw new \InvalidArgumentException($name);
        }
        return '`' . $name . '`';
    }

    private static function placeholders(int $n): string
    {
        return implode(',', array_fill(0, $n, '?'));
    }

    /** Gene has a constellation in this dataset: it passes the expression filter (same list the browser offers). */
    public function hasConstellation(array $ds, string $symbol): bool
    {
        return in_array($ds['id'], Genes::get()->datasets($symbol), true);
    }

    /**
     * Stored partners in secondary-correlation (hclust) order:
     * list of ['symbol', 'correlation', 'rank_correlation', 'locus' => ?[chr, start, end]].
     */
    public function constellation(array $ds, array $ps, string $symbol, int $sign): array
    {
        $key = "{$ds['id']}|{$ps['id']}|$symbol|$sign";
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        // Same query as get_data.php; no ORDER BY, so rows keep their stored (hclust) order.
        // Columns are read by position as get_data.php does: 2 = target gene, 3 = correlation.
        $raw = $this->rows(
            'SELECT * FROM ' . self::col($ds['correlation_table']) . ' WHERE `group` = ? AND `primary_gene` = ? AND `sign` = ?',
            [$ps['db_group'], $symbol, $sign],
            PDO::FETCH_NUM,
        );
        $rows = array_map(fn($r) => ['symbol' => (string) $r[2], 'correlation' => (float) $r[3]], $raw);

        $loci = $this->loci(array_column($rows, 'symbol'));
        $order = array_keys($rows);
        // rank_correlation: |r| as published (6 decimals), ties by symbol - the same rule
        // as the Python reference, so ranks do not depend on the stored precision.
        usort($order, fn($a, $b) => [-round(abs($rows[$a]['correlation']), 6), $rows[$a]['symbol']]
            <=> [-round(abs($rows[$b]['correlation']), 6), $rows[$b]['symbol']]);
        $rank = array_flip($order);
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = $r + ['rank_correlation' => $rank[$i] + 1, 'locus' => $loci[$r['symbol']] ?? null];
        }
        return $this->memo[$key] = array_slice($out, 0, Catalog::TOP_N);
    }

    /** symbol => ['chr', 'start', 'end'] for genes on the drawn chromosomes. */
    private function loci(array $symbols): array
    {
        if (!$symbols) {
            return [];
        }
        $out = [];
        $offset = Catalog::chrOffset();
        foreach ($this->rows('SELECT `Gene_Symbol`, `Chr`, `Start`, `End` FROM ' . self::col(self::META)
            . ' WHERE `Gene_Symbol` IN (' . self::placeholders(count($symbols)) . ')', $symbols) as $m) {
            $chr = (string) $m['Chr'];
            if (isset($offset[$chr]) && is_numeric($m['Start']) && is_numeric($m['End'])) {
                $out[$m['Gene_Symbol']] = ['chr' => $chr, 'start' => (int) $m['Start'], 'end' => (int) $m['End']];
            }
        }
        return $out;
    }

    /** symbol => expression values in the population-set order. */
    public function expression(array $ds, array $ps, array $symbols): array
    {
        if (!$symbols) {
            return [];
        }
        $cols = implode(', ', array_map([self::class, 'col'], $ps['populations']));
        $out = [];
        foreach ($this->rows('SELECT `Gene_Symbol`, ' . $cols . ' FROM ' . self::col($ds['expression_table'])
            . ' WHERE `Gene_Symbol` IN (' . self::placeholders(count($symbols)) . ')', $symbols) as $r) {
            $out[$r['Gene_Symbol']] = array_map(fn($p) => (float) $r[$p], $ps['populations']);
        }
        return $out;
    }

    /** Populations of a set, in set order, with metadata from ImmGen_data_group when available. */
    public function populations(array $ds, array $ps): array
    {
        $meta = [];
        try {
            $st = $this->db()->prepare('SELECT population, color, short_name, long_name, description, author, number_of_sample, sorting_info FROM '
                . self::col(self::POPULATIONS) . ' WHERE data_group = ? AND population IN (' . self::placeholders(count($ps['populations'])) . ')');
            $st->execute([$ds['data_group'], ...$ps['populations']]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $meta[$r['population']] = $r;
            }
        } catch (PDOException $e) {
            error_log('ImmGen API population metadata unavailable: ' . $e->getMessage());
        }
        $out = [];
        foreach ($ps['populations'] as $i => $p) {
            $row = ['id' => $p, 'order' => $i + 1];
            if (isset($meta[$p])) {
                $m = $meta[$p];
                $row += [
                    'short_name' => $m['short_name'], 'long_name' => $m['long_name'], 'description' => $m['description'],
                    'color' => $m['color'], 'author' => $m['author'],
                    'number_of_samples' => $m['number_of_sample'] === null ? null : (int) $m['number_of_sample'],
                    'sorting_info' => $m['sorting_info'],
                ];
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Gene card: name, ids, locus, ortholog, GO, KEGG, BioLegend (null when absent). */
    public function annotation(string $symbol): ?array
    {
        $meta = $this->rows('SELECT * FROM ' . self::col(self::META) . ' WHERE `Gene_Symbol` = ?', [$symbol]);
        if (!$meta) {
            return null;
        }
        $m = $meta[0];
        $na = static fn($v) => ($v === null || $v === 'NA' || $v === '') ? null : $v;
        $M = self::col(self::META);
        $kegg = $this->rows('SELECT k.* FROM ' . self::col(self::KEGG) . " AS k JOIN $M AS m ON m.Entrez_Gene_ID = k.Entrez_Gene_ID WHERE m.Gene_Symbol = ?", [$symbol], PDO::FETCH_NUM);
        $go = $this->rows('SELECT DISTINCT g.GO_ID, g.Category, g.GO_Name FROM ' . self::col(self::GO)
            . " AS g JOIN $M AS m ON m.MGI_ID = g.MGI_ID WHERE m.Gene_Symbol = ? ORDER BY g.Category DESC, g.GO_ID ASC", [$symbol]);
        $orth = $this->rows('SELECT o.* FROM ' . self::col(self::ORTHOLOGY) . " AS o JOIN $M AS m ON m.MGI_ID = o.MGI_ID WHERE m.Gene_Symbol = ?", [$symbol]);
        $bio = $this->rows('SELECT b.* FROM ' . self::col(self::BIOLEGEND) . ' AS b JOIN ' . self::col(self::ORTHOLOGY)
            . " AS o ON o.Human_EntrezID = b.Human_EntrezID JOIN $M AS m ON m.MGI_ID = o.MGI_ID WHERE m.Gene_Symbol = ?", [$symbol]);

        $locus = null;
        $offset = Catalog::chrOffset();
        if ($na($m['Chr'] ?? null) !== null && is_numeric($m['Start'] ?? null) && is_numeric($m['End'] ?? null)) {
            $locus = ['chr' => (string) $m['Chr'], 'start' => (int) $m['Start'], 'end' => (int) $m['End']];
            if ($na($m['Strand'] ?? null) !== null) {
                $locus['strand'] = $m['Strand'];
            }
            $locus['assembly'] = 'mm10';
        }
        $o = $orth[0] ?? null;
        $genes = Genes::get();
        $type = $na($m['Feature_type'] ?? null) ?? $genes->type($symbol);
        $syn = $na($m['Synonyms'] ?? null);
        return [
            'symbol' => $na($m['Gene_Symbol_MGI'] ?? null) ?? $symbol,
            'name' => $na($m['GeneName'] ?? null),
            'type' => $type,
            'synonyms' => $syn === null ? [] : array_values(array_filter(explode('|', $syn), fn($s) => $s !== $symbol)),
            'ids' => ['mgi' => $na($m['MGI_ID'] ?? null), 'ensembl' => $na($m['Ensembl_ID'] ?? null), 'entrez' => $na($m['Entrez_Gene_ID'] ?? null)],
            'locus' => $locus,
            'ortholog' => ($o === null || $na($o['Human_GeneSymbol'] ?? null) === null) ? null : [
                'species' => 'human', 'symbol' => $o['Human_GeneSymbol'], 'entrez' => $na($o['Human_EntrezID'] ?? null),
                'ensembl' => $na($o['Human_EnsemblID'] ?? null), 'summary' => $na($o['Summary'] ?? null),
            ],
            'go' => array_map(fn($g) => ['id' => $g['GO_ID'], 'category' => $g['Category'], 'name' => $g['GO_Name']], $go),
            // KEGG rows are positional in get_data.php (column 2 = id, 3 = name).
            'kegg' => array_values(array_map(fn($k) => ['id' => $k[1], 'name' => $k[2]], array_filter($kegg, fn($k) => count($k) >= 3))),
            'biolegend_pathway' => $bio ? $na($bio[0]['Pathway'] ?? null) : null,
        ];
    }
}
