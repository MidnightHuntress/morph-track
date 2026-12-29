<?php

namespace OM\MorphTrack\Core\Git;

use RuntimeException;
use Symfony\Component\Process\Process;

final class TrackedFiles
{
    /** @return array<string, string> Regular file paths mapped to Git object IDs. */
    public static function listing(string $target, array $paths): array
    {
        $tree = (new Process(['git', '--literal-pathspecs', 'ls-tree', '-rz', $target, '--', ...$paths]))
            ->mustRun()->getOutput();
        $files = [];
        foreach (explode("\0", $tree) as $entry) {
            if (preg_match('/^100[0-9]+ blob ([0-9a-f]+)\t(.+)$/sD', $entry, $match)) {
                $files[$match[2]] = $match[1];
            }
        }

        return $files;
    }

    /** @param array<string, string> $files */
    public static function read(array $files): iterable
    {
        if (! $files) {
            return;
        }
        $batch = (new Process(['git', 'cat-file', '--batch']))
            ->setInput(implode("\n", $files)."\n")->mustRun()->getOutput();
        $offset = 0;
        foreach ($files as $path => $sha) {
            $end = strpos($batch, "\n", $offset);
            if ($end === false || ! preg_match("/^$sha blob ([0-9]+)$/", substr($batch, $offset, $end - $offset), $match)) {
                throw new RuntimeException("Cannot read tracked file $path");
            }
            $length = (int) $match[1];
            yield $path => substr($batch, $end + 1, $length);
            $offset = $end + $length + 2;
        }
    }
}
