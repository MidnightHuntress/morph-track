<?php

namespace OM\MorphTrack\Core\Git;

use RuntimeException;
use Symfony\Component\Process\Process;

final class Comparison
{
    public string $base;

    public string $target;

    public function __construct(string $from, string $to)
    {
        $source = $this->resolve($from);
        $this->target = $this->resolve($to);
        $this->base = trim($this->git('merge-base', $source, $this->target));
    }

    private function git(string ...$args): string
    {
        return (new Process(['git', ...$args]))->mustRun()->getOutput();
    }

    private function resolve(string $ref): string
    {
        $sha = trim($this->git('rev-parse', '--verify', '--end-of-options', $ref.'^{commit}'));
        if (! preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $sha)) {
            throw new RuntimeException('Expected a single commit.');
        }

        return $sha;
    }

    /** @return list<array{status:string,path:string,previous:?string}> */
    public function changes(): array
    {
        $raw = $this->git('diff', '--no-ext-diff', '--name-status', '-z', '-M', $this->base, $this->target, '--');
        $parts = explode("\0", $raw);
        array_pop($parts);
        $changes = [];
        for ($i = 0; $i < count($parts);) {
            $status = $parts[$i++][0];
            $previous = $status === 'R' ? $parts[$i++] : null;
            $changes[] = ['status' => $status, 'path' => $parts[$i++], 'previous' => $previous];
        }

        return $changes;
    }

    /** @return list<string> */
    public function rootFiles(bool $before = false): array
    {
        $tree = $this->git('ls-tree', '-z', '--name-only', $before ? $this->base : $this->target);

        return $tree === '' ? [] : explode("\0", rtrim($tree, "\0"));
    }

    public function read(string $path, bool $before = false): string
    {
        return $this->git('cat-file', 'blob', ($before ? $this->base : $this->target).':'.$path);
    }
}
