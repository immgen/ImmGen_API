<?php
// Server-side constellation figure. SVG is canonical; PNG and PDF are derived from it.
//
// Geometry and colours follow the browser's radarChart.js: the query gene sits
// at the centre, each partner is placed at radius (1 - |r|) on a scale whose
// outer ring is the zoom cutoff, and its angle is either its slot in the
// secondary-correlation order or its genomic position (mm10).

declare(strict_types=1);

namespace ImmGen\Api\Constellation;

use ImmGen\Api\Problem;

final class Render
{
    // PNG resolution cap: 400 dpi is 3333 x 3583 px and fits PHP's default 128 MB.
    // For print, the vector .pdf is the better choice at any size.
    public const MAX_DPI = 400;

    private const POSITIVE = '#4169E1';
    private const NEGATIVE = '#3CB371';
    private const FONT = 'Helvetica, Arial, sans-serif';

    /** The browser's initial zoom cutoff: floor(min |r|) to 0.1 (0.01 above 0.95). */
    public static function defaultZoom(?float $floor): float
    {
        if ($floor === null) {
            return 0.5;
        }
        if ($floor >= 0.95) {
            return floor($floor * 100) / 100;
        }
        return floor($floor * 10) / 10;
    }

    private static function levels(float $zoom): int
    {
        if ($zoom >= 0.99) {
            return 1;
        }
        if ($zoom >= 0.8) {
            return 2;
        }
        return max(1, (int) floor(round((1 - $zoom) * 10, 9)));
    }

