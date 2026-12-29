<?php

use OM\MorphTrack\Analysis\Analyzers;
use OM\MorphTrack\Endpoints\Services\Formatters\FlatVerboseFormatter;
use OM\MorphTrack\Endpoints\Services\Formatters\GroupByPrefixFormatter;
use OM\MorphTrack\Endpoints\Services\Formatters\TableMarkdownFormatter;

return [
    // Use false to disable a check or register an Analyzer class under a new name.
    'analyzers' => [
        'files' => Analyzers\FilesAnalyzer::class,
        'environment' => Analyzers\EnvironmentAnalyzer::class,
        'configuration' => Analyzers\ConfigurationAnalyzer::class,
        'dependencies' => Analyzers\DependenciesAnalyzer::class,
        'queues' => Analyzers\QueuesAnalyzer::class,
        'events' => Analyzers\EventsAnalyzer::class,
        'scheduler' => Analyzers\SchedulerAnalyzer::class,
        'database' => Analyzers\DatabaseAnalyzer::class,
        'api' => Analyzers\ApiAnalyzer::class,
    ],
    'checks' => [
        'fail_on_breaking' => false,
        'fail_on_warning' => false,
    ],
    'report' => [
        'format' => 'text',
    ],
    'openapi_spec' => null,

    'working_dir' => '/var/www/html',
    'route_pipelines' => [
        'post_filtered' => [],
    ],
    'field_change_locale' => 'uk',
    'pretty_print' => [
        'used' => 'group_by_prefix',
        'types' => [
            'group_by_prefix' => [
                'default_route_prefix' => '[APP]',
                'route_prefix_groups' => [
                    '[APP]' => 'api/app',
                    '[WEB]' => 'api/web',
                    '[ADM]' => 'api/admin',
                ],
                'resolver' => GroupByPrefixFormatter::class,
            ],
            'flat_verbose' => [
                'resolver' => FlatVerboseFormatter::class,
            ],
            'table_markdown' => [
                'resolver' => TableMarkdownFormatter::class,
            ],
        ],
    ],
    'docs_support' => [
        'use' => false,
        'scramble' => [
            'server' => 'dev',
        ],
        'swagger' => [
            'api_url' => 'resources/docs/api/api.yaml',
            'server_url' => 'http://localhost',
        ],
        'redoc' => [
            'server_url' => 'http://localhost',
        ],
    ],
    'markdown_formatted' => true,
];
