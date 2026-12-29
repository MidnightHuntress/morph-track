<?php

namespace OM\MorphTrack\Analysis\Dependencies;

use Composer\Semver\Intervals;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use UnexpectedValueException;

final class Versions
{
    // Only print numeric constraints. URLs, aliases, branch names and local paths stay private.
    public static function display(string $value): string
    {
        return preg_match('/^[vVxX0-9.*~^|,=<>!+ -]+$/D', $value) ? $value : '[non-numeric]';
    }

    public static function constraint(string $old, string $new, bool $composer): string
    {
        $old = self::normalize($old, $composer);
        $new = self::normalize($new, $composer);
        if ($old === null || $new === null) {
            return 'changed';
        }
        try {
            $parser = new VersionParser;
            $before = $parser->parseConstraints($old);
            $after = $parser->parseConstraints($new);
            if (! Intervals::haveIntersections($before, $after)) {
                return 'incompatible';
            }
            if (Intervals::isSubsetOf($before, $after)) {
                return Intervals::isSubsetOf($after, $before) ? 'equivalent' : 'widened';
            }

            return Intervals::isSubsetOf($after, $before) ? 'narrowed' : 'changed';
        } catch (UnexpectedValueException) {
            return 'changed';
        }
    }

    public static function satisfies(string $version, string $constraint, bool $composer): ?bool
    {
        $constraint = self::normalize($constraint, $composer);
        if ($constraint === null || ! preg_match('/^v?\d+(?:\.\d+){1,3}$/D', $version)) {
            return null;
        }
        try {
            return Semver::satisfies($version, $constraint);
        } catch (UnexpectedValueException) {
            return null;
        }
    }

    private static function normalize(string $value, bool $composer): ?string
    {
        if (self::display($value) !== $value) {
            return null;
        }
        if ($composer || $value === '*') {
            return $value;
        }

        // Translate only simple npm ranges with stable numeric boundaries.
        if (! preg_match('/^(\^|~|>=?|<=?|=)?v?(\d+)(?:\.(\d+))?(?:\.(\d+))?$/D', $value, $parts)) {
            return null;
        }
        $operator = $parts[1];
        $major = (int) $parts[2];
        $minor = (int) ($parts[3] ?? 0);
        $lower = "$major.$minor.".($parts[4] ?? '0');
        $upper = isset($parts[3]) ? $major.'.'.($minor + 1).'.0' : ($major + 1).'.0.0';
        $partial = ! isset($parts[4]);
        $wildcard = $operator === '' || $operator === '=' || ($operator === '^' && $major === 0);
        if ($operator === '~' || ($partial && $wildcard)) {
            return ">=$lower <$upper";
        }
        if ($partial && in_array($operator, ['>', '<='], true)) {
            return ($operator === '>' ? '>=' : '<').$upper;
        }

        return $operator.$lower;
    }

    public static function change(string $old, string $new): string
    {
        $pattern = '/^v?(\d+)\.(\d+)\.(\d+)(?:\.\d+)?$/D';
        if (! preg_match($pattern, $old, $a) || ! preg_match($pattern, $new, $b)) {
            return 'version changed';
        }
        $order = version_compare(ltrim($new, 'v'), ltrim($old, 'v'));
        if ($order <= 0) {
            return $order < 0 ? 'downgrade' : 'equivalent';
        }
        if ($a[1] !== $b[1]) {
            return 'major update';
        }
        if ($a[2] !== $b[2]) {
            return $a[1] === '0' ? 'pre-1.0 minor update' : 'minor update';
        }

        return 'patch update';
    }
}
