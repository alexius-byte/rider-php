<?php

namespace Rider\System\View\Compilers\Concerns;

trait CompilesHelpers
{
    protected function compileCsrf()
    {
        return '<?php echo \Rider\System\View\Support\Helpers::csrfField(\Rider\System\Utils\Csrf\Csrf::getToken()); ?>';
    }

    protected function compileMethod($method)
    {
        return "<?php echo \Rider\System\View\Support\Helpers::methodField{$method}; ?>";
    }
}
