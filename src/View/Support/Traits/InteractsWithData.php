<?php

namespace Rider\System\View\Support\Traits;

use Rider\System\View\Support\Arr;

trait InteractsWithData
{
    abstract public function all($keys = null);

    abstract protected function data($key = null, $default = null);

    public function exists($key)
    {
        return $this->has($key);
    }

    public function has($key)
    {
        $keys = is_array($key) ? $key : func_get_args();

        $data = $this->all();

        return array_all($keys, fn ($value) => Arr::get($data, $value, $this) !== $this);
    }

    public function hasAny($keys)
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        return array_any($keys, fn ($key) => $this->has($key));
    }

    public function whenHas($key, callable $callback, ?callable $default = null)
    {
        if ($this->has($key)) {
            return $callback(Arr::get($this->all(), $key)) ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    public function filled($key)
    {
        $keys = is_array($key) ? $key : func_get_args();

        return array_all($keys, fn ($value) => ! $this->isEmptyString($value));
    }

    public function isNotFilled($key)
    {
        $keys = is_array($key) ? $key : func_get_args();

        return array_all($keys, fn ($value) => $this->isEmptyString($value));
    }

    public function anyFilled($keys)
    {
        $keys = is_array($keys) ? $keys : func_get_args();

        return array_any($keys, fn ($key) => $this->filled($key));
    }

    public function whenFilled($key, callable $callback, ?callable $default = null)
    {
        if ($this->filled($key)) {
            return $callback(Arr::get($this->all(), $key)) ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    public function missing($key)
    {
        $keys = is_array($key) ? $key : func_get_args();

        return ! $this->has($keys);
    }

    public function whenMissing($key, callable $callback, ?callable $default = null)
    {
        if ($this->missing($key)) {
            return $callback(Arr::get($this->all(), $key)) ?: $this;
        }

        if ($default) {
            return $default();
        }

        return $this;
    }

    protected function isEmptyString($key)
    {
        $value = $this->data($key);

        return ! is_bool($value) && ! is_array($value) && trim((string) $value) === '';
    }

    public function string($key, $default = null)
    {
        return (string) $this->data($key, $default);
    }

    public function boolean($key = null, $default = false)
    {
        return filter_var($this->data($key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    public function integer($key, $default = 0)
    {
        return (int) $this->data($key, $default);
    }

    public function float($key, $default = 0.0)
    {
        return (float) $this->data($key, $default);
    }

    public function array($key = null)
    {
        return (array) (is_array($key) ? $this->only($key)->all() : $this->data($key));
    }
}
