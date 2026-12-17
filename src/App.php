<?php
// Routing table and request dispatch.

declare(strict_types=1);

namespace ImmGen\Api;

use ImmGen\Api\Constellation\Catalog;
use ImmGen\Api\Constellation\Controller as C;
use ImmGen\Api\Datasets\Catalog as DatasetsCatalog;
use ImmGen\Api\Datasets\Controller as D;
use ImmGen\Api\Skyline\Catalog as SkylineCatalog;
use ImmGen\Api\Skyline\Controller as S;

final class App
{
    public const VERSION = '1.4.0';

    /** [method, regex, handler(array $m, array $query): Response] in match order. */
    private static function routes(): array
    {
        $gc = Catalog::PREFIX;
        $ds = "$gc/datasets/(?<ds>[^/]+)";
        $sym = '(?<sym>[^/]+)';
        $cat = DatasetsCatalog::PREFIX;
        $sid = "$cat/(?<id>[^/]+)";
        $file = '(?<file>[^/]+)';
        $sk = SkylineCatalog::PREFIX;
        $sds = "$sk/datasets/(?<ds>[^/]+)";
        return [
            ['GET', '#^/v1/?$#', fn($m, $q) => self::index()],
            ['GET', '#^/v1/openapi\.json$#', fn($m, $q) => self::openapi()],
            ['GET', '#^/v1/docs/?$#', fn($m, $q) => self::docs()],
            ['GET', '#^/v1/skyline/openapi\.json$#', fn($m, $q) => self::skylineOpenapi()],
            ['GET', '#^/v1/skyline/docs/?$#', fn($m, $q) => self::skylineDocs()],
            ['GET', "#^$gc/?$#", fn($m, $q) => self::appIndex()],
            ['GET', "#^$gc/datasets/?$#", fn($m, $q) => C::listDatasets()],
            ['GET', "#^$ds/?$#", fn($m, $q) => C::getDataset($m['ds'])],
            ['GET', "#^$ds/population-sets/?$#", fn($m, $q) => C::listPopulationSets($m['ds'])],
            ['GET', "#^$ds/population-sets/(?<set>[^/]+)$#", fn($m, $q) => C::getPopulationSet($m['ds'], $m['set'])],
            ['GET', "#^$ds/populations/?$#", fn($m, $q) => C::listPopulations($m['ds'], $q)],
            ['POST', "#^$ds/constellations:batch$#", fn($m, $q) => C::batch($m['ds'], (string) file_get_contents('php://input'))],
            ['GET', "#^$ds/constellation-charts/$sym$#", fn($m, $q) => C::constellationChart($m['ds'], $m['sym'], $q)],
            ['GET', "#^$ds/constellations/$sym$#", fn($m, $q) => C::constellation($m['ds'], $m['sym'], $q)],
            // ImmGen Datasets catalogue. Tables are JSON by default, TSV with format=tsv.
            ['GET', "#^$cat/?$#", fn($m, $q) => D::listDatasets($q)],
            ['GET', "#^$sid/?$#", fn($m, $q) => D::getDataset($m['id'])],
            ['GET', "#^$sid/files/?$#", fn($m, $q) => D::listFiles($m['id'], $q)],
            ['GET', "#^$sid/files/$file/download$#", fn($m, $q) => D::download($m['id'], $m['file'])],
            ['GET', "#^$sid/files/$file$#", fn($m, $q) => D::getFile($m['id'], $m['file'])],
            ['GET', "#^$sid/samples/?$#", fn($m, $q) => D::samples($m['id'], $q)],
            ['GET', "#^$sid/publications/?$#", fn($m, $q) => D::publications($m['id'])],
            // RNA-seq Skyline. Expression tables are JSON by default, TSV with format=tsv; charts svg|png|pdf.
            ['GET', "#^$sk/?$#", fn($m, $q) => S::appIndex()],
            ['GET', "#^$sk/datasets/?$#", fn($m, $q) => S::listDatasets()],
            ['GET', "#^$sds/?$#", fn($m, $q) => S::getDataset($m['ds'])],
            ['GET', "#^$sds/population-sets/?$#", fn($m, $q) => S::listPopulationSets($m['ds'])],
            ['GET', "#^$sds/population-sets/(?<set>[^/]+)$#", fn($m, $q) => S::getPopulationSet($m['ds'], $m['set'])],
            ['GET', "#^$sds/populations/?$#", fn($m, $q) => S::listPopulations($m['ds'], $q)],
            ['POST', "#^$sds/expression:batch$#", fn($m, $q) => S::batch($m['ds'], (string) file_get_contents('php://input'), $q)],
            ['GET', "#^$sds/expression-charts/$sym$#", fn($m, $q) => S::expressionChart($m['ds'], $m['sym'], $q)],
            ['GET', "#^$sds/expression/$sym$#", fn($m, $q) => S::expression($m['ds'], $m['sym'], $q)],
            ['GET', '#^/v1/genes/?$#', fn($m, $q) => GenesController::genes($q)],
            ['GET', "#^/v1/genes/$sym$#", fn($m, $q) => GenesController::gene($m['sym'])],
        ];
    }

