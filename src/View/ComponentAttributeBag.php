<?php

namespace Rider\System\View;

use ArrayAccess;
use ArrayIterator;
use BackedEnum;
use IteratorAggregate;
use JsonSerializable;
use Rider\System\View\Support\Arr;
use Rider\System\View\Support\Helpers;
use Rider\System\View\Support\Htmlable;
use Rider\System\View\Support\HtmlString;
use Rider\System\View\Support\Str;
use Rider\System\View\Support\Traits\Conditionable;
use Rider\System\View\Support\Traits\InteractsWithData;
use Rider\System\View\Support\Traits\Macroable;
use Stringable;
use Traversable;

class ComponentAttributeBag implements ArrayAccess, IteratorAggregate, JsonSerializable, Htmlable, Stringable
{
    use Conditionable, InteractsWithData, Macroable;

    protected $attributes = [];

    public function __construct(array $attributes = [])
    {
        $this->setAttributes($attributes);
    }

    public function all($keys = null)
    {
        if (is_null($keys)) {
            return $this->attributes;
        }

        return $this->only($keys)->toArray();
    }

    public function first($default = null)
    {
        return $this->getIterator()->current() ?? Helpers::value($default);
    }

    public function get($key, $default = null)
    {
        return $this->attributes[$key] ?? Helpers::value($default);
    }

    protected function data($key = null, $default = null)
    {
        if (is_null($key)) {
            return $this->attributes;
        }

        return $this->get($key, $default);
    }

