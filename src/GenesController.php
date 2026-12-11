<?php
// Shared gene endpoints: resolver, catalogue sync and annotation.

declare(strict_types=1);

namespace ImmGen\Api;

use ImmGen\Api\Constellation\Catalog;
use ImmGen\Api\Constellation\Store;

final class GenesController
{
    public static function genes(array $query): Response
    {
        $p = new Params($query);
        $q = $p->str('query');
        $dataset = $p->str('dataset');
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $limit = $p->int('limit', 10, 1, 1000);
        $offset = $p->int('offset', 0, 0, PHP_INT_MAX);
        $p->check();
        if ($dataset !== null && !in_array($dataset, array_column(Catalog::datasets(), 'id'), true)) {
            throw new Problem(404, 'not-found', "No dataset '$dataset'.", ['available' => array_column(Catalog::datasets(), 'id')]);
        }
        $cat = Genes::get();

        if ($q !== null) {
            $matches = $cat->search($q, $limit, $dataset);
            if ($format === 'tsv') {
                $rows = array_map(function ($m) use ($cat) {
                    $g = $cat->record($m['symbol']);
                    return [$m['symbol'], $m['match'], $m['matched'], $m['score'], $g['type'], implode('|', $g['synonyms']), implode('|', $g['datasets'])];
                }, $matches);
                return Http::cached(Http::tsv(['symbol', 'match', 'matched', 'score', 'type', 'synonyms', 'datasets'], $rows), Http::MEDIA['tsv']);
            }
            return Http::cachedJson([
                'query' => $q,
                'count' => count($matches),
                'candidates' => array_map(function ($m) use ($cat) {
                    $g = $cat->record($m['symbol']);
                    return $m + ['type' => $g['type'], 'datasets' => $g['datasets'], 'href' => Http::absolute('/v1/genes/' . rawurlencode($m['symbol']))];
                }, $matches),
            ]);
        }

        $symbols = $cat->symbols();
        if ($dataset !== null) {
            $symbols = array_values(array_filter($symbols, fn($s) => $cat->inDataset($s, $dataset)));
        }
        if ($format === 'tsv') {
            $rows = (function () use ($symbols, $cat) {
                foreach ($symbols as $s) {
                    $g = $cat->record($s);
                    yield [$s, $g['type'], implode('|', $g['synonyms']), implode('|', $g['datasets'])];
                }
            })();
            return Http::cached(Http::tsv(['symbol', 'type', 'synonyms', 'datasets'], $rows), Http::MEDIA['tsv'], [], 'immgen_genes.tsv');
        }
        return Http::cachedJson([
            'total' => count($symbols),
            'offset' => $offset,
            'limit' => $limit,
            'genes' => array_map(fn($s) => $cat->record($s), array_slice($symbols, $offset, $limit)),
        ]);
    }

    public static function gene(string $symbol): Response
    {
        $cat = Genes::get();
        [$sym, $how] = $cat->resolve($symbol);
        $store = Store::get();
        $rec = $cat->record($sym);
        $ann = $store->annotation($sym) ?? ['symbol' => $sym, 'type' => $rec['type'], 'synonyms' => $rec['synonyms']];
        $ann += ['type' => $rec['type']];
        $ann['query'] = $symbol;
        $ann['resolved_from'] = $how;
        $ann['constellations'] = array_map(
            fn($d) => ['dataset' => $d, 'href' => Http::absolute(Catalog::PREFIX . "/datasets/$d/constellations/" . rawurlencode($sym))],
            $rec['datasets'],
        );
        $ids = $ann['ids'] ?? [];
        $ann['external_links'] = (object) array_filter([
            'ncbi' => !empty($ids['entrez']) ? "https://www.ncbi.nlm.nih.gov/gene/{$ids['entrez']}" : null,
            'ensembl' => !empty($ids['ensembl']) ? "https://www.ensembl.org/Mus_musculus/geneview?gene={$ids['ensembl']}" : null,
            'alliance' => !empty($ids['mgi']) ? "https://www.alliancegenome.org/gene/{$ids['mgi']}" : null,
        ]);
        $ann['annotation_complete'] = true;
        $ann['provenance'] = [
            'source' => 'ImmGen gene annotation (GENCODE vM25, MGI, NCBI, KEGG, GO)',
            'data_release' => Catalog::DATA_RELEASE,
            'retrieved_at' => Catalog::RELEASE_DATE,
            'backend' => $store->name(),
        ];
        return Http::cachedJson($ann);
    }
}