    public static function handle(string $method, string $path, array $query): Response
    {
        try {
            if ($method === 'OPTIONS') {
                return new Response('', 'text/plain', 204, [
                    'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type, If-None-Match',
                    'Access-Control-Max-Age' => '86400',
                ]);
            }
            $allowed = [];
            foreach (self::routes() as [$verb, $regex, $handler]) {
                if (preg_match($regex, $path, $m)) {
                    $m = array_map('rawurldecode', $m);
                    if ($verb === $method || ($verb === 'GET' && $method === 'HEAD')) {
                        return $handler($m, $query);
                    }
                    $allowed[] = $verb;
                }
            }
            if ($allowed) {
                throw new Problem(405, 'method-not-allowed', "Use " . implode(' or ', array_unique($allowed)) . " for this resource.");
            }
            throw new Problem(404, 'not-found', 'Not Found');
        } catch (Problem $p) {
            return Http::problem($p);
        } catch (\Throwable $e) {
            error_log('ImmGen API error: ' . $e);
            return Http::problem(new Problem(500, 'internal-error', 'Unexpected server error.'));
        }
    }

    public static function run(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $response = self::handle($method, Http::path(), $_GET);
        if ($method === 'HEAD') {
            $response->headers['Content-Length'] = (string) strlen($response->body);
            $response->body = '';
        }
        Http::send($response);
    }

    private static function index(): Response
    {
        return new Response(Http::json([
            'name' => 'ImmGen Data Browser API',
            'version' => self::VERSION,
            'data_release' => Catalog::DATA_RELEASE,
            'apps' => [
                'gene-constellation' => [
                    'index' => Http::absolute(Catalog::PREFIX),
                    'datasets' => Http::absolute(Catalog::PREFIX . '/datasets'),
                    'example' => Http::absolute(Catalog::PREFIX . '/datasets/immgen-uli-rnaseq/constellations/Cd28?population_set=reference&sign=positive'),
                    'chart_example' => Http::absolute(Catalog::PREFIX . '/datasets/immgen-uli-rnaseq/constellation-charts/Cd28?format=svg'),
                ],
                'skyline' => [
                    'index' => Http::absolute(SkylineCatalog::PREFIX),
                    'datasets' => Http::absolute(SkylineCatalog::PREFIX . '/datasets'),
                    'example' => Http::absolute(SkylineCatalog::PREFIX . '/datasets/immgen-uli-rnaseq/expression/Cd19'),
                    'chart_example' => Http::absolute(SkylineCatalog::PREFIX . '/datasets/immgen-uli-rnaseq/expression-charts/Cd19?format=svg'),
                    'openapi' => Http::absolute(SkylineCatalog::PREFIX . '/openapi.json'),
                    'docs' => Http::absolute(SkylineCatalog::PREFIX . '/docs'),
                ],
            ],
            'datasets' => [
                'index' => Http::absolute(DatasetsCatalog::PREFIX),
                'example' => Http::absolute(DatasetsCatalog::PREFIX . '/GSE109125'),
                'data_release' => DatasetsCatalog::release(),
                'browser' => DatasetsCatalog::BROWSER,
            ],
            'genes' => Http::absolute('/v1/genes?query=Cd28'),
            'openapi' => Http::absolute('/v1/openapi.json'),
            'docs' => Http::absolute('/v1/docs'),
        ]), Http::MEDIA['json']);
    }

    private static function appIndex(): Response
    {
        return new Response(Http::json([
            'app' => 'gene-constellation',
            'browser' => 'https://rstats.immgen.org/GeneConstellation/',
            'data_release' => Catalog::DATA_RELEASE,
            'datasets' => Http::absolute(Catalog::PREFIX . '/datasets'),
            'genes' => Http::absolute('/v1/genes'),
            'note' => 'Dataset ids here name the data groups this browser serves; the ImmGen Datasets catalogue (/v1/datasets) is a separate registry of GEO series.',
        ]), Http::MEDIA['json']);
    }

    private static function openapi(): Response
    {
        $spec = self::loadSpec();
        $spec['servers'] = [['url' => Http::absolute(''), 'description' => 'This server']];
        return Http::cachedJson($spec);
    }

