<?php
// Datasets (the browser's data groups) and population sets served by the RNA-seq Skyline.
// Table names, reference-population lists and exclusions are copied from the browser's
// Skyline/get_data.php, so the API answers exactly what the page plots. Population sets
// other than 'reference' come from the browser's own population-tree files
// (Skyline/resources/*_samples*.json), read from config 'skyline_resources_dir'.

declare(strict_types=1);

namespace ImmGen\Api\Skyline;

use ImmGen\Api\Problem;

final class Catalog
{
    // URL namespace of this app. /v1/datasets is reserved for the ImmGen Datasets catalogue.
    public const PREFIX = '/v1/skyline';
    public const BROWSER = 'https://rstats.immgen.org/Skyline/skyline.html';
    public const RESOURCES_URL = 'https://rstats.immgen.org/Skyline/resources';
    public const GENOME = ['assembly' => 'mm10', 'annotation' => 'GENCODE vM25'];
    public const UNIT = 'normalized expression (DESeq2), as plotted by the browser';
    public const NORMALIZATION = 'ImmGen gene expression data are normalized using DESeq2 and range from 0 to about 50,000. '
        . 'They are not keyed to a metric such as FPKM or TPM. Values are means over the replicates of each population.';

    // The browser's expression-level legend: [label, lower bound (inclusive), upper bound (exclusive) or null, colour].
    public const LEVELS = [
        ['Trace', 0, 5, '#3288bd'],
        ['Very Low', 5, 20, '#99d594'],
        ['Low', 20, 80, '#e6f598'],
        ['Medium', 80, 800, '#fee08b'],
        ['High', 800, 8000, '#fc8d59'],
        ['Very High', 8000, null, '#d53e4f'],
    ];

    // get_data.php always drops these immgenT pseudobulk clusters, whatever the user selects.
    private const IMMGENT_EXCLUDED = ['nonT', 'thymocyte', 'unclear.cl14', 'unclear.cl25', 'unclear.cl37', 'unclear.cl47', 'unclear.miniverse', 'unclear.thymocyte'];

