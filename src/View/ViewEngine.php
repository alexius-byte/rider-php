<?php

declare(strict_types=1);

namespace Rider\System\View;

use Closure;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Rider\System\View\Compilers\BladeCompiler;
use Rider\System\View\Compilers\Compiler;
use Rider\System\View\Engines\CompilerEngine;
use Rider\System\View\Engines\EngineResolver;
use Rider\System\View\Engines\PhpEngine;

final class ViewEngine
{
    private readonly bool $dev;
    private readonly string $viewsPath;
    private readonly string $buildPath;
    private ?BladeCompiler $compiler = null;
    private array $pendingCompilerSetup = [];
    private readonly Factory $factory;

    public function __construct(string $views, string $build, string $environment)
    {
        $this->dev = $environment === Factory::DEV_ENVIRONMENT;

        if ($this->dev) {
            $this->viewsPath = self::resolveDirectory($views, 'Views', false);
            $this->buildPath = self::resolveDirectory($build, 'Build', true);
            $finder = new FileViewFinder($this->viewsPath, Compiler::SOURCE_EXTENSION);
            $engine = 'blade';
        } else {
            $this->viewsPath = $views;
            $this->buildPath = self::resolveDirectory($build, 'Build', false);
            $finder = new FileViewFinder($this->buildPath, Compiler::COMPILED_EXTENSION);
            $engine = 'php';
        }

        $engines = new EngineResolver();
        $engines->register('blade', fn () => new CompilerEngine($this->compiler()));
        $engines->register('php', fn () => new PhpEngine());

        $this->factory = new Factory($engines, $engine, $finder, $environment);

        Component::setFactory($this->factory);
    }

    public function render(string $view, array $data = []): string
    {
        return $this->factory->make($view, $data)->render();
    }

    public function make(string $view, array $data = []): View
    {
        return $this->factory->make($view, $data);
    }

    public function first(array $views, array $data = []): View
    {
        return $this->factory->first($views, $data);
    }

    public function exists(string $view): bool
    {
        return $this->factory->exists($view);
    }

    public function share(string|array $key, mixed $value = null): mixed
    {
        return $this->factory->share($key, $value);
    }

    public function renderWhen(bool $condition, string $view, array $data = []): string
    {
        return $this->factory->renderWhen($condition, $view, $data);
    }

    public function renderUnless(bool $condition, string $view, array $data = []): string
    {
        return $this->factory->renderUnless($condition, $view, $data);
    }

    public function renderEach(string $view, array $data, string $iterator, string $empty = 'raw|'): string
    {
        return $this->factory->renderEach($view, $data, $iterator, $empty);
    }