    private static function docs(): Response
    {
        return self::swagger('ImmGen API Docs', Http::absolute('/v1/openapi.json'));
    }

    /** OpenAPI document limited to the RNA-seq Skyline (/v1/skyline). */
    private static function skylineOpenapi(): Response
    {
        $spec = self::skylineSpec(self::loadSpec());
        $spec['servers'] = [['url' => Http::absolute(''), 'description' => 'This server']];
        return Http::cachedJson($spec);
    }

    private static function skylineDocs(): Response
    {
        return self::swagger('ImmGen RNA-seq Skyline API', Http::absolute(SkylineCatalog::PREFIX . '/openapi.json'));
    }

    private static function loadSpec(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Paths, tags and schemas for the Skyline only, taken from the full description. */
    private static function skylineSpec(array $spec): array
    {
        $paths = [];
        foreach ($spec['paths'] as $path => $ops) {
            if ($path !== SkylineCatalog::PREFIX && !str_starts_with($path, SkylineCatalog::PREFIX . '/')) {
                continue;
            }
            if ($path === SkylineCatalog::PREFIX && isset($ops['get'])) {
                $ops['get']['tags'] = ['Skyline'];
            }
            $paths[$path] = $ops;
        }

        $tagNames = [];
        foreach ($paths as $ops) {
            foreach ($ops as $op) {
                if (!is_array($op)) {
                    continue;
                }
                foreach ($op['tags'] ?? [] as $tag) {
                    $tagNames[$tag] = true;
                }
            }
        }
        $tags = [];
        if (isset($tagNames['Skyline'])) {
            $tags[] = [
                'name' => 'Skyline',
                'description' => 'Index of the RNA-seq Skyline API and its data groups.',
            ];
            unset($tagNames['Skyline']);
        }
        foreach ($spec['tags'] ?? [] as $tag) {
            if (isset($tagNames[$tag['name']])) {
                $tags[] = $tag;
                unset($tagNames[$tag['name']]);
            }
        }

        $out = [
            'openapi' => $spec['openapi'] ?? '3.1.0',
            'info' => [
                'title' => 'ImmGen RNA-seq Skyline API',
                'summary' => 'Read-only REST API for the ImmGen RNA-seq Skyline (https://rstats.immgen.org/Skyline/skyline.html).',
                'description' => 'The five Skyline data groups, their population trees, expression of one gene or a batch, and the skyline chart. Gene symbols (mm10 / GENCODE vM25) are case-insensitive and alias-aware. Tables are JSON by default and TSV with format=tsv. Charts are SVG (default), PNG or PDF with format=svg|png|pdf, scale=linear|log10 and range=local|global. Errors are RFC 9457 problem+json.',
                'version' => $spec['info']['version'] ?? self::VERSION,
            ],
            'paths' => $paths,
            'tags' => $tags,
        ];
        $schemas = self::usedSchemas($spec['components']['schemas'] ?? [], $paths);
        if ($schemas) {
            $out['components'] = ['schemas' => $schemas];
        }
        return $out;
    }

    /** Schemas referenced by $root, including schemas those schemas reference. */
    private static function usedSchemas(array $schemas, array $root): array
    {
        $needed = [];
        self::collectSchemaRefs($root, $needed);
        $queue = array_keys($needed);
        while ($queue) {
            $name = array_pop($queue);
            if (!isset($schemas[$name])) {
                continue;
            }
            $more = [];
            self::collectSchemaRefs($schemas[$name], $more);
            foreach ($more as $ref => $_) {
                if (!isset($needed[$ref])) {
                    $needed[$ref] = true;
                    $queue[] = $ref;
                }
            }
        }
        $out = [];
        foreach ($schemas as $name => $schema) {
            if (isset($needed[$name])) {
                $out[$name] = $schema;
            }
        }
        return $out;
    }

    private static function collectSchemaRefs(mixed $node, array &$names): void
    {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value) && preg_match('~^#/components/schemas/([^/]+)$~', $value, $m)) {
                $names[$m[1]] = true;
            } else {
                self::collectSchemaRefs($value, $names);
            }
        }
    }

    private static function swagger(string $title, string $specUrl): Response
    {
        $title = htmlspecialchars($title, ENT_QUOTES);
        $spec = htmlspecialchars($specUrl, ENT_QUOTES);
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>$title</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.17.14/swagger-ui.min.css">
<style>body{margin:0;background:#fff}</style>
</head>
<body>
<div id="ui"></div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/swagger-ui/5.17.14/swagger-ui-bundle.min.js"></script>
<script>SwaggerUIBundle({url: "$spec", dom_id: "#ui", deepLinking: true});</script>
</body>
</html>
HTML;
        return new Response($html, Http::MEDIA['html']);
    }
}
