<?php

namespace OM\MorphTrack\Analysis\Dependencies;

use OM\MorphTrack\Analysis\AnalysisResult;

final class DependencyDiff
{
    public function __construct(private string $manifest, private string $lock, private AnalysisResult $result) {}

    public function compare(array $base, array $target): void
    {
        $before = $base[$this->manifest] ?? [];
        $after = $target[$this->manifest] ?? [];
        if (isset($base[$this->manifest]) && ! isset($target[$this->manifest])) {
            $this->result->breaking[] = "$this->manifest removed";
        } elseif (isset($target[$this->manifest])) {
            $this->requirements($before, $after);
            if (isset($after['platform:php'], $after['php'])
                && Versions::satisfies($after['platform:php']['constraint'], $after['php']['constraint'], true) === false) {
                $this->result->breaking[] = "$this->manifest config.platform.php outside required PHP range";
            }
            if (! isset($target[$this->lock]) && ! isset($base[$this->lock]) && ($before !== $after || ! isset($base[$this->manifest]))) {
                $this->result->warnings[] = "$this->manifest changed without a tracked $this->lock";
            }
        }

        if (! isset($target[$this->lock])) {
            if (isset($base[$this->lock])) {
                $this->result->warnings[] = "$this->lock removed, resolved versions are no longer pinned";
            }

            return;
        }
        $locked = $target[$this->lock];
        if (isset($base[$this->lock])) {
            $old = $base[$this->lock];
            $this->packages($old['packages'], $locked['packages'], $before, $after);
            if ($before !== $after && $old == $locked && isset($target[$this->manifest])) {
                $this->result->warnings[] = "$this->manifest changed without a matching $this->lock update";
            }
        } else {
            $this->result->added[] = "$this->lock added (".count($locked['packages']).' packages)';
        }
        if (isset($target[$this->manifest])) {
            $this->consistency($after, $locked);
        }
    }

    private function requirements(array $before, array $after): void
    {
        foreach (array_diff_key($before, $after) as $name => $entry) {
            $runtime = $entry['scope'] === 'runtime' && ! $this->platform($name);
            $this->issue("$this->manifest removed {$entry['scope']} dependency $name", $runtime);
        }
        foreach ($after as $name => $entry) {
            $scope = $entry['scope'];
            $constraint = $entry['constraint'];
            $label = "$this->manifest $name";
            $version = Versions::display($constraint);
            $prior = $before[$name] ?? null;
            if ($prior === $entry) {
                continue;
            }
            if (! $prior) {
                $this->result->added[] = "$label added $scope requirement $version";
                if ($this->platform($name) || $scope === 'engine' || $scope === 'peer') {
                    $this->result->warnings[] = "$label verify new $scope requirement";
                }
            } else {
                if ($scope !== $prior['scope']) {
                    $this->issue("$label moved {$prior['scope']} -> $scope", $prior['scope'] === 'runtime');
                }
                if ($prior['constraint'] !== $constraint) {
                    $kind = Versions::constraint($prior['constraint'], $constraint, $this->manifest === 'composer.json');
                    if ($kind !== 'equivalent') {
                        $old = Versions::display($prior['constraint']);
                        $risk = $kind === 'incompatible' || ($kind === 'narrowed' && ($scope === 'engine' || $this->platform($name)));
                        $this->issue("$label $kind constraint $old -> $version", $risk && ! in_array($scope, ['dev', 'optional'], true));
                    }
                }
            }
            if (in_array($constraint, ['*', 'latest', 'dev-main', 'dev-master', ''], true)) {
                $this->result->warnings[] = "$label floating requirement";
            }
        }
    }

