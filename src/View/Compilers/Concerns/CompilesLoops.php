<?php

namespace Rider\System\View\Compilers\Concerns;

use Rider\System\View\ViewException;

trait CompilesLoops
{
    // Name of the variable exposed by @foreach/@forelse (Laravel calls it $loop). Kept unusual so
    // that application data can use $loop freely without being overwritten by the engine.
    public const LOOP_VARIABLE = 'foreachState';

    protected $forElseCounter = 0;

    protected $foreachLoops = [];

    protected $foreachStack = [];

    protected function compileForelse($expression)
    {
        $empty = '$__empty_'.++$this->forElseCounter;

        preg_match('/\( *(.+) +as +(.+)\)$/is', $expression ?? '', $matches);

        if ($matches === []) {
            throw new ViewException('Malformed @forelse statement.');
        }

        $iteratee = trim($matches[1]);

        $iteration = trim($matches[2]);

        $initLoop = "\$__currentLoopData = {$iteratee}; \$__env->addLoop(\$__currentLoopData);";

        $iterateLoop = '$__env->incrementLoopIndices(); $'.self::LOOP_VARIABLE.' = $__env->getLastLoop();';

        return "<?php {$empty} = true; {$initLoop} foreach(\$__currentLoopData as {$iteration}): {$iterateLoop} {$empty} = false; ?>";
    }

    protected function compileEmpty($expression)
    {
        if ($expression) {
            return "<?php if(empty{$expression}): ?>";
        }

        $empty = '$__empty_'.$this->forElseCounter--;

        return "<?php endforeach; \$__env->popLoop(); \$".self::LOOP_VARIABLE." = \$__env->getLastLoop(); if ({$empty}): ?>";
    }

    protected function compileEndforelse()
    {
        return '<?php endif; ?>';
    }

    protected function compileEndEmpty()
    {
        return '<?php endif; ?>';
    }

    protected function compileFor($expression)
    {
        return "<?php for{$expression}: ?>";
    }

    protected function compileForeach($expression)
    {
        preg_match('/\( *(.+) +as +(.*)\)$/is', $expression ?? '', $matches);

        if ($matches === []) {
            throw new ViewException('Malformed @foreach statement.');
        }

        $iteratee = trim($matches[1]);

        $iteration = trim($matches[2]);

        $id = count($this->foreachLoops);

        $this->foreachLoops[$id] = [$iteratee, $iteration];
        $this->foreachStack[] = $id;

        return $this->foreachPlaceholder('open', $id);
    }

    protected function resetForeachLoops()
    {
        $this->foreachLoops = [];
        $this->foreachStack = [];
    }

    protected function foreachPlaceholder($side, $id)
    {
        return "##FOREACH-{$side}-{$id}##";
    }

    // Keep the loop bookkeeping only for loops whose compiled body can observe it: a direct
    // LOOP_VARIABLE reference, dynamic variable access, anything that forwards the local scope
    // (get_defined_vars() is how @include, @extends and include aliases pass variables), or a
    // view rendered from the body (@each, components) that reads the shared loop stack.
    // By-reference loops are tracked too, so they iterate a copy like Laravel does.
    // Loops are resolved innermost first, so an outer loop sees the compiled header and body of
    // its inner loops: loops containing a tracked loop are themselves tracked and
    // ->parent/->depth stay exact.
    protected function resolveForeachLoops($result)
    {
        foreach (array_reverse($this->foreachLoops, true) as $id => [$iteratee, $iteration]) {
            $open = $this->foreachPlaceholder('open', $id);
            $close = $this->foreachPlaceholder('close', $id);

            $start = strpos($result, $open);
            $end = strpos($result, $close);

            $tracked = $start === false || $end === false
                || preg_match('/(^|=>)\s*&/', $iteration) === 1
                || preg_match(
                    '/\$'.self::LOOP_VARIABLE.'\b|\$\$|\$\{|get_defined_vars\s*\(|compact\s*\(|extract\s*\(|renderEach\s*\(|startComponent\s*\(/',
                    substr($result, $start + strlen($open), $end - $start - strlen($open))
                ) === 1;

            $result = str_replace(
                [$open, $close],
                $tracked
                    ? [
                        "<?php \$__currentLoopData = {$iteratee}; \$__env->addLoop(\$__currentLoopData); foreach(\$__currentLoopData as {$iteration}): \$__env->incrementLoopIndices(); \$".self::LOOP_VARIABLE." = \$__env->getLastLoop(); ?>",
                        $this->compileTrackedEndforeach(),
                    ]
                    : ["<?php foreach({$iteratee} as {$iteration}): ?>", '<?php endforeach; ?>'],
                $result
            );
        }

        $this->resetForeachLoops();

        return $result;
    }

    protected function compileBreak($expression)
    {
        if ($expression) {
            preg_match('/\(\s*(-?\d+)\s*\)$/', $expression, $matches);

            return $matches ? '<?php break '.max(1, $matches[1]).'; ?>' : "<?php if{$expression} break; ?>";
        }

        return '<?php break; ?>';
    }

    protected function compileContinue($expression)
    {
        if ($expression) {
            preg_match('/\(\s*(-?\d+)\s*\)$/', $expression, $matches);

            return $matches ? '<?php continue '.max(1, $matches[1]).'; ?>' : "<?php if{$expression} continue; ?>";
        }

        return '<?php continue; ?>';
    }

    protected function compileEndfor()
    {
        return '<?php endfor; ?>';
    }

    protected function compileEndforeach()
    {
        if ($this->foreachStack === []) {
            return $this->compileTrackedEndforeach();
        }

        return $this->foreachPlaceholder('close', array_pop($this->foreachStack));
    }

    protected function compileTrackedEndforeach()
    {
        return '<?php endforeach; $__env->popLoop(); $'.self::LOOP_VARIABLE.' = $__env->getLastLoop(); ?>';
    }

    protected function compileWhile($expression)
    {
        return "<?php while{$expression}: ?>";
    }

    protected function compileEndwhile()
    {
        return '<?php endwhile; ?>';
    }
}
