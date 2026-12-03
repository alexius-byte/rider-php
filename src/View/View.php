<?php

namespace Rider\System\View;

use ArrayAccess;
use BadMethodCallException;
use Rider\System\View\Engines\Engine;
use Rider\System\View\Support\Helpers;
use Rider\System\View\Support\Htmlable;
use Rider\System\View\Support\Str;
use Rider\System\View\Support\Traits\Macroable;
use Stringable;
use Throwable;

class View implements ArrayAccess, Htmlable, Stringable
{
    use Macroable {
        __call as macroCall;
    }

    protected $factory;

    protected $engine;

    protected $view;

    protected $data;

    protected $path;

    public function __construct(Factory $factory, Engine $engine, $view, $path, $data = [])
    {
        $this->view = $view;
        $this->path = $path;
        $this->engine = $engine;
        $this->factory = $factory;

        $this->data = (array) $data;
    }

    public function fragment($fragment)
    {
        return $this->render(function () use ($fragment) {
            return $this->factory->getFragment($fragment);
        });
    }

    public function fragments(?array $fragments = null)
    {
        return is_null($fragments)
            ? $this->allFragments()
            : implode('', array_map(fn ($f) => $this->fragment($f), $fragments));
    }

    public function fragmentIf($boolean, $fragment)
    {
        if (Helpers::value($boolean)) {
            return $this->fragment($fragment);
        }

        return $this->render();
    }

    public function fragmentsIf($boolean, ?array $fragments = null)
    {
        if (Helpers::value($boolean)) {
            return $this->fragments($fragments);
        }

        return $this->render();
    }

    protected function allFragments()
    {
        return implode('', $this->render(fn () => $this->factory->getFragments()));
    }

    public function render(?callable $callback = null)
    {
        $previousFactory = Component::setFactory($this->factory);

        try {
            $contents = $this->renderContents();

            $response = isset($callback) ? $callback($this, $contents) : null;

            // Once we have the contents of the view, we will flush the sections if we are
            // done rendering all views so that there is nothing left hanging over when
            // another view gets rendered in the future by the application developer.
            $this->factory->flushStateIfDoneRendering();

            return ! is_null($response) ? $response : $contents;
        } catch (Throwable $e) {
            $this->factory->flushState();

            throw $e;
        } finally {
            Component::setFactory($previousFactory);
        }
    }

    protected function renderContents()
    {
        // We will keep track of the number of views being rendered so we can flush
        // the section after the complete rendering operation is done. This will
        // clear out the sections for any separate views that may be rendered.
        $this->factory->incrementRender();

        $contents = $this->getContents();

        // Once we've finished rendering the view, we'll decrement the render count
        // so that each section gets flushed out next time a view is created and
        // no old sections are staying around in the memory of an environment.
        $this->factory->decrementRender();

        return $contents;
    }

    protected function getContents()
    {
        return $this->engine->get($this->path, $this->gatherData());
    }

    public function gatherData()
    {
        $data = array_merge($this->factory->getShared(), $this->data);

        foreach ($data as $key => $value) {
            if ($value instanceof self) {
                $data[$key] = $value->render();
            }
        }

        return $data;
    }

    public function renderSections()
    {
        return $this->render(function () {
            return $this->factory->getSections();
        });
    }

    public function with($key, $value = null)
    {
        if (is_array($key)) {
            $this->data = array_merge($this->data, $key);
        } else {
            $this->data[$key] = $value;
        }

        return $this;
    }

    public function nest($key, $view, array $data = [])
    {
        return $this->with($key, $this->factory->make($view, $data));
    }

    public function name()
    {
        return $this->getName();
    }

    public function getName()
    {
        return $this->view;
    }

    public function getData()
    {
        return $this->data;
    }

    public function getPath()
    {
        return $this->path;
    }

    public function setPath($path)
    {
        $this->path = $path;
    }

    public function getFactory()
    {
        return $this->factory;
    }

    public function getEngine()
    {
        return $this->engine;
    }

    public function offsetExists($offset): bool
    {
        return array_key_exists($offset, $this->data);
    }

    public function offsetGet($offset): mixed
    {
        return $this->data[$offset];
    }

    public function offsetSet($offset, $value): void
    {
        $this->with($offset, $value);
    }

    public function offsetUnset($offset): void
    {
        unset($this->data[$offset]);
    }

    public function &__get($key)
    {
        return $this->data[$key];
    }

    public function __set($key, $value)
    {
        $this->with($key, $value);
    }

    public function __isset($key)
    {
        return isset($this->data[$key]);
    }

    public function __unset($key)
    {
        unset($this->data[$key]);
    }

    public function __call($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (! str_starts_with($method, 'with')) {
            throw new BadMethodCallException(sprintf(
                'Method %s::%s does not exist.', static::class, $method
            ));
        }

        return $this->with(Str::camel(substr($method, 4)), $parameters[0]);
    }

    public function toHtml()
    {
        return $this->render();
    }

    public function __toString()
    {
        return $this->render();
    }
}
