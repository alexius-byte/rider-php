<?php

namespace Rider\System\View\Engines;

use Closure;
use Rider\System\View\ViewException;

class EngineResolver
{
    protected $resolvers = [];

    protected $resolved = [];

    public function register($engine, Closure $resolver)
    {
        $this->forget($engine);

        $this->resolvers[$engine] = $resolver;
    }

    public function resolve($engine)
    {
        if (isset($this->resolved[$engine])) {
            return $this->resolved[$engine];
        }

        if (isset($this->resolvers[$engine])) {
            return $this->resolved[$engine] = call_user_func($this->resolvers[$engine]);
        }

        throw new ViewException("Engine [{$engine}] not found.");
    }

    public function forget($engine)
    {
        unset($this->resolved[$engine]);
    }
}
