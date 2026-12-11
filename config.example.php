<?php
// Copy to config.php (same folder, outside the web root) and fill in.
// Never commit config.php: it holds the database password.

return [
    // URL prefix the API is mounted at; routes are <base_path>/v1/...
    'base_path' => '/api',

    // Public origin for links in responses, e.g. 'https://rstats.immgen.org'.
    // Empty = derive from the request (Host / X-Forwarded-* headers).
    'base_url' => '',

    // The same MySQL database get_data.php reads (read-only account recommended).
    'db' => [
        'dsn' => 'mysql:host=mysql.orchestra;dbname=rstatsimmgen;charset=utf8mb4',
        'user' => 'CHANGE_ME',
        'password' => 'CHANGE_ME',
    ],

    // Gene catalogue JSON files the browser already serves.
    'resources_dir' => '/path/to/GeneConstellation/resources',

    // The Skyline page's resources folder (population trees and gene lists the page serves),
    // e.g. '/n/www/rstats.immgen.org/docroot/Skyline/resources'. Needed by /v1/skyline.
    'skyline_resources_dir' => '/path/to/Skyline/resources',

    // Writable folder for the compiled gene catalogue (optional but much faster).
    'cache_dir' => __DIR__ . '/cache',

    'cache_max_age' => 86400,

    // PNG/PDF rendering. By default the API draws them itself: PDF in pure PHP (vector),
    // PNG with the GD extension and a TrueType font found in /usr/share/fonts.
    // Optional: an external converter, used first when set. Templates get {in} (SVG file),
    // {out}, {scale} (= dpi/96) and {dpi}. Example:
    //   'svg_converter' => ['png' => 'rsvg-convert -f png -z {scale} -b white -o {out} {in}',
    //                       'pdf' => 'rsvg-convert -f pdf -o {out} {in}'],
    'svg_converter' => [],

    // Optional: TrueType fonts for PNG text, [regular, bold], if none of the usual system fonts is found.
    // 'figure_fonts' => ['/usr/share/fonts/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf'],
];
