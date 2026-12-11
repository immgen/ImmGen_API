<?php
// Shared gene vocabulary: canonical symbols, aliases and the resolver.
//
// Built from the GENCODE vM25 catalogue the browsers already serve
// (gencode_GRCm38_genes_no_rRNA_20200610*.json). The lookup indexes are cached
// in serialized form and hold one packed string per gene, so the whole
// catalogue (~55k genes) costs ~20 MB of memory instead of ~120 MB of nested arrays.
// Genes::skyline() is a second index that adds the Skyline gene lists (Skyline\Catalog::geneFiles)
// with no dataset flag (flags mean "has a Gene Constellation"). Genes::get(), used by /genes and
// Gene Constellation, does not load them, so its answers are unchanged.

declare(strict_types=1);

namespace ImmGen\Api;

use ImmGen\Api\Constellation\Catalog;
use ImmGen\Api\Skyline\Catalog as SkylineCatalog;

final class Genes
{
    public const CATALOGUE_FILE = 'gencode_GRCm38_genes_no_rRNA_20200610.json';
    private const CACHE_VERSION = 4;
    private const SEP = "\x1F";

    /** symbol => "type<SEP>syn1|syn2<SEP>dataset bit flags", sorted by symbol */
    private array $genes;
    /** lower(symbol) => "Sym1|Sym2" */
    private array $lower;
    /** lower(alias) => "Sym1|Sym2" */
    private array $alias;
    /** dataset ids, bit i = 1 << i */
    private array $datasetIds;

    private static ?Genes $instance = null;
    private static ?Genes $skyline = null;

    public static function get(): Genes
    {
        return self::$instance ??= new Genes([]);
    }

    /** The shared catalogue plus the Skyline gene lists (symbols the Skyline page offers). */
    public static function skyline(): Genes
    {
        $extra = SkylineCatalog::geneFiles();
        return $extra ? (self::$skyline ??= new Genes($extra)) : self::get();
    }

    private function __construct(array $extra)
    {
        $cfg = immgen_config();
        $dir = rtrim((string) $cfg['resources_dir'], '/\\');
        $this->datasetIds = array_column(Catalog::datasets(), 'id');
        $sources = [$dir . '/' . self::CATALOGUE_FILE];
        foreach (Catalog::datasets() as $ds) {
            $sources[] = $dir . '/' . $ds['genes_file'];
        }
        $sources = array_merge($sources, $extra);
        $cacheFile = rtrim((string) $cfg['cache_dir'], '/\\') . '/genes_v' . self::CACHE_VERSION . '_' . hash('crc32b', implode('|', $sources)) . '.ser';
        $newest = max(array_map(fn($f) => is_file($f) ? filemtime($f) : 0, $sources));
        $data = null;
        if (is_file($cacheFile) && filemtime($cacheFile) >= $newest) {
            $data = @unserialize((string) file_get_contents($cacheFile), ['allowed_classes' => false]);
        }
        if (!is_array($data)) {
            $data = $this->build($dir, $extra);
            $this->writeCache($cacheFile, $data);
        }
        [$this->genes, $this->lower, $this->alias] = $data;
    }

