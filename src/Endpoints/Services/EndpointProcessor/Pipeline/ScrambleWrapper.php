<?php

namespace OM\MorphTrack\Endpoints\Services\EndpointProcessor\Pipeline;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;

class ScrambleWrapper
{
    public static function get(): ?array
    {
        if (! class_exists(Generator::class)) {
            return null;
        }

        $class = app(Generator::class);

        return self::make($class);
    }

    public static function make($scrambleGenerator): ?array
    {
        if (! class_exists(Scramble::class)) {
            return null;
        }

        $config = Scramble::getGeneratorConfig('default');

        return $scrambleGenerator($config);
    }
}
