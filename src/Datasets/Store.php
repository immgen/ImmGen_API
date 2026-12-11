<?php
// Reads the DataPage table (ImmGen_datasets) and merges it with the build manifest into one
// record per GEO series. Columns are read by position, as dataPage_get_data.php does:
//   0 Name, 1 GeoAccession, 2 Description, 3 CellTypes, 4 DataTypes, 5-14 PubMed..PubMed10,
//   15 NormalizedData, 16 NormalizedName, 17 RawGeneCount, 18 RawName.
// No ORDER BY: rows keep their stored order, which is the order the browser shows.

declare(strict_types=1);

namespace ImmGen\Api\Datasets;

use ImmGen\Api\Db;
use PDO;

final class Store
{
    private const NOT_APPLICABLE = 'Not Applicable';
    private const MEDIA = [
        'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values', 'txt' => 'text/plain',
        'csv.gz' => 'application/gzip', 'tsv.gz' => 'application/gzip', 'txt.gz' => 'application/gzip',
        'tar' => 'application/x-tar', 'bw' => 'application/octet-stream', 'bed' => 'text/plain', 'bed.gz' => 'application/gzip',
    ];

    private static ?Store $instance = null;
    private ?array $records = null;

    public static function get(): Store
    {
        return self::$instance ??= new Store();
    }

    public function name(): string
    {
        return Db::name();
    }

    /** id => record, in browser order. */
    public function all(): array
    {
        if ($this->records !== null) {
            return $this->records;
        }
        $raw = Db::rows('SELECT * FROM ' . Db::col(Catalog::TABLE) . ' LIMIT ' . Catalog::MAX_ROWS, [], PDO::FETCH_NUM);
        $out = [];
        foreach ($raw as $row) {
            $acc = strtoupper(self::text($row[1] ?? ''));
            if ($acc === '' || isset($out[$acc])) {
                if ($acc !== '') {
                    error_log("ImmGen API: duplicate row for $acc in " . Catalog::TABLE . '; the first is served');
                }
                continue;
            }
            $out[$acc] = $this->record($acc, $row, count($out) + 1);
        }
        return $this->records = $out;
    }

    public function find(string $id): ?array
    {
        return $this->all()[strtoupper(trim($id))] ?? null;
    }

    // ------------------------------------------------------------------ record

    private function record(string $acc, array $row, int $order): array
    {
        $m = Catalog::manifest();
        $geo = $m['series'][$acc] ?? null;
        $dt = Catalog::dataType(self::text($row[4] ?? ''));
        $assay = Catalog::ASSAY_OVERRIDES[$acc] ?? $dt['assay'];
        $public = $geo['public_date'] ?? null;
        return [
            'id' => $acc,
            'order' => $order,
            'name' => self::text($row[0] ?? ''),
            'description' => self::text($row[2] ?? ''),
            'data_type' => ['id' => $dt['id'], 'label' => $dt['label']],
            'assay' => ['id' => $assay, 'label' => Catalog::ASSAYS[$assay] ?? $assay],
            'species' => $geo['species'] ?? [],
            'cell_types' => self::cellTypes(self::text($row[3] ?? '')),
            'year' => is_string($public) && $public !== '' ? (int) substr($public, 0, 4) : null,
            'dates' => ['public' => $public, 'submitted' => $geo['submission_date'] ?? null, 'last_updated' => $geo['last_update_date'] ?? null],
            'sample_count' => isset($geo['n_samples']) ? (int) $geo['n_samples'] : null,
            'platforms' => $geo['platforms'] ?? [],
            'series_types' => $geo['series_types'] ?? [],
            'accessions' => [
                'geo' => $acc,
                'sra' => $geo['sra'] ?? [],
                'bioproject' => $geo['bioproject'] ?? null,
                'superseries' => $geo['subseries_of'] ?? [],
                'subseries' => $geo['superseries_of'] ?? [],
            ],
            'geo' => $geo === null ? null : ['title' => $geo['title'] ?? null, 'summary' => $geo['summary'] ?? null],
            'publications' => self::publications(array_slice($row, 5, 10), $geo['pubmed_ids'] ?? []),
            'files' => self::files($acc, $row, $geo['supplementary_files'] ?? []),
            'samples' => $geo['samples'] ?? null,
        ];
    }

