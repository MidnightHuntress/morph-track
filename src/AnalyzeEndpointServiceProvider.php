<?php

namespace OM\MorphTrack;

use Illuminate\Foundation\Application as LaravelApplication;
use Illuminate\Support\ServiceProvider;
use OM\MorphTrack\Analysis\AnalyzeCommand;
use OM\MorphTrack\Core\Service\DocsSupport\DocsHelper;
use OM\MorphTrack\Core\Service\DocsSupport\DocsSupportFabric;
use OM\MorphTrack\Endpoints\Console\Command\AnalyzeEndpointCommand;
use OM\MorphTrack\Endpoints\Console\Command\CheckApiCommand;
use OM\MorphTrack\Endpoints\Console\Command\Dev\DumpRequest;
use OM\MorphTrack\Endpoints\Console\Command\DropWorktree;
use OM\MorphTrack\Endpoints\Console\Command\ListWorktrees;
use OM\MorphTrack\Endpoints\Dto\Configuration\EndpointsConfig;
use OM\MorphTrack\Instructions\Console\Command\GenerateInstructionCommand;
use OM\MorphTrack\MarkdownTranslator\MarkdownTranslator;

class AnalyzeEndpointServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([
            AnalyzeCommand::class,
            AnalyzeEndpointCommand::class,
            CheckApiCommand::class,
            GenerateInstructionCommand::class,
            ListWorktrees::class,
            DropWorktree::class,
            DumpRequest::class,
        ]);

        $this->app->singleton('markdown-translator', function ($app) {
            $config = new GlobalConfig;

            return new MarkdownTranslator(
                translator: $app['translator'],
                locale: $config->localization,
                markdownFormatted: $config->markdownFormatted,
            );
        });

        $this->app->singleton(GlobalConfig::class, fn () => new GlobalConfig);
        $this->app->singleton(EndpointsConfig::class, fn () => new EndpointsConfig);


        $this->app->bind(DocsHelper::class, function ($app) {
            /** @var DocsSupportFabric $fabric */
            $fabric = $app->make(DocsSupportFabric::class);

            return $fabric->make();
        });

        require_once __DIR__.'/Helpers.php';

        if (! $this->app->configurationIsCached()) {
            $config = $this->app['config'];
            $defaults = require __DIR__.'/../config/morph_track_config.php';
            $settings = $config->get('morph_track_config', []);
            $legacy = $config->get('endpoints', []);
            if (is_array($legacy) && isset($legacy['pretty_print'], $legacy['route_pipelines'])) {
                $settings = array_replace($legacy, $settings);
            }
            foreach (['analyzers', 'checks', 'report'] as $key) {
                $settings[$key] = array_replace($defaults[$key], $settings[$key] ?? []);
            }
            $config->set('morph_track_config', array_replace($defaults, $settings));
        }
    }

    public function boot(): void
    {
        if ($this->app instanceof LaravelApplication && $this->app->runningInConsole()) {
            $this->publishes(
                [__DIR__.'/../config/morph_track_config.php' => config_path('morph_track_config.php')],
                'morph_track_config'
            );

            $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
        }
    }

    public function provides(): array
    {
        return [EndpointsConfig::class];
    }
}
