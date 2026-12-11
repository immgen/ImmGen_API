<?php
// ImmGen Datasets catalogue endpoints (/v1/datasets): series, files, samples and publications.

declare(strict_types=1);

namespace ImmGen\Api\Datasets;

use ImmGen\Api\Http;
use ImmGen\Api\Params;
use ImmGen\Api\Problem;
use ImmGen\Api\Response;

final class Controller
{
    private const AUTHORS_IN_CITATION = 6;

    // ------------------------------------------------------------------ helpers

    private static function headers(): array
    {
        return ['X-Data-Release' => Catalog::release()];
    }

    private static function json(array $data): Response
    {
        return Http::cached(Http::json($data), Http::MEDIA['json'], self::headers());
    }

    private static function tsv(array $columns, iterable $rows, string $filename, string $describedBy): Response
    {
        return Http::cached(Http::tsv($columns, $rows), Http::MEDIA['tsv'],
            self::headers() + ['Link' => '<' . $describedBy . '>; rel="describedby"; type="application/json"'], $filename);
    }

    public static function provenance(): array
    {
        $m = Catalog::manifest();
        return [
            'source' => 'ImmGen Datasets (' . Catalog::BROWSER . '), table ' . Catalog::TABLE,
            'enrichment' => [
                'generated_at' => $m['generated_at'],
                'sources' => ['NCBI GEO (dates, species, samples, SRA, BioProject, SuperSeries)', 'NCBI PubMed (citations)', 'ImmGen storage (file size, SHA-256)'],
            ],
            'data_release' => Catalog::release(),
            'backend' => Store::get()->name(),
        ];
    }

    private static function path(string $id, string $suffix = ''): string
    {
        return Catalog::PREFIX . '/' . rawurlencode($id) . $suffix;
    }

    /** The series, or 404 dataset-not-found naming the series an accession belongs to when it is a sample, SRA or BioProject id. */
    private static function series(string $id): array
    {
        $id = Store::text($id);
        $r = Store::get()->find($id);
        if ($r !== null) {
            return $r;
        }
        $extra = ['hint' => 'Dataset ids are GEO series accessions (GSE...). Use /v1/datasets?accession= to look up a sample, SRA, BioProject or PubMed id.'];
        $hits = [];
        foreach (Store::get()->all() as $rec) {
            if (self::accessionMatch($rec, $id) !== null) {
                $hits[] = $rec['id'];
            }
        }
        if ($hits) {
            $extra['matches'] = $hits;
        }
        throw new Problem(404, 'dataset-not-found', "No ImmGen series '$id'.", $extra);
    }

    private static function links(array $r): array
    {
        $sra = $r['accessions']['sra'][0] ?? null;
        $bp = $r['accessions']['bioproject'];
        return array_filter([
            'self' => Http::absolute(self::path($r['id'])),
            'files' => Http::absolute(self::path($r['id'], '/files')),
            'samples' => Http::absolute(self::path($r['id'], '/samples')),
            'publications' => Http::absolute(self::path($r['id'], '/publications')),
            'browser' => Catalog::BROWSER,
            'geo' => Catalog::geoUrl($r['id']),
            'geo_supplementary' => Catalog::geoSupplementaryDir($r['id']),
            'sra' => $sra ? 'https://www.ncbi.nlm.nih.gov/sra?term=' . rawurlencode($sra) : null,
            'bioproject' => $bp ? 'https://www.ncbi.nlm.nih.gov/bioproject/' . rawurlencode($bp) : null,
        ], fn($v) => $v !== null);
    }

    private static function datasetBody(array $r, bool $detail): array
    {
        $body = [
            'id' => $r['id'],
            'name' => $r['name'],
            'description' => $r['description'],
            'data_type' => $r['data_type'],
            'assay' => $r['assay'],
            'species' => $r['species'],
            'cell_types' => $r['cell_types'],
            'year' => $r['year'],
            'dates' => $r['dates'],
            'sample_count' => $r['sample_count'],
            'platforms' => $r['platforms'],
            'accessions' => $r['accessions'],
            'publications' => $r['publications'],
            'files' => array_map(fn($f) => [
                'id' => $f['id'], 'kind' => $f['kind'], 'label' => $f['label'], 'url' => $f['url'], 'size_bytes' => $f['size_bytes'],
            ], array_values(array_filter($r['files'], fn($f) => $f['kind'] !== 'geo-supplementary'))),
            'data_release' => Catalog::release(),
            'license' => Catalog::LICENSE,
            'order' => $r['order'],
        ];
        if ($detail) {
            $body['geo'] = $r['geo'] === null ? null : $r['geo'] + ['series_types' => $r['series_types']];
        }
        $body['links'] = self::links($r);
        return $body;
    }

