<?php

use BeyondCode\ClaudeCode\Events\TokenRejected;
use BeyondCode\ClaudeCode\Exceptions\ClaudeCodeException;
use BeyondCode\ClaudeCode\Exceptions\InvalidTokenException;
use BeyondCode\ClaudeCode\Tests\Fixtures\AssistantAgent;
use BeyondCode\ClaudeCode\Tests\Fixtures\WeatherTool;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\TextDelta;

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
 *
 * An event wrapped in a "line" key is printed as a CLI line of its own, and a "fake_permission" line asks to use a tool.
 */
function fakeClaudeOutput(int $invocation, array $events, ?array $result = null): void
{
    $lines = array_map(fn (array $event): array => match (true) {
        isset($event['line']) => $event['line'],
        isset($event['fake_permission']) => $event,
        default => ['type' => 'stream_event', 'event' => $event, 'parent_tool_use_id' => null],
    }, $events);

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

/**
 * The stream events of a message that only calls the weather tool for the given city, streaming its input in two parts.
 */
function weatherToolCallEvents(string $city): array
{
    $input = json_encode(['city' => $city]);

    return [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'mcp__laravel__WeatherTool', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => substr($input, 0, 12)]],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'input_json_delta', 'partial_json' => substr($input, 12)]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 3]],
        ['type' => 'message_stop'],
    ];
}

/**
 * Create the Laravel AI SDK's conversation tables and keep titles from calling the CLI.
 */
function useConversationStore(): void
{
    test()->loadMigrationsFrom(dirname((new ReflectionClass(AiServiceProvider::class))->getFileName(), 2).'/database/migrations');

    config()->set('ai.conversations.generate_title', false);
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
    fakeClaudeOutput(1, weatherToolCallEvents('Berlin'));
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

it('serves the tools to the CLI over its MCP bridge', function () {
    fakeClaudeOutput(1, textMessageEvents('Hi!'), ['result' => 'Hi!']);

    agent(tools: [new WeatherTool])->prompt('Hello');

    $mcp = fakeClaudeInvocation(1)['mcp'];

    expect($mcp['initialize']['subtype'])->toBe('success')
        ->and($mcp['initialize']['response']['mcp_response']['id'])->toBe(0)
        ->and($mcp['initialize']['response']['mcp_response']['result']['protocolVersion'])->toBe('2025-11-25')
        ->and($mcp['initialize']['response']['mcp_response']['result']['serverInfo']['name'])->toBe('laravel')
        ->and($mcp['tools/list']['response']['mcp_response']['id'])->toBe(1)
        ->and($mcp['tools/list']['response']['mcp_response']['result']['tools'])->toEqual([[
            'name' => 'WeatherTool',
            'description' => 'Get the current weather for a city.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['city' => ['type' => 'string', 'description' => 'The city name.']],
                'required' => ['city'],
                'additionalProperties' => false,
            ],
        ]]);
});

it('returns structured output and Claude\'s reasoning', function () {
    fakeClaudeOutput(1, [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'Paris is the capital, ']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => 'about 2.1 million people.']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'abc']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'StructuredOutput', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"capital": "Paris", "population_millions": 2.1}']],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 20]],
        ['type' => 'message_stop'],
    ], ['result' => '', 'structured_output' => ['capital' => 'Paris', 'population_millions' => 2.1]]);

    $response = agent(schema: fn ($schema) => [
        'capital' => $schema->string()->required(),
        'population_millions' => $schema->number()->required(),
    ])->prompt('Capital of France?');

    $arguments = fakeClaudeInvocation(1)['arguments'];
    $schema = json_decode($arguments[array_search('--json-schema', $arguments) + 1], true);

    expect($response['capital'])->toBe('Paris')
        ->and($response['population_millions'])->toBe(2.1)
        ->and($response->reasoning)->toBe('Paris is the capital, about 2.1 million people.')
        ->and($schema['required'])->toEqualCanonicalizing(['capital', 'population_millions'])
        ->and(implode(' ', $arguments))->toContain('--thinking-display summarized');
});

it('streams reasoning and text events', function () {
    fakeClaudeOutput(1, [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'thinking_delta', 'thinking' => '7 × 11 × 13']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'Not ']],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'prime.']],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 7]],
        ['type' => 'message_stop'],
    ], ['result' => 'Not prime.']);

    $events = collect(agent()->stream('Is 1001 prime?'));

    $types = $events->map(fn ($event): string => class_basename($event))
        ->reject(fn (string $type): bool => $type === 'StreamEnd')
        ->values()
        ->all();

    expect($types)->toBe(['StreamStart', 'ReasoningStart', 'ReasoningDelta', 'ReasoningEnd', 'TextStart', 'TextDelta', 'TextDelta', 'TextEnd'])
        ->and(ReasoningDelta::combine($events->whereInstanceOf(ReasoningDelta::class)))->toBe('7 × 11 × 13')
        ->and(TextDelta::combine($events->whereInstanceOf(TextDelta::class)))->toBe('Not prime.');
});