    public static function datasets(): array
    {
        return [
            [
                'id' => 'immgen-uli-rnaseq',
                'title' => 'ImmGen ULI RNASeq',
                'data_group' => 'ImmGen ULI RNASeq',
                'description' => 'ImmGen ultra-low-input RNA-seq of sorted mouse immune and stromal populations (ImmGen ATAC/ULI RNA-seq compendium).',
                'data_release' => '20230510',
                'expression_table' => 'ImmGen_ATAC_ULI_RNAseq_expr_20230510',
                'population_table' => 'ImmGen_data_group_20230510',
                'maximum_table' => 'ImmGen_data_group_maximum_20191122',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_20200610.json',
                'trees' => ['cell_type' => 'immgen_uli_rnaseq_samples.json', 'organ' => 'immgen_uli_rnaseq_samples_by_organ.json'],
                'reference' => ['LTHSC_34-_BM', 'MMP2_150+48+_BM', 'proB_CLP_BM', 'proB_FrBC_BM', 'B_Fo_Sp', 'B_MZ_Sp', 'B_GC_CC_Sp', 'B_PC_Sp', 'B1b_PC', 'preT_DN1_Th', 'T_DP_Th', 'T_4_Nve_Sp', 'NKT_Sp', 'Treg_4_25hi_Sp', 'T_8_Nve_Sp', 'T8_TE_LCMV_d7_Sp', 'T8_Tem_LCMV_d180_Sp', 'Tgd_g2+d1_24a+_Th', 'Tgd_g2+d17_LN', 'Tgd_Sp', 'NK_27-11b+_Sp', 'ILC2_SI', 'ILC3_NKp46-CCR6-_SI', 'ILC3_NKp46+_SI', 'Mo_6C+II-_Bl', 'DC_8+_Sp', 'DC_pDC_Sp', 'GN_BM', 'GN_Thio_PC', 'MC_heparinase_PC', 'MF_PC', 'MF_RP_Sp', 'MF_microglia_CNS', 'MF_Alv_Lu', 'Ep_MEChi_Th', 'LEC_SLN', 'IAP_SLN', 'MAIT_Sp'],
                'reference_except' => null,
                'excluded' => [],
                'sorting_pdf' => ['dir' => 'Sorting_PDFs_ATAC', 'by' => 'id'],
                'label_margin' => 220,
            ],
            [
                'id' => 'immgen-mnp-opensource',
                'title' => 'ImmGen MNP OpenSource',
                'data_group' => 'ImmGen MNP OpenSource',
                'description' => 'ImmGen mononuclear phagocyte OpenSource ULI RNA-seq: dendritic cells, macrophages and monocytes across tissues and perturbations.',
                'data_release' => '20200610',
                'expression_table' => 'ImmGen_OSMNP_ULI_RNAseq_expr_20200610',
                'population_table' => 'ImmGen_data_group_20230510',
                'maximum_table' => 'ImmGen_data_group_maximum_20191122',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_20200610.json',
                'trees' => ['cell_type' => 'immgen_OSMNP_uli_rnaseq_samples.json', 'organ' => 'immgen_OSMNP_uli_rnaseq_samples_by_organ.json'],
                'reference' => ['MF_64pLYVEpIIp_Ao', 'MF_E10_5_YS', 'DC_24p8anXCR1n_Sp', 'DC_XCR1nSIRPap_Th', 'MF_115pICAM2p226n6Cn_PC', 'Mo_6Cp_Bl', 'MF_E16_5_PC', 'MF_KC_Clec4FpTim4p64p_Lv', 'MF_11cpSigFp_BAL', 'Mo_6Cp_Lu', 'MF_CCR2p64p6ClonGFPp_Ht', 'MF_45lo_CNS', 'MF_microglia_CNS', 'DC_8ap_PP', 'MF_DRG', 'MF_B220n6Cn64pTim4p_PC'],
                'reference_except' => null,
                'excluded' => [],
                'sorting_pdf' => ['dir' => 'Sorting_PDFs_OSMNP', 'by' => 'short_name'],
                'label_margin' => 220,
            ],
            [
                'id' => 'immgen-cgc',
                'title' => 'ImmGen CGC Cytokines',
                'data_group' => 'ImmGen CGC',
                'description' => 'ImmGen CGC: RNA-seq of mouse immune populations after in vivo treatment with IL-2, IL-4, IL-7, IL-9, IL-15, IL-21 or PBS.',
                'data_release' => '20210430',
                'expression_table' => 'ImmGen_CGC_RNAseq_expr_20210430',
                'population_table' => 'ImmGen_data_group_CGC_20210430',
                'maximum_table' => 'ImmGen_data_group_CGC_maximum_20210430',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_CGC_20210430.json',
                'trees' => ['cell_type' => 'immgen_CGC_samples.json', 'cytokine' => 'immgen_CGC_samples_by_cytokine.json'],
                'reference' => null,
                'reference_except' => ['MFrp.IL15'],
                'excluded' => [],
                'sorting_pdf' => null,
                'label_margin' => 220,
            ],
            [
                'id' => 'immgen-cytokines-inflammatory',
                'title' => 'ImmGen Inflammatory Cytokines',
                'data_group' => 'ImmGen Cytokines Inflammatory',
                'description' => 'ImmGen inflammatory cytokines: RNA-seq of mouse immune populations after in vivo treatment with IL-1b, IL-6, TNFa or PBS.',
                'data_release' => '20230727',
                'expression_table' => 'ImmGen_Cytokines_Inflammatory_RNAseq_expr_20230727',
                'population_table' => 'ImmGen_data_group_Cytokines_Inflammatory_20230727',
                'maximum_table' => 'ImmGen_data_group_Cytokines_Inflammatory_maximum_20230727',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_Cytokines_Inflammatory_20230727.json',
                'trees' => ['cell_type' => 'immgen_Cytokines_Inflammatory_samples.json', 'cytokine' => 'immgen_Cytokines_Inflammatory_samples_by_cytokine.json'],
                'reference' => null,
                'reference_except' => [],
                'excluded' => [],
                'sorting_pdf' => null,
                'label_margin' => 220,
            ],
            [
                'id' => 'immgent-pseudobulk',
                'title' => 'immgenT Pseudobulk',
                'data_group' => 'immgenT Pseudobulk',
                'description' => 'immgenT: pseudobulk expression of T-cell clusters (CD4, CD8, CD8aa, DN, DP, gdT, Treg, Tz).',
                'data_release' => '20260318',
                'expression_table' => 'ImmGen_immgenT_Pseudobulk_RNAseq_expr',
                'population_table' => 'ImmGen_data_group_immgenT_Pseudobulk',
                'maximum_table' => 'ImmGen_data_group_immgenT_Pseudobulk_maximum',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_20200610.json',
                'trees' => ['cell_type' => 'immgenT_pseudobulk_samples.json'],
                'reference' => null,
                'reference_except' => [],
                'excluded' => self::IMMGENT_EXCLUDED,
                'sorting_pdf' => null,
                'label_margin' => 120,
            ],
        ];
    }

    public static function dataset(string $id): array
    {
        $key = strtolower($id);
        foreach (self::datasets() as $ds) {
            if ($key === $ds['id'] || $key === strtolower($ds['data_group']) || $key === strtolower($ds['title'])) {
                return $ds;
            }
        }
        throw new Problem(404, 'not-found', "No Skyline dataset '$id'.", ['available' => array_column(self::datasets(), 'id')]);
    }

