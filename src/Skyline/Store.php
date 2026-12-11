<?php
// Reads the Skyline browser's tables (the ones Skyline/get_data.php uses) with prepared
// statements through the shared read-only connection. Table names come only from Catalog;
// population ids are only ever used as array keys, never put into SQL.

declare(strict_types=1);

namespace ImmGen\Api\Skyline;

use ImmGen\Api\Db;
use PDO;

final class Store
{
    private const POPULATION_COLUMNS = 'population, color, short_name, long_name, description, author, number_of_sample, sorting_info, color_unique_set, population_group';

    private static array $memo = [];

    public static function name(): string
    {
        return Db::name();
    }

    /**
     * Every population of the dataset in browser (`order`) order, excluded clusters removed:
     * id => ['id', 'order', 'short_name', 'long_name', 'description', 'group', 'color',
     *        'color_within_group', 'author', 'number_of_samples', 'sorting_pdf'].
     */
    public static function populations(array $ds): array
    {
        $key = 'pops|' . $ds['id'];
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $rows = Db::rows('SELECT ' . self::POPULATION_COLUMNS . ' FROM ' . Db::col($ds['population_table'])
            . ' WHERE data_group = ? ORDER BY `order`', [$ds['data_group']]);
        $text = static fn($v): ?string => ($v === null || trim((string) $v) === '' || $v === 'NA') ? null : trim((string) $v);
        $out = [];
        $order = 0;
        foreach ($rows as $r) {
            $id = (string) $r['population'];
            if (isset($out[$id]) || in_array($id, $ds['excluded'], true)) {
                continue;
            }
            // Same fallbacks as get_data.php: short_name -> id, long_name -> short_name.
            $short = $text($r['short_name']) ?? $id;
            $out[$id] = [
                'id' => $id,
                'order' => ++$order,
                'short_name' => $short,
                'long_name' => $text($r['long_name']) ?? $short,
                'description' => $text($r['description']),
                'group' => $text($r['population_group']),
                'color' => $text($r['color']),
                'color_within_group' => $text($r['color_unique_set']),
                'author' => $text($r['author']),
                'number_of_samples' => is_numeric($r['number_of_sample']) && (int) $r['number_of_sample'] > 0 ? (int) $r['number_of_sample'] : null,
                'sorting_pdf' => self::sortingPdf($ds, $id, $short, (string) ($r['sorting_info'] ?? '')),
            ];
        }
        return self::$memo[$key] = $out;
    }

    private static function sortingPdf(array $ds, string $id, string $short, string $flag): ?string
    {
        $cfg = $ds['sorting_pdf'];
        if ($cfg === null || $flag !== '1') {
            return null;
        }
        $name = $cfg['by'] === 'short_name' ? $short : $id;
        return Catalog::RESOURCES_URL . '/' . $cfg['dir'] . '/' . rawurlencode($name) . '.pdf';
    }

    /**
     * Population ids of a set that exist in the database, in browser order.
     * Rule-based reference sets (populations = null) are every population except reference_except.
     */
    public static function members(array $ds, array $ps): array
    {
        // Case-insensitive, like MySQL's `population IN (...)` in get_data.php: the ULI tree lists
        // MC_SK_F while the table has MC_Sk_F, and the page still shows it.
        $pops = self::populations($ds);
        if ($ps['populations'] === null) {
            $except = array_flip(array_map('strtolower', $ds['reference_except'] ?? []));
            return array_values(array_filter(array_keys($pops), fn($id) => !isset($except[strtolower((string) $id)])));
        }
        $want = array_flip(array_map('strtolower', $ps['populations']));
        return array_values(array_filter(array_keys($pops), fn($id) => isset($want[strtolower((string) $id)])));
    }

    /** Populations a client may ask for by id: the 'all' set plus the reference set. */
    public static function selectable(array $ds): array
    {
        $key = 'sel|' . $ds['id'];
        if (!isset(self::$memo[$key])) {
            $ids = array_merge(self::members($ds, Catalog::populationSet($ds, 'all')), self::members($ds, Catalog::populationSet($ds, 'reference')));
            $keep = array_flip($ids);
            self::$memo[$key] = array_values(array_filter(array_keys(self::populations($ds)), fn($id) => isset($keep[$id])));
        }
        return self::$memo[$key];
    }

    /** The browser's 'Global' scale maximum: the largest value in the dataset's maximum table. */
    public static function globalMax(array $ds): float
    {
        $key = 'max|' . $ds['id'];
        if (!isset(self::$memo[$key])) {
            $max = 0.0;
            foreach (Db::rows('SELECT value FROM ' . Db::col($ds['maximum_table']) . ' WHERE data_group = ?', [$ds['data_group']], PDO::FETCH_NUM) as $r) {
                if (is_numeric($r[0]) && (float) $r[0] > $max) {
                    $max = (float) $r[0];
                }
            }
            self::$memo[$key] = $max;
        }
        return self::$memo[$key];
    }

    /**
     * symbol => [population id => ?float] for the requested populations. A symbol with no row in the
     * expression table is absent. With duplicate rows the first one wins, as in get_data.php.
     */
    public static function expression(array $ds, array $symbols, array $populations): array
    {
        $symbols = array_values(array_unique($symbols));
        if (!$symbols) {
            return [];
        }
        $out = [];
        foreach (array_chunk($symbols, 500) as $chunk) {
            $rows = Db::rows('SELECT * FROM ' . Db::col($ds['expression_table']) . ' WHERE `Gene_Symbol` IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk);
            foreach ($rows as $r) {
                $sym = (string) $r['Gene_Symbol'];
                if (isset($out[$sym])) {
                    continue;
                }
                $values = [];
                foreach ($populations as $p) {
                    $v = $r[$p] ?? null;
                    $values[$p] = is_numeric($v) ? (float) $v : null;
                }
                $out[$sym] = $values;
            }
        }
        // MySQL compares case-insensitively: key rows by the requested spelling.
        $byLower = [];
        foreach ($out as $sym => $values) {
            $byLower[strtolower((string) $sym)] ??= $values;
        }
        $result = [];
        foreach ($symbols as $s) {
            $v = $out[$s] ?? $byLower[strtolower($s)] ?? null;
            if ($v !== null) {
                $result[$s] = $v;
            }
        }
        return $result;
    }
}
