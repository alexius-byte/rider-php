<?php

namespace Rider\System\View;

class ViewName
{
    public static function normalize($name)
    {
        return str_replace('/', '.', trim($name));
    }
}
