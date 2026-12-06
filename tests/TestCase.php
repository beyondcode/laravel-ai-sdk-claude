<?php

namespace BeyondCode\ClaudeCode\Tests;

use BeyondCode\ClaudeCode\ClaudeCodeServiceProvider;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [
            AiServiceProvider::class,
            ClaudeCodeServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        $app['config']->set('ai.default', 'claude-code');
    }
}