    public function directive(string $name, callable $handler): void
    {
        Compiler::assertValidDirectiveName($name);

        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->directive($name, $handler));
    }

    public function if(string $name, callable $callback): void
    {
        Compiler::assertValidDirectiveName($name);

        // The condition is evaluated at render time, so it must exist even when the compiler never loads.
        $this->factory->condition($name, $callback);
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->if($name, $callback));
    }

    public function extend(callable $compiler): void
    {
        $this->configureCompiler(fn (BladeCompiler $blade) => $blade->extend($compiler));
    }

    public function precompiler(callable $precompiler): void
    {
        $this->configureCompiler(fn (BladeCompiler $blade) => $blade->precompiler($precompiler));
    }

    public function stringable(string|Closure $class, ?callable $handler = null): void
    {
        $this->factory->stringable($class, $handler);
    }

    public function component(string $class, ?string $alias = null, string $prefix = ''): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->component($class, $alias, $prefix));
    }

    public function components(array $components, string $prefix = ''): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->components($components, $prefix));
    }

    public function componentNamespace(string $namespace, string $prefix): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->componentNamespace($namespace, $prefix));
    }

    public function defaultComponentNamespace(string $namespace): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->defaultComponentNamespace($namespace));
    }

    public function aliasComponent(string $path, ?string $alias = null): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->aliasComponent($path, $alias));
    }

    public function include(string $path, ?string $alias = null): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->include($path, $alias));
    }

    public function aliasInclude(string $path, ?string $alias = null): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->aliasInclude($path, $alias));
    }

    public function withoutDoubleEncoding(): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->withoutDoubleEncoding());
    }

    public function withoutComponentTags(): void
    {
        $this->configureCompiler(fn (BladeCompiler $compiler) => $compiler->withoutComponentTags());
    }

    public function compileString(string $value): string
    {
        return $this->compiler()->compileString($value);
    }

    // $exclude: files or directories inside the views directory that must not be compiled (e.g.
    // sources only used through @inline). Their previously compiled files are pruned.
    public function build(array $exclude = []): int
    {
        if (! $this->dev) {
            throw new ViewException(sprintf(
                "Views can only be built in the '%s' environment.", Factory::DEV_ENVIRONMENT
            ));
        }

        $this->assertBuildDoesNotContainViews();

        $skip = $this->resolveExcluded($exclude);
        // The build directory may live inside the views directory; its files are never sources.
        $skip[self::comparablePath($this->buildPath)] = true;

        $sources = [];

        foreach ($this->files($this->viewsPath, $skip) as $file) {
            $path = self::normalizePath($file->getPathname());

            // The scan does not enter links (symlinks, Windows junctions) while the finder follows
            // them, so dev would render views the build silently leaves out. PHP reports a junction
            // as neither a directory nor a link, so compare with realpath(), which resolves both.
            if (self::comparablePath((string) realpath($path)) !== self::comparablePath($path)) {
                throw new ViewException("Links (symlinks, junctions) inside the views directory are not supported: [{$path}].");
            }

            if (str_ends_with($path, Compiler::SOURCE_EXTENSION)) {
                $sources[] = $path;
            }
        }

        $compiler = $this->compiler();
        $expected = [];

        foreach ($sources as $path) {
            $expected[$compiler->getCompiledPath($path)] = true;
        }

        // Pruning first, with exact (case-sensitive) paths, also removes copies a dev render wrote
        // under a differently-cased directory, so the build mirrors the sources' case exactly.
        $this->pruneBuild($expected);

        foreach ($sources as $path) {
            $compiler->compile($path);
        }

        return count($sources);
    }

    private function compiler(): BladeCompiler
    {
        if ($this->compiler === null) {
            $this->compiler = new BladeCompiler($this->viewsPath, $this->buildPath);
            $this->compiler->setViewFactory($this->factory);

            foreach ($this->pendingCompilerSetup as $setup) {
                $setup($this->compiler);
            }

            $this->pendingCompilerSetup = [];
        }

        return $this->compiler;
    }

    // Production only renders build/*.php, so compile-time registrations are queued and the
    // compiler (with its directive traits) is loaded only when something actually compiles.
    private function configureCompiler(Closure $setup): void
    {
        if ($this->compiler === null) {
            $this->pendingCompilerSetup[] = $setup;

            return;
        }

        $setup($this->compiler);
    }

    private function pruneBuild(array $compiled): void
    {
        foreach ($this->files($this->buildPath) as $file) {
            $path = self::normalizePath($file->getPathname());

            if ($file->isDir()) {
                if ((new FilesystemIterator($path))->valid() === false) {
                    rmdir($path);
                }
            } elseif (
                (str_ends_with($path, Compiler::COMPILED_EXTENSION) && ! isset($compiled[$path]))
                || preg_match('/\.php\.\d+\.tmp$/', $path) === 1
            ) {
                unlink($path);
            }
        }
    }

    // $skip: comparablePath() => true; matching files are dropped and matching directories are not entered.
    private function files(string $directory, array $skip = []): RecursiveIteratorIterator
    {
        $iterator = new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS);

        if ($skip !== []) {
            $iterator = new RecursiveCallbackFilterIterator(
                $iterator,
                static fn ($file): bool => ! isset($skip[self::comparablePath($file->getPathname())])
            );
        }

        return new RecursiveIteratorIterator($iterator, RecursiveIteratorIterator::CHILD_FIRST);
    }

    // A missing path or one outside the views directory is an error, so a typo never silently
    // compiles (and ships) a source that was meant to stay out of the build.
    private function resolveExcluded(array $exclude): array
    {
        $views = self::comparablePath($this->viewsPath).'/';
        $skip = [];

        foreach ($exclude as $path) {
            $real = is_string($path) ? realpath($path) : false;

            if ($real === false) {
                throw new ViewException('Excluded path ['.(is_string($path) ? $path : get_debug_type($path)).'] does not exist.');
            }

            $real = self::comparablePath($real);

            if (! str_starts_with($real.'/', $views)) {
                throw new ViewException("Excluded path [{$path}] is not inside the views directory [{$this->viewsPath}].");
            }

            $skip[$real] = true;
        }

        return $skip;
    }

    // Pruning deletes every *.php without a source, and *.blade.php also ends in .php, so the
    // build directory must never be (or contain) the views directory. Inside it is fine.
    private function assertBuildDoesNotContainViews(): void
    {
        if (str_starts_with(self::comparablePath($this->viewsPath).'/', self::comparablePath($this->buildPath).'/')) {
            throw new ViewException(
                "The build directory [{$this->buildPath}] must not be the views directory or contain it."
            );
        }
    }

    private static function comparablePath(string $path): string
    {
        $path = self::normalizePath($path);

        return in_array(PHP_OS_FAMILY, ['Windows', 'Darwin'], true) ? strtolower($path) : $path;
    }

    private static function resolveDirectory(string $path, string $label, bool $create): string
    {
        if ($create && ! is_dir($path) && ! @mkdir($path, 0777, true) && ! is_dir($path)) {
            throw new ViewException("{$label} directory [{$path}] could not be created.");
        }

        $real = realpath($path);

        if ($real === false || ! is_dir($real) || ! is_readable($real)) {
            throw new ViewException("{$label} directory [{$path}] does not exist or is not readable.");
        }

        if ($create && ! is_writable($real)) {
            throw new ViewException("{$label} directory [{$path}] is not writable.");
        }

        return self::normalizePath($real);
    }

    private static function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
