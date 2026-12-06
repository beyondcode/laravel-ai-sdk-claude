<?php

use BeyondCode\ClaudeCode\Tests\Fixtures\WeatherTool;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\Streaming\Events\Citation;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;

use function Laravel\Ai\agent;

beforeEach(function () {
    if (! getenv('CLAUDE_CODE_OAUTH_TOKEN')) {
        $this->markTestSkipped('Set CLAUDE_CODE_OAUTH_TOKEN to run tests against the Claude Code CLI.');
    }

    config()->set('claude-code.token', getenv('CLAUDE_CODE_OAUTH_TOKEN'));
    config()->set('claude-code.models.text.default', 'haiku');
});

it('answers using the instructions and conversation history', function () {
    $response = agent(
        instructions: 'You answer in English, using exactly one word in capital letters.',
        messages: [
            new UserMessage('My favourite fruit is the mango. Remember it.'),
            new AssistantMessage('Noted.'),
        ],
    )->prompt('Which fruit do I like best?');

    expect($response->text)->toBe('MANGO')
        ->and($response->meta->provider)->toBe('claude-code')
        ->and($response->meta->model)->toStartWith('claude-haiku')
        ->and($response->usage->outputTokens)->toBeGreaterThan(0);
});

it('lets the Laravel AI SDK run the tools Claude calls', function () {
    $tool = new WeatherTool;

    $response = agent(
        instructions: 'Use the weather tool for every city the user names, then answer in one short sentence per city.',
        tools: [$tool],
    )->prompt('What is the weather in Berlin and in Lisbon?');

    expect($tool->cities)->toEqualCanonicalizing(['Berlin', 'Lisbon'])
        ->and($response->text)->toContain('-3')->toContain('24')
        ->and($response->steps)->toHaveCount(2)
        ->and($response->toolResults)->toHaveCount(2);
});

it('streams text and tool calls', function () {
    $events = collect(agent(tools: [new WeatherTool])->stream('Use the tool to get the weather in Berlin, then tell me in one sentence.'));

    expect($events->whereInstanceOf(ToolCall::class)->first()?->toolCall->arguments)->toBe(['city' => 'Berlin'])
        ->and(TextDelta::combine($events->whereInstanceOf(TextDelta::class)))->toContain('-3');
});

it('returns structured output', function () {
    $response = agent(
        schema: fn ($schema) => [
            'capital' => $schema->string()->required(),
            'population_millions' => $schema->number()->required(),
        ],
    )->prompt('What is the capital of France and roughly how many million people live there?');

    expect($response['capital'])->toBe('Paris')
        ->and($response['population_millions'])->toBeNumeric();
});

it('searches the web with Claude Code\'s WebSearch tool', function () {
    $events = collect(agent(
        instructions: 'Search the web before you answer, and link your sources.',
        tools: [(new WebSearch)->allow(['php.net'])->max(2)],
    )->stream('What is the latest stable PHP release? Answer in one sentence.'));

    $citations = Citation::combine($events->whereInstanceOf(Citation::class));
    $searches = $events->whereInstanceOf(ProviderToolEvent::class);

    expect($searches->pluck('status')->unique()->values()->all())->toBe(['started', 'completed', 'result_received'])
        ->and($citations)->not->toBeEmpty()
        ->and($citations->every(fn ($citation) => str_contains(parse_url($citation->url, PHP_URL_HOST), 'php.net')))->toBeTrue()
        ->and(TextDelta::combine($events->whereInstanceOf(TextDelta::class)))->toContain('PHP');
});
