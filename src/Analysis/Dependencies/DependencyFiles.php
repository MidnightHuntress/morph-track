<?php

namespace OM\MorphTrack\Analysis\Dependencies;

use InvalidArgumentException;
use stdClass;

final class DependencyFiles
{
    public const MANIFESTS = ['composer.json' => 'composer.lock', 'package.json' => 'package-lock.json'];

    private const COMPOSER = ['require' => 'runtime', 'require-dev' => 'dev'];

    private const NPM = [
        'dependencies' => 'runtime', 'devDependencies' => 'dev',
        'optionalDependencies' => 'optional', 'peerDependencies' => 'peer', 'engines' => 'engine',
    ];

    public function parse(string $path, string $source): array
    {
        $doc = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
        if (! $doc instanceof stdClass) {
            throw new InvalidArgumentException;
        }

        return match ($path) {
            'composer.json' => $this->requirements($doc, true),
            'package.json' => $this->requirements($doc, false),
            'composer.lock' => $this->composerLock($doc),
            'package-lock.json' => $this->npmLock($doc),
        };
    }

    private function requirements(stdClass $doc, bool $composer): array
    {
        $requirements = [];
        $sections = $composer ? self::COMPOSER : self::NPM;
        if ($composer && isset($doc->config->platform)) {
            $doc->platform = $doc->config->platform;
            $sections['platform'] = 'platform';
        }
        foreach ($sections as $section => $scope) {
            if (! property_exists($doc, $section)) {
                continue;
            }
            $entries = $doc->$section;
            if (! $entries instanceof stdClass && $entries !== []) {
                throw new InvalidArgumentException;
            }
            foreach ($entries as $name => $constraint) {
                $this->validateName($name);
                if ($scope === 'platform' && $constraint === false) {
                    $constraint = 'disabled';
                }
                if (! is_string($constraint)) {
                    throw new InvalidArgumentException;
                }
                $key = in_array($scope, ['engine', 'platform', 'peer'], true) ? "$scope:$name" : $name;
                $requirements[$key] = ['scope' => $scope, 'constraint' => trim($constraint)];
            }
        }
        ksort($requirements);

        return $requirements;
    }

    private function composerLock(stdClass $doc): array
    {
        $packages = [];
        $provided = [];
        foreach (['packages' => false, 'packages-dev' => true] as $section => $dev) {
            $entries = $doc->$section ?? ($dev ? [] : null);
            if (! is_array($entries)) {
                throw new InvalidArgumentException;
            }
            foreach ($entries as $entry) {
                $name = $entry->name ?? null;
                $this->validateName($name);
                if (isset($packages[$name])) {
                    throw new InvalidArgumentException;
                }
                $packages[$name] = $this->locked($entry, $dev);
                foreach (['provide', 'replace'] as $field) {
                    foreach (array_keys((array) ($entry->$field ?? [])) as $alias) {
                        $provided[$alias] = true;
                    }
                }
            }
        }

        return [
            'packages' => $packages,
            'root' => null,
            'provided' => $provided,
            'hash' => $doc->{'content-hash'} ?? null,
        ];
    }

    private function npmLock(stdClass $doc): array
    {
        $packages = [];
        $provided = [];
        $root = null;
        if (($doc->lockfileVersion ?? null) === 1 && (! property_exists($doc, 'dependencies') || $doc->dependencies instanceof stdClass)) {
            $this->npmTree($doc->dependencies ?? new stdClass, '', $packages);
        } elseif (in_array($doc->lockfileVersion ?? null, [2, 3], true) && ($doc->packages ?? null) instanceof stdClass) {
            foreach ($doc->packages as $path => $entry) {
                if (! $entry instanceof stdClass) {
                    throw new InvalidArgumentException;
                }
                if ($path === '') {
                    $root = $this->requirements($entry, false);
                } elseif (str_starts_with($path, 'node_modules/')) {
                    $name = substr($path, strlen('node_modules/'));
                    $this->validateName($name);
                    if (! empty($entry->link)) {
                        $provided[$name] = true;

                        continue;
                    }
                    $packages[$name] = $this->locked($entry, $entry->dev ?? false);
                }
            }
        } else {
            throw new InvalidArgumentException;
        }

        return compact('packages', 'root', 'provided');
    }

    private function npmTree(stdClass $entries, string $prefix, array &$packages): void
    {
        foreach ($entries as $name => $entry) {
            $this->validateName($name);
            if (! $entry instanceof stdClass) {
                throw new InvalidArgumentException;
            }
            $key = $prefix.$name;
            $packages[$key] = $this->locked($entry, $entry->dev ?? false);
            if (isset($entry->dependencies)) {
                if (! $entry->dependencies instanceof stdClass) {
                    throw new InvalidArgumentException;
                }
                $this->npmTree($entry->dependencies, $key.'/node_modules/', $packages);
            }
        }
    }

    private function locked(stdClass $entry, mixed $dev): array
    {
        $version = $entry->version ?? null;
        if (! is_string($version) || $version === '' || ! is_bool($dev)) {
            throw new InvalidArgumentException;
        }

        return [
            'version' => $version,
            'dev' => $dev,
            'platform' => $this->platformRequirements($entry),
            'reference' => $entry->source->reference ?? $entry->dist->reference ?? null,
            'integrity' => $entry->integrity ?? $entry->dist->shasum ?? null,
        ];
    }

    private function platformRequirements(stdClass $entry): array
    {
        $platform = [];
        foreach ((array) ($entry->require ?? []) as $name => $constraint) {
            if (is_string($name) && ($name === 'php' || str_starts_with($name, 'ext-'))) {
                $this->validateName($name);
                if (! is_string($constraint)) {
                    throw new InvalidArgumentException;
                }
                $platform[$name] = $constraint;
            }
        }
        ksort($platform);

        return $platform;
    }

    private function validateName(mixed $name): void
    {
        if (! is_string($name) || ! preg_match('~^[@a-zA-Z0-9_.-]+(?:/[@a-zA-Z0-9_.-]+)*$~D', $name)) {
            throw new InvalidArgumentException;
        }
    }
}
