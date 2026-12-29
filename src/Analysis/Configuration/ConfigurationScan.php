<?php

namespace OM\MorphTrack\Analysis\Configuration;

use OM\MorphTrack\Core\Git\Comparison;
use OM\MorphTrack\Core\Git\TrackedFiles;
use PhpParser\Error;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class ConfigurationScan
{
    public const TEMPLATE = '.env.example';

    /** @var array<string, array{0: ?ConfigFile, 1: ?ConfigFile}> */
    public array $files = [];

    public array $changed = [];

    /** Resolved ASTs for changed application files only, shared by the runtime analyzers. */
    public array $syntax = [];

    public ?EnvironmentTemplate $before = null;

    public ?EnvironmentTemplate $after = null;

    public function __construct(Comparison $comparison, array $changes)
    {
        foreach ($changes as $change) {
            foreach ([$change['path'], $change['previous']] as $path) {
                if ($path && ($path === self::TEMPLATE || preg_match('~^(config|app|routes|bootstrap)/.*\.php$~D', $path))) {
                    $this->changed[$path] = true;
                }
            }
        }
        if (! $this->changed) {
            return;
        }

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $workers = ['config/queue.php', 'config/horizon.php'];
        $checkWorkers = (bool) array_intersect($workers, array_keys($this->changed));
        $cache = [];
        $syntax = [];
        foreach ([$comparison->base, $comparison->target] as $side => $ref) {
            $tree = TrackedFiles::listing($ref, [self::TEMPLATE, 'config/', 'app/', 'routes/', 'bootstrap/']);
            if (isset($tree[self::TEMPLATE])) {
                $template = new EnvironmentTemplate($comparison->read(self::TEMPLATE, $side === 0));
                if ($side === 0) {
                    $this->before = $template;
                } else {
                    $this->after = $template;
                }
            }

            // Only a removal or a newly empty example needs a search through unchanged callers.
            $checkExisting = $side === 1 && $this->needsReferenceScan();
            $selected = [];
            foreach ($tree as $path => $sha) {
                if (! str_ends_with($path, '.php') || str_starts_with($path, 'bootstrap/cache/')) {
                    continue;
                }
                if ($checkExisting || isset($this->changed[$path]) || ($checkWorkers && in_array($path, $workers, true))) {
                    $selected[$path] = $sha;
                }
            }
            foreach (array_chunk($selected, 100, true) as $batch) {
                foreach (TrackedFiles::read($batch) as $path => $source) {
                    $config = str_starts_with($path, 'config/');
                    $unchanged = ! isset($this->changed[$path]);
                    if ($unchanged && ! in_array($path, $workers, true) && stripos($source, 'env') === false) {
                        continue;
                    }
                    $id = ($unchanged ? 'unchanged:' : '').($config ? 'config:' : 'code:').$tree[$path];
                    if (! isset($cache[$id])) {
                        $file = new ConfigFile;
                        try {
                            $nodes = $parser->parse($source) ?? [];
                            $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
                            $file->inspect($nodes, $config);
                            if (! $config && ! $unchanged) {
                                $syntax[$id] = $nodes;
                            }
                        } catch (Error $error) {
                            $file->valid = false;
                            $file->parseFailed = true;
                            $file->diagnostics[] = 'Cannot parse PHP at line '.$error->getStartLine();
                        }
                        $cache[$id] = $file;
                    }
                    if (! $config && ! $unchanged) {
                        $this->syntax[$side][$path] = $syntax[$id] ?? null;
                    }
                    $this->files[$path] ??= [$unchanged ? $cache[$id] : null, null];
                    $this->files[$path][$side] = $cache[$id];
                }
            }
        }
    }

    private function needsReferenceScan(): bool
    {
        if (! isset($this->changed[self::TEMPLATE]) || $this->before?->valid === false || $this->after?->valid === false) {
            return false;
        }
        $before = $this->before?->entries ?? [];
        $after = $this->after?->entries ?? [];
        if (array_diff_key($before, $after)) {
            return true;
        }
        foreach ($after as $key => $entry) {
            if ($entry['empty'] && ! ($before[$key]['empty'] ?? false)) {
                return true;
            }
        }

        return false;
    }
}
