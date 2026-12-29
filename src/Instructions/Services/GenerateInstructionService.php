<?php

namespace OM\MorphTrack\Instructions\Services;

use OM\MorphTrack\Core\Git\Comparison;
use OM\MorphTrack\GlobalConfig;
use OM\MorphTrack\MarkdownSupport;

class GenerateInstructionService
{
    public function __construct(protected GlobalConfig $config) {}

    public function getGitChangedFiles(string $from = 'origin/main', string $to = 'HEAD'): array
    {
        return self::paths((new Comparison($from, $to))->changes());
    }

    public static function paths(array $changes): array
    {
        return array_column(array_filter($changes, fn ($change) => $change['status'] !== 'D'), 'path');
    }

    public function getInstructions(array $files, ?Comparison $comparison = null, bool $hasReview = false): array
    {
        $groups = InstructionGroupFactory::makeAll($comparison);

        foreach ($files as $file) {
            foreach ($groups as $group) {
                if (! $group->match($file)) {
                    continue;
                }

                $group->addFile($file);
            }
        }

        $instructions = [__m(key: 'generate-instruction::instructions_header', locale: $this->config->localization, markdown: MarkdownSupport::HEADING_H2)];

        foreach ($groups as $group) {
            $instructions = array_merge($instructions, $group->toLines($this->config));
        }

        if (! $hasReview && count($instructions) === 1) {
            $instructions[] = __(key: 'generate-instruction::no_instruction', locale: $this->config->localization);
        }

        return $instructions;
    }
}