    public function only($keys)
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } else {
            $values = Arr::only($this->attributes, Arr::wrap($keys));
        }

        return new static($values);
    }

    public function except($keys)
    {
        if (is_null($keys)) {
            $values = $this->attributes;
        } else {
            $values = Arr::except($this->attributes, Arr::wrap($keys));
        }

        return new static($values);
    }

    public function filter($callback)
    {
        return new static(array_filter($this->attributes, $callback, ARRAY_FILTER_USE_BOTH));
    }

    public function whereStartsWith($needles)
    {
        return $this->filter(function ($value, $key) use ($needles) {
            return Str::startsWith($key, $needles);
        });
    }

    public function whereDoesntStartWith($needles)
    {
        return $this->filter(function ($value, $key) use ($needles) {
            return ! Str::startsWith($key, $needles);
        });
    }

    public function thatStartWith($needles)
    {
        return $this->whereStartsWith($needles);
    }

    public function onlyProps($keys)
    {
        return $this->only(static::extractPropNames($keys));
    }

    public function exceptProps($keys)
    {
        return $this->except(static::extractPropNames($keys));
    }

    public function class($classList)
    {
        $classList = Arr::wrap($classList);

        return $this->merge(['class' => Arr::toCssClasses($classList)]);
    }

    public function style($styleList)
    {
        $styleList = Arr::wrap($styleList);

        return $this->merge(['style' => Arr::toCssStyles($styleList)]);
    }

    public function merge(array $attributeDefaults = [], $escape = true)
    {
        $attributeDefaults = array_map(function ($value) use ($escape) {
            return ! $value instanceof AppendableAttributeValue && $this->shouldEscapeAttributeValue($escape, $value)
                        ? Helpers::e($value)
                        : $value;
        }, $attributeDefaults);

        $appendableAttributes = [];
        $nonAppendableAttributes = [];

        foreach ($this->attributes as $key => $value) {
            $isAppendable = $key === 'class' || $key === 'style' || (
                isset($attributeDefaults[$key]) &&
                $attributeDefaults[$key] instanceof AppendableAttributeValue
            );

            if ($isAppendable) {
                $appendableAttributes[$key] = $value;
            } else {
                $nonAppendableAttributes[$key] = $value;
            }
        }

        $attributes = [];

        foreach ($appendableAttributes as $key => $value) {
            $defaultsValue = isset($attributeDefaults[$key]) && $attributeDefaults[$key] instanceof AppendableAttributeValue
                        ? $this->resolveAppendableAttributeDefault($attributeDefaults, $key, $escape)
                        : ($attributeDefaults[$key] ?? '');

            if ($key === 'style') {
                $value = Str::finish($value, ';');

                if (is_string($defaultsValue) && $defaultsValue !== '') {
                    $defaultsValue = Str::finish($defaultsValue, ';');
                }
            }

            $attributes[$key] = implode(' ', array_unique(array_filter([$defaultsValue, $value])));
        }

        $attributes = array_merge($attributes, $nonAppendableAttributes);

        // prepends() defaults for attributes the caller did not pass are still unresolved objects.
        foreach ($attributeDefaults as $key => $value) {
            if ($value instanceof AppendableAttributeValue) {
                $attributeDefaults[$key] = $this->resolveAppendableAttributeDefault($attributeDefaults, $key, $escape);
            }
        }

        return new static(array_merge($attributeDefaults, $attributes));
    }

    protected function shouldEscapeAttributeValue($escape, $value)
    {
        if (! $escape || is_null($value) || is_bool($value) || $value instanceof Htmlable) {
            return false;
        }

        return ! is_object($value) || $value instanceof Stringable || $value instanceof BackedEnum;
    }

    // Called by compiled component tags for bound attributes (:attr="$value"); lives here, not in
    // the compiler, so production renders never load BladeCompiler.
    public static function sanitizeComponentAttribute($value)
    {
        return is_string($value) ||
               (is_object($value) && ! $value instanceof self && method_exists($value, '__toString'))
                        ? Helpers::e($value)
                        : $value;
    }

    public function prepends($value)
    {
        return new AppendableAttributeValue($value);
    }

    protected function resolveAppendableAttributeDefault($attributeDefaults, $key, $escape)
    {
        if ($this->shouldEscapeAttributeValue($escape, $value = $attributeDefaults[$key]->value)) {
            $value = Helpers::e($value);
        }

        return $value;
    }

    public function isEmpty()
    {
        return trim((string) $this) === '';
    }

    public function isNotEmpty()
    {
        return ! $this->isEmpty();
    }

    public function getAttributes()
    {
        return $this->attributes;
    }

    public function setAttributes(array $attributes)
    {
        if (isset($attributes['attributes']) &&
            $attributes['attributes'] instanceof self) {
            $parentBag = $attributes['attributes'];

            unset($attributes['attributes']);

            $attributes = $parentBag->merge($attributes, escape: false)->getAttributes();
        }

        $this->attributes = $attributes;
    }

    public static function extractPropNames(array $keys)
    {
        $props = [];

        foreach ($keys as $key => $default) {
            $key = is_numeric($key) ? $default : $key;

            $props[] = $key;
            $props[] = Str::kebab($key);
        }

        return $props;
    }

    public function toHtml()
    {
        return (string) $this;
    }

    public function __invoke(array $attributeDefaults = [])
    {
        return new HtmlString((string) $this->merge($attributeDefaults));
    }

    public function offsetExists($offset): bool
    {
        return isset($this->attributes[$offset]);
    }

    public function offsetGet($offset): mixed
    {
        return $this->get($offset);
    }

    public function offsetSet($offset, $value): void
    {
        $this->attributes[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->attributes[$offset]);
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->attributes);
    }

    public function jsonSerialize(): mixed
    {
        return $this->attributes;
    }

    public function toArray()
    {
        return $this->all();
    }

    public function __toString()
    {
        $string = '';

        foreach ($this->attributes as $key => $value) {
            if ($value === false || is_null($value)) {
                continue;
            }

            if ($value === true) {
                $value = $key === 'x-data' || str_starts_with($key, 'wire:') ? '' : $key;
            }

            $string .= ' '.$key.'="'.str_replace('"', '\\"', trim($value)).'"';
        }

        return trim($string);
    }
}
