<?php

namespace Rider\System\View\Compilers\Concerns;

trait CompilesClasses
{
    protected function compileClass($expression)
    {
        $expression = is_null($expression) ? '([])' : $expression;

        return "class=\"<?php echo \Rider\System\View\Support\Arr::toCssClasses{$expression}; ?>\"";
    }
}
