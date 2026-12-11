<?php
// Datasets and population sets served by Gene Constellation.
// Population lists and table names are copied from the browser's get_data.php,
// so the API answers exactly what the browser shows.

declare(strict_types=1);

namespace ImmGen\Api\Constellation;

use ImmGen\Api\Problem;

final class Catalog
{
    // URL namespace of this app. /v1/datasets is reserved for the ImmGen Datasets catalogue.
    public const PREFIX = '/v1/gene-constellation';

    public const DATA_RELEASE = '20200610';
    public const RELEASE_DATE = '2020-06-10';
    public const TOP_N = 50;  // partners stored per gene, sign and population set
    public const EXPRESSION_FLOOR = 20;  // gene kept if expression > 20 ...
    public const EXPRESSION_MIN_POPULATIONS = 2;  // ... in at least 2 populations
    public const GENOME = ['assembly' => 'mm10', 'annotation' => 'GENCODE vM25'];
    public const CORRELATION_METHOD = 'Pearson correlation of normalized expression across the populations of the selected population set. Genes are kept when expression > 20 in at least 2 populations of the dataset; the 50 strongest positive and 50 strongest negative partners are stored per gene. Secondary-correlation order is R hclust (complete linkage, Euclidean) on log2(expression / row mean) of the stored partners.';

    // mm10 chromosome lengths in the order the browser draws them (radarChart.js).
    public const CHR_LENGTH = ['1' => 195471971, '2' => 182113224, '3' => 160039680, '4' => 156508116, '5' => 151834684, '6' => 149736546, '7' => 145441459, '8' => 129401213, '9' => 124595110, '10' => 130694993, '11' => 122082543, '12' => 120129022, '13' => 120421639, '14' => 124902244, '15' => 104043685, '16' => 98207768, '17' => 94987271, '18' => 90702639, '19' => 61431566, 'X' => 171031299, 'Y' => 91744698, 'MT' => 16299];
    public const TOTAL_GENOME_LENGTH = 2725537669;

