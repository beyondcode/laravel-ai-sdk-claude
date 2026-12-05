<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Mpociot\ClaudeCode\Events\TokenRejected;
use Mpociot\ClaudeCode\Exceptions\InvalidTokenException;
use Mpociot\ClaudeCode\Tests\Fixtures\WeatherTool;

use function Laravel\Ai\agent;

beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/fake-claude-'.uniqid();

    File::ensureDirectoryExists($this->directory);

    // Laravel loads .env values into $_ENV, which child processes inherit...
    $_ENV['FAKE_CLAUDE_DIRECTORY'] = $this->directory;
    $_ENV['ANTHROPIC_API_KEY'] = 'sk-ant-api03-should-not-be-used';

    config()->set('claude-code.binary', __DIR__.'/Fixtures/fake-claude');
    config()->set('claude-code.token', 'sk-ant-oat01-test-token');
});

afterEach(function () {
    unset($_ENV['FAKE_CLAUDE_DIRECTORY'], $_ENV['ANTHROPIC_API_KEY']);

    File::deleteDirectory($this->directory);
});

/**
 * Script the CLI output of the given invocation from the given Anthropic stream events and final result.
 */
function fakeClaudeOutput(int $invocation, array $events, ?array $result = null): void
{
    $lines = array_map(fn (array $event): array => ['type' => 'stream_event', 'event' => $event, 'parent_tool_use_id' => null], $events);

    if ($result !== null) {
        $lines[] = ['type' => 'result', 'subtype' => 'success', 'is_error' => false, ...$result];
    }

    file_put_contents(
        test()->directory."/output-{$invocation}.jsonl",
        implode("\n", array_map(fn (array $line): string => json_encode($line), $lines))."\n",
    );
}

function fakeClaudeInvocation(int $invocation): array
{
    return json_decode(file_get_contents(test()->directory."/invocation-{$invocation}.json"), true);
}

function textMessageEvents(string $text): array
{
    return [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'cache_read_input_tokens' => 5]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 7]],
        ['type' => 'message_stop'],
    ];
}

it('runs the CLI with the subscription token instead of API credentials', function () {
    fakeClaudeOutput(1, textMessageEvents('MANGO'), ['result' => 'MANGO']);

    $response = agent(
        instructions: 'Answer in one word.',
        messages: [new UserMessage('I like mangos.'), new AssistantMessage('Noted.')],
    )->prompt('Which fruit do I like?', model: 'opus');

    $invocation = fakeClaudeInvocation(1);

    expect($response->text)->toBe('MANGO')
        ->and($response->usage->inputTokens)->toBe(15)
        ->and($response->usage->outputTokens)->toBe(7)
        ->and($invocation['environment'])->toBe(['CLAUDE_CODE_OAUTH_TOKEN' => 'sk-ant-oat01-test-token', 'ANTHROPIC_API_KEY' => false])
        ->and($invocation['arguments'])->toContain('opus')
        ->and($invocation['system_prompt'])->toBe('Answer in one word.')
        ->and($invocation['session'])->toBe([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'I like mangos.']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Noted.']]],
        ])
        ->and($invocation['stdin'][1]['message'])->toBe(['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Which fruit do I like?']]])
        ->and(dirname($invocation['working_directory']))->not->toBeDirectory();
});

it('ends a step at the tool calls and sends their results with the next step', function () {
    fakeClaudeOutput(1, [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'mcp__laravel__WeatherTool', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"city": "Ber']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => 'lin"}']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 3]],
        ['type' => 'message_stop'],
    ]);

    fakeClaudeOutput(2, textMessageEvents('It is snowing in Berlin.'), ['result' => 'It is snowing in Berlin.']);

    $tool = new WeatherTool;

    $response = agent(tools: [$tool])->prompt('Weather in Berlin?');

    $second = fakeClaudeInvocation(2);

    expect($tool->cities)->toBe(['Berlin'])
        ->and($response->text)->toBe('It is snowing in Berlin.')
        ->and($response->steps)->toHaveCount(2)
        ->and(fakeClaudeInvocation(1)['arguments'])->toContain('--mcp-config')
        ->and($second['session'])->toBe([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Weather in Berlin?']]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'mcp__laravel__WeatherTool', 'input' => ['city' => 'Berlin']]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'Snowing, -3°C']]],
        ])
        ->and($second['stdin'][1]['message']['content'])->toBe([['type' => 'text', 'text' => 'Continue.']]);
});

it('reports a rate limited subscription so agents can fail over', function () {
    fakeClaudeOutput(1, [], ['is_error' => true, 'api_error_status' => 429, 'result' => "You've hit your usage limit."]);

    agent()->prompt('Hello');
})->throws(RateLimitedException::class);

it('replaces an existing provider when its driver is swapped to claude-code', function () {
    config()->set('ai.providers.anthropic', [
        'driver' => 'claude-code',
        'key' => 'sk-ant-api03-from-the-anthropic-entry',
    ]);

    fakeClaudeOutput(1, textMessageEvents('Hi!'), ['result' => 'Hi!']);

    $response = agent()->prompt('Hello', provider: 'anthropic');

    expect($response->text)->toBe('Hi!')
        ->and($response->meta->provider)->toBe('anthropic')
        ->and(fakeClaudeInvocation(1)['environment']['CLAUDE_CODE_OAUTH_TOKEN'])->toBe('sk-ant-oat01-test-token')
        ->and(fakeClaudeInvocation(1)['arguments'])->toContain('sonnet');
});

it('reports a rejected token and fails over to the next provider', function () {
    Event::fake([TokenRejected::class]);

    config()->set('ai.providers.backup', ['driver' => 'claude-code']);

    fakeClaudeOutput(1, [], ['is_error' => true, 'api_error_status' => 401, 'result' => 'Failed to authenticate. API Error: 401 OAuth token has expired.']);
    fakeClaudeOutput(2, textMessageEvents('Hi from the backup!'), ['result' => 'Hi from the backup!']);

    $response = agent()->prompt('Hello', provider: ['claude-code', 'backup']);

    expect($response->text)->toBe('Hi from the backup!');

    Event::assertDispatchedTimes(TokenRejected::class, 1);
    Event::assertDispatched(TokenRejected::class, fn (TokenRejected $event): bool => $event->provider === 'claude-code'
        && $event->exception instanceof InvalidTokenException
        && str_contains($event->exception->getMessage(), 'OAuth token has expired'));
});
