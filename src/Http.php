<?php
// Request and response helpers: strong ETags, long-lived caching, JSON/TSV,
// absolute links and parameter validation.

declare(strict_types=1);

namespace ImmGen\Api;

final class Response
{
    public function __construct(
        public string $body,
        public string $mediaType,
        public int $status = 200,
        public array $headers = [],
    ) {
    }
}

final class Http
{
    public const MEDIA = [
        'json' => 'application/json',
        'tsv' => 'text/tab-separated-values; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
        'html' => 'text/html; charset=utf-8',
        'problem' => 'application/problem+json',
    ];

    /** Path of the current request relative to the API mount (e.g. "/v1/genes"). */
    public static function path(): string
    {
        $uri = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $base = rtrim((string) immgen_config()['base_path'], '/');
        if ($base !== '' && str_starts_with($uri, $base)) {
            $uri = substr($uri, strlen($base));
        }
        return $uri === '' ? '/' : $uri;
    }

    public static function json(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public static function tsv(array $columns, iterable $rows): string
    {
        $cell = static function (mixed $v): string {
            if ($v === null) {
                return '';
            }
            if (is_float($v)) {
                $v = self::num($v);
            }
            return str_replace(["\t", "\n"], ' ', (string) $v);
        };
        $lines = [implode("\t", $columns)];
        foreach ($rows as $row) {
            $lines[] = implode("\t", array_map($cell, $row));
        }
        return implode("\n", $lines) . "\n";
    }

    /** Shortest round-trip float text, matching JSON output (0.76389, 1.0). */
    public static function num(float $v): string
    {
        $s = json_encode($v, JSON_PRESERVE_ZERO_FRACTION);
        return $s;
    }

    /** Successful GET: strong ETag, long max-age, 304 on If-None-Match. */
    public static function cached(string $content, string $mediaType, array $headers = [], ?string $filename = null): Response
    {
        $etag = '"' . substr(hash('sha256', $content), 0, 32) . '"';
        $h = [
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=' . (int) immgen_config()['cache_max_age'],
            'Vary' => 'Accept-Encoding',
            'X-Data-Release' => Constellation\Catalog::DATA_RELEASE,
        ];
        if ($filename !== null) {
            $h['Content-Disposition'] = 'inline; filename="' . $filename . '"';
        }
        $h = array_merge($h, $headers);
        $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if ($inm !== '' && in_array($etag, array_map('trim', explode(',', $inm)), true)) {
            return new Response('', $mediaType, 304, $h);
        }
        return new Response($content, $mediaType, 200, $h);
    }

    public static function cachedJson(mixed $data): Response
    {
        return self::cached(self::json($data), self::MEDIA['json']);
    }

    /** Absolute URL for a path under the API mount, e.g. absolute('/v1/genes/Cd28'). */
    public static function absolute(string $pathAndQuery): string
    {
        $cfg = immgen_config();
        $origin = rtrim((string) $cfg['base_url'], '/');
        if ($origin === '') {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
            $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $origin = ($https ? 'https' : 'http') . '://' . $host;
        }
        return $origin . rtrim((string) $cfg['base_path'], '/') . $pathAndQuery;
    }

    public static function send(Response $r): void
    {
        http_response_code($r->status);
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Expose-Headers: ETag, Link, X-Data-Release');
        foreach ($r->headers as $k => $v) {
            header("$k: $v");
        }
        if ($r->status !== 304 && $r->status !== 204) {
            header('Content-Type: ' . $r->mediaType);
            header('Content-Length: ' . strlen($r->body));
            echo $r->body;
        }
    }

    public static function problem(Problem $p): Response
    {
        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return new Response(self::json($p->body($path)), self::MEDIA['problem'], $p->status);
    }
}

/** Query-string validation with FastAPI-compatible problem details. */
final class Params
{
    private array $errors = [];

    public function __construct(private array $query)
    {
    }

    private function raw(string $name): ?string
    {
        $v = $this->query[$name] ?? null;
        if (is_array($v)) {
            $this->errors[] = ['parameter' => $name, 'message' => 'must be given once'];
            return null;
        }
        return $v;
    }

    public function str(string $name, ?string $default = null): ?string
    {
        $v = $this->raw($name);
        return $v === null ? $default : $v;
    }

    public function enum(string $name, array $allowed, string $default): string
    {
        $v = $this->raw($name);
        if ($v === null) {
            return $default;
        }
        if (!in_array($v, $allowed, true)) {
            $this->errors[] = ['parameter' => $name, 'message' => "Input should be " . implode(', ', array_map(fn($a) => "'$a'", $allowed))];
            return $default;
        }
        return $v;
    }

    public function int(string $name, int $default, int $min, int $max): int
    {
        $v = $this->raw($name);
        if ($v === null) {
            return $default;
        }
        if (filter_var($v, FILTER_VALIDATE_INT) === false) {
            $this->errors[] = ['parameter' => $name, 'message' => 'Input should be a valid integer'];
            return $default;
        }
        $i = (int) $v;
        if ($i < $min || $i > $max) {
            $this->errors[] = ['parameter' => $name, 'message' => "Input should be between $min and $max"];
            return $default;
        }
        return $i;
    }

    public function float(string $name, ?float $default, float $min, float $max): ?float
    {
        $v = $this->raw($name);
        if ($v === null || $v === '') {
            return $default;
        }
        if (!is_numeric($v)) {
            $this->errors[] = ['parameter' => $name, 'message' => 'Input should be a valid number'];
            return $default;
        }
        $f = (float) $v;
        if ($f < $min || $f > $max) {
            $this->errors[] = ['parameter' => $name, 'message' => "Input should be between $min and $max"];
            return $default;
        }
        return $f;
    }

    public function addError(string $name, string $message): void
    {
        $this->errors[] = ['parameter' => $name, 'message' => $message];
    }

    /** Throw one 422 invalid-parameter problem listing every bad parameter. */
    public function check(): void
    {
        if ($this->errors) {
            $msg = implode('; ', array_map(fn($e) => "{$e['parameter']}: {$e['message']}", $this->errors));
            throw new Problem(422, 'invalid-parameter', $msg, ['errors' => $this->errors]);
        }
    }
}
