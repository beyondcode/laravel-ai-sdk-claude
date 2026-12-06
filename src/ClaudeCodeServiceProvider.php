<?php

namespace BeyondCode\ClaudeCode;

use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Ai\AiManager;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class ClaudeCodeServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-ai-sdk-claude')
            ->hasConfigFile('claude-code');
    }

    public function packageRegistered(): void
    {
        $this->callAfterResolving(AiManager::class, function (AiManager $manager): void {
            $manager->extend('claude-code', fn ($app, array $config): ClaudeCodeProvider => new ClaudeCodeProvider(
                new ClaudeCodeGateway($app->make(Dispatcher::class)),
                // The package config supplies the token and models a provider entry leaves out...
                [...$app['config']->get('claude-code', []), ...array_filter($config, fn (mixed $value): bool => $value !== null)],
                $app->make(Dispatcher::class),
            ));
        });
    }
}
