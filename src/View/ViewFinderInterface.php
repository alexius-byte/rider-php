<?php

namespace Rider\System\View;

interface ViewFinderInterface
{
    public function find($view);

    public function flush();
}
