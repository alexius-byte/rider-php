<?php

namespace Rider\System\View\Engines;

use Throwable;

class PhpEngine implements Engine
{
    public function get($path, array $data = [])
    {
        return $this->evaluatePath($path, $data);
    }

    protected function evaluatePath($path, $data)
    {
        $obLevel = ob_get_level();

        ob_start();

        // We'll evaluate the contents of the view inside a try/catch block so we can
        // flush out any stray output that might get out before an error occurs or
        // an exception is thrown. This prevents any partial views from leaking.
        try {
            static::requireView($path, $data);
        } catch (Throwable $e) {
            $this->handleViewException($e, $obLevel);
        }

        return ltrim(ob_get_clean());
    }

    protected static function requireView($__path, $__data)
    {
        (static function () use ($__path, $__data) {
            extract($__data, EXTR_SKIP);

            return require $__path;
        })();
    }

    protected function handleViewException(Throwable $e, $obLevel)
    {
        while (ob_get_level() > $obLevel) {
            ob_end_clean();
        }

        throw $e;
    }
}