    /** Trimmed, whitespace-collapsed, valid UTF-8. */
    public static function text(mixed $v): string
    {
        $s = (string) ($v ?? '');
        if ($s !== '' && !preg_match('//u', $s)) {
            $s = function_exists('mb_convert_encoding') ? mb_convert_encoding($s, 'UTF-8', 'Windows-1252') : (string) @iconv('Windows-1252', 'UTF-8//IGNORE', $s);
        }
        return trim((string) (preg_replace('/\s+/u', ' ', $s) ?? $s));
    }

    private static function cellTypes(string $s): array
    {
        $out = [];
        foreach (explode(',', $s) as $c) {
            $c = rtrim(trim($c), '.');
            if ($c !== '' && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** PubMed columns hold PMIDs and some PMC ids; GEO-linked PubMed ids not in the table are added with source GEO. */
    private static function publications(array $cells, array $geoPmids): array
    {
        $m = Catalog::manifest();
        $out = [];
        $seen = [];
        $add = function (?string $pmid, ?string $pmcid, string $source) use (&$out, &$seen, $m): void {
            $pmcid ??= $pmid !== null ? ($m['publications'][$pmid]['pmcid'] ?? null) : null;
            $key = $pmid ?? $pmcid;
            if ($key === null || isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $out[] = ['pmid' => $pmid, 'pmcid' => $pmcid, 'source' => $source];
        };
        foreach ($cells as $cell) {
            $v = strtoupper(self::text($cell));
            if ($v === '') {
                continue;
            }
            if (preg_match('/^PMC\d+$/', $v)) {
                $add(isset($m['pmc_to_pmid'][$v]) ? (string) $m['pmc_to_pmid'][$v] : null, $v, 'ImmGen');
            } elseif (preg_match('/^\d+$/', $v)) {
                $add($v, null, 'ImmGen');
            } else {
                error_log("ImmGen API: unrecognised PubMed id '$v' in " . Catalog::TABLE);
            }
        }
        foreach ($geoPmids as $pmid) {
            $add((string) $pmid, null, 'GEO');
        }
        return $out;
    }

    private static function files(string $acc, array $row, array $geoFiles): array
    {
        $m = Catalog::manifest();
        $out = [];
        $stats = function (string $url) use ($m): array {
            $f = $m['files'][$url] ?? [];
            return [
                'size_bytes' => isset($f['size_bytes']) ? (int) $f['size_bytes'] : null,
                'last_modified' => $f['last_modified'] ?? null,
                'checksum' => empty($f['sha256']) ? null : ['algorithm' => 'sha256', 'value' => $f['sha256']],
            ];
        };
        foreach ([['normalized', 'normalized-table', 15, 16], ['raw', 'raw-count-table', 17, 18]] as [$id, $kind, $fileCol, $labelCol]) {
            $name = self::text($row[$fileCol] ?? '');
            if ($name === '' || strcasecmp($name, self::NOT_APPLICABLE) === 0) {
                continue;
            }
            $url = Catalog::FILE_HOST . rawurlencode($acc) . '/' . rawurlencode("$name.csv");
            $label = self::text($row[$labelCol] ?? '');
            $out[] = ['id' => $id, 'kind' => $kind, 'label' => $label !== '' ? $label : "$name.csv", 'filename' => "$name.csv",
                'format' => 'csv', 'media_type' => self::MEDIA['csv'], 'host' => 'ImmGen storage (sharehost.hms.harvard.edu)', 'url' => $url] + $stats($url);
        }
        foreach (Catalog::EXTRA_FILES[$acc] ?? [] as $x) {
            $url = Catalog::FILE_HOST . rawurlencode($x['path']);
            $out[] = ['id' => $x['id'], 'kind' => $x['kind'], 'label' => $x['label'], 'filename' => basename($x['path']),
                'format' => 'csv', 'media_type' => self::MEDIA['csv'], 'host' => 'ImmGen storage (sharehost.hms.harvard.edu)', 'url' => $url] + $stats($url);
        }
        foreach ($geoFiles as $ftp) {
            $name = basename((string) $ftp);
            $fmt = preg_match('/\.((?:csv|tsv|txt|bed)\.gz|csv|tsv|txt|tar|bw|bed)$/i', $name, $x) ? strtolower($x[1]) : 'other';
            $out[] = ['id' => $name, 'kind' => 'geo-supplementary', 'label' => $name, 'filename' => $name, 'format' => $fmt,
                'media_type' => self::MEDIA[$fmt] ?? 'application/octet-stream', 'host' => 'NCBI GEO', 'url' => Catalog::https((string) $ftp),
                'size_bytes' => null, 'last_modified' => null, 'checksum' => null];
        }
        return $out;
    }
}