    public static function datasets(): array
    {
        return [
            [
                'id' => 'immgen-uli-rnaseq',
                'title' => 'ImmGen ULI RNASeq',
                'data_group' => 'ImmGen ULI RNASeq',
                'description' => 'ImmGen ultra-low-input RNA-seq of sorted mouse immune and stromal populations (ImmGen ATAC/ULI RNA-seq compendium).',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_20200610_ULI_RNAseq.json',
                'expression_table' => 'ImmGen_ATAC_ULI_RNAseq_expr_20200610',
                'correlation_table' => 'GeneConstellation_ULI_RNAseq_20200610',
                'population_sets' => [
                ['id' => 'reference', 'label' => 'Reference populations', 'db_group' => 'Key Populations', 'populations' => ['LTHSC_34-_BM', 'MMP2_150+48+_BM', 'proB_CLP_BM', 'proB_FrBC_BM', 'B_Fo_Sp', 'B_MZ_Sp', 'B_GC_CC_Sp', 'B_PC_Sp', 'B1b_PC', 'preT_DN1_Th', 'T_DP_Th', 'T_4_Nve_Sp', 'NKT_Sp', 'Treg_4_25hi_Sp', 'T_8_Nve_Sp', 'T8_TE_LCMV_d7_Sp', 'T8_Tem_LCMV_d180_Sp', 'Tgd_g2+d1_24a+_Th', 'Tgd_g2+d17_LN', 'Tgd_Sp', 'NK_27-11b+_Sp', 'ILC2_SI', 'ILC3_NKp46-CCR6-_SI', 'ILC3_NKp46+_SI', 'Mo_6C+II-_Bl', 'DC_8+_Sp', 'DC_pDC_Sp', 'GN_BM', 'GN_Thio_PC', 'MC_heparinase_PC', 'MF_PC', 'MF_RP_Sp', 'MF_microglia_CNS', 'MF_Alv_Lu', 'Ep_MEChi_Th', 'LEC_SLN', 'IAP_SLN']],
                ['id' => 'b-cells', 'label' => 'B Cells', 'db_group' => 'B Cells', 'populations' => ['proB_CLP_BM', 'proB_FrA_BM', 'proB_FrBC_BM', 'B_FrE_BM', 'B_T1_Sp', 'B_T2_Sp', 'B_T3_Sp', 'B_Sp', 'B_Fem_Sp', 'B_Fo_Sp', 'B_MZ_Sp', 'B_mem_Sp', 'B_GC_CC_Sp', 'B_GC_CB_Sp', 'B_PB_Sp', 'B_PC_Sp', 'B_PC_BM', 'B1b_PC']],
                ['id' => 't-cells', 'label' => 'T Cells', 'db_group' => 'T Cells', 'populations' => ['preT_DN1_Th', 'preT_DN2a_Th', 'preT_DN2b_Th', 'preT_DN3_Th', 'T_DN4_Th', 'T_ISP_Th', 'T_DP_Th', 'T_4_Th', 'T_4_Nve_Sp', 'T_4_Nve_Fem_Sp', 'T_4_Sp_aCD3+CD40_18hr', 'T_8_Th', 'T_8_Nve_Sp', 'T8_TN_P14_Sp', 'T8_TE_LCMV_d7_Sp', 'T8_MP_LCMV_d7_Sp', 'T8_IEL_LCMV_d7_Gut', 'T8_Tcm_LCMV_d180_Sp', 'T8_Tem_LCMV_d180_Sp', 'Treg_4_25hi_Sp', 'Treg_4_FP3+_Nrplo_Co', 'NKT_Sp', 'NKT_Sp_LPS_3hr', 'NKT_Sp_LPS_18hr', 'NKT_Sp_LPS_3d', 'NKT_19-8-TCRb+CD1daGalCerTet+_Lu', 'NKT_19-8-TCRb+CD1daGalCerTet+_Sp', 'NKT_19-8-TCRb+CD1daGalCerTet+_Th', 'NKT_19-8-TCRb+CD1daGalCerTet+_Lv', 'T_4_19-8-TCRb+_Sp', 'Tgd_g2+d17_24a+_Th', 'Tgd_g2+d1_24a+_Th', 'Tgd_g1_1+d1_24a+_Th', 'Tgd_g2+d17_LN', 'Tgd_g2+d1_LN', 'Tgd_g1_1+d1_LN', 'Tgd_Sp']],
                ['id' => 'myeloid-cells', 'label' => 'Myeloid Cells', 'db_group' => 'MNP Cells', 'populations' => ['DC_8+_Sp', 'DC_4+_Sp', 'DC_pDC_Sp', 'MF_PC', 'MF_Fem_PC', 'MF_226+II+480lo_PC', 'MF_102+480+_PC', 'MF_RP_Sp', 'MF_Alv_Lu', 'MF_pIC_Alv_Lu', 'MF_microglia_CNS', 'MF_AT', 'Mo_6C+II-_Bl', 'Mo_6C-II-_Bl']],
                ],
            ],
            [
                'id' => 'immgen-mnp-opensource',
                'title' => 'ImmGen MNP OpenSource',
                'data_group' => 'ImmGen MNP OpenSource',
                'description' => 'ImmGen mononuclear phagocyte OpenSource ULI RNA-seq: dendritic cells, macrophages and monocytes across tissues and perturbations.',
                'genes_file' => 'gencode_GRCm38_genes_no_rRNA_20200610_OSMNP.json',
                'expression_table' => 'ImmGen_OSMNP_ULI_RNAseq_expr_20200610',
                'correlation_table' => 'GeneConstellation_OSMNP_20200610',
                'population_sets' => [
                ['id' => 'reference', 'label' => 'Reference populations', 'db_group' => 'Key Populations', 'populations' => ['MF_64pLYVEpIIp_Ao', 'MF_E10_5_YS', 'DC_24p8anXCR1n_Sp', 'DC_XCR1nSIRPap_Th', 'MF_115pICAM2p226n6Cn_PC', 'Mo_6Cp_Bl', 'MF_E16_5_PC', 'MF_KC_Clec4FpTim4p64p_Lv', 'MF_11cpSigFp_BAL', 'Mo_6Cp_Lu', 'MF_CCR2p64p6ClonGFPp_Ht', 'MF_45lo_CNS', 'MF_microglia_CNS', 'DC_8ap_PP', 'MF_DRG', 'MF_B220n6Cn64pTim4p_PC']],
                ['id' => 'dendritic-cells', 'label' => 'Dendritic Cells', 'db_group' => 'Dendritic Cells', 'populations' => ['DC_24p8apXCR1n_Sp', 'DC_24p8apXCR1p_Sp', 'DC_24p8anXCR1n_Sp', 'DC_24p8anXCR1p_Sp', 'DC_SigHn_64n11chipBst2n11bp8anRFPn_Sp', 'DC_SigHn_64n11chipBst2n11bp8anRFPp_Sp', 'DC_XCR1pSIRPan_Th', 'DC_XCR1nSIRPap_Th', 'DC_pDC_DN_BM', 'DC_pDC_DN_Sp', 'DC_pDC_DP_BM', 'DC_pDC_SigHp6Cn_BM', 'DC_pDC_SigHn6Cp_BM', 'DC_pDC_SigHn6Cp_Sp', 'DC_cDC1_XCR1p_Lv', 'DC_cDC2_172ap_Lv', 'DC_pDC_120g8p11cintp6Cp_Lv', 'DC_103p11bnsiglecFn_Lu', 'DC_103n11bpsiglecFn_Lu', 'DC_8p4n_Sp', 'DC_mig_103p_LuLN', 'DC_mig_11bp_LuLN', 'DC_res_11bp_LuLN', 'DC_res_8p_LuLN', 'DC_8ap_MLN', 'DC_8ap_PP', 'DC_8an103p11bn_MLN', 'DC_8an103p11bn_PP', 'DC_8an103p_MLN', 'DC_8an103p_PP', 'DC_8an103n_MLN', 'DC_8an103n_PP']],
                ['id' => 'macrophages', 'label' => 'Macrophages', 'db_group' => 'Macrophages', 'populations' => ['MF_64pLYVEpIIn_Ao', 'MF_64pLYVEpIIp_Ao', 'MF_64pLYVEnIIp_Ao', 'MF_PC', 'MF_F_PC', 'MF_E10_5_YS', 'MF_d6_EB', 'MF_d8_EB', 'MF_64p_Th', 'MF_115pICAM2p226n6Cn_PC', 'MF_115p36p6ClopICAM2n226n_Thio_72h_PC', 'MF_115p36p6ClopICAM2n226n_Thio_24h_PC', 'MF_64p6Cn6Gn_E14_5_Kd', 'MF_64p6Cn6Gn_E14_5_Lu', 'MF_64p6Cn6Gn_E16_5_Kd', 'MF_64p6Cn6Gn_E16_5_Lu', 'MF_64p6Cn6Gn_E18_5_Br', 'MF_64p6Cn6Gn_E18_5_Co', 'MF_64p6Cn6Gn_E18_5_Dr', 'MF_64p6Cn6Gn_E18_5_Ep', 'MF_64p6Cn6Gn_E18_5_F_Ht', 'MF_64p6Cn6Gn_E18_5_Kd', 'MF_64p6Cn6Gn_E18_5_Lv', 'MF_64p6Cn6Gn_E18_5_PC', 'MF_64p6Cn6Gn_E18_5_Sp', 'MF_64p6Cn6Gn_E18_5_Thy', 'MF_64p6Cn6Gn_Kd_Neo', 'MF_64p6Cn6Gn_Lu_Neo', 'MF_E14_5_F_PC', 'MF_E16_5_PC', 'MF_E18_5_F_PC', 'MF_PC_F_Neo', 'MF_KC_Clec4FpTim4p64p_APAP_12h_Lv', 'MF_KC_Clec4FpTim4p64p_APAP_36h_Lv', 'MF_KC_Clec4FpTim4p64p_Lv', 'MF_KC_Clec4FpTim4p64p_PBS_Lv', 'MF_11cpSigFp_BAL', 'MF_11cpSigFp_LPS_d6_BAL', 'MF_64p6Cn206pIIn_LPS_d3_Lu', 'MF_64p6Cn206pIIn_LPS_d6_Lu', 'MF_64p6Cn206pIIn_Lu', 'MF_64p6Cn206pIIp_LPS_d3_Lu', 'MF_64p6Cn206pIIp_LPS_d6_Lu', 'MF_64p6Cn206nIIp_LPS_d3_Lu', 'MF_64p6Cn206nIIp_LPS_d6_Lu', 'MF_64p6Cn206nIIp_Lu', 'MF_SSChipSigFn_LPS_d3_BAL', 'MF_SSChipSigFn_LPS_d6_BAL', 'MF_CCR2p64p6ClonGFPp_Ht', 'MF_CCR2p64p6ClonGFPp_inj_d2_Ht', 'MF_CCR2p64p6ClonGFPp_inj_d4_Ht', 'MF_CCR2nFlt3n64p6ClonGFPntdTomaton_Ht', 'MF_CCR2nFlt3n64p6ClonGFPntdTomaton_inj_d2_Ht', 'MF_CCR2nFlt3n64p6ClonGFPntdTomatop_Ht', 'MF_11blop64p169p_Calb_48h_Lv', 'MF_11blop64p169p_Calb_8h_Lv', 'MF_11blop64p169p_Lv', 'MF_45lo_Calb_48h_CNS', 'MF_45lo_Calb_8h_CNS', 'MF_45lo_CNS', 'MF_6Gn480hi_Calb_48h_Kd', 'MF_6Gn480hi_Calb_8h_Kd', 'MF_6Gn480hi_Kd', 'MF_alv_6GnSigFp11cp_Lu', 'MF_microglia_cerebel_CNS', 'MF_microglia_cerebr_CNS', 'MF_pIC_alv_siglecFp_Lu', 'MF_226pIIp_PC', 'MF_226pIIp480lo_PC', 'MF_480p_SP', 'MF_480p64pMerTKp_WAT', 'MF_480p64pLyve1p_MS', 'MF_480p64pMerTKp_AT', 'MF_480p64pMerTKp_MAT', 'MF_64pMerTKp11blo_Sp', 'MF_alv_11cp64pSiglecFp_Lu', 'MF_DRG', 'MF_microglia_CNS', 'MF_SN', 'MF_B220n6Cn64pTim4n_PC', 'MF_B220n6Cn64pTim4p_PC', 'MG_cerebel', 'MG_cortex', 'MG_hippo', 'MG_SC']],
                ['id' => 'monocytes', 'label' => 'Monocytes', 'db_group' => 'Monocytes', 'populations' => ['Mo_115p6Cp36lopICAM2n226n_Thio_24h_PC', 'Mo_115pICAM2n226n6Cn_Thio_4h_PC', 'Mo_115pICAM2n226n6Cn_Thio_8h_PC', 'Mo_6Cp_Bl', 'Mo_6Cp_Thio_24h_BI', 'Mo_6Cp_Thio_72h_BI', 'Mo_6CpThio_4h_BI', 'Mo_6CpThio_8h_BI', 'Mo_6Chi11bp_APAP_12h_Lv', 'Mo_6Chi11bp_APAP_36h_Lv', 'Mo_6Chi11bp_PBS_Lv', 'Mo_6Cint11cint_APAP_36h_Lv', 'Mo_64p6CpIIp_LPS_d3_Lu', 'Mo_64p6CpIIp_LPS_d6_Lu', 'Mo_6Cp_Lu', 'Mo_SSClop6Cp_LPS_d3_BAL', 'Mo_64p6ChinGFPp_inj_d2_Ht', 'Mo_64p6ChinGFPp_inj_d4_Ht', 'Mo_6Cn_Bl', 'Mo_6Cn_Lu']],
                ],
            ],
        ];
    }