    /** Release used in X-Data-Release and data_release= (YYYYMMDD). */
    public static function release(array $ds): string
    {
        return (string) $ds['data_release'];
    }

    /** Folder holding the browser's Skyline/resources files, or null when not configured. */
    public static function resourcesDir(): ?string
    {
        $dir = immgen_config()['skyline_resources_dir'] ?? null;
        return ($dir === null || $dir === '') ? null : rtrim((string) $dir, '/\\');
    }

    /** Gene catalogue files of the Skyline datasets that exist on disk (extra sources for the shared resolver). */
    public static function geneFiles(): array
    {
        $dir = self::resourcesDir();
        if ($dir === null) {
            return [];
        }
        $files = array_values(array_unique(array_column(self::datasets(), 'genes_file')));
        return array_values(array_filter(array_map(fn($f) => "$dir/$f", $files), 'is_file'));
    }

    public static function slug(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
    }

    /**
     * Population sets in display order: reference, all, then each group of the cell-type tree,
     * then organ or cytokine groups. Each: ['id', 'label', 'kind', 'populations' => ?list].
     * 'populations' is null for rule-based reference sets (resolved against the database by Store).
     */
    public static function populationSets(array $ds): array
    {
        static $memo = [];
        if (isset($memo[$ds['id']])) {
            return $memo[$ds['id']];
        }
        $trees = [];
        foreach ($ds['trees'] as $kind => $file) {
            $trees[$kind] = self::tree($file);
        }
        $all = [];
        foreach ($trees['cell_type'] as [, $members]) {
            foreach ($members as $p) {
                $all[$p] = true;
            }
        }
        $sets = [
            ['id' => 'reference', 'label' => 'Reference populations', 'kind' => 'reference', 'populations' => $ds['reference']],
            ['id' => 'all', 'label' => 'All populations', 'kind' => 'all', 'populations' => array_keys($all)],
        ];
        $prefix = ['cell_type' => '', 'organ' => 'organ-', 'cytokine' => 'cytokine-'];
        foreach ($trees as $kind => $groups) {
            foreach ($groups as [$label, $members]) {
                $sets[] = ['id' => $prefix[$kind] . self::slug($label), 'label' => $label, 'kind' => $kind, 'populations' => $members];
            }
        }
        return $memo[$ds['id']] = $sets;
    }

    public static function populationSet(array $ds, string $setId): array
    {
        $key = strtolower(trim($setId));
        $sets = self::populationSets($ds);
        foreach ($sets as $ps) {
            if ($key === $ps['id']) {
                return $ps;
            }
        }
        foreach ($sets as $ps) {
            if ($key === strtolower($ps['label'])) {
                return $ps;
            }
        }
        throw new Problem(404, 'invalid-population-set', "Dataset '{$ds['id']}' has no population set '$setId'.",
            ['available' => array_column($sets, 'id')]);
    }

    /** A population-tree file as [[group label, [population ids...]], ...] in file order. */
    private static function tree(string $file): array
    {
        $dir = self::resourcesDir();
        if ($dir === null) {
            throw new Problem(503, 'backend-unavailable', "The Skyline population lists are not configured on this server (config 'skyline_resources_dir').");
        }
        $json = @file_get_contents("$dir/$file");
        if ($json === false) {
            throw new Problem(503, 'backend-unavailable', "Skyline population list not found: $file");
        }
        $roots = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        $groups = [];
        foreach ($roots as $root) {
            foreach ($root['children'] ?? [] as $group) {
                $members = [];
                self::leaves($group, $members);
                if ($members) {
                    $groups[] = [(string) $group['title'], $members];
                }
            }
        }
        return $groups;
    }

    private static function leaves(array $node, array &$out): void
    {
        if (!empty($node['children'])) {
            foreach ($node['children'] as $c) {
                self::leaves($c, $out);
            }
        } elseif (isset($node['key']) && !in_array((string) $node['key'], $out, true)) {
            $out[] = (string) $node['key'];
        }
    }

    /** The browser's expression level (legend band) of a value. */
    public static function level(?float $v): ?string
    {
        if ($v === null) {
            return null;
        }
        foreach (self::LEVELS as [$label, $lo, $hi]) {
            if ($hi === null || $v < $hi) {
                return $label;
            }
        }
        return null;
    }

    public static function levelsBody(): array
    {
        return array_map(fn($l) => ['label' => $l[0], 'min' => $l[1], 'max' => $l[2], 'color' => $l[3]], self::LEVELS);
    }
}
