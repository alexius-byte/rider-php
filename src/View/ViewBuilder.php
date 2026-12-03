<?php

declare(strict_types=1);

namespace Rider\System\View;

use Closure;

final class ViewBuilder
{
    // $exclude lists files or directories inside $views that are not compiled (e.g. sources only
    // used through @inline); their previously compiled files are removed from $build.
    // $bootstrap receives the ViewEngine before compiling, to register the same directives and
    // components the application uses (e.g. the closure returned by bootstrap/view.php).
    public function __construct(
        private readonly string $views,
        private readonly string $build,
        private readonly array $exclude = [],
        private readonly ?Closure $bootstrap = null,
    ) {
    }

    // Compiles every .blade.php under $views into $build (mirrored paths), removes compiled files
    // whose source no longer exists or is excluded and returns how many views were compiled.
    // Runs regardless of APP_ENV: calling it is the explicit decision to build.
    public function execute(): int
    {
        $engine = new ViewEngine($this->views, $this->build, Factory::DEV_ENVIRONMENT);

        if ($this->bootstrap !== null) {
            ($this->bootstrap)($engine);
        }

        return $engine->build($this->exclude);
    }
}
