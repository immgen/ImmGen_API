<?php
// RNA-seq Skyline endpoints: datasets (data groups), population sets, populations,
// expression of one gene or a batch, and the skyline chart.

declare(strict_types=1);

namespace ImmGen\Api\Skyline;

use ImmGen\Api\Constellation\Store as AnnotationStore;
use ImmGen\Api\Genes;
use ImmGen\Api\Http;
use ImmGen\Api\Params;
use ImmGen\Api\Problem;
use ImmGen\Api\Response;

final class Controller
{
    public const BATCH_CAP = 500;
    private const ORDERS = ['population', 'expression'];
    private const INCLUDE = ['annotation'];

    // ------------------------------------------------------------------ helpers

    private static function headers(array $ds): array
    {
        return ['X-Data-Release' => Catalog::release($ds)];
    }

    private static function json(array $ds, array $data): Response
    {
        return Http::cached(Http::json($data), Http::MEDIA['json'], self::headers($ds));
    }

    private static function release(array $ds, ?string $release): void
    {
        if ($release !== null && $release !== '' && $release !== Catalog::release($ds)) {
            throw new Problem(404, 'release-not-available', "Data release '$release' is not served for '{$ds['id']}'; current release is " . Catalog::release($ds) . '.',
                ['available' => [Catalog::release($ds)]]);
        }
    }

    public static function provenance(array $ds): array
    {
        return [
            'source' => 'ImmGen Skyline (' . Catalog::BROWSER . '), data group ' . $ds['data_group'],
            'data_release' => $ds['data_release'],
            'backend' => Store::name(),
        ];
    }

    private static function queryString(array $params): string
    {
        $q = array_filter($params, fn($v) => $v !== null && $v !== '');
        return $q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '';
    }

    private static function withFormat(string $url, string $qs, string $format): string
    {
        return Http::absolute($url . ($qs === '' ? "?format=$format" : "$qs&format=$format"));
    }

    private static function datasetBody(array $ds, bool $detail): array
    {
        $body = [
            'id' => $ds['id'],
            'title' => $ds['title'],
            'data_group' => $ds['data_group'],
            'description' => $ds['description'],
            'assay' => 'RNA-seq',
            'species' => 'Mus musculus',
            'genome' => Catalog::GENOME,
            'data_release' => $ds['data_release'],
            'apps' => ['skyline'],
            'href' => Http::absolute(Catalog::PREFIX . '/datasets/' . $ds['id']),
        ];
        if ($detail) {
            $body['unit'] = Catalog::UNIT;
            $body['normalization'] = Catalog::NORMALIZATION;
            $body['population_count'] = count(Store::selectable($ds));
            $body['global_max'] = Store::globalMax($ds);
            $body['expression_levels'] = Catalog::levelsBody();
            $body['population_sets'] = array_map(fn($ps) => self::setBody($ds, $ps), Catalog::populationSets($ds));
            $body['browser'] = Catalog::BROWSER . '?' . http_build_query(['datagroup' => $ds['data_group']], '', '&', PHP_QUERY_RFC3986);
        } else {
            $body['population_sets'] = array_column(Catalog::populationSets($ds), 'id');
        }
        return $body;
    }

    private static function setBody(array $ds, array $ps): array
    {
        return [
            'id' => $ps['id'], 'label' => $ps['label'], 'kind' => $ps['kind'], 'dataset' => $ds['id'],
            'population_count' => count(Store::members($ds, $ps)),
        ];
    }

