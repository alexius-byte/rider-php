<?php

namespace Rider\System\View;

use Closure;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Rider\System\View\Support\Htmlable;

abstract class Component
{
    protected $except = [];

    public $componentName;

    public $attributes;

    protected static $factory;

    protected static $componentsResolver;

    protected static $bladeViewCache = [];

    protected static $propertyCache = [];

    protected static $methodCache = [];

    protected static $constructorParametersCache = [];

    protected static $ignoredParameterNames = [];

    abstract public function render();

    public static function resolve($data)
    {
        if (static::$componentsResolver) {
            return call_user_func(static::$componentsResolver, static::class, $data);
        }

        $arguments = [];

        foreach (static::extractConstructorParameters() as $name => $parameter) {
            if (array_key_exists($name, $data)) {
                $arguments[$name] = $data[$name];
            } elseif ($parameter->isVariadic()) {
                continue;
            } elseif ($parameter->isDefaultValueAvailable()) {
                $arguments[$name] = $parameter->getDefaultValue();
            } elseif ($parameter->allowsNull()) {
                $arguments[$name] = null;
            } else {
                throw new ViewException(sprintf(
                    'Unable to resolve parameter [$%s] of component [%s]: pass it as an attribute.', $name, static::class
                ));
            }
        }

        return new static(...$arguments);
    }

    protected static function extractConstructorParameters()
    {
        if (! isset(static::$constructorParametersCache[static::class])) {
            $constructor = (new ReflectionClass(static::class))->getConstructor();

            $parameters = [];

            foreach ($constructor ? $constructor->getParameters() : [] as $parameter) {
                $parameters[$parameter->getName()] = $parameter;
            }

            static::$constructorParametersCache[static::class] = $parameters;
        }

        return static::$constructorParametersCache[static::class];
    }

    public function resolveView()
    {
        $view = $this->render();

        if ($view instanceof View) {
            return $view;
        }

        if ($view instanceof Htmlable) {
            return $view;
        }

        $resolver = function ($view) {
            if ($view instanceof View) {
                return $view;
            }

            return $this->extractBladeViewFromString($view);
        };

        return $view instanceof Closure ? function (array $data = []) use ($view, $resolver) {
            return $resolver($view($data));
        }
        : $resolver($view);
    }

    protected function extractBladeViewFromString($contents)
    {
        $key = sprintf('%s::%s', static::class, $contents);

        if (isset(static::$bladeViewCache[$key])) {
            return static::$bladeViewCache[$key];
        }

        if (is_string($contents) && $this->factory()->exists($contents)) {
            return static::$bladeViewCache[$key] = $contents;
        }

        throw new ViewException(sprintf(
            'Component [%s] must render an existing view name or a View instance; inline Blade templates are not supported.',
            static::class
        ));
    }

    public function data()
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        return array_merge($this->extractPublicProperties(), $this->extractPublicMethods());
    }

    protected function extractPublicProperties()
    {
        $class = get_class($this);

        if (! isset(static::$propertyCache[$class])) {
            $reflection = new ReflectionClass($this);

            static::$propertyCache[$class] = array_values(array_map(
                fn (ReflectionProperty $property) => $property->getName(),
                array_filter(
                    $reflection->getProperties(ReflectionProperty::IS_PUBLIC),
                    fn (ReflectionProperty $property) => ! $property->isStatic() && ! $this->shouldIgnore($property->getName())
                )
            ));
        }

        $values = [];

        foreach (static::$propertyCache[$class] as $property) {
            $values[$property] = $this->{$property};
        }

        return $values;
    }

    protected function extractPublicMethods()
    {
        $class = get_class($this);

        if (! isset(static::$methodCache[$class])) {
            $reflection = new ReflectionClass($this);

            static::$methodCache[$class] = array_values(array_map(
                fn (ReflectionMethod $method) => $method->getName(),
                array_filter(
                    $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
                    fn (ReflectionMethod $method) => ! $this->shouldIgnore($method->getName())
                )
            ));
        }

        $values = [];

        foreach (static::$methodCache[$class] as $method) {
            $values[$method] = $this->createVariableFromMethod(new ReflectionMethod($this, $method));
        }

        return $values;
    }

    protected function createVariableFromMethod(ReflectionMethod $method)
    {
        return $method->getNumberOfParameters() === 0
                        ? $this->createInvokableVariable($method->getName())
                        : Closure::fromCallable([$this, $method->getName()]);
    }

    protected function createInvokableVariable(string $method)
    {
        return new InvokableComponentVariable(function () use ($method) {
            return $this->{$method}();
        });
    }

    protected function shouldIgnore($name)
    {
        return str_starts_with($name, '__') ||
               in_array($name, $this->ignoredMethods());
    }

    protected function ignoredMethods()
    {
        return array_merge([
            'data',
            'render',
            'resolve',
            'resolveView',
            'shouldRender',
            'view',
            'withName',
            'withAttributes',
            'flushCache',
            'forgetFactory',
            'forgetComponentsResolver',
            'resolveComponentsUsing',
            'setFactory',
            'ignoredParameterNames',
        ], $this->except);
    }

    public function withName($name)
    {
        $this->componentName = $name;

        return $this;
    }

    public function withAttributes(array $attributes)
    {
        $this->attributes = $this->attributes ?: $this->newAttributeBag();

        $this->attributes->setAttributes($attributes);

        return $this;
    }

    protected function newAttributeBag(array $attributes = [])
    {
        return new ComponentAttributeBag($attributes);
    }

    public function shouldRender()
    {
        return true;
    }

    public function view($view, $data = [], $mergeData = [])
    {
        return $this->factory()->make($view, $data, $mergeData);
    }

    protected function factory()
    {
        if (is_null(static::$factory)) {
            throw new ViewException('No view factory is set for components; create a ViewEngine first.');
        }

        return static::$factory;
    }

    // View::render() sets the rendering factory for the duration of each render (and restores the
    // previous one), so several ViewEngine instances in one process never resolve components
    // through each other's finder. Returns the factory that was set before.
    public static function setFactory(?Factory $factory): ?Factory
    {
        $previous = static::$factory;
        static::$factory = $factory;

        return $previous;
    }

    public static function ignoredParameterNames()
    {
        if (! isset(static::$ignoredParameterNames[static::class])) {
            static::$ignoredParameterNames[static::class] = array_keys(static::extractConstructorParameters());
        }

        return static::$ignoredParameterNames[static::class];
    }

    public static function flushCache()
    {
        static::$bladeViewCache = [];
        static::$constructorParametersCache = [];
        static::$methodCache = [];
        static::$propertyCache = [];
    }

    public static function forgetFactory()
    {
        static::$factory = null;
    }

    public static function forgetComponentsResolver()
    {
        static::$componentsResolver = null;
    }

    public static function resolveComponentsUsing($resolver)
    {
        static::$componentsResolver = $resolver;
    }
}
