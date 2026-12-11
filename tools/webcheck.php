<?php
// One-off check of the PHP that the WEB SERVER runs (it can differ from the `php` command).
// Copy into the web root under an unguessable name, open it in a browser once, then DELETE it.
// It prints only what the ImmGen API needs to know - no phpinfo(), no passwords.

header('Content-Type: text/plain; charset=utf-8');

// Set this to where you unzipped the bundle.
$apiDir = '/n/www/rstats.immgen.org/immgen-api';

$yes = fn($b) => $b ? 'yes' : 'NO';
$disabled = array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions'))));

echo "PHP version:        " . PHP_VERSION . " (" . PHP_SAPI . ")\n";
echo "Runs as user:       " . (function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? posix_geteuid()) : get_current_user()) . "\n";
echo "memory_limit:       " . ini_get('memory_limit') . "\n";
echo "open_basedir:       " . (ini_get('open_basedir') ?: '(none)') . "\n";
echo "disable_functions:  " . ($disabled ? implode(', ', $disabled) : '(none)') . "\n\n";

foreach (['pdo', 'pdo_mysql', 'mysqli', 'json', 'mbstring', 'zlib', 'gd', 'imagick', 'Zend OPcache'] as $ext) {
    printf("extension %-13s %s\n", $ext . ':', $yes(extension_loaded($ext)));
}
if (extension_loaded('gd')) {
    $info = gd_info();
    echo "GD FreeType:        " . $yes(!empty($info['FreeType Support'])) . "\n";
    echo "GD PNG:             " . $yes(!empty($info['PNG Support'])) . "\n";
}
echo "TrueType fonts for PNG text:\n";
foreach (['/usr/share/fonts/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
          '/usr/share/fonts/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Regular.ttf',
          '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf'] as $f) {
    echo '  ' . (@is_readable($f) ? 'found    ' : 'missing  ') . "$f\n";
}

$procOpen = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
echo "\nproc_open allowed:  " . $yes($procOpen) . "\n";
if ($procOpen && function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
    $rsvg = trim((string) shell_exec('command -v rsvg-convert 2>/dev/null'));
    echo "rsvg-convert:       " . ($rsvg ?: 'not found') . "\n";
}

echo "\nAPI folder:         $apiDir\n";
echo "  bootstrap readable: " . $yes(@is_readable("$apiDir/src/bootstrap.php")) . "\n";
echo "  config.php readable: " . $yes(@is_readable("$apiDir/config.php")) . "\n";
echo "  cache/ writable:    " . $yes(@is_writable("$apiDir/cache")) . "\n";
