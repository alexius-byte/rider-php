<?php

namespace Rider\System\View\Support\Traits;

use Closure;
use ReflectionFunction;
use ReflectionNamedType;
use RuntimeException;

trait ReflectsClosures
{
    protected function firstClosureParameterType(Closure $closure)
    {
        $parameters = (new ReflectionFunction($closure))->getParameters();

        if ($parameters === []) {
            throw new RuntimeException('The given Closure has no parameters.');
        }

        $type = $parameters[0]->getType();

        if (! $type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw new RuntimeException('The first parameter of the given Closure is missing a type hint.');
        }

        return $type->getName();
    }
}
