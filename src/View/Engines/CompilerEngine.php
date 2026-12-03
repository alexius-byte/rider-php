<?php

namespace Rider\System\View\Engines;

use Rider\System\View\Compilers\CompilerInterface;
use Rider\System\View\ViewException;
use Throwable;

class CompilerEngine extends PhpEngine
{
    protected $compiler;

    protected $lastCompiled = [];

    protected $compiled = [];

    public function __construct(CompilerInterface $compiler)
    {
        $this->compiler = $compiler;
    }

    public function get($path, array $data = [])
    {
        $this->lastCompiled[] = $path;

        // Development mode always compiles the view the first time it is rendered in
        // the current process, so edits to templates, directives and components are
        // picked up without relying on file modification times.
        if (! isset($this->compiled[$path])) {
            $this->compiler->compile($path);

            $this->compiled[$path] = true;
        }

        $results = $this->evaluatePath($this->compiler->getCompiledPath($path), $data);

        array_pop($this->lastCompiled);

        return $results;
    }

    protected function handleViewException(Throwable $e, $obLevel)
    {
        $e = new ViewException($this->getMessage($e), 0, 1, $e->getFile(), $e->getLine(), $e);

        parent::handleViewException($e, $obLevel);
    }

    protected function getMessage(Throwable $e)
    {
        return $e->getMessage().' (View: '.realpath(array_last($this->lastCompiled)).')';
    }

    public function getCompiler()
    {
        return $this->compiler;
    }

    public function forgetCompiled()
    {
        $this->compiled = [];
    }
}
