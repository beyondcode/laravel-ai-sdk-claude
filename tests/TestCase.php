<?php

namespace Mpociot\ClaudeCode\Tests;

use Laravel\Ai\AiServiceProvider;
use Mpociot\ClaudeCode\ClaudeCodeServiceProvider;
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
