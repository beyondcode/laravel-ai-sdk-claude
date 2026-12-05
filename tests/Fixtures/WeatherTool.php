<?php

namespace Mpociot\ClaudeCode\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class WeatherTool implements Tool
{
    /** @var array<int, string> */
    public array $cities = [];

    public function description(): string
    {
        return 'Get the current weather for a city.';
    }

    public function handle(Request $request): string
    {
        $this->cities[] = $request['city'];

        return match ($request['city']) {
            'Berlin' => 'Snowing, -3°C',
            default => 'Sunny, 24°C',
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'city' => $schema->string()->description('The city name.')->required(),
        ];
    }
}
