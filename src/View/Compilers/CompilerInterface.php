<?php

namespace Rider\System\View\Compilers;

interface CompilerInterface
{
    public function getCompiledPath($path);

    public function compile($path);
}
