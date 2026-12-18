<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use StreamPreprocess\Pipeline\Pattern\AllOf;
use StreamPreprocess\Pipeline\Pattern\AnyOf;
use StreamPreprocess\Pipeline\Pattern\Ext;
use StreamPreprocess\Pipeline\Pattern\Not;
use StreamPreprocess\Pipeline\Pattern\Suffix;

final readonly class Pattern
{
    public static function ext(string $extension): Ext
    {
        return new Ext($extension);
    }

    public static function suffix(string $suffix): Suffix
    {
        return new Suffix($suffix);
    }

    public static function allOf(PathPatternInterface ...$patterns): AllOf
    {
        return new AllOf(...$patterns);
    }

    public static function anyOf(PathPatternInterface ...$patterns): AnyOf
    {
        return new AnyOf(...$patterns);
    }

    public static function not(PathPatternInterface $pattern): Not
    {
        return new Not($pattern);
    }
}
