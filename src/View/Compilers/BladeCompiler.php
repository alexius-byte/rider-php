<?php

namespace Rider\System\View\Compilers;

use ParseError;
use Rider\System\View\Factory;
use Rider\System\View\Support\Arr;
use Rider\System\View\Support\Str;
use Rider\System\View\ViewException;

class BladeCompiler extends Compiler implements CompilerInterface
{
    use Concerns\CompilesClasses,
        Concerns\CompilesComments,
        Concerns\CompilesComponents,
        Concerns\CompilesConditionals,
        Concerns\CompilesEchos,
        Concerns\CompilesFragments,
        Concerns\CompilesHelpers,
        Concerns\CompilesIncludes,
        Concerns\CompilesInlines,
        Concerns\CompilesJson,
        Concerns\CompilesJs,
        Concerns\CompilesLayouts,
        Concerns\CompilesLoops,
        Concerns\CompilesRawPhp,
        Concerns\CompilesStacks,
        Concerns\CompilesStyles,
        Concerns\CompilesUseStatements;

    const DEFAULT_ECHO_FORMAT = '\Rider\System\View\Support\Helpers::e(%s)';

    protected $extensions = [];

    protected $customDirectives = [];

    protected $prepareStringsForCompilationUsing = [];

    protected $precompilers = [];

    protected $path;

    protected $compilers = [
        'Extensions',
        'Statements',
        'Echos',
    ];

    protected $rawTags = ['{!!', '!!}'];

    protected $contentTags = ['{{', '}}'];

    protected $escapedTags = ['{{{', '}}}'];

    protected $echoFormat = self::DEFAULT_ECHO_FORMAT;

    protected $footer = [];

    protected $rawBlocks = [];

    protected $blockIdCounter = 0;

    protected $classComponentAliases = [];

    protected $classComponentNamespaces = [];

    protected $defaultComponentNamespace;

    protected $compilesComponentTags = true;

    protected $viewFactory;

    public function compile($path = null)
    {
        if ($path) {
            $this->setPath($path);
        }

        $contents = file_get_contents($this->getPath());

        if ($contents === false) {
            throw new ViewException("Unable to read view [{$this->getPath()}].");
        }

        // The file being compiled seeds @inline cycle detection; compileString() alone does not.
        $this->inlineStack = [str_replace('\\', '/', $this->getPath())];
        $this->blockIdCounter = 0;

        try {
            $contents = $this->appendFilePath($this->compileString($contents));
        } finally {
            $this->inlineStack = [];
        }

        $this->writeCompiled($this->getCompiledPath($this->getPath()), $contents);
    }

    protected function appendFilePath($contents)
    {
        $tokens = $this->getOpenAndClosingPhpTokens($contents);

        if ($tokens !== [] && array_last($tokens) !== T_CLOSE_TAG) {
            $contents .= ' ?>';
        }

        return $contents."<?php /**PATH {$this->getRelativePath($this->getPath())} ENDPATH**/ ?>";
    }

    protected function getOpenAndClosingPhpTokens($contents)
    {
        $tokens = [];

        foreach (token_get_all($contents) as $token) {
            if ($token[0] === T_OPEN_TAG || $token[0] === T_OPEN_TAG_WITH_ECHO || $token[0] === T_CLOSE_TAG) {
                $tokens[] = $token[0];
            }
        }

        return $tokens;
    }

    public function getPath()
    {
        return $this->path;
    }

    public function setPath($path)
    {
        $this->path = $path;
    }

