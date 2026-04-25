<?php

namespace SMMahfujurRahman\Localization;

use Illuminate\Support\ServiceProvider;
use SMMahfujurRahman\Localization\Commands\ExtractTranslationCommand;
use SMMahfujurRahman\Localization\Commands\WrapTranslationCommand;
use SMMahfujurRahman\Localization\Commands\SortTranslationCommand;

class LocalizationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Publish config
        $this->publishes([
            __DIR__ . '/../config/localization.php' => config_path('localization.php'),
        ], 'localization-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                ExtractTranslationCommand::class,
                WrapTranslationCommand::class,
                SortTranslationCommand::class,
            ]);
        }
    }

    public function register(): void
    {
        // Merge package config with any published user config
        $this->mergeConfigFrom(
            __DIR__ . '/../config/localization.php',
            'localization'
        );
    }
}
