<?php

namespace Rider\System\View\Compilers\Concerns;

use Rider\System\View\ViewException;

trait CompilesUseStatements
{
    protected function compileUse($expression)
    {
        // An inlined file is pasted into its host (possibly inside @if/@foreach or more than once),
        // where a PHP `use` statement would be a duplicate or a parse error.
        if ($this->inlined) {
            throw new ViewException("@use is not supported in a view loaded through @inline ([{$this->getPath()}]); use fully qualified names there.");
        }

        $expression = trim(preg_replace('/[()]/', '', $expression), " '\"");

        if (str_contains($expression, '{')) {
            $pathWithOptionalModifier = $expression;
            $aliasWithLeadingSpace = '';
        } else {
            $segments = explode(',', $expression);
            $pathWithOptionalModifier = trim($segments[0], " '\"");

            $aliasWithLeadingSpace = isset($segments[1])
                ? ' as '.trim($segments[1], " '\"")
                : '';
        }

        if (str_starts_with($pathWithOptionalModifier, 'function ')) {
            $modifierWithTrailingSpace = 'function ';
            $path = explode(' ', $pathWithOptionalModifier, 2)[1] ?? $pathWithOptionalModifier;
        } elseif (str_starts_with($pathWithOptionalModifier, 'const ')) {
            $modifierWithTrailingSpace = 'const ';
            $path = explode(' ', $pathWithOptionalModifier, 2)[1] ?? $pathWithOptionalModifier;
        } else {
            $modifierWithTrailingSpace = '';
            $path = $pathWithOptionalModifier;
        }

        $path = ltrim($path, '\\');

        return "<?php use {$modifierWithTrailingSpace}\\{$path}{$aliasWithLeadingSpace}; ?>";
    }
}
