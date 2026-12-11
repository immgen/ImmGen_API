<?php
// Server-side skyline chart. SVG is canonical; PNG and PDF are derived from it by the
// shared converter (Constellation\Render::convert -> Figure).
//
// Layout and colours follow the browser's skyline.html: one horizontal bar per population
// in browser order, x axis on top with grid lines, the four scalings (Local, Local (log10),
// Global, Global (log10)) and the six-band expression-level legend under the plot.
// Only <rect>, <line> and <text> with absolute coordinates are emitted (no transforms),
// which is the subset Figure converts.

declare(strict_types=1);

namespace ImmGen\Api\Skyline;

use ImmGen\Api\Constellation\Render as ConstellationRender;

final class Render
{
    public const MAX_DPI = ConstellationRender::MAX_DPI;
    private const FONT = 'Helvetica, Arial, sans-serif';
    private const WIDTH = 900;
    private const TOP = 90;
    private const RIGHT = 40;
    private const BOTTOM = 72;
    // The browser's log-scale tick values.
    private const LOG_TICKS = [1, 2, 5, 10, 20, 50, 100, 200, 500, 1000, 2000, 5000, 10000, 20000, 50000, 100000, 200000, 500000, 1000000];

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function f(float $v): string
    {
        return sprintf('%.2f', $v);
    }

    // ------------------------------------------------------------ d3 scale arithmetic

    /** d3-array tickIncrement: > 0 is a step, < 0 is -1/step for steps below 1. */
    private static function tickIncrement(float $start, float $stop, float $count): float
    {
        if (!($count > 0)) {
            return 0.0;
        }
        $step = ($stop - $start) / $count;
        if (!($step > 0) || !is_finite($step)) {
            return 0.0;
        }
        $power = (int) floor(log10($step));
        $error = $step / 10 ** $power;
        $factor = $error >= sqrt(50) ? 10 : ($error >= sqrt(10) ? 5 : ($error >= sqrt(2) ? 2 : 1));
        return $power >= 0 ? $factor * 10 ** $power : -(10 ** -$power) / $factor;
    }

    /** d3 linear scale .nice() with the default 10 ticks. */
    public static function niceLinear(float $start, float $stop): array
    {
        $pre = null;
        for ($i = 0; $i < 10; $i++) {
            $step = self::tickIncrement($start, $stop, 10);
            if ($step === $pre || $step == 0.0) {
                break;
            }
            if ($step > 0) {
                $start = floor($start / $step) * $step;
                $stop = ceil($stop / $step) * $step;
            } else {
                $start = ceil($start * $step) / $step;
                $stop = floor($stop * $step) / $step;
            }
            $pre = $step;
        }
        return [$start, $stop];
    }

    /** d3-array ticks(start, stop, count). */
    public static function linearTicks(float $start, float $stop, float $count): array
    {
        $inc = self::tickIncrement($start, $stop, $count);
        if ($inc == 0.0) {
            return [$start];
        }
        $ticks = [];
        if ($inc > 0) {
            $r0 = round($start / $inc);
            $r1 = round($stop / $inc);
            if ($r0 * $inc < $start) {
                $r0++;
            }
            if ($r1 * $inc > $stop) {
                $r1--;
            }
            for ($r = $r0; $r <= $r1; $r++) {
                $ticks[] = $r * $inc;
            }
        } else {
            $inc = -$inc;
            $r0 = round($start * $inc);
            $r1 = round($stop * $inc);
            if ($r0 / $inc < $start) {
                $r0++;
            }
            if ($r1 / $inc > $stop) {
                $r1--;
            }
            for ($r = $r0; $r <= $r1; $r++) {
                $ticks[] = $r / $inc;
            }
        }
        return $ticks;
    }