    private function build(string $dir, array $extra = []): array
    {
        $type = [];
        $syns = [];
        $flags = [];
        $add = static function (array $rec) use (&$type, &$syns, &$flags): void {
            $name = (string) $rec['name'];
            $syn = (string) ($rec['synonyms'] ?? 'NA');
            $list = $syn === 'NA' ? [] : array_values(array_filter(explode('|', $syn), fn($s) => $s !== '' && $s !== $name));
            $type[$name] = (string) ($rec['type'] ?? '');
            $syns[$name] = implode('|', $list);
            $flags[$name] = 0;
        };
        foreach (self::load($dir . '/' . self::CATALOGUE_FILE) as $rec) {
            $add($rec);
        }
        foreach (Catalog::datasets() as $i => $ds) {
            foreach (self::load($dir . '/' . $ds['genes_file']) as $rec) {
                if (!isset($type[$rec['name']])) {
                    $add($rec);
                }
                $flags[$rec['name']] |= 1 << $i;
            }
        }
        foreach ($extra as $file) {
            foreach (self::load($file) as $rec) {
                if (!isset($type[$rec['name']])) {
                    $add($rec);
                }
            }
        }
        $genes = [];
        $lower = [];
        $alias = [];
        foreach ($type as $sym => $t) {
            $sym = (string) $sym;
            $genes[$sym] = $t . self::SEP . $syns[$sym] . self::SEP . $flags[$sym];
            $l = strtolower($sym);
            $lower[$l] = isset($lower[$l]) ? $lower[$l] . '|' . $sym : $sym;
        }
        foreach ($syns as $sym => $list) {
            $sym = (string) $sym;
            foreach ($list === '' ? [] : explode('|', $list) as $s) {
                $l = strtolower($s);
                if ($l !== strtolower($sym)) {
                    $alias[$l] = isset($alias[$l]) ? $alias[$l] . '|' . $sym : $sym;
                }
            }
        }
        ksort($genes, SORT_STRING);
        return [$genes, $lower, $alias];
    }

