<?php

namespace Rider\System\View\Compilers\Concerns;

use Rider\System\View\Support\Js;

trait CompilesJs
{
    protected function compileJs(string $expression)
    {
        return sprintf(
            "<?php echo \%s::from(%s)->toHtml() ?>",
            Js::class, $this->stripParentheses($expression)
        );
    }
}
