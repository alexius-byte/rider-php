<?php

namespace Rider\System\View\Support;

use BackedEnum;
use Closure;

class Helpers
{
    public static function e($value, $doubleEncode = true): string
    {
        if ($value instanceof DeferringDisplayableValue) {
            $value = $value->resolveDisplayableValue();
        }

        if ($value instanceof Htmlable) {
            return $value->toHtml() ?? '';
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
    }

    public static function value($value, ...$args)
    {
        return $value instanceof Closure ? $value(...$args) : $value;
    }

    public static function methodField($method): HtmlString
    {
        return new HtmlString('<input type="hidden" name="_method" value="'.static::e($method).'">');
    }

    public static function csrfField(string $token): HtmlString
    {
        return new HtmlString('<input type="hidden" name="csrf_token" value="'.static::e($token).'" autocomplete="off">');
    }
}
