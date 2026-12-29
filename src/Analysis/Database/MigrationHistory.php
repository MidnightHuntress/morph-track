<?php

namespace OM\MorphTrack\Analysis\Database;

use OM\MorphTrack\Core\Git\TrackedFiles;

final class MigrationHistory
{
    /** Read tracked PHP blobs in Laravel migration order with two Git processes. */
    public function sources(string $target): iterable
    {
        $files = TrackedFiles::listing($target, ['database/migrations/']);
        $files = array_filter($files, fn ($path) => str_ends_with($path, '.php'), ARRAY_FILTER_USE_KEY);
        uksort($files, fn ($a, $b) => strcmp(basename($a), basename($b)) ?: strcmp($a, $b));

        return TrackedFiles::read($files);
    }
}