    private static function includes(?string $include): array
    {
        if ($include === null || trim($include) === '') {
            return [];
        }
        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $include)), fn($s) => $s !== '')));
        $bad = array_values(array_diff($items, self::INCLUDE));
        if ($bad) {
            sort($bad);
            throw new Problem(422, 'invalid-parameter', 'include: unknown value(s) ' . implode(', ', $bad) . '; allowed ' . implode(', ', self::INCLUDE) . '.',
                ['errors' => [['parameter' => 'include', 'message' => 'allowed: ' . implode(', ', self::INCLUDE)]]]);
        }
        return $items;
    }

    /**
     * The populations to show, in browser order: an explicit list (populations=) or a set
     * (population_set=, default reference). Returns [ids, set or null].
     */
    private static function selection(array $ds, ?string $set, array|string|null $populations): array
    {
        if (is_string($populations)) {
            $populations = trim($populations) === '' ? null : explode(',', $populations);
        }
        if ($populations !== null) {
            $populations = array_map(fn($s) => is_string($s) ? trim($s) : $s, $populations);
        }
        $hasSet = $set !== null && trim($set) !== '';
        if ($populations !== null && $hasSet) {
            throw new Problem(422, 'invalid-parameter', 'Give either population_set or populations, not both.',
                ['errors' => [['parameter' => 'populations', 'message' => 'cannot be combined with population_set']]]);
        }
        if ($populations === null) {
            $ps = Catalog::populationSet($ds, $hasSet ? $set : 'reference');
            return [Store::members($ds, $ps), $ps];
        }
        $pops = Store::populations($ds);
        $allowed = array_flip(Store::selectable($ds));
        $byLower = [];
        foreach (array_keys($allowed) as $id) {
            $byLower[strtolower($id)] ??= $id;
            $byLower[strtolower($pops[$id]['short_name'])] ??= $id;
        }
        $want = [];
        $unknown = [];
        foreach ($populations as $p) {
            if (!is_string($p) || $p === '') {
                continue;
            }
            // An unencoded '+' (many ULI ids have one) reaches PHP as a space.
            $id = isset($allowed[$p]) ? $p : ($byLower[strtolower($p)] ?? $byLower[strtolower(str_replace(' ', '+', $p))] ?? null);
            if ($id === null) {
                $unknown[] = $p;
            } else {
                $want[$id] = true;
            }
        }
        if ($unknown) {
            throw new Problem(422, 'invalid-parameter', 'populations: unknown population(s) ' . implode(', ', array_slice($unknown, 0, 20))
                . " in '{$ds['id']}'; see " . Http::absolute(Catalog::PREFIX . "/datasets/{$ds['id']}/populations") . '.',
                ['errors' => [['parameter' => 'populations', 'message' => 'unknown population id(s)']], 'unknown' => $unknown]);
        }
        if (!$want) {
            throw new Problem(422, 'invalid-parameter', 'populations: give at least one population id.',
                ['errors' => [['parameter' => 'populations', 'message' => 'empty list']]]);
        }
        return [array_values(array_filter(array_keys($pops), fn($id) => isset($want[$id]))), null];
    }

    /** Resolve a symbol or alias with the shared resolver; [symbol, how]. */
    private static function resolve(string $query): array
    {
        return Genes::skyline()->resolve($query);
    }

    private static function notInDataset(array $ds, string $symbol): Problem
    {
        return new Problem(404, 'gene-not-in-dataset', "$symbol is in the gene catalogue but has no expression row in '{$ds['id']}'.",
            ['symbol' => $symbol, 'dataset' => $ds['id']]);
    }

    /**
     * Rows for one gene in plot order: [['id', 'short_name', 'group', 'value', 'level', 'color'], ...].
     * 'color' is the bar colour the browser draws: the lineage colour when the selection spans
     * more than one group, otherwise each population's colour within its group.
     */
    private static function rows(array $ds, array $ids, array $values, string $orderBy): array
    {
        $pops = Store::populations($ds);
        $groups = [];
        foreach ($ids as $id) {
            $groups[(string) $pops[$id]['group']] = true;
        }
        $byGroup = count($groups) > 1;
        $rows = [];
        foreach ($ids as $id) {
            $p = $pops[$id];
            $v = $values[$id] ?? null;
            $rows[] = [
                'id' => $id,
                'short_name' => $p['short_name'],
                'group' => $p['group'],
                'value' => $v,
                'level' => Catalog::level($v),
                'color' => $byGroup ? $p['color'] : ($p['color_within_group'] ?? $p['color']),
            ];
        }
        if ($orderBy === 'expression') {
            $rank = array_flip($ids);
            usort($rows, fn($a, $b) => [-($a['value'] ?? -INF), $rank[$a['id']]] <=> [-($b['value'] ?? -INF), $rank[$b['id']]]);
        }
        return $rows;
    }

    /** Shared by the JSON, TSV and chart responses. */
    public static function build(array $ds, string $query, ?string $set, ?string $populations, string $orderBy, array $include): array
    {
        [$symbol, $how] = self::resolve($query);
        [$ids, $ps] = self::selection($ds, $set, $populations);
        $values = Store::expression($ds, [$symbol], $ids)[$symbol] ?? null;
        if ($values === null) {
            throw self::notInDataset($ds, $symbol);
        }
        $rows = self::rows($ds, $ids, $values, $orderBy);
        $present = array_filter(array_column($rows, 'value'), fn($v) => $v !== null);
        $top = null;
        foreach ($rows as $r) {
            if ($r['value'] !== null && ($top === null || $r['value'] > $top['value'])) {
                $top = $r;
            }
        }

        $path = Catalog::PREFIX . "/datasets/{$ds['id']}/expression/" . rawurlencode($symbol);
        $chart = Catalog::PREFIX . "/datasets/{$ds['id']}/expression-charts/" . rawurlencode($symbol);
        $qs = self::queryString([
            'population_set' => $ps === null ? null : ($ps['id'] === 'reference' ? null : $ps['id']),
            'populations' => $ps === null ? implode(',', $ids) : null,
            'order_by' => $orderBy === 'population' ? null : $orderBy,
        ]);
        $body = [
            'dataset' => ['id' => $ds['id'], 'title' => $ds['title']],
            'gene' => ['symbol' => $symbol, 'query' => $query, 'resolved_from' => $how],
            'population_set' => $ps === null ? null : ['id' => $ps['id'], 'label' => $ps['label']],
            'parameters' => ['order_by' => $orderBy],
            'unit' => Catalog::UNIT,
            'count' => count($rows),
            'summary' => [
                'max' => $top === null ? null : ['population' => $top['id'], 'value' => $top['value']],
                'mean' => $present ? round(array_sum($present) / count($present), 4) : null,
                'global_max' => Store::globalMax($ds),
            ],
            'populations' => $rows,
        ];
        if (in_array('annotation', $include, true)) {
            $body['annotation'] = AnnotationStore::get()->annotation($symbol);
        }
        $body['provenance'] = self::provenance($ds);
        $body['links'] = [
            'self' => Http::absolute($path . $qs),
            'tsv' => self::withFormat($path, $qs, 'tsv'),
            'svg' => self::withFormat($chart, $qs, 'svg'),
            'png' => self::withFormat($chart, $qs, 'png'),
            'pdf' => self::withFormat($chart, $qs, 'pdf'),
            'populations' => Http::absolute(Catalog::PREFIX . "/datasets/{$ds['id']}/populations"),
            'gene' => Http::absolute('/v1/genes/' . rawurlencode($symbol)),
            'browser' => Catalog::BROWSER . '?' . http_build_query(['gene' => $symbol, 'datagroup' => $ds['data_group']], '', '&', PHP_QUERY_RFC3986),
        ];
        return $body;
    }

    /** Common query parameters of the expression, TSV and chart endpoints. */
    private static function common(Params $p): array
    {
        return [
            'population_set' => $p->str('population_set'),
            'populations' => $p->str('populations'),
            'order_by' => $p->enum('order_by', self::ORDERS, 'population'),
            'data_release' => $p->str('data_release'),
        ];
    }

    // ---------------------------------------------------------- app, datasets & populations

    public static function appIndex(): Response
    {
        return Http::cached(Http::json([
            'app' => 'skyline',
            'title' => 'ImmGen RNA-seq Skyline',
            'browser' => Catalog::BROWSER,
            'datasets' => Http::absolute(Catalog::PREFIX . '/datasets'),
            'genes' => Http::absolute('/v1/genes'),
            'example' => Http::absolute(Catalog::PREFIX . '/datasets/immgen-uli-rnaseq/expression/Cd19'),
            'chart_example' => Http::absolute(Catalog::PREFIX . '/datasets/immgen-uli-rnaseq/expression-charts/Cd19?format=svg'),
            'openapi' => Http::absolute(Catalog::PREFIX . '/openapi.json'),
            'docs' => Http::absolute(Catalog::PREFIX . '/docs'),
            'note' => 'Dataset ids here name the data groups of the Skyline page; the ImmGen Datasets catalogue (/v1/datasets) is a separate registry of GEO series.',
        ]), Http::MEDIA['json'], ['X-Data-Release' => 'multiple']);
    }

    public static function listDatasets(): Response
    {
        return Http::cached(Http::json([
            'datasets' => array_map(fn($d) => self::datasetBody($d, false), Catalog::datasets()),
            'source' => 'ImmGen Skyline (' . Catalog::BROWSER . ')',
        ]), Http::MEDIA['json'], ['X-Data-Release' => 'multiple']);
    }

    public static function getDataset(string $datasetId): Response
    {
        $ds = Catalog::dataset($datasetId);
        return self::json($ds, self::datasetBody($ds, true) + ['provenance' => self::provenance($ds)]);
    }

    public static function listPopulationSets(string $datasetId): Response
    {
        $ds = Catalog::dataset($datasetId);
        return self::json($ds, [
            'dataset' => $ds['id'],
            'population_sets' => array_map(fn($ps) => self::setBody($ds, $ps), Catalog::populationSets($ds)),
            'provenance' => self::provenance($ds),
        ]);
    }

    public static function getPopulationSet(string $datasetId, string $setId): Response
    {
        $ds = Catalog::dataset($datasetId);
        $ps = Catalog::populationSet($ds, $setId);
        $pops = Store::populations($ds);
        return self::json($ds, self::setBody($ds, $ps) + [
            'populations' => array_map(fn($id) => $pops[$id], Store::members($ds, $ps)),
            'provenance' => self::provenance($ds),
        ]);
    }

    public static function listPopulations(string $datasetId, array $query): Response
    {
        $ds = Catalog::dataset($datasetId);
        $p = new Params($query);
        $set = $p->str('population_set');
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $p->check();
        $pops = Store::populations($ds);
        $sets = Catalog::populationSets($ds);
        $membership = [];
        foreach ($sets as $ps) {
            foreach (Store::members($ds, $ps) as $id) {
                $membership[$id][] = $ps['id'];
            }
        }
        $ids = ($set !== null && $set !== '') ? Store::members($ds, Catalog::populationSet($ds, $set)) : Store::selectable($ds);
        $rows = array_map(fn($id) => $pops[$id] + ['population_sets' => $membership[$id] ?? []], $ids);
        if ($format === 'tsv') {
            $cols = ['id', 'order', 'short_name', 'long_name', 'description', 'group', 'color', 'color_within_group', 'author', 'number_of_samples', 'sorting_pdf', 'population_sets'];
            $table = array_map(fn($r) => array_map(fn($c) => $c === 'population_sets' ? implode('|', $r[$c]) : $r[$c], $cols), $rows);
            return Http::cached(Http::tsv($cols, $table), Http::MEDIA['tsv'], self::headers($ds), "{$ds['id']}_populations.tsv");
        }
        return self::json($ds, [
            'dataset' => $ds['id'],
            'population_set' => ($set !== null && $set !== '') ? Catalog::populationSet($ds, $set)['id'] : null,
            'count' => count($rows),
            'populations' => $rows,
            'provenance' => self::provenance($ds),
        ]);
    }

    // ---------------------------------------------------------------- expression

    /** Expression of one gene: JSON (default) or, with format=tsv, a table (one row per population). */
    public static function expression(string $datasetId, string $symbol, array $query): Response
    {
        $p = new Params($query);
        $c = self::common($p);
        $include = $p->str('include');
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $p->check();
        $ds = Catalog::dataset($datasetId);
        self::release($ds, $c['data_release']);
        $inc = $format === 'tsv' ? [] : self::includes($include);
        $b = self::build($ds, $symbol, $c['population_set'], $c['populations'], $c['order_by'], $inc);
        if ($format === 'json') {
            return self::json($ds, $b);
        }
        $cols = ['dataset', 'gene', 'population', 'short_name', 'group', 'value', 'level'];
        $rows = array_map(fn($r) => [$ds['id'], $b['gene']['symbol'], $r['id'], $r['short_name'], $r['group'], $r['value'], $r['level']], $b['populations']);
        return Http::cached(Http::tsv($cols, $rows), Http::MEDIA['tsv'],
            self::headers($ds) + ['Link' => '<' . $b['links']['self'] . '>; rel="describedby"; type="application/json"'],
            "{$b['gene']['symbol']}_{$ds['id']}_expression.tsv");
    }

    /** The skyline chart: SVG (default, canonical), PNG or PDF, chosen with format=. */
    public static function expressionChart(string $datasetId, string $symbol, array $query): Response
    {
        $p = new Params($query);
        $c = self::common($p);
        $format = $p->enum('format', ['svg', 'png', 'pdf'], 'svg');
        $scale = $p->enum('scale', ['linear', 'log10'], 'linear');
        $range = $p->enum('range', ['local', 'global'], 'local');
        $dpi = $format === 'png' ? $p->int('dpi', 150, 72, Render::MAX_DPI) : 96;
        $p->check();
        $ds = Catalog::dataset($datasetId);
        self::release($ds, $c['data_release']);
        $b = self::build($ds, $symbol, $c['population_set'], $c['populations'], $c['order_by'], []);
        $gene = $b['gene']['symbol'];
        $context = $ds['title'] . ', ' . ($b['population_set']['label'] ?? 'selected populations');
        $svg = Render::svg($gene, $b['populations'], $scale, $range, (float) $b['summary']['global_max'], $context, $ds['label_margin']);
        $content = $format === 'svg' ? $svg : Render::convert($svg, $format, $dpi);
        return Http::cached($content, Http::MEDIA[$format],
            self::headers($ds) + ['Link' => '<' . $b['links']['self'] . '>; rel="describedby"; type="application/json"'],
            "{$gene}_{$ds['id']}_skyline.$format");
    }

    /**
     * Several genes in one call (up to BATCH_CAP): one shared population list and one value
     * vector per gene. JSON, or with ?format=tsv a genes x populations matrix (failed genes omitted).
     */
    public static function batch(string $datasetId, string $rawBody, array $query): Response
    {
        $ds = Catalog::dataset($datasetId);
        $q = new Params($query);
        $format = $q->enum('format', ['json', 'tsv'], 'json');
        $q->check();
        $in = json_decode($rawBody, true);
        if (!is_array($in) || array_is_list($in) && $in !== []) {
            throw new Problem(422, 'invalid-parameter', 'Request body must be a JSON object.', ['errors' => [['parameter' => 'body', 'message' => 'invalid JSON']]]);
        }
        $p = new Params([]);
        $symbols = $in['symbols'] ?? null;
        if (!is_array($symbols) || !array_is_list($symbols) || count($symbols) < 1 || array_filter($symbols, fn($s) => !is_string($s))) {
            $p->addError('symbols', 'a non-empty list of strings is required');
            $symbols = [];
        }
        $set = $in['population_set'] ?? null;
        if ($set !== null && !is_string($set)) {
            $p->addError('population_set', 'Input should be a valid string');
            $set = null;
        }
        $pops = $in['populations'] ?? null;
        if ($pops !== null && !is_string($pops) && !(is_array($pops) && array_is_list($pops) && !array_filter($pops, fn($s) => !is_string($s)))) {
            $p->addError('populations', 'Input should be a list of population ids or a comma-separated string');
            $pops = null;
        }
        $release = $in['data_release'] ?? null;
        if ($release !== null && !is_string($release)) {
            $p->addError('data_release', 'Input should be a valid string');
            $release = null;
        }
        $p->check();
        self::release($ds, $release);
        if (count($symbols) > self::BATCH_CAP) {
            throw new Problem(413, 'batch-too-large', count($symbols) . ' symbols requested; the cap is ' . self::BATCH_CAP . ' per call.', ['cap' => self::BATCH_CAP]);
        }
        [$ids, $ps] = self::selection($ds, $set, $pops);

        $resolved = [];
        $results = [];
        foreach ($symbols as $i => $sym) {
            try {
                $resolved[$i] = self::resolve($sym);
            } catch (Problem $e) {
                $results[$i] = ['query' => $sym, 'status' => $e->status, 'problem' => $e->body()];
            }
        }
        $values = Store::expression($ds, array_map(fn($r) => $r[0], $resolved), $ids);
        foreach ($resolved as $i => [$symbol, $how]) {
            if (!isset($values[$symbol])) {
                $e = self::notInDataset($ds, $symbol);
                $results[$i] = ['query' => $symbols[$i], 'status' => $e->status, 'problem' => $e->body()];
                continue;
            }
            $results[$i] = ['query' => $symbols[$i], 'status' => 200, 'symbol' => $symbol, 'resolved_from' => $how,
                'values' => array_map(fn($id) => $values[$symbol][$id], $ids)];
        }
        ksort($results);
        $results = array_values($results);
        $headers = self::headers($ds);

        if ($format === 'tsv') {
            $rows = [];
            foreach ($results as $r) {
                if ($r['status'] === 200) {
                    $rows[] = array_merge([$r['symbol']], $r['values']);
                }
            }
            $cols = array_merge(['gene'], $ids);
            return new Response(Http::tsv($cols, $rows), Http::MEDIA['tsv'], 200,
                $headers + ['Content-Disposition' => 'inline; filename="' . $ds['id'] . '_expression_matrix.tsv"']);
        }
        $all = Store::populations($ds);
        $out = [
            'dataset' => $ds['id'],
            'population_set' => $ps === null ? null : $ps['id'],
            'unit' => Catalog::UNIT,
            'populations' => array_map(fn($id) => ['id' => $id, 'short_name' => $all[$id]['short_name'], 'group' => $all[$id]['group']], $ids),
            'requested' => count($symbols),
            'succeeded' => count(array_filter($results, fn($r) => $r['status'] === 200)),
            'results' => $results,
            'provenance' => self::provenance($ds),
        ];
        return new Response(Http::json($out), Http::MEDIA['json'], 200, $headers);
    }
}