    public static function dataset(string $id): array
    {
        $key = strtolower($id);
        foreach (self::datasets() as $ds) {
            if ($key === $ds['id'] || $key === strtolower($ds['data_group'])) {
                return $ds;
            }
        }
        throw new Problem(404, 'not-found', "No dataset '$id'.", ['available' => array_column(self::datasets(), 'id')]);
    }

    public static function populationSet(array $ds, string $setId): array
    {
        $key = strtolower($setId);
        foreach ($ds['population_sets'] as $ps) {
            if ($key === $ps['id'] || $key === strtolower($ps['label']) || $key === strtolower($ps['db_group'])) {
                return $ps;
            }
        }
        throw new Problem(404, 'invalid-population-set', "Dataset '{$ds['id']}' has no population set '$setId'.",
            ['available' => array_column($ds['population_sets'], 'id')]);
    }

    /** Start of each chromosome on the concatenated genome. */
    public static function chrOffset(): array
    {
        static $off = null;
        if ($off === null) {
            $off = [];
            $acc = 0;
            foreach (self::CHR_LENGTH as $c => $len) {
                $off[(string) $c] = $acc;
                $acc += $len;
            }
        }
        return $off;
    }

    /** Angle (radians, clockwise from 12 o'clock) of a locus in the browser's genome view. */
    public static function angle(string $chr, int $start, int $end): float
    {
        $mid = self::chrOffset()[$chr] + ($start + $end) / 2;
        return 2 * M_PI * $mid / self::TOTAL_GENOME_LENGTH;
    }
}