it('sends image and document attachments to Claude', function () {
    fakeClaudeOutput(1, textMessageEvents('A red square.'), ['result' => 'A red square.']);

    agent()->prompt('Describe these.', attachments: [
        Image::fromBase64(base64_encode('png-bytes'), 'image/png'),
        Document::fromString('Quarterly revenue: 42', 'text/plain'),
    ]);

    expect(fakeClaudeInvocation(1)['stdin'][1]['message']['content'])->toEqual([
        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode('png-bytes')]],
        ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => 'Quarterly revenue: 42']],
        ['type' => 'text', 'text' => 'Describe these.'],
    ]);
});

it('maps failed turns to the SDK\'s failover exceptions', function (int $status, string $exception) {
    fakeClaudeOutput(1, [], ['is_error' => true, 'api_error_status' => $status, 'result' => 'API Error.']);

    expect(fn () => agent()->prompt('Hello'))->toThrow($exception);
})->with([
    'usage limit' => [429, RateLimitedException::class],
    'overloaded' => [529, ProviderOverloadedException::class],
    'server error' => [500, ProviderOverloadedException::class],
]);

it('maps the stop reason to a finish reason', function (string $stopReason, FinishReason $finishReason) {
    $events = textMessageEvents('Cut off');
    $events[4]['delta']['stop_reason'] = $stopReason;

    fakeClaudeOutput(1, $events, ['result' => 'Cut off']);

    expect(agent()->prompt('Hello')->steps->first()->finishReason)->toBe($finishReason);
})->with([
    ['end_turn', FinishReason::Stop],
    ['max_tokens', FinishReason::Length],
    ['refusal', FinishReason::ContentFilter],
]);

it('reports a CLI that exits without finishing the turn', function () {
    file_put_contents($this->directory.'/error-1.txt', 'Error: unknown option --thinking-display');

    expect(fn () => agent()->prompt('Hello'))->toThrow(
        ClaudeCodeException::class,
        'The Claude Code CLI exited with code 1 before finishing the turn: Error: unknown option --thinking-display',
    );
});

it('kills a CLI that does not finish in time and removes its files', function () {
    fakeClaudeOutput(1, []);

    expect(fn () => agent()->prompt('Hello', timeout: 1))->toThrow(ClaudeCodeException::class, 'did not finish within 1 seconds');

    $invocation = fakeClaudeInvocation(1);

    expect(posix_kill($invocation['pid'], 0))->toBeFalse()
        ->and(dirname($invocation['working_directory']))->not->toBeDirectory();
});

it('explains how to create a token when none is configured', function () {
    config()->set('claude-code.token', null);

    expect(fn () => agent()->prompt('Hello'))->toThrow(ClaudeCodeException::class, 'Run `claude setup-token`');
});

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

it('replays a remembered conversation on the next prompt', function () {
    useConversationStore();

    fakeClaudeOutput(1, textMessageEvents('Noted, you like mangos.'), ['result' => 'Noted, you like mangos.']);
    fakeClaudeOutput(2, textMessageEvents('Mangos.'), ['result' => 'Mangos.']);

    $user = (object) ['id' => 7];

    $first = (new AssistantAgent)->forUser($user)->prompt('I like mangos.');

    $second = (new AssistantAgent)->continue($first->conversationId, as: $user)->prompt('Which fruit do I like?');

    $invocation = fakeClaudeInvocation(2);

    expect($second->text)->toBe('Mangos.')
        ->and($second->conversationId)->toBe($first->conversationId)
        ->and($invocation['session'])->toBe([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'I like mangos.']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Noted, you like mangos.']]],
        ])
        ->and($invocation['stdin'][1]['message']['content'])->toBe([['type' => 'text', 'text' => 'Which fruit do I like?']]);
});

