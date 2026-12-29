<?php

namespace OM\MorphTrack\Analysis\Configuration;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;

final class EnvironmentTemplate
{
    public array $entries = [];

    public array $duplicates = [];

    public bool $valid = true;

    public function __construct(string $source)
    {
        try {
            $entries = (new Parser)->parse($source);
        } catch (InvalidFileException) {
            // The exception can include the original line, including credentials.
            $this->valid = false;

            return;
        }

        foreach ($entries as $entry) {
            $name = $entry->getName();
            if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_.]*$/D', $name)) {
                $this->valid = false;

                return;
            }
            if (isset($this->entries[$name])) {
                $this->duplicates[$name] = true;
            }
            $value = $entry->getValue()->getOrElse(null);
            $chars = $value?->getChars();
            $this->entries[$name] = [
                'empty' => $chars === null || $chars === '',
                'fingerprint' => hash('sha256', serialize([$chars, $value?->getVars()])),
            ];
        }
    }
}