    // ------------------------------------------------------------------ filters

    /** alias => canonical id for data_type / assay values (id, label or the table's own spelling). */
    private static function vocabulary(string $kind): array
    {
        $map = [];
        if ($kind === 'data_type') {
            foreach (Catalog::DATA_TYPES as $raw => [$id, $label]) {
                $map[Catalog::slug($raw)] = $map[Catalog::slug($label)] = $map[$id] = $id;
            }
            foreach (Store::get()->all() as $r) {
                $map[$r['data_type']['id']] ??= $r['data_type']['id'];
            }
        } else {
            foreach (Catalog::ASSAYS as $id => $label) {
                $map[Catalog::slug($label)] = $map[$id] = $id;
            }
        }
        $map['z-other'] = 'other';
        return $map;
    }

    private static function filters(Params $p): array
    {
        $f = [];
        foreach (['q', 'cell_type', 'species', 'accession'] as $k) {
            $v = Store::text($p->str($k, ''));
            $f[$k] = $v === '' ? null : $v;
        }
        foreach (['data_type', 'assay'] as $k) {
            $v = Store::text($p->str($k, ''));
            $f[$k] = null;
            if ($v === '') {
                continue;
            }
            $vocab = self::vocabulary($k);
            $ids = [];
            foreach (array_filter(array_map('trim', explode(',', $v)), fn($s) => $s !== '') as $item) {
                $id = $vocab[Catalog::slug($item)] ?? null;
                if ($id === null) {
                    $p->addError($k, "unknown value '$item'; allowed " . implode(', ', array_values(array_unique($vocab))));
                } else {
                    $ids[] = $id;
                }
            }
            if ($ids) {
                $f[$k] = array_values(array_unique($ids));
            } elseif (!array_filter(array_map('trim', explode(',', $v)), fn($s) => $s !== '')) {
                $p->addError($k, 'Input should list at least one value');
            }
        }
        $y = Store::text($p->str('year', ''));
        $f['year'] = null;
        if ($y !== '') {
            if (preg_match('/^(\d{4})?\s*-\s*(\d{4})?$/', $y, $m) && (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '')) {
                $f['year'] = [($m[1] ?? '') === '' ? 0 : (int) $m[1], ($m[2] ?? '') === '' ? 9999 : (int) $m[2]];
            } elseif (preg_match('/^\d{4}$/', $y)) {
                $f['year'] = [(int) $y, (int) $y];
            } else {
                $p->addError('year', "Input should be a year (2018) or a range (2015-2018, 2015-, -2018)");
            }
            if ($f['year'] !== null && $f['year'][0] > $f['year'][1]) {
                $p->addError('year', 'range start is after its end');
                $f['year'] = null;
            }
        }
        return $f;
    }

    /** How a series matches a reverse-lookup accession, or null. */
    private static function accessionMatch(array $r, string $accession): ?string
    {
        $a = strtoupper(trim($accession));
        $acc = $r['accessions'];
        if ($a === $r['id']) {
            return 'geo';
        }
        if (in_array($a, $acc['sra'], true)) {
            return 'sra';
        }
        if ($acc['bioproject'] !== null && $a === strtoupper($acc['bioproject'])) {
            return 'bioproject';
        }
        if (in_array($a, $acc['superseries'], true)) {
            return 'superseries';  // this series is part of the requested SuperSeries
        }
        if (in_array($a, $acc['subseries'], true)) {
            return 'subseries';  // the requested series is part of this SuperSeries
        }
        $pmid = preg_match('/^(?:PMID:?\s*)?(\d+)$/', $a, $m) ? $m[1] : null;
        foreach ($r['publications'] as $pub) {
            if (($pmid !== null && $pub['pmid'] === $pmid) || ($pub['pmcid'] !== null && strtoupper($pub['pmcid']) === $a)) {
                return 'publication';
            }
        }
        if (str_starts_with($a, 'GSM')) {
            foreach ($r['samples'] ?? [] as $s) {
                if ($s['accession'] === $a) {
                    return 'sample';
                }
            }
        }
        return null;
    }