    public function compileString($value)
    {
        [$this->footer, $result] = [[], ''];

        $this->resetForeachLoops();

        foreach ($this->prepareStringsForCompilationUsing as $callback) {
            $value = $callback($value);
        }

        $value = $this->storeUncompiledBlocks($value);

        // First we will compile the Blade component tags. This is a precompile style
        // step which compiles the component Blade tags into @component directives
        // that may be used by Blade. Then we should call any other precompilers.
        $value = $this->compileComponentTags(
            $this->compileComments($value)
        );

        foreach ($this->precompilers as $precompiler) {
            $value = $precompiler($value);
        }

        // Here we will loop through all of the tokens returned by the Zend lexer and
        // parse each one into the corresponding valid PHP. We will then have this
        // template as the correctly rendered PHP that can be rendered natively.
        foreach (token_get_all($value) as $token) {
            $result .= is_array($token) ? $this->parseToken($token) : $token;
        }

        if (! empty($this->rawBlocks)) {
            $result = $this->restoreRawContent($result);
        }

        $result = $this->resolveForeachLoops($result);

        // If there are any footer lines that need to get added to a template we will
        // add them here at the end of the template. This gets used mainly for the
        // template inheritance via the extends keyword that should be appended.
        if ($this->footer !== []) {
            $result = $this->addFooters($result);
        }

        return str_replace(
            ['##BEGIN-COMPONENT-CLASS##', '##END-COMPONENT-CLASS##'],
            '',
            $result);
    }

    protected function storeUncompiledBlocks($value)
    {
        if (str_contains($value, '@verbatim')) {
            $value = $this->storeVerbatimBlocks($value);
        }

        if (str_contains($value, '@php')) {
            $value = $this->storePhpBlocks($value);
        }

        return $value;
    }

    protected function storeVerbatimBlocks($value)
    {
        return preg_replace_callback('/(?<!@)@verbatim(\s*)(.*?)@endverbatim/s', function ($matches) {
            return $matches[1].$this->storeRawBlock($matches[2]);
        }, $value);
    }

    protected function storePhpBlocks($value)
    {
        return preg_replace_callback('/(?<!@)@php(.*?)@endphp/s', function ($matches) {
            return $this->storeRawBlock("<?php{$matches[1]}?>");
        }, $value);
    }

    protected function storeRawBlock($value)
    {
        return $this->getRawPlaceholder(
            array_push($this->rawBlocks, $value) - 1
        );
    }

    // Default id for @once/@pushOnce/@prependOnce: derived from the file and position rather than
    // random, so every @inline copy of the same partial shares it (like @include does).
    protected function newBlockId()
    {
        $path = $this->getPath();

        return $path
            ? hash('xxh128', str_replace('\\', '/', $path).':'.$this->blockIdCounter++)
            : (string) Str::uuid();
    }

    protected function compileComponentTags($value)
    {
        if (! $this->compilesComponentTags) {
            return $value;
        }

        return (new ComponentTagCompiler(
            $this->classComponentAliases, $this->classComponentNamespaces, $this
        ))->compile($value);
    }

    protected function restoreRawContent($result)
    {
        $result = preg_replace_callback('/'.$this->getRawPlaceholder('(\d+)').'/', function ($matches) {
            return $this->rawBlocks[$matches[1]];
        }, $result);

        $this->rawBlocks = [];

        return $result;
    }

    // Ends in '#' (neither '@' nor a word character) so a following {{ }} is not read as the
    // escaped echo @{{ }} and a following @directive still compiles.
    protected function getRawPlaceholder($replace)
    {
        return '@__raw_block_'.$replace.'__#';
    }

    protected function addFooters($result)
    {
        return ltrim($result, "\n")
                ."\n".implode("\n", array_reverse($this->footer));
    }

    protected function parseToken($token)
    {
        [$id, $content] = $token;

        if ($id == T_INLINE_HTML) {
            foreach ($this->compilers as $type) {
                $content = $this->{"compile{$type}"}($content);
            }
        }

        return $content;
    }

    protected function compileExtensions($value)
    {
        foreach ($this->extensions as $compiler) {
            $value = $compiler($value, $this);
        }

        return $value;
    }