    /**
     * The x domain the browser uses: [lo, hi].
     * Local: [0, max * 1.05] (log: [1, max * 2]); Global: [0, dataset max] (log: [1, dataset max * 2]);
     * 10 when the largest value is <= 0.1. Not rounded: the page (d3 v5) calls .nice() before
     * .domain(), which leaves the domain as given.
     */
    public static function domain(array $values, string $scale, string $range, float $globalMax): array
    {
        $max = 0.0;
        foreach ($values as $v) {
            if ($v !== null && $v > $max) {
                $max = $v;
            }
        }
        if ($scale === 'linear') {
            $hi = $range === 'global' ? $globalMax : ($max > 0.1 ? $max * 1.05 : 10.0);
            return [0.0, $hi > 0 ? $hi : 10.0];
        }
        $hi = $range === 'global' ? $globalMax * 2 : ($max > 0.1 ? $max * 2 : 10.0);
        return [1.0, $hi > 1 ? $hi : 10.0];
    }

    private static function fmtTick(float $v): string
    {
        return abs($v - round($v)) < 1e-9 ? number_format($v, 0, '.', ',') : rtrim(rtrim(sprintf('%.3f', $v), '0'), '.');
    }

    /** The browser's row-label font size for n populations. */
    private static function labelSize(int $n): int
    {
        foreach ([20 => 14, 40 => 13, 60 => 12, 80 => 11, 100 => 10, 120 => 9, 140 => 8, 160 => 7] as $upTo => $size) {
            if ($n <= $upTo) {
                return $size;
            }
        }
        return 6;
    }

    private static function band(int $n): float
    {
        foreach ([20 => 24, 40 => 18, 80 => 14, 120 => 11] as $upTo => $band) {
            if ($n <= $upTo) {
                return $band;
            }
        }
        return 9;
    }

    // ---------------------------------------------------------------------- SVG

