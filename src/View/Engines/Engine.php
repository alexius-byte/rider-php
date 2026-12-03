<?php

namespace Rider\System\View\Engines;

interface Engine
{
    public function get($path, array $data = []);
}