    private static function load(string $file): array
    {
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new Problem(503, 'backend-unavailable', 'Gene catalogue file not found: ' . basename($file));
        }
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function writeCache(string $file, array $data): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return; // cache is optional
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, serialize($data)) !== false) {
            @rename($tmp, $file);
        }
    }

    // ------------------------------------------------------------- accessors

    public function exists(string $symbol): bool
    {
        return isset($this->genes[$symbol]);
    }

    /** Every canonical symbol, byte order. */
    public function symbols(): array
    {
        return array_map('strval', array_keys($this->genes));
    }

    /** ['symbol', 'type', 'synonyms', 'datasets'] */
    public function record(string $symbol): array
    {
        [$type, $syns, $flags] = explode(self::SEP, $this->genes[$symbol]);
        return [
            'symbol' => $symbol,
            'type' => $type === '' ? null : $type,
            'synonyms' => $syns === '' ? [] : explode('|', $syns),
            'datasets' => $this->flagsToIds((int) $flags),
        ];
    }

    public function type(string $symbol): ?string
    {
        return isset($this->genes[$symbol]) ? $this->record($symbol)['type'] : null;
    }

    /** Datasets in which the gene has a constellation (passes the expression filter). */
    public function datasets(string $symbol): array
    {
        if (!isset($this->genes[$symbol])) {
            return [];
        }
        return $this->flagsToIds((int) substr($this->genes[$symbol], strrpos($this->genes[$symbol], self::SEP) + 1));
    }

    public function inDataset(string $symbol, ?string $datasetId): bool
    {
        return $datasetId === null || in_array($datasetId, $this->datasets($symbol), true);
    }

    public function countInDataset(string $datasetId): int
    {
        $bit = 1 << (int) array_search($datasetId, $this->datasetIds, true);
        $n = 0;
        foreach ($this->genes as $packed) {
            if (((int) substr($packed, strrpos($packed, self::SEP) + 1)) & $bit) {
                $n++;
            }
        }
        return $n;
    }

    private function flagsToIds(int $flags): array
    {
        $ids = [];
        foreach ($this->datasetIds as $i => $id) {
            if ($flags & (1 << $i)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    private static function split(?string $packed): array
    {
        return $packed === null || $packed === '' ? [] : explode('|', $packed);
    }

    // -------------------------------------------------------------- resolver

    /** Ranked candidates: [symbol, match, matched, score]. */
    public function search(string $query, int $limit = 10, ?string $dataset = null): array
    {
        $q = trim($query);
        $ql = strtolower($q);
        if ($ql === '') {
            return [];
        }
        $out = [];
        $seen = [];
        $add = function (string $sym, string $kind, string $matched, float $score) use (&$out, &$seen, $dataset): void {
            if (isset($seen[$sym]) || !$this->inDataset($sym, $dataset)) {
                return;
            }
            $seen[$sym] = true;
            $out[] = ['symbol' => $sym, 'match' => $kind, 'matched' => $matched, 'score' => round($score, 3)];
        };
        $firstAlias = function (string $sym, string $lowerAlias): string {
            foreach ($this->record($sym)['synonyms'] as $s) {
                if (strtolower($s) === $lowerAlias) {
                    return $s;
                }
            }
            return $lowerAlias;
        };

        if (isset($this->genes[$q])) {
            $add($q, 'symbol', $q, 1.0);
        }
        foreach (self::split($this->lower[$ql] ?? null) as $sym) {
            $add($sym, 'symbol_case_insensitive', $sym, 0.95);
        }
        $hits = self::split($this->alias[$ql] ?? null);
        sort($hits, SORT_STRING);
        foreach ($hits as $sym) {
            $add($sym, 'alias', $firstAlias($sym, $ql), 0.9);
        }
        if (count($out) < $limit) {
            $prefix = [];
            foreach ($this->genes as $s => $_) {
                if (str_starts_with(strtolower((string) $s), $ql)) {
                    $prefix[] = (string) $s;
                }
            }
            usort($prefix, fn($a, $b) => [strlen($a), $a] <=> [strlen($b), $b]);
            foreach ($prefix as $s) {
                $add($s, 'symbol_prefix', $s, 0.5 + 0.4 * strlen($ql) / strlen($s));
                if (count($out) >= $limit * 3) {
                    break;
                }
            }
        }
        if (count($out) < $limit) {
            $aliases = [];
            foreach ($this->alias as $a => $_) {
                if (str_starts_with((string) $a, $ql)) {
                    $aliases[] = (string) $a;
                }
            }
            sort($aliases, SORT_STRING);
            foreach ($aliases as $a) {
                foreach (self::split($this->alias[$a]) as $sym) {
                    $add($sym, 'alias_prefix', $firstAlias($sym, $a), 0.3 + 0.2 * strlen($ql) / strlen($a));
                }
                if (count($out) >= $limit * 3) {
                    break;
                }
            }
        }
        usort($out, fn($x, $y) => [-$x['score'], $x['symbol']] <=> [-$y['score'], $y['symbol']]);
        return array_slice($out, 0, $limit);
    }

    /** Resolve a symbol or alias to exactly one canonical gene: [symbol, how]. */
    public function resolve(string $query, ?string $dataset = null): array
    {
        $q = trim($query);
        if (isset($this->genes[$q])) {
            return [$q, 'symbol'];
        }
        $hits = self::split($this->lower[strtolower($q)] ?? null);
        if (count($hits) === 1) {
            return [$hits[0], 'symbol_case_insensitive'];
        }
        if (count($hits) > 1) {
            throw self::ambiguous($q, $hits);
        }
        $aliases = self::split($this->alias[strtolower($q)] ?? null);
        if ($dataset !== null) {
            $inDs = array_values(array_filter($aliases, fn($s) => $this->inDataset($s, $dataset)));
            $aliases = $inDs ?: $aliases;
        }
        if (count($aliases) === 1) {
            return [$aliases[0], 'alias'];
        }
        if (count($aliases) > 1) {
            throw self::ambiguous($q, $aliases);
        }
        $suggestions = array_column($this->search($q, 5, $dataset), 'symbol');
        throw new Problem(404, 'gene-not-found', "'$q' is not a symbol or alias in the ImmGen gene catalogue (mm10 / GENCODE vM25).",
            ['query' => $q, 'suggestions' => $suggestions]);
    }

    private static function ambiguous(string $q, array $symbols): Problem
    {
        sort($symbols, SORT_STRING);
        return new Problem(409, 'ambiguous-symbol', "'$q' matches " . count($symbols) . ' genes; call again with one of the candidate symbols.',
            ['query' => $q, 'candidates' => $symbols]);
    }
}
