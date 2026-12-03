<?php

namespace Rider\System\View\Compilers\Concerns;

trait CompilesStyles
{
    protected function compileStyle($expression)
    {
        $expression = is_null($expression) ? '([])' : $expression;

        return "style=\"<?php echo \Rider\System\View\Support\Arr::toCssStyles{$expression} ?>\"";
    }
}