    private static function fmtLevel(float $v, float $zoom): string
    {
        $digits = $zoom >= 0.95 ? 3 : ($zoom >= 0.9 ? 2 : 1);
        return sprintf('%.' . $digits . 'f', $v);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function f(float $v): string
    {
        return sprintf('%.2f', $v); // same rounding as Python's format(), unlike number_format()
    }

    /** @param array $neighbors partners in secondary-correlation order (Store::constellation rows) */
    public static function svg(string $query, array $neighbors, string $arrange, float $zoom, string $subtitle, int $width = 800, int $height = 860): string
    {
        $marginTop = 70;
        $radius = min($width, $height - $marginTop) / 2 - 60;
        $cx = $width / 2;
        $cy = $marginTop + ($height - $marginTop) / 2;
        $maxValue = 1 - $zoom;
        $levels = self::levels($zoom);
        $offset = Catalog::chrOffset();

        $rScale = fn(float $v): float => $maxValue > 0 ? $radius * $v / $maxValue : 0.0;
        $polar = fn(float $rad, float $angle): array => [$cx + $rad * cos($angle - M_PI / 2), $cy + $rad * sin($angle - M_PI / 2)];

        $shown = array_values(array_filter($neighbors, fn($n) => abs($n['correlation']) >= $zoom - 1e-12));
        if ($arrange === 'gene_location') {
            $shown = array_values(array_filter($shown, fn($n) => $n['locus'] !== null && isset($offset[$n['locus']['chr']])));
        }

        $out = [
            sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" font-family="%s">', $width, $height, $width, $height, self::FONT),
            '<title>Gene Constellation: ' . self::e($query) . '</title>',
            '<defs><filter id="glow"><feGaussianBlur stdDeviation="2.5" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter></defs>',
            sprintf('<rect width="%d" height="%d" fill="#ffffff"/>', $width, $height),
            '<text x="20" y="28" font-size="18" font-weight="bold" fill="#800000">Gene: ' . self::e($query) . '</text>',
            '<text x="20" y="50" font-size="14" fill="#333333">Expression Correlation Coefficient - ' . self::e($subtitle) . '</text>',
        ];

        // Grid circles and level labels.
        for ($d = $levels; $d >= 1; $d--) {
            $out[] = sprintf('<circle cx="%s" cy="%s" r="%s" fill="#9E9E9E" fill-opacity="0.1" stroke="#CDCDCD" filter="url(#glow)"/>',
                self::f($cx), self::f($cy), self::f($radius / $levels * $d));
        }
        for ($d = $levels; $d >= 1; $d--) {
            $out[] = sprintf('<text x="%s" y="%s" dy="0.4em" font-size="12" font-weight="bold" fill="#8B4513">%s</text>',
                self::f($cx + 4), self::f($cy - $d * $radius / $levels), self::fmtLevel(1 - $maxValue * $d / $levels, $zoom));
        }

        // Axes.
        $angles = [];
        if ($arrange === 'gene_location') {
            foreach ($offset as $c => $start) {
                [$x2, $y2] = $polar($rScale($maxValue * 1.1), 2 * M_PI * $start / Catalog::TOTAL_GENOME_LENGTH);
                $out[] = sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#ffffff" stroke-width="2"/>', self::f($cx), self::f($cy), self::f($x2), self::f($y2));
            }
            foreach ($offset as $c => $start) {
                if ($c === 'MT') {
                    continue; // too short to label
                }
                $mid = $start + Catalog::CHR_LENGTH[$c] / 2;
                [$x, $y] = $polar($rScale($maxValue * 1.07), 2 * M_PI * $mid / Catalog::TOTAL_GENOME_LENGTH);
                $out[] = sprintf('<text x="%s" y="%s" dy="0.35em" text-anchor="middle" font-size="13" font-weight="bold" fill="#263238">Chr%s</text>', self::f($x), self::f($y), $c);
            }
            foreach ($shown as $n) {
                $angles[] = Catalog::angle($n['locus']['chr'], $n['locus']['start'], $n['locus']['end']);
            }
        } else {
            $total = max(count($neighbors), 1);
            $slot = [];
            foreach ($neighbors as $i => $n) {
                $slot[$n['symbol']] = $i;
                [$x2, $y2] = $polar($rScale($maxValue * 1.1), 2 * M_PI * $i / $total);
                $out[] = sprintf('<line x1="%s" y1="%s" x2="%s" y2="%s" stroke="#ffffff" stroke-width="2"/>', self::f($cx), self::f($cy), self::f($x2), self::f($y2));
            }
            foreach ($shown as $n) {
                $angles[] = 2 * M_PI * $slot[$n['symbol']] / $total;
            }
        }

        // Query gene at the centre.
        $out[] = sprintf('<circle cx="%s" cy="%s" r="5" fill="#800000"/>', self::f($cx), self::f($cy));
        $out[] = sprintf('<text x="%s" y="%s" text-anchor="middle" font-size="13" font-weight="bold" fill="#800000">%s</text>', self::f($cx), self::f($cy - 10), self::e($query));

        // Partners.
        foreach ($shown as $i => $n) {
            [$x, $y] = $polar($rScale(1 - abs($n['correlation'])), $angles[$i]);
            $color = $n['correlation'] > 0 ? self::POSITIVE : self::NEGATIVE;
            $sym = self::e($n['symbol']);
            $out[] = sprintf('<g><title>%s: r = %s</title><circle cx="%s" cy="%s" r="9" fill="%s" stroke="#FFFAFA" stroke-width="2"/>'
                . '<text x="%s" y="%s" dy="0.35em" text-anchor="middle" font-size="13" font-weight="bold" fill="#333333">%s</text></g>',
                $sym, sprintf('%.3f', $n['correlation']), self::f($x), self::f($y), $color, self::f($x), self::f($y + 18), $sym);
        }

        $hidden = count($neighbors) - count($shown);
        $zoomText = rtrim(rtrim(sprintf('%.6f', $zoom), '0'), '.');
        $foot = count($shown) . " partners shown; zoom cutoff |r| >= $zoomText";
        if ($hidden) {
            $foot .= "; $hidden below cutoff" . ($arrange === 'gene_location' ? ' or without locus' : '') . ' not drawn';
        }
        $out[] = sprintf('<text x="20" y="%d" font-size="11" fill="#666666">%s - ImmGen Gene Constellation</text>', $height - 12, self::e($foot));
        $out[] = '</svg>';
        return implode("\n", $out);
    }

    /**
     * Convert SVG to png or pdf. Tries, in order: a command template in config
     * 'svg_converter' (e.g. rsvg-convert), the Imagick extension, then the built-in
     * renderer (Figure: pure-PHP vector PDF; PNG via GD + a TrueType font).
     */
    public static function convert(string $svg, string $format, int $dpi = 150): string
    {
        $scale = $dpi / 96;
        $template = immgen_config()['svg_converter'][$format] ?? null;
        if ($template && function_exists('proc_open')) {
            $result = self::runConverter($template, $svg, $format, $scale, $dpi);
            if ($result !== null) {
                return $result;
            }
        }
        if (extension_loaded('imagick')) {
            $im = new \Imagick();
            $im->setResolution(96 * $scale, 96 * $scale);
            $im->setBackgroundColor(new \ImagickPixel('white'));
            $im->readImageBlob($svg);
            $im->setImageFormat($format);
            return $im->getImagesBlob();
        }
        if ($format === 'pdf') {
            return \ImmGen\Api\Figure::toPdf($svg);
        }
        if ($format === 'png' && \ImmGen\Api\Figure::pngAvailable()) {
            return \ImmGen\Api\Figure::toPng($svg, $scale);
        }
        throw new Problem(501, 'format-unavailable',
            "This server cannot render .$format (needs the GD extension with FreeType and a TrueType font, rsvg-convert, or Imagick); the .svg figure is available.");
    }

    private static function runConverter(string $template, string $svg, string $format, float $scale, int $dpi): ?string
    {
        $in = tempnam(sys_get_temp_dir(), 'igc') . '.svg';
        $out = tempnam(sys_get_temp_dir(), 'igc') . '.' . $format;
        try {
            file_put_contents($in, $svg);
            $cmd = strtr($template, [
                '{in}' => escapeshellarg($in), '{out}' => escapeshellarg($out),
                '{scale}' => (string) $scale, '{dpi}' => (string) $dpi,
            ]);
            $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $out . '.log', 'w'], 2 => ['file', $out . '.log', 'a']], $pipes);
            if (!is_resource($proc)) {
                return null;
            }
            fclose($pipes[0]);
            $code = proc_close($proc);
            if ($code !== 0 || !is_file($out) || filesize($out) === 0) {
                error_log("ImmGen API svg converter failed ($code): " . @file_get_contents($out . '.log'));
                return null;
            }
            return (string) file_get_contents($out);
        } finally {
            foreach ([$in, $out, $out . '.log', substr($in, 0, -4), substr($out, 0, -strlen($format) - 1)] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        }
    }
}
