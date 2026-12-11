<?php
// Front controller: every /api request is routed here (see .htaccess).
// Only this folder should be web-visible; src/, config.php and cache/ stay outside it.

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

\ImmGen\Api\App::run();
