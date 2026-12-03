<?php

namespace Rider\System\View\Compilers;

use InvalidArgumentException;
use Rider\System\View\ViewException;

abstract class Compiler
{
    public const SOURCE_EXTENSION = '.blade.php';

    public const COMPILED_EXTENSION = '.php';

    protected $sourcePath;

    protected $buildPath;

    public function __construct(string $sourcePath, string $buildPath)
    {
        $this->sourcePath = rtrim(str_replace('\\', '/', $sourcePath), '/');
        $this->buildPath = rtrim(str_replace('\\', '/', $buildPath), '/');
    }

    public static function assertValidDirectiveName($name)
    {
        if (! preg_match('/^\w+(?:::\w+)?$/x', $name)) {
            throw new InvalidArgumentException("The directive name [{$name}] is not valid. Directive names must only contain alphanumeric characters and underscores.");
        }
    }

    public function getCompiledPath($path)
    {
        return $this->buildPath.'/'.substr($this->getRelativePath($path), 0, -strlen(static::SOURCE_EXTENSION)).static::COMPILED_EXTENSION;
    }

    public function getRelativePath($path)
    {
        $path = str_replace('\\', '/', $path);

        if (! str_starts_with($path, $this->sourcePath.'/') || ! str_ends_with($path, static::SOURCE_EXTENSION)) {
            throw new ViewException("View [{$path}] is not a ".static::SOURCE_EXTENSION." file inside [{$this->sourcePath}].");
        }

        return substr($path, strlen($this->sourcePath) + 1);
    }

    public function getSourcePath()
    {
        return $this->sourcePath;
    }

    public function getBuildPath()
    {
        return $this->buildPath;
    }

    protected function writeCompiled($compiledPath, $contents)
    {
        if (is_file($compiledPath) && hash_file('xxh128', $compiledPath) === hash('xxh128', $contents)) {
            return;
        }

        $directory = dirname($compiledPath);

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            throw new ViewException("Unable to create build directory [{$directory}].");
        }

        $temporary = $compiledPath.'.'.getmypid().'.tmp';

        if (file_put_contents($temporary, $contents, LOCK_EX) === false || ! rename($temporary, $compiledPath)) {
            @unlink($temporary);

            throw new ViewException("Unable to write compiled view [{$compiledPath}].");
        }

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($compiledPath, true);
        }
    }
}