    protected function compileStatements($template)
    {
        preg_match_all('/\B@(@?\w+(?:::\w+)?)([ \t]*)(\( ( [\S\s]*? ) \))?/x', $template, $matches);

        $offset = 0;

        for ($i = 0; isset($matches[0][$i]); $i++) {
            $match = [
                $matches[0][$i],
                $matches[1][$i],
                $matches[2][$i],
                $matches[3][$i] ?: null,
                $matches[4][$i] ?: null,
            ];

            // Here we check to see if we have properly found the closing parenthesis by
            // regex pattern or not, and will recursively continue on to the next ")"
            // then check again until the tokenizer confirms we find the right one.
            while (isset($match[4]) &&
                   Str::endsWith($match[0], ')') &&
                   ! $this->hasEvenNumberOfParentheses($match[0])) {
                if (($after = Str::after($template, $match[0])) === $template) {
                    break;
                }

                $rest = Str::before($after, ')');

                if (isset($matches[0][$i + 1]) && Str::contains($rest.')', $matches[0][$i + 1])) {
                    unset($matches[0][$i + 1]);
                    $i++;
                }

                $match[0] = $match[0].$rest.')';
                $match[3] = $match[3].$rest.')';
                $match[4] = $match[4].$rest;
            }

            [$template, $offset] = $this->replaceFirstStatement(
                $match[0],
                $this->compileStatement($match),
                $template,
                $offset
            );
        }

        return $template;
    }

    protected function replaceFirstStatement($search, $replace, $subject, $offset)
    {
        $search = (string) $search;

        if ($search === '') {
            return $subject;
        }

        $position = strpos($subject, $search, $offset);

        if ($position !== false) {
            return [
                substr_replace($subject, $replace, $position, strlen($search)),
                $position + strlen($replace),
            ];
        }

        return [$subject, 0];
    }

    protected function hasEvenNumberOfParentheses(string $expression)
    {
        try {
            $tokens = token_get_all('<?php '.$expression);
        } catch (ParseError) {
            return false;
        }

        if (Arr::last($tokens) !== ')') {
            return false;
        }

        $opening = 0;
        $closing = 0;

        foreach ($tokens as $token) {
            if ($token === ')') {
                $closing++;
            } elseif ($token === '(') {
                $opening++;
            }
        }

        return $opening === $closing;
    }

    protected function compileStatement($match)
    {
        if (str_contains($match[1], '@')) {
            $match[0] = isset($match[3]) ? $match[1].$match[3] : $match[1];
        } elseif (isset($this->customDirectives[$match[1]])) {
            $match[0] = $this->callCustomDirective($match[1], Arr::get($match, 3));
        } elseif (method_exists($this, $method = 'compile'.ucfirst($match[1]))) {
            $match[0] = $this->$method(Arr::get($match, 3));
        } else {
            return $match[0];
        }

        return isset($match[3]) ? $match[0] : $match[0].$match[2];
    }

    protected function callCustomDirective($name, $value)
    {
        $value ??= '';

        if (str_starts_with($value, '(') && str_ends_with($value, ')')) {
            $value = Str::substr($value, 1, -1);
        }

        return call_user_func($this->customDirectives[$name], trim($value));
    }

    public function stripParentheses($expression)
    {
        if (Str::startsWith($expression, '(')) {
            $expression = substr($expression, 1, -1);
        }

        return $expression;
    }

    public function extend(callable $compiler)
    {
        $this->extensions[] = $compiler;
    }

    public function getExtensions()
    {
        return $this->extensions;
    }

    public function if($name, callable $callback)
    {
        $this->getViewFactory()->condition($name, $callback);

        $this->directive($name, function ($expression) use ($name) {
            return $expression !== ''
                    ? "<?php if (\$__env->check('{$name}', {$expression})): ?>"
                    : "<?php if (\$__env->check('{$name}')): ?>";
        });

        $this->directive('unless'.$name, function ($expression) use ($name) {
            return $expression !== ''
                ? "<?php if (! \$__env->check('{$name}', {$expression})): ?>"
                : "<?php if (! \$__env->check('{$name}')): ?>";
        });

        $this->directive('else'.$name, function ($expression) use ($name) {
            return $expression !== ''
                ? "<?php elseif (\$__env->check('{$name}', {$expression})): ?>"
                : "<?php elseif (\$__env->check('{$name}')): ?>";
        });

        $this->directive('end'.$name, function () {
            return '<?php endif; ?>';
        });
    }

