<?php

namespace Rider\System\View;

use Closure;
use InvalidArgumentException;
use Rider\System\View\Engines\EngineResolver;
use Rider\System\View\Support\Arr;
use Rider\System\View\Support\Traits\Macroable;
use Rider\System\View\Support\Traits\ReflectsClosures;

class Factory
{
    use Macroable,
        Concerns\ManagesComponents,
        Concerns\ManagesFragments,
        Concerns\ManagesLayouts,
        Concerns\ManagesLoops,
        Concerns\ManagesStacks,
        ReflectsClosures;

    public const DEV_ENVIRONMENT = 'dev';

    protected $engines;

    protected $engine;

    protected $finder;

    protected $environment;

    protected $conditions = [];

    protected $echoHandlers = [];

    protected $shared = [];

    protected $renderCount = 0;

    protected $renderedOnce = [];

    protected $normalizedNameCache = [];

    public function __construct(EngineResolver $engines, string $engine, ViewFinderInterface $finder, string $environment)
    {
        $this->engines = $engines;
        $this->engine = $engine;
        $this->finder = $finder;
        $this->environment = $environment;

        $this->share('__env', $this);
    }

    public function make($view, $data = [], $mergeData = [])
    {
        $path = $this->finder->find(
            $view = $this->normalizeName($view)
        );

        return $this->viewInstance($view, $path, array_merge($mergeData, $data));
    }

    public function first(array $views, $data = [], $mergeData = [])
    {
        $view = Arr::first($views, function ($view) {
            return $this->exists($view);
        });

        if (! $view) {
            throw new InvalidArgumentException('None of the views in the given array exist.');
        }

        return $this->make($view, $data, $mergeData);
    }

    public function renderWhen($condition, $view, $data = [], $mergeData = [])
    {
        if (! $condition) {
            return '';
        }

        return $this->make($view, $data, $mergeData)->render();
    }

    public function renderUnless($condition, $view, $data = [], $mergeData = [])
    {
        return $this->renderWhen(! $condition, $view, $data, $mergeData);
    }

    public function renderEach($view, $data, $iterator, $empty = 'raw|')
    {
        $result = '';

        // If is actually data in the array, we will loop through the data and append
        // an instance of the partial view to the final result HTML passing in the
        // iterated value of this data array, allowing the views to access them.
        if (count($data) > 0) {
            foreach ($data as $key => $value) {
                $result .= $this->make(
                    $view, ['key' => $key, $iterator => $value]
                )->render();
            }
        }

        // If there is no data in the array, we will render the contents of the empty
        // view. Alternatively, the "empty view" could be a raw string that begins
        // with "raw|" for convenience and to let this know that it is a string.
        else {
            $result = str_starts_with($empty, 'raw|')
                        ? substr($empty, 4)
                        : $this->make($empty)->render();
        }

        return $result;
    }

    protected function normalizeName($name)
    {
        return $this->normalizedNameCache[$name] ??= ViewName::normalize($name);
    }

    protected function viewInstance($view, $path, $data)
    {
        return new View($this, $this->engines->resolve($this->engine), $view, $path, $data);
    }

    public function exists($view)
    {
        try {
            $this->finder->find($this->normalizeName($view));
        } catch (ViewException) {
            return false;
        }

        return true;
    }

    public function share($key, $value = null)
    {
        $keys = is_array($key) ? $key : [$key => $value];

        foreach ($keys as $key => $value) {
            $this->shared[$key] = $value;
        }

        return $value;
    }

    public function incrementRender()
    {
        $this->renderCount++;
    }

    public function decrementRender()
    {
        $this->renderCount--;
    }

    public function doneRendering()
    {
        return $this->renderCount === 0;
    }

    public function hasRenderedOnce(string $id)
    {
        return isset($this->renderedOnce[$id]);
    }

    public function markAsRenderedOnce(string $id)
    {
        $this->renderedOnce[$id] = true;
    }

    public function environment(...$environments)
    {
        if (count($environments) === 1 && is_array($environments[0])) {
            $environments = $environments[0];
        }

        return in_array($this->environment, $environments, true);
    }

    public function isDev()
    {
        return $this->environment === static::DEV_ENVIRONMENT;
    }

    public function condition(string $name, callable $callback)
    {
        $this->conditions[$name] = $callback;
    }

    public function check($name, ...$parameters)
    {
        if (! isset($this->conditions[$name])) {
            throw new ViewException("Blade condition [{$name}] is not registered.");
        }

        return call_user_func($this->conditions[$name], ...$parameters);
    }

    public function stringable($class, $handler = null)
    {
        if ($class instanceof Closure) {
            [$class, $handler] = [$this->firstClosureParameterType($class), $class];
        }

        $this->echoHandlers[$class] = $handler;
    }

    public function hasEchoHandlers()
    {
        return $this->echoHandlers !== [];
    }

    public function applyEchoHandler($value)
    {
        if (is_object($value) && isset($this->echoHandlers[get_class($value)])) {
            return call_user_func($this->echoHandlers[get_class($value)], $value);
        }

        if (is_iterable($value) && isset($this->echoHandlers['iterable'])) {
            return call_user_func($this->echoHandlers['iterable'], $value);
        }

        return $value;
    }

    public function flushState()
    {
        $this->renderCount = 0;
        $this->renderedOnce = [];
        $this->loopsStack = [];

        $this->flushSections();
        $this->flushStacks();
        $this->flushComponents();
        $this->flushFragments();
    }

    public function flushStateIfDoneRendering()
    {
        if ($this->doneRendering()) {
            $this->flushState();
        }
    }

    public function getEngineResolver()
    {
        return $this->engines;
    }

    public function getFinder()
    {
        return $this->finder;
    }

    public function getEnvironment()
    {
        return $this->environment;
    }

    public function flushFinderCache()
    {
        $this->getFinder()->flush();
    }

    public function shared($key, $default = null)
    {
        return Arr::get($this->shared, $key, $default);
    }

    public function getShared()
    {
        return $this->shared;
    }
}