    private static function lower(string $s): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    }

    /** null when the series does not pass the filters, else ['matched_on' => ?string]. */
    private static function matches(array $r, array $f): ?array
    {
        if ($f['data_type'] !== null && !in_array($r['data_type']['id'], $f['data_type'], true)) {
            return null;
        }
        if ($f['assay'] !== null && !in_array($r['assay']['id'], $f['assay'], true)) {
            return null;
        }
        if ($f['year'] !== null && ($r['year'] === null || $r['year'] < $f['year'][0] || $r['year'] > $f['year'][1])) {
            return null;
        }
        if ($f['species'] !== null) {
            $want = self::lower(Catalog::SPECIES_ALIASES[self::lower($f['species'])] ?? $f['species']);
            if (!in_array($want, array_map([self::class, 'lower'], $r['species']), true)) {
                return null;
            }
        }
        if ($f['cell_type'] !== null) {
            $want = self::lower(Store::text($f['cell_type']));
            if (!array_filter($r['cell_types'], fn($c) => str_contains(self::lower($c), $want))) {
                return null;
            }
        }
        if ($f['q'] !== null) {
            $hay = self::lower(implode(' ', [$r['id'], $r['name'], $r['description'], implode(', ', $r['cell_types']),
                $r['data_type']['label'], $r['assay']['label'], $r['geo']['title'] ?? '']));
            foreach (preg_split('/\s+/', self::lower($f['q'])) as $term) {
                if ($term !== '' && !str_contains($hay, $term)) {
                    return null;
                }
            }
        }
        $on = null;
        if ($f['accession'] !== null) {
            $on = self::accessionMatch($r, $f['accession']);
            if ($on === null) {
                return null;
            }
        }
        return ['matched_on' => $on];
    }

    /** [[record, match], ...] in browser order. */
    private static function select(array $f): array
    {
        $out = [];
        foreach (Store::get()->all() as $r) {
            $m = self::matches($r, $f);
            if ($m !== null) {
                $out[] = [$r, $m];
            }
        }
        return $out;
    }

    private static function applied(array $f): array
    {
        $out = [];
        foreach ($f as $k => $v) {
            if ($v === null) {
                continue;
            }
            if ($k === 'year') {
                $v = $v[0] === $v[1] ? (string) $v[0] : ($v[0] ?: '') . '-' . ($v[1] === 9999 ? '' : $v[1]);
            }
            $out[$k] = $v;
        }
        return $out;
    }

    // ------------------------------------------------------------------ series

    public static function listDatasets(array $query): Response
    {
        $p = new Params($query);
        $f = self::filters($p);
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $limit = $p->int('limit', Catalog::MAX_ROWS, 1, Catalog::MAX_ROWS);
        $offset = $p->int('offset', 0, 0, PHP_INT_MAX);
        $p->check();
        $hits = self::select($f);
        $page = array_slice($hits, $offset, $limit);
        // Links are rebuilt from the parsed parameters (as Constellation does), never from the raw query string.
        $build = fn(array $q) => $q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '';
        $qs = $build(array_diff_key($query, ['format' => 1]));
        $qsTsv = $build(array_merge($query, ['format' => 'tsv']));

        if ($format === 'tsv') {
            $cols = ['id', 'name', 'data_type', 'assay', 'species', 'cell_types', 'year', 'public_date', 'sample_count', 'pubmed_ids',
                'sra', 'bioproject', 'superseries', 'normalized_table_url', 'raw_table_url', 'geo_url', 'description'];
            $rows = array_map(function ($t) {
                [$r] = $t;
                $file = fn(string $id) => array_values(array_filter($r['files'], fn($x) => $x['id'] === $id))[0]['url'] ?? null;
                return [$r['id'], $r['name'], $r['data_type']['label'], $r['assay']['label'], implode('|', $r['species']), implode('|', $r['cell_types']),
                    $r['year'], $r['dates']['public'], $r['sample_count'], implode('|', array_filter(array_column($r['publications'], 'pmid'))),
                    implode('|', $r['accessions']['sra']), $r['accessions']['bioproject'], implode('|', $r['accessions']['superseries']),
                    $file('normalized'), $file('raw'), Catalog::geoUrl($r['id']), $r['description']];
            }, $page);
            return self::tsv($cols, $rows, 'immgen_datasets.tsv', Http::absolute(Catalog::PREFIX . $qs));
        }
        return self::json([
            'total' => count($hits),
            'offset' => $offset,
            'limit' => $limit,
            'filters' => (object) self::applied($f),
            'datasets' => array_map(fn($t) => self::datasetBody($t[0], false) + ($t[1]['matched_on'] !== null ? ['matched_on' => $t[1]['matched_on']] : []), $page),
            'provenance' => self::provenance(),
            'links' => [
                'self' => Http::absolute(Catalog::PREFIX . $qs),
                'tsv' => Http::absolute(Catalog::PREFIX . $qsTsv),
                'browser' => Catalog::BROWSER,
            ],
        ]);
    }

    public static function getDataset(string $id): Response
    {
        return self::json(self::datasetBody(self::series($id), true) + ['provenance' => self::provenance()]);
    }

    // ------------------------------------------------------------------ files

    private static function fileBody(array $r, array $f): array
    {
        $self = self::path($r['id'], '/files/' . rawurlencode($f['id']));
        return $f + ['dataset' => $r['id'], 'links' => [
            'self' => Http::absolute($self),
            'download' => Http::absolute($self . '/download'),
            'dataset' => Http::absolute(self::path($r['id'])),
        ]];
    }

    private static function file(array $r, string $fileId): array
    {
        $fileId = Store::text($fileId);
        foreach ([true, false] as $exact) {
            foreach ($r['files'] as $f) {
                if ($exact ? $f['id'] === $fileId : strcasecmp($f['id'], $fileId) === 0) {
                    return $f;
                }
            }
        }
        throw new Problem(404, 'file-not-found', "Series {$r['id']} has no file '$fileId'.", ['available' => array_column($r['files'], 'id')]);
    }

    public static function listFiles(string $id, array $query): Response
    {
        $p = new Params($query);
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $p->check();
        $r = self::series($id);
        $files = array_map(fn($f) => self::fileBody($r, $f), $r['files']);
        if ($format === 'tsv') {
            $cols = ['dataset', 'id', 'kind', 'label', 'filename', 'format', 'size_bytes', 'sha256', 'last_modified', 'host', 'url'];
            $rows = array_map(fn($f) => [$r['id'], $f['id'], $f['kind'], $f['label'], $f['filename'], $f['format'], $f['size_bytes'],
                $f['checksum']['value'] ?? null, $f['last_modified'], $f['host'], $f['url']], $files);
            return self::tsv($cols, $rows, "{$r['id']}_files.tsv", Http::absolute(self::path($r['id'], '/files')));
        }
        $sra = $r['accessions']['sra'];
        return self::json([
            'dataset' => $r['id'],
            'count' => count($files),
            'files' => $files,
            'other_sources' => array_values(array_filter([
                ['name' => 'GEO supplementary files', 'url' => Catalog::geoSupplementaryDir($r['id'])],
                $sra ? ['name' => 'SRA raw reads', 'url' => 'https://www.ncbi.nlm.nih.gov/sra?term=' . rawurlencode($sra[0]), 'accessions' => $sra] : null,
            ], fn($x) => $x !== null && $x['url'] !== null)),
            'note' => 'The API describes files and redirects downloads; it never streams them. Sizes and SHA-256 are from the catalogue build (provenance.enrichment.generated_at).',
            'provenance' => self::provenance(),
        ]);
    }

    public static function getFile(string $id, string $fileId): Response
    {
        $r = self::series($id);
        return self::json(self::fileBody($r, self::file($r, $fileId)) + ['provenance' => self::provenance()]);
    }

    public static function download(string $id, string $fileId): Response
    {
        $r = self::series($id);
        $f = self::file($r, $fileId);
        return new Response('', 'text/plain', 302, [
            'Location' => $f['url'],
            'Cache-Control' => 'public, max-age=' . (int) immgen_config()['cache_max_age'],
            'Link' => '<' . Http::absolute(self::path($r['id'], '/files/' . rawurlencode($f['id']))) . '>; rel="describedby"; type="application/json"',
        ] + self::headers());
    }

    // ------------------------------------------------------------------ samples, publications

    public static function samples(string $id, array $query): Response
    {
        $p = new Params($query);
        $format = $p->enum('format', ['json', 'tsv'], 'json');
        $p->check();
        $r = self::series($id);
        $samples = array_map(fn($s) => ['accession' => $s['accession'], 'title' => $s['title'], 'url' => Catalog::geoUrl($s['accession'])], $r['samples'] ?? []);
        if ($format === 'tsv') {
            return self::tsv(['dataset', 'accession', 'title', 'url'], array_map(fn($s) => [$r['id'], $s['accession'], $s['title'], $s['url']], $samples),
                "{$r['id']}_samples.tsv", Http::absolute(self::path($r['id'], '/samples')));
        }
        $body = [
            'dataset' => $r['id'],
            'available' => $r['samples'] !== null,
            'count' => count($samples),
            'source' => 'NCBI GEO',
            'samples' => $samples,
        ];
        if ($r['accessions']['subseries']) {
            $body['note'] = 'SuperSeries: samples of its SubSeries (' . implode(', ', $r['accessions']['subseries']) . ').';
        }
        $body['provenance'] = self::provenance();
        return self::json($body);
    }

    private static function citation(array $p): ?string
    {
        if (empty($p['title']) && empty($p['journal'])) {
            return null;
        }
        $parts = [];
        $a = $p['authors'] ?? [];
        if ($a) {
            $parts[] = implode(', ', array_slice($a, 0, self::AUTHORS_IN_CITATION)) . (count($a) > self::AUTHORS_IN_CITATION ? ', et al.' : '.');
        }
        if (!empty($p['title'])) {
            $parts[] = rtrim($p['title'], '.') . '.';
        }
        $src = (string) ($p['journal'] ?? '');
        if (!empty($p['year'])) {
            $src .= ($src === '' ? '' : '. ') . $p['year'];
        }
        if (!empty($p['volume'])) {
            $src .= ';' . $p['volume'] . (!empty($p['issue']) ? '(' . $p['issue'] . ')' : '');
        }
        if (!empty($p['pages'])) {
            $src .= ':' . $p['pages'];
        }
        if ($src !== '') {
            $parts[] = $src . '.';
        }
        if (!empty($p['doi'])) {
            $parts[] = 'doi:' . $p['doi'] . '.';
        }
        if (!empty($p['pmid'])) {
            $parts[] = 'PMID: ' . $p['pmid'] . '.';
        }
        return implode(' ', $parts);
    }

    private static function publicationBody(array $ref): array
    {
        $meta = $ref['pmid'] !== null ? (Catalog::manifest()['publications'][$ref['pmid']] ?? []) : [];
        $p = [
            'pmid' => $ref['pmid'],
            'pmcid' => $ref['pmcid'] ?? ($meta['pmcid'] ?? null),
            'doi' => $meta['doi'] ?? null,
            'source' => $ref['source'],
            'title' => $meta['title'] ?? null,
            'authors' => $meta['authors'] ?? [],
            'journal' => $meta['journal'] ?? null,
            'year' => $meta['year'] ?? null,
            'volume' => $meta['volume'] ?? null,
            'issue' => $meta['issue'] ?? null,
            'pages' => $meta['pages'] ?? null,
        ];
        $p['citation'] = self::citation($p);
        $p['links'] = array_filter([
            'pubmed' => $p['pmid'] ? "https://pubmed.ncbi.nlm.nih.gov/{$p['pmid']}/" : null,
            'pmc' => $p['pmcid'] ? "https://www.ncbi.nlm.nih.gov/pmc/articles/{$p['pmcid']}/" : null,
            'doi' => $p['doi'] ? 'https://doi.org/' . implode('/', array_map('rawurlencode', explode('/', $p['doi']))) : null,
        ], fn($v) => $v !== null);
        return $p;
    }

    public static function publications(string $id): Response
    {
        $r = self::series($id);
        $pubs = array_map([self::class, 'publicationBody'], $r['publications']);
        return self::json([
            'dataset' => $r['id'],
            'count' => count($pubs),
            'publications' => $pubs,
            'note' => "source 'ImmGen' = listed by the ImmGen Datasets table (the browser's PubMed column); 'GEO' = linked to the series in GEO only.",
            'provenance' => self::provenance(),
        ]);
    }
}