    public function component($class, $alias = null, $prefix = '')
    {
        if (! is_null($alias) && str_contains($alias, '\\')) {
            [$class, $alias] = [$alias, $class];
        }

        $class = ltrim($class, '\\');

        if (is_null($alias)) {
            $alias = str_contains($class, '\\View\\Components\\')
                ? implode(':', array_map(
                    fn ($segment) => Str::kebab($segment),
                    explode('\\', Str::after($class, '\\View\\Components\\'))
                ))
                : Str::kebab(Str::afterLast($class, '\\'));
        }

        if (! empty($prefix)) {
            $alias = $prefix.'-'.$alias;
        }

        $this->classComponentAliases[$alias] = $class;
    }

    public function components(array $components, $prefix = '')
    {
        foreach ($components as $key => $value) {
            if (is_numeric($key)) {
                $this->component($value, null, $prefix);
            } else {
                $this->component($key, $value, $prefix);
            }
        }
    }

    public function getClassComponentAliases()
    {
        return $this->classComponentAliases;
    }

    public function componentNamespace($namespace, $prefix)
    {
        $this->classComponentNamespaces[$prefix] = $namespace;
    }

    public function getClassComponentNamespaces()
    {
        return $this->classComponentNamespaces;
    }

    public function defaultComponentNamespace(string $namespace)
    {
        $this->defaultComponentNamespace = trim($namespace, '\\');
    }

    public function getDefaultComponentNamespace()
    {
        return $this->defaultComponentNamespace;
    }

    public function aliasComponent($path, $alias = null)
    {
        $alias = $alias ?: Arr::last(explode('.', $path));

        $this->directive($alias, function ($expression) use ($path) {
            return $expression
                        ? "<?php \$__env->startComponent('{$path}', {$expression}); ?>"
                        : "<?php \$__env->startComponent('{$path}'); ?>";
        });

        $this->directive('end'.$alias, function ($expression) {
            return '<?php echo $__env->renderComponent(); ?>';
        });
    }

    public function include($path, $alias = null)
    {
        $this->aliasInclude($path, $alias);
    }

    public function aliasInclude($path, $alias = null)
    {
        $alias = $alias ?: Arr::last(explode('.', $path));

        $this->directive($alias, function ($expression) use ($path) {
            $expression = $this->stripParentheses($expression) ?: '[]';

            return "<?php echo \$__env->make('{$path}', {$expression}, array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>";
        });
    }

    public function bindDirective($name, callable $handler)
    {
        $this->directive($name, $handler, bind: true);
    }

    public function directive($name, callable $handler, bool $bind = false)
    {
        static::assertValidDirectiveName($name);

        $this->customDirectives[$name] = $bind ? $handler->bindTo($this, BladeCompiler::class) : $handler;
    }

    public function getCustomDirectives()
    {
        return $this->customDirectives;
    }

    public function prepareStringsForCompilationUsing(callable $callback)
    {
        $this->prepareStringsForCompilationUsing[] = $callback;

        return $this;
    }

    public function precompiler(callable $precompiler)
    {
        $this->precompilers[] = $precompiler;
    }

    public function usingEchoFormat($format, callable $callback)
    {
        $originalEchoFormat = $this->echoFormat;

        $this->setEchoFormat($format);

        try {
            $output = call_user_func($callback);
        } finally {
            $this->setEchoFormat($originalEchoFormat);
        }

        return $output;
    }

    public function setEchoFormat($format)
    {
        $this->echoFormat = $format;
    }

    public function withDoubleEncoding()
    {
        $this->setEchoFormat('\Rider\System\View\Support\Helpers::e(%s, true)');
    }

    public function withoutDoubleEncoding()
    {
        $this->setEchoFormat('\Rider\System\View\Support\Helpers::e(%s, false)');
    }

    public function withoutComponentTags()
    {
        $this->compilesComponentTags = false;
    }

    public function setViewFactory(Factory $factory)
    {
        $this->viewFactory = $factory;
    }

    public function getViewFactory()
    {
        if (is_null($this->viewFactory)) {
            throw new ViewException('The Blade compiler has no view factory.');
        }

        return $this->viewFactory;
    }
}
