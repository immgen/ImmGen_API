<?php
// Built-in conversion of the API's figure SVG to PDF and PNG, for servers without
// rsvg-convert or Imagick. Handles the SVG subset the figure renderers emit:
// <rect>, <circle>, <line> and <text> with fill / fill-opacity / stroke / stroke-width /
// font-size / font-weight / text-anchor / dy (em). <title>, <defs> and filters are ignored.
//
// PDF: pure PHP, vector, standard Helvetica (no font embedding, no extensions).
// PNG: PHP's GD extension with a TrueType font found on the server.

declare(strict_types=1);

namespace ImmGen\Api;

final class Figure
{
    // Helvetica and Helvetica-Bold advance widths (1/1000 em) for ASCII 32..126 (Adobe AFM).
    private const W_REGULAR = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    // TrueType fonts commonly present on Linux (RHEL/CentOS, Debian) and Windows: [regular, bold].
    private const FONT_CANDIDATES = [
        ['/usr/share/fonts/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'],
        ['/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf', '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf'],
        ['/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'],
        ['/usr/share/fonts/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation/LiberationSans-Bold.ttf'],
        ['/usr/share/fonts/liberation-sans/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf'],
        ['/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf'],
        ['C:/Windows/Fonts/arial.ttf', 'C:/Windows/Fonts/arialbd.ttf'],
    ];

