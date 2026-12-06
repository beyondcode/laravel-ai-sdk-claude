<?php

namespace BeyondCode\ClaudeCode\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class WeatherTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    /** @var array<int, string> */
    public array $cities = [];

    /**
     * Run without approval unless a test calls requireApproval().
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return false;
    }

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
