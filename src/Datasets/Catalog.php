<?php
// ImmGen Datasets catalogue: the registry of ImmGen series (GEO) behind the DataPage browser
// (rstats.immgen.org/DataPage). Rows come from the browser's MySQL table; everything the table
// does not hold (GEO dates, samples, species, SRA/BioProject, citations, file sizes and checksums)
// comes from data/datasets_manifest.json, built by API/tools/build_datasets_manifest.py.

declare(strict_types=1);

namespace ImmGen\Api\Datasets;

final class Catalog
{
    public const PREFIX = '/v1/datasets';
    public const TABLE = 'ImmGen_datasets';
    public const MAX_ROWS = 1000;  // the browser reads LIMIT 0, 30; the API reads every row up to this cap
    public const BROWSER = 'https://rstats.immgen.org/DataPage/';
    public const FILE_HOST = 'https://sharehost.hms.harvard.edu/immgen/';
    public const MANIFEST = 'datasets_manifest.json';
    // Licence of the catalogue's data, as a URL (e.g. https://creativecommons.org/licenses/by/4.0/). Not yet decided: omitted while null.
    public const LICENSE = null;

    /** DataTypes column value => [data_type id, label, assay id]. The browser shows z_Other as "Other". */
    public const DATA_TYPES = [
        'RNASeq' => ['rna-seq', 'RNA-seq', 'rna-seq'],
        'ATAC Seq' => ['atac-seq', 'ATAC-seq', 'atac-seq'],
        'Microarray v1' => ['microarray-v1', 'Microarray v1', 'microarray'],
        'Microarray v2' => ['microarray-v2', 'Microarray v2', 'microarray'],
        'z_Other' => ['other', 'Other', 'other'],
    ];

    public const ASSAYS = [
        'rna-seq' => 'RNA-seq',
        'atac-seq' => 'ATAC-seq',
        'chip-seq' => 'ChIP-seq',
        'microarray' => 'Microarray',
        'other' => 'Other',
    ];

    /** Series whose assay is not implied by their DataTypes value (named in the row itself). */
    public const ASSAY_OVERRIDES = [
        'GSE75250' => 'chip-seq',  // "Genome-wide profilings of IFN-stimulated murine splenic B cells by ChIP-seq", DataTypes z_Other
    ];

    public const SPECIES_ALIASES = ['mouse' => 'Mus musculus', 'human' => 'Homo sapiens'];

    /** Files the browser links to outside the table (DataPage main.js). Keep in sync with the manifest tool. */
    public const EXTRA_FILES = [
        'GSE100738' => [
            ['id' => 'atac-ocrs', 'kind' => 'processed-table', 'label' => 'Processed ATAC-seq data and called peaks', 'path' => 'ImmGenATAC18_AllOCRsInfo.csv'],
        ],
    ];

    /** The build manifest, or an empty one when the file is missing (the API then serves the table alone). */
    public static function manifest(): array
    {
        static $m = null;
        if ($m === null) {
            $file = dirname(__DIR__, 2) . '/data/' . self::MANIFEST;
            $m = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($m)) {
                error_log("ImmGen API: datasets manifest missing or invalid at $file");
                $m = [];
            }
            $m += ['generated_at' => null, 'series' => [], 'publications' => [], 'pmc_to_pmid' => [], 'files' => []];
        }
        return $m;
    }

    /** Catalogue release: the day the manifest was built (YYYYMMDD), sent as X-Data-Release. */
    public static function release(): string
    {
        $at = self::manifest()['generated_at'];
        return is_string($at) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $at, $d) ? $d[1] . $d[2] . $d[3] : 'unversioned';
    }

    public static function dataType(string $raw): array
    {
        if (isset(self::DATA_TYPES[$raw])) {
            [$id, $label, $assay] = self::DATA_TYPES[$raw];
        } else {
            $label = $raw === '' ? 'Other' : $raw;
            $id = self::slug($label);
            $assay = 'other';
        }
        return ['id' => $id, 'label' => $label, 'assay' => $assay];
    }

    public static function slug(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    }

    /** NCBI serves the GEO FTP tree over HTTPS too. */
    public static function https(string $url): string
    {
        return (string) preg_replace('#^ftp://ftp\.ncbi\.nlm\.nih\.gov/#', 'https://ftp.ncbi.nlm.nih.gov/', $url);
    }

    public static function geoUrl(string $acc): string
    {
        return 'https://www.ncbi.nlm.nih.gov/geo/query/acc.cgi?acc=' . rawurlencode($acc);
    }

    public static function geoSupplementaryDir(string $acc): ?string
    {
        if (!preg_match('/^GSE(\d+)$/', $acc, $m)) {
            return null;
        }
        $stub = strlen($m[1]) > 3 ? 'GSE' . substr($m[1], 0, -3) . 'nnn' : 'GSEnnn';
        return "https://ftp.ncbi.nlm.nih.gov/geo/series/$stub/$acc/suppl/";
    }
}
