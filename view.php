<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Rider\System\Env\Dotenv;
use Rider\System\View\ViewEngine;

Dotenv::load(__DIR__ . '/.env');

$command = $argv[1] ?? 'build';

try {
    if ($command !== 'build') {
        throw new InvalidArgumentException("Unknown command [{$command}]. Usage: php view.php build");
    }

    $view = new ViewEngine(__DIR__ . '/views', __DIR__ . '/build', (string) ($_ENV['APP_ENV'] ?? ''));

    $bootstrap = __DIR__ . '/bootstrap/view.php';

    if (is_file($bootstrap)) {
        (require $bootstrap)($view);
    }

    $count = $view->build();

    echo "Compiled {$count} view(s) into build/\n";
} catch (Throwable $e) {
    echo "Error: {$e->getMessage()}\n";
    exit(1);
}