    /**
     * @param array $rows [['short_name' => string, 'value' => ?float, 'color' => ?string], ...] in plot order
     * @param string $scale linear | log10
     * @param string $range local | global
     */
    public static function svg(string $gene, array $rows, string $scale, string $range, float $globalMax, string $context, int $labelMargin = 220): string
    {
        $n = max(count($rows), 1);
        $band = self::band($n);
        $left = $labelMargin;
        $plotW = self::WIDTH - $left - self::RIGHT;
        $plotH = $band * $n;
        $top = self::TOP;
        $height = (int) ceil($top + $plotH + self::BOTTOM);
        [$lo, $hi] = self::domain(array_column($rows, 'value'), $scale, $range, $globalMax);
        $log = $scale === 'log10';
        $x = function (float $v) use ($lo, $hi, $log, $left, $plotW): float {
            if ($log) {
                $t = (log10(max($v, $lo)) - log10($lo)) / (log10($hi) - log10($lo));
            } else {
                $t = ($v - $lo) / ($hi - $lo);
            }
            return $left + $plotW * min(1.0, max(0.0, $t));
        };
        $cx = $left + $plotW / 2;
        $scaleLabel = ($range === 'global' ? 'Global' : 'Local') . ($log ? ' (log10)' : '');

        $out = [
            sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" font-family="%s">', self::WIDTH, $height, self::WIDTH, $height, self::FONT),
            '<title>ImmGen Skyline: ' . self::e($gene) . '</title>',
            sprintf('<rect width="%d" height="%d" fill="#ffffff"/>', self::WIDTH, $height),
            sprintf('<text x="%s" y="24" text-anchor="middle" font-size="16" font-weight="bold" fill="#000000">Gene: %s</text>', self::f($cx), self::e($gene)),
            sprintf('<text x="%s" y="44" text-anchor="middle" font-size="13" fill="#000000">Expression Value Normalized by DESeq2</text>', self::f($cx)),
            sprintf('<text x="%s" y="62" text-anchor="middle" font-size="11" fill="#555555">%s - scale %s</text>', self::f($cx), self::e($context), $scaleLabel),
        ];

        // Grid lines and tick labels (axis on top, as in the browser).
        $ticks = $log
            ? array_values(array_filter(self::LOG_TICKS, fn($t) => $t >= $lo && $t <= $hi))
            : self::linearTicks($lo, $hi, min(10.0, $hi - $lo));
        foreach ($ticks as $t) {
            $tx = $x((float) $t);
            $out[] = sprintf('<line x1="%s" y1="%d" x2="%s" y2="%s" stroke="#e3e3e3" stroke-width="1"/>', self::f($tx), $top, self::f($tx), self::f($top + $plotH));
            $out[] = sprintf('<text x="%s" y="%d" text-anchor="middle" font-size="10" fill="#333333">%s</text>', self::f($tx), $top - 6, self::fmtTick((float) $t));
        }
        $out[] = sprintf('<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="#333333" stroke-width="1"/>', $left, $top, $left + $plotW, $top);

        // Bars and row labels.
        $fs = self::labelSize(count($rows));
        foreach ($rows as $i => $r) {
            $y = $top + $i * $band;
            $name = self::e((string) $r['short_name']);
            $v = $r['value'];
            $w = $v === null ? 0.0 : $x((float) $v) - $left;
            if ($w >= 0.5) { // GD would draw a zero-width rect as a 1-px sliver
                $color = self::hex($r['color'] ?? null);
                $out[] = sprintf('<g><title>%s: %s</title><rect x="%d" y="%s" width="%s" height="%s" fill="%s"/></g>',
                    $name, self::e(self::fmtValue((float) $v)), $left, self::f($y + $band / 16), self::f(max(0.0, $w)), self::f($band * 7 / 8), $color);
            }
            $out[] = sprintf('<text x="%d" y="%s" dy="0.35em" text-anchor="end" font-size="%d" fill="#333333">%s</text>', $left - 6, self::f($y + $band / 2), $fs, $name);
        }
        $out[] = sprintf('<line x1="%d" y1="%d" x2="%d" y2="%s" stroke="#333333" stroke-width="1"/>', $left, $top, $left, self::f($top + $plotH));

        // Expression-level legend: the browser's six bands, clipped to the domain.
        $ly = $top + $plotH + 15;
        foreach (Catalog::LEVELS as [$label, $bLo, $bHi, $color]) {
            $x0 = $x(max((float) $bLo, $lo));
            $x1 = $x($bHi === null ? $hi : min((float) $bHi, $hi));
            if ($x1 - $x0 < 0.5) {
                continue;
            }
            $out[] = sprintf('<g><title>%s: %s</title><rect x="%s" y="%s" width="%s" height="20" fill="%s"/></g>', $label,
                $bHi === null ? '&gt; ' . number_format($bLo) : number_format($bLo) . ' - ' . number_format($bHi), self::f($x0), self::f($ly), self::f($x1 - $x0), $color);
            if ($x1 - $x0 >= strlen($label) * 5.6 + 6) {
                $out[] = sprintf('<text x="%s" y="%s" dy="0.35em" text-anchor="middle" font-size="10" fill="#222222">%s</text>', self::f(($x0 + $x1) / 2), self::f($ly + 10), $label);
            }
        }
        if ($labelMargin >= 180) {
            $out[] = sprintf('<text x="%d" y="%s" dy="0.35em" text-anchor="end" font-size="12" font-weight="bold" fill="#000000">Expression Value Range</text>', $left - 8, self::f($ly + 10));
        } else {
            $out[] = sprintf('<text x="%d" y="%s" text-anchor="end" font-size="12" font-weight="bold" fill="#000000">Expression</text>', $left - 8, self::f($ly + 8));
            $out[] = sprintf('<text x="%d" y="%s" text-anchor="end" font-size="12" font-weight="bold" fill="#000000">Value Range</text>', $left - 8, self::f($ly + 21));
        }

        $out[] = sprintf('<text x="20" y="%d" font-size="11" fill="#666666">%d populations - ImmGen Skyline (rstats.immgen.org/Skyline)</text>', $height - 10, count($rows));
        $out[] = '</svg>';
        return implode("\n", $out);
    }

    /** '#RRGGBB' (the only form Figure converts); '#RGB' is expanded, anything else is grey. */
    private static function hex(?string $c): string
    {
        $c = trim((string) $c);
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $c)) {
            return strtolower($c);
        }
        if (preg_match('/^#([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F])$/', $c, $m)) {
            return strtolower("#$m[1]$m[1]$m[2]$m[2]$m[3]$m[3]");
        }
        return '#808080';
    }

    public static function fmtValue(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ','), '0'), '.');
    }

    public static function convert(string $svg, string $format, int $dpi): string
    {
        return ConstellationRender::convert($svg, $format, $dpi);
    }
}
