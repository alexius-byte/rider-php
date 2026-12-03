<?php

namespace Rider\System\View\Compilers\Concerns;

use Rider\System\View\ViewException;

trait CompilesInlines
{
    protected $inlineStack = [];

    // True on the cloned compiler that compiles an inlined file.
    protected $inlined = false;

    // @inline('checkout.license') pastes the compiled contents of checkout/_license.blade.php
    // (or checkout/license.blade.php) in place, at build time: the compiled view carries the
    // code itself and keeps no reference to the inlined file.
    protected function compileInline($expression)
    {
        $name = trim($this->stripParentheses($expression ?? ''));

        if (! preg_match('/^([\'"])([\w\-]+(?:[.\/][\w\-]+)*)\1$/', $name, $matches)) {
            throw new ViewException("@inline expects a quoted view name, e.g. @inline('checkout.license'); got [{$name}].");
        }

        $path = $this->resolveInlinePath($matches[2]);

        $stack = $this->inlineStack;

        if (in_array($path, $stack, true)) {
            throw new ViewException("Circular @inline('{$matches[2]}'): ".implode(' -> ', [...$stack, $path]));
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new ViewException("Unable to read inlined view [{$path}].");
        }

        $nested = clone $this;
        $nested->rawBlocks = [];
        $nested->inlineStack = [...$stack, $path];
        $nested->inlined = true;
        $nested->blockIdCounter = 0;
        $nested->setPath($path);

        // Stored as a raw block so the outer echo/statement passes never touch the inlined code.
        return $this->storeRawBlock($nested->compileString($contents));
    }

    protected function resolveInlinePath($name)
    {
        $segments = explode('/', str_replace('.', '/', $name));
        $last = array_pop($segments);

        $candidates = str_starts_with($last, '_')
            ? [[...$segments, $last]]
            : [[...$segments, '_'.$last], [...$segments, $last]];

        $tried = [];

        foreach ($candidates as $candidate) {
            $path = $this->sourcePath.'/'.implode('/', $candidate).static::SOURCE_EXTENSION;

            if (is_file($path)) {
                return $path;
            }

            $tried[] = $path;
        }

        throw new ViewException("@inline('{$name}') found none of: ".implode(', ', $tried));
    }
}