it('pauses for approval and resumes once the tool call is approved', function () {
    useConversationStore();

    fakeClaudeOutput(1, weatherToolCallEvents('Berlin'));
    fakeClaudeOutput(2, textMessageEvents('It is snowing in Berlin.'), ['result' => 'It is snowing in Berlin.']);

    $tool = (new WeatherTool)->requireApproval('Weather lookups are billed.');
    $user = (object) ['id' => 7];

    $paused = (new AssistantAgent([$tool]))->forUser($user)->prompt('Weather in Berlin?');

    expect($tool->cities)->toBe([])
        ->and($paused->pendingApprovals)->toHaveCount(1)
        ->and($paused->pendingApprovals->first()->tool)->toBe('WeatherTool')
        ->and($paused->pendingApprovals->first()->arguments)->toBe(['city' => 'Berlin'])
        ->and($this->directory.'/invocation-2.json')->not->toBeFile();

    $response = (new AssistantAgent([$tool]))
        ->continue($paused->conversationId, as: $user)
        ->prompt(Decision::approveAll());

    $invocation = fakeClaudeInvocation(2);

    expect($tool->cities)->toBe(['Berlin'])
        ->and($response->text)->toBe('It is snowing in Berlin.')
        ->and($invocation['session'])->toBe([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Weather in Berlin?']]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'mcp__laravel__WeatherTool', 'input' => ['city' => 'Berlin']]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => 'Snowing, -3°C']]],
        ])
        ->and($invocation['stdin'][1]['message']['content'])->toBe([['type' => 'text', 'text' => 'Continue.']]);
});

it('lets Claude search the web within the agent\'s search options', function () {
    fakeClaudeOutput(1, [
        ['type' => 'message_start', 'message' => ['model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10]]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Let me search.']],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'id' => 'toolu_search', 'name' => 'WebSearch', 'input' => []]],
        ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'input_json_delta', 'partial_json' => '{"query":"latest PHP release"}']],
        ['type' => 'content_block_stop', 'index' => 1],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'tool_use'], 'usage' => ['output_tokens' => 3]],
        ['type' => 'message_stop'],
        ['fake_permission' => ['tool_name' => 'WebSearch', 'tool_use_id' => 'toolu_search', 'input' => ['query' => 'latest PHP release', 'blocked_domains' => ['example.com']]]],
        ['fake_permission' => ['tool_name' => 'WebSearch', 'tool_use_id' => 'toolu_again', 'input' => ['query' => 'PHP 8.5']]],
        ['fake_permission' => ['tool_name' => 'Bash', 'tool_use_id' => 'toolu_bash', 'input' => ['command' => 'ls']]],
        ['line' => [
            'type' => 'user',
            'parent_tool_use_id' => null,
            'message' => ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_search', 'content' => '...']]],
            'tool_use_result' => ['query' => 'latest PHP release', 'results' => [
                ['tool_use_id' => 'srvtoolu_1', 'content' => [
                    ['title' => 'PHP 8.5 released', 'url' => 'https://www.php.net/releases/8.5/'],
                    ['title' => 'Supported versions', 'url' => 'https://www.php.net/supported-versions.php'],
                ]],
                'PHP 8.5 is the latest release.',
            ]],
        ]],
        ...textMessageEvents('PHP 8.5 is out, see [the release](https://www.php.net/releases/8.5/).'),
    ], ['result' => 'PHP 8.5 is out.']);

    $stream = agent(tools: [(new WebSearch)->allow(['php.net'])->max(1)])->stream('Latest PHP?');
    $events = collect($stream);
    $invocation = fakeClaudeInvocation(1);

    expect($invocation['arguments'])->toContain('--permission-prompt-tool')
        ->and($invocation['arguments'][array_search('--tools', $invocation['arguments']) + 1])->toBe('WebSearch')
        ->and(array_column($invocation['permissions'], 'response'))->toBe([
            ['behavior' => 'allow', 'updatedInput' => ['query' => 'latest PHP release', 'allowed_domains' => ['php.net']]],
            ['behavior' => 'deny', 'message' => 'The limit of 1 web searches has been reached. Answer with the results you have.'],
            ['behavior' => 'deny', 'message' => 'This tool is not available.'],
        ])
        ->and($stream->text)->toBe("Let me search.\n\nPHP 8.5 is out, see [the release](https://www.php.net/releases/8.5/).")
        ->and($stream->usage->outputTokens)->toBe(10)
        ->and($stream->citations->map(fn ($citation) => [$citation->url, $citation->title])->all())->toBe([
            ['https://www.php.net/releases/8.5/', 'PHP 8.5 released'],
        ])
        ->and($events->whereInstanceOf(ProviderToolEvent::class)->map(fn ($event) => [$event->itemId, $event->status, $event->provider])->values()->all())->toBe([
            ['toolu_search', 'started', 'claude-code'],
            ['toolu_search', 'completed', 'claude-code'],
            ['toolu_search', 'result_received', 'claude-code'],
        ]);
});

it('does not let Claude use any CLI tool unless the agent enables web search', function () {
    fakeClaudeOutput(1, textMessageEvents('Hi!'), ['result' => 'Hi!']);

    agent()->prompt('Hello');

    $arguments = fakeClaudeInvocation(1)['arguments'];

    expect($arguments[array_search('--tools', $arguments) + 1])->toBe('')
        ->and($arguments)->not->toContain('--permission-prompt-tool');
});