    private function packages(array $old, array $new, array $before, array $after): void
    {
        foreach (array_diff_key($old, $new) as $name => $package) {
            $kind = isset($before[$name]) || isset($before['peer:'.$name]) ? 'direct' : 'transitive';
            $this->result->warnings[] = "$this->lock removed $kind $name ".Versions::display($package['version']);
        }
        foreach ($new as $name => $package) {
            $prior = $old[$name] ?? null;
            if ($prior === $package) {
                continue;
            }
            $direct = isset($after[$name]) || isset($after['peer:'.$name]);
            $runtime = ($after[$name]['scope'] ?? null) === 'runtime';
            $kind = $direct ? 'direct' : 'transitive';
            $scope = $package['dev'] ? 'dev' : 'production';
            $label = "$this->lock $kind $scope $name";
            $version = Versions::display($package['version']);
            foreach ($package['platform'] as $key => $constraint) {
                $oldConstraint = $prior['platform'][$key] ?? '*';
                $newExtension = ! isset($prior['platform'][$key]) && str_starts_with($key, 'ext-');
                if ($newExtension || ($oldConstraint !== $constraint
                    && in_array(Versions::constraint($oldConstraint, $constraint, true), ['narrowed', 'incompatible'], true))) {
                    $this->result->warnings[] = "$label verify $key requirement ".Versions::display($constraint);
                }
            }
            if (! $prior) {
                $this->result->added[] = "$label added $version";

                continue;
            }
            if ($prior['dev'] !== $package['dev']) {
                $this->result->warnings[] = "$label changed installation scope";
            }
            $change = Versions::change($prior['version'], $package['version']);
            if ($prior['version'] !== $package['version'] && $change !== 'equivalent') {
                $previous = Versions::display($prior['version']);
                $this->issue("$label $change $previous -> $version", $runtime && in_array($change, ['major update', 'downgrade'], true));
            } elseif ($prior['reference'] !== $package['reference'] || $prior['integrity'] !== $package['integrity']) {
                $this->result->warnings[] = "$label reference or integrity changed at $version";
            }
        }
    }

    private function consistency(array $requirements, array $lock): void
    {
        $composer = $this->manifest === 'composer.json';
        if ($lock['root'] !== null && $lock['root'] !== $requirements) {
            $this->result->warnings[] = "$this->lock root requirements differ from $this->manifest";
        }
        if ($composer) {
            foreach ($lock['packages'] as $name => $package) {
                foreach ($package['platform'] as $key => $range) {
                    $pinned = $requirements['platform:'.$key]['constraint'] ?? null;
                    if ($pinned === 'disabled' || ($pinned !== null && Versions::satisfies($pinned, $range, true) === false)) {
                        $this->issue("$this->lock $name does not support config.platform.$key", ! $package['dev']);
                    }
                }
            }
        }
        foreach ($requirements as $name => $entry) {
            if ($composer && str_starts_with($name, 'ext-') && ($requirements['platform:'.$name]['constraint'] ?? null) === 'disabled') {
                $this->issue("$this->manifest required $name disabled in config.platform", $entry['scope'] === 'runtime');
            }
            if ($this->platform($name) || ! in_array($entry['scope'], ['runtime', 'dev'], true)) {
                continue;
            }
            $package = $lock['packages'][$name] ?? null;
            if (! $package && isset($lock['provided'][$name])) {
                continue;
            }
            if (! $package) {
                $this->result->warnings[] = "$this->lock no direct entry for $name, verify provider or workspace";

                continue;
            }
            if ($package['dev'] && $entry['scope'] === 'runtime') {
                $this->result->breaking[] = "$this->lock runtime dependency $name is only installed in dev";
            }
            if (Versions::satisfies($package['version'], $entry['constraint'], $composer) === false) {
                $this->issue("$this->lock $name locked version outside declared constraint", $entry['scope'] === 'runtime');
            }
        }
    }

    private function platform(string $name): bool
    {
        return $this->manifest === 'composer.json' && ! str_contains($name, '/');
    }

    private function issue(string $message, bool $breaking): void
    {
        if ($breaking) {
            $this->result->breaking[] = $message;
        } else {
            $this->result->warnings[] = $message;
        }
    }
}
