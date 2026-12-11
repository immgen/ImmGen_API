<?php
// Gene Constellation endpoints: datasets, population sets, constellations, figures.

declare(strict_types=1);

namespace ImmGen\Api\Constellation;

use ImmGen\Api\Genes;
use ImmGen\Api\Http;
use ImmGen\Api\Params;
use ImmGen\Api\Problem;
use ImmGen\Api\Response;

final class Controller
{
    public const BATCH_CAP = 100;
    private const SIGNS = ['positive', 'negative'];
    private const ORDERS = ['secondary_correlation', 'correlation', 'gene_location'];
    private const INCLUDE = ['expression', 'annotation', 'populations'];
    private const CHROMOSOMES = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14', '15', '16', '17', '18', '19', 'X', 'Y', 'MT'];

    // ------------------------------------------------------------------ helpers

    private static function release(?string $release): void
    {
        if ($release !== null && $release !== '' && $release !== Catalog::DATA_RELEASE) {
            throw new Problem(404, 'release-not-available', "Data release '$release' is not served; current release is " . Catalog::DATA_RELEASE . '.',
                ['available' => [Catalog::DATA_RELEASE]]);
        }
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
            throw new Problem(422, 'invalid-parameter', 'include: unknown value(s) ' . implode(', ', $bad) . '; allowed ' . implode(', ', self::INCLUDE) . '.');
        }
        return $items;
    }

    public static function provenance(): array
    {
        return [
            'source' => 'ImmGen Gene Constellation (rstats.immgen.org/GeneConstellation)',
            'data_release' => Catalog::DATA_RELEASE,
            'retrieved_at' => Catalog::RELEASE_DATE,
            'backend' => Store::get()->name(),
        ];
    }

    private static function resolveForDataset(array $ds, string $query): array
    {
        [$symbol, $how] = Genes::get()->resolve($query, $ds['id']);
        if (!Store::get()->hasConstellation($ds, $symbol)) {
            throw new Problem(404, 'below-threshold',
                "$symbol is in the gene catalogue but has no constellation in '{$ds['id']}': it is not expressed above "
                . Catalog::EXPRESSION_FLOOR . ' in at least ' . Catalog::EXPRESSION_MIN_POPULATIONS . ' populations.',
                ['symbol' => $symbol, 'datasets_with_constellation' => Genes::get()->datasets($symbol)]);
        }
        return [$symbol, $how];
    }

    private static function datasetBody(array $ds, bool $detail): array
    {
        $body = [
            'id' => $ds['id'],
            'title' => $ds['title'],
            'data_group' => $ds['data_group'],
            'description' => $ds['description'],
            'assay' => 'RNA-seq (ULI)',
            'species' => 'Mus musculus',
            'genome' => Catalog::GENOME,
            'data_release' => Catalog::DATA_RELEASE,
            'apps' => ['gene-constellation'],
            'population_sets' => array_column($ds['population_sets'], 'id'),
        ];
        if ($detail) {
            $n = Genes::get()->countInDataset($ds['id']);
            $body['constellation'] = [
                'method' => Catalog::CORRELATION_METHOD,
                'correlation' => 'pearson',
                'partners_stored_per_sign' => Catalog::TOP_N,
                'expression_filter' => ['min_expression_exclusive' => Catalog::EXPRESSION_FLOOR, 'min_populations' => Catalog::EXPRESSION_MIN_POPULATIONS],
                'correlation_floor' => "Per gene: only the strongest 50 partners per sign are stored, so a constellation's "
                    . 'correlation_floor (smallest |r| returned) varies by gene and population set.',
                'genes_with_constellation' => $n,
            ];
        }
        return $body;
    }

    private static function setBody(array $ds, array $ps): array
    {
        return ['id' => $ps['id'], 'label' => $ps['label'], 'dataset' => $ds['id'], 'population_count' => count($ps['populations'])];
    }

    private static function neighborBody(array $n, int $rankSecondary): array
    {
        $loc = null;
        if ($n['locus'] !== null) {
            $loc = $n['locus'] + ['assembly' => 'mm10'];
            if (in_array($loc['chr'], self::CHROMOSOMES, true)) {
                $loc['angle'] = round(Catalog::angle($loc['chr'], $loc['start'], $loc['end']), 6);
            }
        }
        return [
            'symbol' => $n['symbol'],
            'correlation' => round($n['correlation'], 6),
            'rank_correlation' => $n['rank_correlation'],
            'rank_secondary' => $rankSecondary,
            'locus' => $loc,
        ];
    }

    /** Apply min_correlation / limit / order_by; returns [[neighbor, rank_secondary], ...]. */
    private static function select(array $neighbors, ?float $minCorrelation, int $limit, string $orderBy): array
    {
        $items = [];
        foreach ($neighbors as $i => $n) {
            $items[] = [$n, $i + 1];
        }
        if ($minCorrelation !== null) {
            $items = array_values(array_filter($items, fn($t) => abs($t[0]['correlation']) >= $minCorrelation));
        }
        if ($limit < Catalog::TOP_N) {
            $items = array_values(array_filter($items, fn($t) => $t[0]['rank_correlation'] <= $limit));
        }
        if ($orderBy === 'correlation') {
            usort($items, fn($a, $b) => $a[0]['rank_correlation'] <=> $b[0]['rank_correlation']);
        } elseif ($orderBy === 'gene_location') {
            $chrom = array_flip(self::CHROMOSOMES);
            $key = fn($t) => $t[0]['locus'] ? [$chrom[$t[0]['locus']['chr']] ?? 99, $t[0]['locus']['start']] : [100, 0];
            usort($items, fn($a, $b) => $key($a) <=> $key($b));
        }
        return $items;
    }

    private static function queryString(array $params): string
    {
        $q = array_filter($params, fn($v) => $v !== null && $v !== '');
        $q = array_map(fn($v) => is_float($v) ? Http::num($v) : $v, $q);
        return $q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '';
    }

    /** Shared by JSON, TSV, figure and batch responses. */
    public static function build(array $ds, array $ps, string $query, string $sign, ?float $minCorrelation, int $limit, string $orderBy, array $include): array
    {
        $store = Store::get();
        [$symbol, $how] = self::resolveForDataset($ds, $query);
        $neighbors = $store->constellation($ds, $ps, $symbol, $sign === 'positive' ? 1 : -1);
        $floor = $neighbors ? min(array_map(fn($n) => abs($n['correlation']), $neighbors)) : null;
        $items = self::select($neighbors, $minCorrelation, $limit, $orderBy);

        $path = Catalog::PREFIX . "/datasets/{$ds['id']}/constellations/" . rawurlencode($symbol);
        $chart = Catalog::PREFIX . "/datasets/{$ds['id']}/constellation-charts/" . rawurlencode($symbol);
        $qs = self::queryString([
            'population_set' => $ps['id'], 'sign' => $sign, 'min_correlation' => $minCorrelation,
            'limit' => $limit === Catalog::TOP_N ? null : $limit,
            'order_by' => $orderBy === 'secondary_correlation' ? null : $orderBy,
        ]);
        $body = [
            'dataset' => ['id' => $ds['id'], 'title' => $ds['title']],
            'population_set' => ['id' => $ps['id'], 'label' => $ps['label']],
            'gene' => ['symbol' => $symbol, 'query' => $query, 'resolved_from' => $how],
            'sign' => $sign,
            'parameters' => ['order_by' => $orderBy, 'min_correlation' => $minCorrelation, 'limit' => $limit],
            'correlation_floor' => $floor === null ? null : round($floor, 6),
            'count' => count($items),
            'neighbors' => array_map(fn($t) => self::neighborBody($t[0], $t[1]), $items),
        ];
        if (in_array('expression', $include, true)) {
            $symbols = array_merge([$symbol], array_map(fn($t) => $t[0]['symbol'], $items));
            $values = $store->expression($ds, $ps, $symbols);
            $map = [];
            foreach ($symbols as $s) {
                $map[$s] = $values[$s] ?? null;
            }
            $body['expression'] = [
                'unit' => 'normalized expression (as plotted by the browser; floor 0.1)',
                'populations' => $ps['populations'],
                'values' => (object) $map,
            ];
        }
        if (in_array('annotation', $include, true)) {
            $body['annotation'] = $store->annotation($symbol);
        }
        if (in_array('populations', $include, true)) {
            $body['populations'] = $store->populations($ds, $ps);
        }
        $body['provenance'] = self::provenance() + ['method' => Catalog::CORRELATION_METHOD];
        $body['links'] = [
            'self' => Http::absolute($path . $qs),
            'tsv' => Http::absolute($path . ($qs === '' ? '?format=tsv' : $qs . '&format=tsv')),
            'svg' => Http::absolute($chart . ($qs === '' ? '?format=svg' : $qs . '&format=svg')),
            'png' => Http::absolute($chart . ($qs === '' ? '?format=png' : $qs . '&format=png')),
            'pdf' => Http::absolute($chart . ($qs === '' ? '?format=pdf' : $qs . '&format=pdf')),
            'gene' => Http::absolute('/v1/genes/' . rawurlencode($symbol)),
        ];
        return $body;
    }

    /** Common query parameters of the constellation, TSV and figure endpoints. */
    private static function common(Params $p): array
    {
        return [
            'population_set' => $p->str('population_set', 'reference'),
            'sign' => $p->enum('sign', self::SIGNS, 'positive'),
            'min_correlation' => $p->float('min_correlation', null, 0, 1),
            'limit' => $p->int('limit', Catalog::TOP_N, 1, Catalog::TOP_N),
            'order_by' => $p->enum('order_by', self::ORDERS, 'secondary_correlation'),
            'data_release' => $p->str('data_release'),
        ];
    }

    // ---------------------------------------------------------- datasets & populations

    public static function listDatasets(): Response
    {
        return Http::cachedJson([
            'datasets' => array_map(fn($d) => self::datasetBody($d, false), Catalog::datasets()),
            'provenance' => self::provenance(),
        ]);
    }

    public static function getDataset(string $datasetId): Response
    {
        return Http::cachedJson(self::datasetBody(Catalog::dataset($datasetId), true) + ['provenance' => self::provenance()]);
    }

    public static function listPopulationSets(string $datasetId): Response
    {
        $ds = Catalog::dataset($datasetId);
        return Http::cachedJson([
            'dataset' => $ds['id'],
            'population_sets' => array_map(fn($ps) => self::setBody($ds, $ps), $ds['population_sets']),
            'provenance' => self::provenance(),
        ]);
    }

    public static function getPopulationSet(string $datasetId, string $setId): Response
    {
        $ds = Catalog::dataset($datasetId);
        $ps = Catalog::populationSet($ds, $setId);
        return Http::cachedJson(self::setBody($ds, $ps) + ['populations' => Store::get()->populations($ds, $ps), 'provenance' => self::provenance()]);
    }

    public static function listPopulations(string $datasetId, array $query): Response
    {
        $ds = Catalog::dataset($datasetId);
        $p = new Params($query);
        $set = $p->str('population_set');
        $p->check();
        if ($set !== null && $set !== '') {
            $ps = Catalog::populationSet($ds, $set);
            $pops = array_map(fn($row) => $row + ['population_sets' => [$ps['id']]], Store::get()->populations($ds, $ps));
        } else {
            $set = null;
            $seen = [];
            foreach ($ds['population_sets'] as $ps) {
                foreach (Store::get()->populations($ds, $ps) as $row) {
                    if (!isset($seen[$row['id']])) {
                        $seen[$row['id']] = $row + ['population_sets' => []];
                    }
                    $seen[$row['id']]['population_sets'][] = $ps['id'];
                }
            }
            $pops = array_values($seen);
            foreach ($pops as $i => &$row) {
                $row['order'] = $i + 1;
            }
            unset($row);
        }
        return Http::cachedJson([
            'dataset' => $ds['id'], 'population_set' => $set, 'count' => count($pops), 'populations' => $pops, 'provenance' => self::provenance(),
        ]);
    }

    // ------------------------------------------------------------ constellations

    /** One constellation as JSON (default) or, with format=tsv, as a table. */
    public static function constellation(string $datasetId, string $symbol, array $query): Response
    {
        if (preg_match('/^(.+)\.(tsv|svg|png|pdf)$/i', $symbol, $old)) {
            // Removed in 1.3.0: say where the table or figure went instead of reporting an unknown gene.
            $fmt = strtolower($old[2]);
            $where = $fmt === 'tsv' ? 'constellations' : 'constellation-charts';
            $path = Catalog::PREFIX . '/datasets/' . rawurlencode($datasetId) . "/$where/" . rawurlencode($old[1]);
            throw new Problem(404, 'not-found', "The .$fmt URL was removed in API 1.3.0; use " . ($fmt === 'tsv'
                ? 'the constellation URL with format=tsv.' : "/constellation-charts/{symbol}?format=$fmt."),
                ['use' => Http::absolute($path . '?format=' . $fmt)]);
        }
        $p = new Params($query);
        $c = self::common($p);
        $include = $p->str('include');
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $p->check();
        self::release($c['data_release']);
        $ds = Catalog::dataset($datasetId);
        $ps = Catalog::populationSet($ds, $c['population_set']);
        if (str_ends_with($symbol, '.json')) {
            $symbol = substr($symbol, 0, -5);
        }
        $inc = self::includes($include);
        // The table has no expression/annotation/populations columns, so include is not fetched for it.
        $body = self::build($ds, $ps, $symbol, $c['sign'], $c['min_correlation'], $c['limit'], $c['order_by'], $format === 'tsv' ? [] : $inc);
        return $format === 'tsv' ? self::constellationTsv($ds, $ps, $c['sign'], $body) : Http::cachedJson($body);
    }

    private static function constellationTsv(array $ds, array $ps, string $sign, array $b): Response
    {
        $cols = ['dataset', 'population_set', 'gene', 'sign', 'partner', 'correlation', 'rank_correlation', 'rank_secondary', 'chr', 'start', 'end'];
        $rows = [];
        foreach ($b['neighbors'] as $n) {
            $loc = $n['locus'] ?? [];
            $rows[] = [$ds['id'], $ps['id'], $b['gene']['symbol'], $sign, $n['symbol'], $n['correlation'], $n['rank_correlation'],
                $n['rank_secondary'], $loc['chr'] ?? null, $loc['start'] ?? null, $loc['end'] ?? null];
        }
        return Http::cached(Http::tsv($cols, $rows), Http::MEDIA['tsv'],
            ['Link' => '<' . $b['links']['self'] . '>; rel="describedby"; type="application/json"'], $b['gene']['symbol'] . '_constellation.tsv');
    }

    /** The constellation chart: SVG (default, canonical), PNG or PDF, chosen with format=. */
    public static function constellationChart(string $datasetId, string $symbol, array $query): Response
    {
        $p = new Params($query);
        $c = self::common($p);
        $format = $p->enum('format', ['svg', 'png', 'pdf'], 'svg');
        $zoom = $p->float('zoom', null, 0, 0.99);
        $dpi = $format === 'png' ? $p->int('dpi', 150, 72, Render::MAX_DPI) : 96;
        $p->check();
        self::release($c['data_release']);
        $ds = Catalog::dataset($datasetId);
        $ps = Catalog::populationSet($ds, $c['population_set']);
        $b = self::build($ds, $ps, $symbol, $c['sign'], $c['min_correlation'], $c['limit'], $c['order_by'], []);
        $gene = $b['gene']['symbol'];
        $keep = array_flip(array_column($b['neighbors'], 'symbol'));
        $full = Store::get()->constellation($ds, $ps, $gene, $c['sign'] === 'positive' ? 1 : -1);
        $neighbors = array_values(array_filter($full, fn($n) => isset($keep[$n['symbol']]))); // secondary order for slots
        $arrange = $c['order_by'] === 'gene_location' ? 'gene_location' : 'secondary_correlation';
        $z = $zoom ?? ($c['min_correlation'] ?? Render::defaultZoom($b['correlation_floor']));
        $svg = Render::svg($gene, $neighbors, $arrange, $z, "{$ds['title']}, {$ps['label']}, {$c['sign']}");
        $content = $format === 'svg' ? $svg : Render::convert($svg, $format, $dpi);
        return Http::cached($content, Http::MEDIA[$format],
            ['Link' => '<' . $b['links']['self'] . '>; rel="describedby"; type="application/json"'], "{$gene}_constellation.$format");
    }

    public static function batch(string $datasetId, string $rawBody): Response
    {
        $ds = Catalog::dataset($datasetId);
        $in = json_decode($rawBody, true);
        $p = new Params([]);
        if (!is_array($in)) {
            throw new Problem(422, 'invalid-parameter', 'Request body must be a JSON object.', ['errors' => [['parameter' => 'body', 'message' => 'invalid JSON']]]);
        }
        $symbols = $in['symbols'] ?? null;
        if (!is_array($symbols) || !array_is_list($symbols) || count($symbols) < 1 || array_filter($symbols, fn($s) => !is_string($s))) {
            $p->addError('symbols', 'a non-empty list of strings is required');
        }
        $str = function (string $k, ?string $default) use ($in, $p): ?string {
            $v = $in[$k] ?? $default;
            if ($v !== null && !is_string($v)) {
                $p->addError($k, 'Input should be a valid string');
                return $default;
            }
            return $v;
        };
        $set = $str('population_set', 'reference');
        $sign = $str('sign', 'positive');
        if (!in_array($sign, self::SIGNS, true)) {
            $p->addError('sign', "Input should be 'positive' or 'negative'");
        }
        $orderBy = $str('order_by', 'secondary_correlation');
        if (!in_array($orderBy, self::ORDERS, true)) {
            $p->addError('order_by', "Input should be one of " . implode(', ', self::ORDERS));
        }
        $minCor = $in['min_correlation'] ?? null;
        if ($minCor !== null && (!is_int($minCor) && !is_float($minCor) || $minCor < 0 || $minCor > 1)) {
            $p->addError('min_correlation', 'Input should be a number between 0 and 1');
        }
        $limit = $in['limit'] ?? Catalog::TOP_N;
        if (!is_int($limit) || $limit < 1 || $limit > Catalog::TOP_N) {
            $p->addError('limit', 'Input should be an integer between 1 and ' . Catalog::TOP_N);
        }
        $include = $in['include'] ?? null;
        if ($include !== null && (!is_array($include) || array_filter($include, fn($s) => !is_string($s)))) {
            $p->addError('include', 'Input should be a list of strings');
        }
        $release = $str('data_release', null);
        $p->check();

        self::release($release);
        if (count($symbols) > self::BATCH_CAP) {
            throw new Problem(413, 'batch-too-large', count($symbols) . ' symbols requested; the cap is ' . self::BATCH_CAP . ' per call.', ['cap' => self::BATCH_CAP]);
        }
        $ps = Catalog::populationSet($ds, $set);
        $inc = self::includes($include ? implode(',', $include) : null);
        $results = [];
        foreach ($symbols as $sym) {
            try {
                $c = self::build($ds, $ps, $sym, $sign, $minCor === null ? null : (float) $minCor, $limit, $orderBy, $inc);
                unset($c['provenance']);
                $results[] = ['query' => $sym, 'status' => 200, 'constellation' => $c];
            } catch (Problem $e) {
                $results[] = ['query' => $sym, 'status' => $e->status, 'problem' => $e->body()];
            }
        }
        $out = [
            'dataset' => $ds['id'],
            'population_set' => $ps['id'],
            'sign' => $sign,
            'requested' => count($symbols),
            'succeeded' => count(array_filter($results, fn($r) => $r['status'] === 200)),
            'results' => $results,
            'provenance' => self::provenance() + ['method' => Catalog::CORRELATION_METHOD],
        ];
        return new Response(Http::json($out), Http::MEDIA['json'], 200, ['X-Data-Release' => Catalog::DATA_RELEASE]);
    }
}