    /** Parse the SVG subset: ['width', 'height', 'items' => [[tag, attrs, text], ...]]. */
    public static function parse(string $svg): array
    {
        if (!preg_match('/<svg\b([^>]*)>/', $svg, $root)) {
            throw new \InvalidArgumentException('not an SVG document');
        }
        $ra = self::attrs($root[1]);
        $svg = preg_replace(['#<defs>.*?</defs>#s', '#<title>.*?</title>#s'], '', $svg);
        preg_match_all('#<(rect|circle|line|text)\b([^>]*?)(?:/>|>(.*?)</text>)#s', $svg, $m, PREG_SET_ORDER);
        $items = [];
        foreach ($m as $el) {
            $items[] = [$el[1], self::attrs($el[2]), html_entity_decode($el[3] ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8')];
        }
        return ['width' => (float) $ra['width'], 'height' => (float) $ra['height'], 'items' => $items];
    }

    private static function attrs(string $s): array
    {
        preg_match_all('/([\w:-]+)="([^"]*)"/', $s, $m, PREG_SET_ORDER);
        $a = [];
        foreach ($m as $p) {
            $a[$p[1]] = $p[2];
        }
        return $a;
    }

    /** '#RRGGBB' -> [r, g, b] in 0..255, or null for none/absent. */
    private static function rgb(?string $c): ?array
    {
        if ($c === null || $c === 'none' || !preg_match('/^#([0-9a-f]{6})$/i', $c, $m)) {
            return null;
        }
        return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))];
    }

    /** Text width in px for the standard Helvetica metrics. */
    private static function textWidth(string $text, float $size, bool $bold): float
    {
        $w = $bold ? self::W_BOLD : self::W_REGULAR;
        $sum = 0;
        foreach (str_split($text) as $ch) {
            $o = ord($ch);
            $sum += ($o >= 32 && $o <= 126) ? $w[$o - 32] : 556;
        }
        return $sum * $size / 1000;
    }

    /** Text placement shared by PDF and PNG: [x, baseline y, size, bold]. */
    private static function textBox(array $a, string $text, ?callable $measure = null): array
    {
        $size = (float) ($a['font-size'] ?? 12);
        $bold = ($a['font-weight'] ?? '') === 'bold';
        $x = (float) ($a['x'] ?? 0);
        $y = (float) ($a['y'] ?? 0);
        if (isset($a['dy']) && str_ends_with($a['dy'], 'em')) {
            $y += (float) $a['dy'] * $size;
        } elseif (isset($a['dy'])) {
            $y += (float) $a['dy'];
        }
        $anchor = $a['text-anchor'] ?? 'start';
        if ($anchor !== 'start') {
            $w = $measure ? $measure($text, $size, $bold) : self::textWidth($text, $size, $bold);
            $x -= $anchor === 'middle' ? $w / 2 : $w;
        }
        return [$x, $y, $size, $bold];
    }

    // ---------------------------------------------------------------- PDF

    public static function toPdf(string $svg): string
    {
        $title = preg_match('#<title>(.*?)</title>#s', $svg, $t) ? html_entity_decode($t[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : 'ImmGen figure';
        $doc = self::parse($svg);
        $W = $doc['width'];
        $H = $doc['height'];
        $n = static fn(float $v): string => rtrim(rtrim(sprintf('%.3f', $v), '0'), '.') ?: '0';
        $col = static fn(array $c): string => implode(' ', array_map(fn($v) => $n($v / 255), $c));
        $alphas = [];
        $ops = ['q', sprintf('0.75 0 0 -0.75 0 %s cm', $n($H * 0.75))]; // SVG px, y down

        foreach ($doc['items'] as [$tag, $a, $text]) {
            $fill = self::rgb($a['fill'] ?? ($tag === 'line' ? null : '#000000'));
            $stroke = self::rgb($a['stroke'] ?? null);
            $sw = (float) ($a['stroke-width'] ?? 1);
            $op = (float) ($a['fill-opacity'] ?? 1);
            $gs = '';
            if ($fill && $op < 1) {
                $key = 'GS' . (int) round($op * 1000);
                $alphas[$key] = $op;
                $gs = "/$key gs ";
            }
            if ($tag === 'rect') {
                if ($fill) {
                    $ops[] = sprintf('%s%s rg %s %s %s %s re f', $gs, $col($fill), $n((float) ($a['x'] ?? 0)), $n((float) ($a['y'] ?? 0)), $n((float) $a['width']), $n((float) $a['height']));
                }
            } elseif ($tag === 'circle') {
                $path = self::pdfCircle((float) $a['cx'], (float) $a['cy'], (float) $a['r'], $n);
                if ($fill) {
                    $ops[] = sprintf('q %s%s rg %s f Q', $gs, $col($fill), $path);
                }
                if ($stroke) {
                    $ops[] = sprintf('%s RG %s w %s S', $col($stroke), $n($sw), $path);
                }
            } elseif ($tag === 'line') {
                if ($stroke) {
                    $ops[] = sprintf('%s RG %s w %s %s m %s %s l S', $col($stroke), $n($sw),
                        $n((float) $a['x1']), $n((float) $a['y1']), $n((float) $a['x2']), $n((float) $a['y2']));
                }
            } elseif ($tag === 'text' && $text !== '') {
                [$x, $y, $size, $bold] = self::textBox($a, $text);
                $ops[] = sprintf('BT %s rg /%s %s Tf 1 0 0 -1 %s %s Tm (%s) Tj ET', $col($fill ?? [0, 0, 0]), $bold ? 'F2' : 'F1', $n($size), $n($x), $n($y), self::pdfString($text));
            }
        }
        $ops[] = 'Q';
        $content = implode("\n", $ops);
        $filter = '';
        if (function_exists('gzcompress')) {
            $content = gzcompress($content, 6);
            $filter = ' /Filter /FlateDecode';
        }

        $gsDict = '';
        foreach ($alphas as $k => $v) {
            $gsDict .= sprintf('/%s << /Type /ExtGState /ca %s >> ', $k, $n($v));
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >> /ExtGState << %s>> >> >>',
                $n($W * 0.75), $n($H * 0.75), $gsDict),
            sprintf("<< /Length %d%s >>\nstream\n%s\nendstream", strlen($content), $filter, $content),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Producer (ImmGen API) /Title (' . self::pdfString($title) . ') >>',
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$obj\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $o) {
            $pdf .= sprintf("%010d 00000 n \n", $o);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, count($objects), $xref);
        return $pdf;
    }

    private static function pdfCircle(float $cx, float $cy, float $r, callable $n): string
    {
        $k = 0.5522847498 * $r;
        return sprintf('%s %s m %s %s %s %s %s %s c %s %s %s %s %s %s c %s %s %s %s %s %s c %s %s %s %s %s %s c h',
            $n($cx + $r), $n($cy),
            $n($cx + $r), $n($cy + $k), $n($cx + $k), $n($cy + $r), $n($cx), $n($cy + $r),
            $n($cx - $k), $n($cy + $r), $n($cx - $r), $n($cy + $k), $n($cx - $r), $n($cy),
            $n($cx - $r), $n($cy - $k), $n($cx - $k), $n($cy - $r), $n($cx), $n($cy - $r),
            $n($cx + $k), $n($cy - $r), $n($cx + $r), $n($cy - $k), $n($cx + $r), $n($cy));
    }

    private static function pdfString(string $s): string
    {
        if (preg_match('/[^\x20-\x7E]/', $s)) {
            $conv = function_exists('mb_convert_encoding') ? @mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : false;
            $s = $conv !== false ? $conv : preg_replace('/[^\x20-\x7E]/', '?', $s);
        }
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    // ---------------------------------------------------------------- PNG

    /** [regular, bold] TrueType files, from config 'figure_fonts' or common system paths; null if none. */
    public static function fonts(): ?array
    {
        $cfg = immgen_config()['figure_fonts'] ?? null;
        $candidates = $cfg ? [$cfg] : self::FONT_CANDIDATES;
        foreach ($candidates as [$regular, $bold]) {
            if (@is_readable($regular)) {
                return [$regular, @is_readable($bold) ? $bold : $regular];
            }
        }
        return null;
    }

    /** php.ini size ("128M", "1G", "-1") in bytes; -1 = unlimited. */
    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    public static function pngAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagettftext') && self::fonts() !== null;
    }

    public static function toPng(string $svg, float $scale): string
    {
        if (!self::pngAvailable()) {
            throw new \RuntimeException('GD with FreeType and a TrueType font is required for PNG');
        }
        [$fontRegular, $fontBold] = self::fonts();
        $doc = self::parse($svg);
        // Supersample 2x and downscale for smooth edges at screen sizes; large (high-dpi)
        // images are drawn directly, which keeps memory to ~4 bytes per output pixel.
        $outPixels = $doc['width'] * $doc['height'] * $scale * $scale;
        $ss = $outPixels * 4 <= 8.0e6 ? 2 : 1; // up to ~150 dpi
        $need = memory_get_usage(true) + (int) ($outPixels * $ss * $ss * 4 * ($ss === 2 ? 1.3 : 1.2)) + 64 * 1024 * 1024;
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && $need > $limit) {
            // Some servers lock memory_limit (php_admin_value); then refuse cleanly instead of a fatal error.
            @ini_set('memory_limit', (string) $need);
            $now = self::bytes((string) ini_get('memory_limit'));
            if ($now > 0 && $need > $now) {
                throw new Problem(422, 'invalid-parameter', 'This PNG resolution needs more memory than the server allows; use a lower dpi or the .pdf (vector).');
            }
        }
        $k = $scale * $ss;
        $W = (int) round($doc['width'] * $k);
        $H = (int) round($doc['height'] * $k);
        $img = imagecreatetruecolor($W, $H);
        imagealphablending($img, true);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        $color = static fn(array $c, float $opacity = 1.0) => imagecolorallocatealpha($img, $c[0], $c[1], $c[2], (int) round(127 * (1 - $opacity)));
        // GD sizes TrueType text in points at 96 dpi: px * 0.75.
        $measure = static function (string $t, float $size, bool $bold) use ($fontRegular, $fontBold, $k): float {
            $b = imagettfbbox($size * 0.75 * $k, 0, $bold ? $fontBold : $fontRegular, $t);
            return ($b[2] - $b[0]) / $k;
        };

        foreach ($doc['items'] as [$tag, $a, $text]) {
            $fill = self::rgb($a['fill'] ?? ($tag === 'line' ? null : '#000000'));
            $stroke = self::rgb($a['stroke'] ?? null);
            $sw = (float) ($a['stroke-width'] ?? 1);
            $op = (float) ($a['fill-opacity'] ?? 1);
            if ($tag === 'rect' && $fill) {
                $x = (float) ($a['x'] ?? 0) * $k;
                $y = (float) ($a['y'] ?? 0) * $k;
                imagefilledrectangle($img, (int) round($x), (int) round($y), (int) round($x + (float) $a['width'] * $k) - 1, (int) round($y + (float) $a['height'] * $k) - 1, $color($fill, $op));
            } elseif ($tag === 'circle') {
                $cx = (int) round((float) $a['cx'] * $k);
                $cy = (int) round((float) $a['cy'] * $k);
                $d = (int) round(2 * (float) $a['r'] * $k);
                if ($fill) {
                    imagefilledellipse($img, $cx, $cy, $d, $d, $color($fill, $op));
                }
                if ($stroke) {
                    imagesetthickness($img, max(1, (int) round($sw * $k)));
                    imagearc($img, $cx, $cy, $d, $d, 0, 360, $color($stroke));
                    imagesetthickness($img, 1);
                }
            } elseif ($tag === 'line' && $stroke) {
                imagesetthickness($img, max(1, (int) round($sw * $k)));
                imageline($img, (int) round((float) $a['x1'] * $k), (int) round((float) $a['y1'] * $k),
                    (int) round((float) $a['x2'] * $k), (int) round((float) $a['y2'] * $k), $color($stroke));
                imagesetthickness($img, 1);
            } elseif ($tag === 'text' && $text !== '') {
                [$x, $y, $size, $bold] = self::textBox($a, $text, $measure);
                imagettftext($img, $size * 0.75 * $k, 0, (int) round($x * $k), (int) round($y * $k), $color($fill ?? [0, 0, 0]), $bold ? $fontBold : $fontRegular, $text);
            }
        }

        if ($ss > 1) {
            $outW = (int) round($doc['width'] * $scale);
            $outH = (int) round($doc['height'] * $scale);
            $out = imagecreatetruecolor($outW, $outH);
            imagecopyresampled($out, $img, 0, 0, 0, 0, $outW, $outH, $W, $H);
            imagedestroy($img);
        } else {
            $out = $img;
        }
        ob_start();
        imagepng($out, null, 6);
        imagedestroy($out);
        return (string) ob_get_clean();
    }
}
