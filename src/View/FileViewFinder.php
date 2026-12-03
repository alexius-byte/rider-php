<?php

namespace Rider\System\View;

class FileViewFinder implements ViewFinderInterface
{
    protected $path;

    protected $extension;

    protected $views = [];

    public function __construct(string $path, string $extension)
    {
        $this->path = rtrim(str_replace('\\', '/', $path), '/');
        $this->extension = $extension;
    }

    public function find($view)
    {
        if (isset($this->views[$view])) {
            return $this->views[$view];
        }

        $viewPath = $this->path.'/'.str_replace('.', '/', trim($view)).$this->extension;

        if (strlen($viewPath) < (PHP_MAXPATHLEN - 1) && is_file($viewPath)) {
            return $this->views[$view] = $viewPath;
        }

        throw new ViewException("View [{$view}] not found in [{$this->path}].");
    }

    public function flush()
    {
        $this->views = [];
    }

    public function getPath()
    {
        return $this->path;
    }

    public function getExtension()
    {
        return $this->extension;
    }
}
