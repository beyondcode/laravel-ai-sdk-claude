<?php

namespace BeyondCode\ClaudeCode;

use BeyondCode\ClaudeCode\Events\TokenRejected;
use BeyondCode\ClaudeCode\Exceptions\ClaudeCodeException;
use BeyondCode\ClaudeCode\Exceptions\InvalidTokenException;
use Generator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Files\TranscribableAudio;
use Laravel\Ai\Contracts\Gateway\Gateway;
use Laravel\Ai\Contracts\Providers\AudioProvider;
use Laravel\Ai\Contracts\Providers\EmbeddingProvider;
use Laravel\Ai\Contracts\Providers\ImageProvider;
use Laravel\Ai\Contracts\Providers\SupportsWebSearch;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Contracts\Providers\TranscriptionProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Gateway\Anthropic\Concerns\MapsAttachments;
use Laravel\Ai\Gateway\Concerns\StreamsToolInput;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Providers\Tools\WebSearch;
use Laravel\Ai\Responses\AudioResponse;
use Laravel\Ai\Responses\Data\Citation;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\ProviderToolCall;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\Data\UrlCitation;
use Laravel\Ai\Responses\EmbeddingsResponse;
use Laravel\Ai\Responses\ImageResponse;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Streaming\Events\Citation as CitationEvent;
use Laravel\Ai\Streaming\Events\ProviderToolEvent;
use Laravel\Ai\Streaming\Events\ReasoningDelta;
use Laravel\Ai\Streaming\Events\ReasoningEnd;
use Laravel\Ai\Streaming\Events\ReasoningStart;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Laravel\Ai\Streaming\Events\TextStart;
use Laravel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Laravel\Ai\ToolChoice;
use Laravel\Ai\Tools\ToolNameResolver;
use LogicException;

class ClaudeCodeGateway implements Gateway
{
    use MapsAttachments;
    use StreamsToolInput;

    /**
     * The message that asks Claude to continue once the tool results it asked for are in the history.
     */
    protected const CONTINUE_PROMPT = 'Continue.';

    public function __construct(protected Dispatcher $events) {}

    /**
     * {@inheritdoc}
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $events = $this->step('', $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout);

        foreach ($events as $event) {
            //
        }

        return $events->getReturn();
    }

    /**
     * {@inheritdoc}
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        return yield from $this->step($invocationId, $provider, $model, $instructions, $messages, $tools, $schema, $options, $timeout);
    }

    /**
     * Run one step through the Claude Code CLI, yielding stream events and returning the step's response.
     *
     * The step ends as soon as Claude finishes a message that calls the application's tools, so the
     * Laravel AI SDK can run them, ask for approval, and send their results with the next step.
     *
     * @param  array<int, Message|array<string, mixed>>  $messages
     * @param  array<int, mixed>  $tools
     * @param  array<string, Type>|null  $schema
     * @return Generator<int, mixed, mixed, StepResponse>
     */
    protected function step(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
    ): Generator {
        [$history, $prompt] = $this->splitMessages($this->mapMessages($messages));

        $output = $this->process($provider, $options)->run(
            $model,
            $instructions,
            $history,
            $prompt,
            $this->mapTools($tools, $options),
            filled($schema) ? (new ObjectSchema($schema))->toSchema() : null,
            $timeout,
            $this->argumentsFor($provider, $options),
            $this->webSearchOptions($provider, $tools, $options),
        );

        $messageId = $this->generateEventId();
        $searches = [];
        $afterSearch = false;
        $responseModel = $model;
        $text = '';
        $reasoning = '';
        $reasoningId = null;
        $textStarted = false;
        $streamStarted = false;
        $block = [];
        $toolCalls = [];
        $structured = null;
        $stopReason = null;
        $messageUsage = [];
        $usage = new TextUsage;

        foreach ($output as $message) {
            if (($message['type'] ?? null) === 'result') {
                $this->ensureSuccessful($message, $provider);

                $structured = $message['structured_output'] ?? $structured;

                break;
            }

            // The CLI runs web searches itself and reports each result as a tool result message...
            if (($message['type'] ?? null) === 'user' && blank($message['parent_tool_use_id'] ?? null)) {
                $searchId = $message['message']['content'][0]['tool_use_id'] ?? null;

                if (isset($searches[$searchId]) && is_array($message['tool_use_result'] ?? null)) {
                    $searches[$searchId]['result'] = $message['tool_use_result'];

                    yield (new ProviderToolEvent($this->generateEventId(), $searchId, 'web_search', $message['tool_use_result'], 'result_received', time(), provider: $provider->name()))->withInvocationId($invocationId);
                }

                continue;
            }

            if (($message['type'] ?? null) !== 'stream_event' || filled($message['parent_tool_use_id'] ?? null)) {
                continue;
            }

            $event = $message['event'] ?? [];
            $type = $event['type'] ?? null;

            if ($type === 'message_start') {
                $messageUsage = $event['message']['usage'] ?? [];
                $responseModel = $event['message']['model'] ?? $model;

                if (! $streamStarted) {
                    $streamStarted = true;

                    yield (new StreamStart($this->generateEventId(), $provider->name(), $responseModel, time()))->withInvocationId($invocationId);
                }
            } elseif ($type === 'content_block_start') {
                $block = [...($event['content_block'] ?? []), 'json' => ''];

                if ($this->isApplicationTool($block)) {
                    yield from $this->toolInputStart($invocationId, $block['id'] ?? null, $this->toolName($block));
                } elseif (($block['type'] ?? null) === 'tool_use' && ($block['name'] ?? null) === 'WebSearch') {
                    yield (new ProviderToolEvent($this->generateEventId(), $block['id'] ?? '', 'web_search', [], 'started', time(), provider: $provider->name()))->withInvocationId($invocationId);
                }
            } elseif ($type === 'content_block_delta') {
                $delta = $event['delta'] ?? [];

                if (($delta['type'] ?? null) === 'text_delta' && ($delta['text'] ?? '') !== '') {
                    if (! $textStarted) {
                        $textStarted = true;

                        yield (new TextStart($this->generateEventId(), $messageId, time()))->withInvocationId($invocationId);
                    }

                    // Text Claude writes after a search continues the same answer, so it starts a new paragraph...
                    $textDelta = $afterSearch && $text !== '' && ! str_ends_with($text, "\n") && ! str_starts_with($delta['text'], "\n")
                        ? "\n\n".$delta['text']
                        : $delta['text'];

                    $afterSearch = false;
                    $text .= $textDelta;

                    yield (new TextDelta($this->generateEventId(), $messageId, $textDelta, time()))->withInvocationId($invocationId);
                } elseif (($delta['type'] ?? null) === 'thinking_delta' && ($delta['thinking'] ?? '') !== '') {
                    if ($reasoningId === null) {
                        $reasoningId = $this->generateEventId();

                        yield (new ReasoningStart($this->generateEventId(), $reasoningId, time()))->withInvocationId($invocationId);
                    }

                    $reasoning .= $delta['thinking'];

                    yield (new ReasoningDelta($this->generateEventId(), $reasoningId, $delta['thinking'], time()))->withInvocationId($invocationId);
                } elseif (($delta['type'] ?? null) === 'input_json_delta') {
                    $block['json'] = ($block['json'] ?? '').($delta['partial_json'] ?? '');

                    if ($this->isApplicationTool($block)) {
                        yield from $this->toolInputDelta($invocationId, $block['id'] ?? null, $this->toolName($block), (string) ($delta['partial_json'] ?? ''));
                    }
                }
            } elseif ($type === 'content_block_stop') {
                if (($block['type'] ?? null) === 'thinking' && $reasoningId !== null) {
                    yield (new ReasoningEnd($this->generateEventId(), $reasoningId, time()))->withInvocationId($invocationId);

                    $reasoningId = null;
                }

                if (($block['type'] ?? null) === 'tool_use') {
                    $input = json_decode($block['json'] ?: '{}', true) ?: [];

                    if ($this->isApplicationTool($block)) {
                        $toolCalls[] = $toolCall = new ToolCall($block['id'], $this->toolName($block), $input, $block['id']);

                        yield (new ToolCallEvent($this->generateEventId(), $toolCall, time()))->withInvocationId($invocationId);
                    } elseif (($block['name'] ?? null) === 'StructuredOutput') {
                        $structured = $input;
                    } elseif (($block['name'] ?? null) === 'WebSearch') {
                        $searches[$block['id']] = ['input' => $input, 'result' => null];
                        $afterSearch = true;

                        yield (new ProviderToolEvent($this->generateEventId(), $block['id'], 'web_search', $input, 'completed', time(), provider: $provider->name()))->withInvocationId($invocationId);
                    }
                }

                $block = [];
            } elseif ($type === 'message_delta') {
                $stopReason = $event['delta']['stop_reason'] ?? $stopReason;
                $usage = $usage->add($this->usageFrom([...$messageUsage, ...($event['usage'] ?? [])]));
            } elseif ($type === 'message_stop' && $toolCalls !== []) {
                break;
            }
        }

        // Releasing the generator stops the CLI, which is still waiting for the tool results...
        unset($output);

        $citations = $this->citedSearchResults($searches, $text);

        foreach ($citations as $citation) {
            yield (new CitationEvent($this->generateEventId(), $messageId, $citation, time()))->withInvocationId($invocationId);
        }

        if ($textStarted) {
            yield (new TextEnd($this->generateEventId(), $messageId, time()))->withInvocationId($invocationId);
        }

        return new StepResponse(
            text: $text === '' && $structured !== null ? (string) json_encode($structured) : $text,
            toolCalls: $toolCalls,
            finishReason: $toolCalls !== [] ? FinishReason::ToolCalls : $this->finishReason($stopReason),
            usage: $usage,
            meta: new Meta($provider->name(), $responseModel, collect($citations)),
            structured: $structured,
            reasoning: $reasoning,
            providerToolCalls: array_map(
                fn (string $id, array $search): ProviderToolCall => new ProviderToolCall($id, 'web_search', $search),
                array_keys($searches),
                array_values($searches),
            ),
        );
    }

    /**
     * Get the search results the given answer links to, in the order the searches returned them.
     *
     * @param  array<string, array{input: array<string, mixed>, result: array<string, mixed>|null}>  $searches
     * @return array<int, Citation>
     */
    protected function citedSearchResults(array $searches, string $text): array
    {
        return collect($searches)
            ->flatMap(fn (array $search): array => $search['result']['results'] ?? [])
            ->filter(fn (mixed $result): bool => is_array($result))
            ->flatMap(fn (array $result): array => $result['content'] ?? [])
            ->filter(fn (mixed $link): bool => is_array($link) && filled($link['url'] ?? null) && str_contains($text, $link['url']))
            ->unique('url')
            ->map(fn (array $link): UrlCitation => new UrlCitation($link['url'], $link['title'] ?? null))
            ->values()
            ->all();
    }

    /**
     * Get the options of the web search the agent enabled, or null when Claude may not search the web.
     *
     * @param  array<int, mixed>  $tools
     * @return array<string, mixed>|null
     */
    protected function webSearchOptions(TextProvider $provider, array $tools, ?TextGenerationOptions $options): ?array
    {
        $search = collect($tools)->first(fn (mixed $tool): bool => $tool instanceof WebSearch);

        if (! $search instanceof WebSearch || ! $provider instanceof SupportsWebSearch || $options?->toolChoice?->mode === ToolChoice::none) {
            return null;
        }

        return $provider->webSearchToolOptions($search);
    }

    /**
     * Create the process that runs the CLI for the given provider.
     */
    protected function process(TextProvider $provider, ?TextGenerationOptions $options): ClaudeCodeProcess
    {
        $config = $provider->additionalConfiguration();

        if (blank($config['token'] ?? null)) {
            throw new ClaudeCodeException('No Claude Code OAuth token is configured. Run `claude setup-token` and set CLAUDE_CODE_OAUTH_TOKEN in your environment.');
        }

        return new ClaudeCodeProcess(
            $config['binary'] ?? 'claude',
            $config['token'],
            array_filter([
                'CLAUDE_CODE_MAX_OUTPUT_TOKENS' => $options?->maxTokens === null ? null : (string) $options->maxTokens,
            ]),
        );
    }

    /**
     * Get the additional CLI arguments for the agent's provider options.
     *
     * @return array<int, string>
     */
    protected function argumentsFor(TextProvider $provider, ?TextGenerationOptions $options): array
    {
        $providerOptions = $options?->providerOptions($provider->driver()) ?? [];

        return filled($providerOptions['effort'] ?? null) ? ['--effort', (string) $providerOptions['effort']] : [];
    }

    /**
     * Map the given Laravel messages to Anthropic Messages API format, which the CLI's sessions use.
     *
     * @param  array<int, Message|array<string, mixed>>  $messages
     * @return array<int, array{role: string, content: array<int, array<string, mixed>>}>
     */
    protected function mapMessages(array $messages): array
    {
        $mapped = [];

        foreach ($messages as $message) {
            $message = Message::tryFrom($message);

            $content = match ($message->role) {
                MessageRole::User => [
                    ...($message instanceof UserMessage ? $this->mapAttachments($message->attachments) : []),
                    ...$this->textBlock($message->content),
                ],
                MessageRole::Assistant => [
                    ...$this->textBlock($message->content),
                    ...($message instanceof AssistantMessage ? $message->toolCalls->map(fn (ToolCall $toolCall): array => [
                        'type' => 'tool_use',
                        'id' => $toolCall->id,
                        'name' => ClaudeCodeProcess::TOOL_PREFIX.$toolCall->name,
                        'input' => (object) $toolCall->arguments,
                    ])->all() : []),
                ],
                MessageRole::ToolResult => $message instanceof ToolResultMessage ? $message->toolResults->map(fn (ToolResult $result): array => [
                    'type' => 'tool_result',
                    'tool_use_id' => $result->id,
                    'content' => $result->text(),
                    ...($result->failed ? ['is_error' => true] : []),
                ])->values()->all() : [],
            };

            if ($content !== []) {
                $mapped[] = ['role' => $message->role === MessageRole::Assistant ? 'assistant' : 'user', 'content' => $content];
            }
        }

        return $mapped;
    }

    /**
     * Split the mapped messages into the history to resume and the content of the message that starts the turn.
     *
     * A user message starts the turn itself. Tool results stay in the history, because the CLI
     * settles tool calls left open in a resumed session before it reads the next message.
     *
     * @param  array<int, array{role: string, content: array<int, array<string, mixed>>}>  $messages
     * @return array{0: array<int, array{role: string, content: array<int, array<string, mixed>>}>, 1: array<int, array<string, mixed>>}
     */
    protected function splitMessages(array $messages): array
    {
        $last = end($messages);

        if ($last !== false && $last['role'] === 'user' && ! in_array('tool_result', array_column($last['content'], 'type'), true)) {
            array_pop($messages);

            return [$messages, $last['content']];
        }

        return [$messages, [['type' => 'text', 'text' => self::CONTINUE_PROMPT]]];
    }

    /**
     * Map the given tools to the MCP tool definitions the CLI lists.
     *
     * @param  array<int, mixed>  $tools
     * @return array<int, array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    protected function mapTools(array $tools, ?TextGenerationOptions $options): array
    {
        if ($options?->toolChoice?->mode === ToolChoice::none) {
            return [];
        }

        return collect($tools)
            ->filter(fn (mixed $tool): bool => $tool instanceof Tool)
            ->map(function (Tool $tool): array {
                $schema = $tool->schema(new JsonSchemaTypeFactory);

                return [
                    'name' => ToolNameResolver::resolve($tool),
                    'description' => (string) $tool->description(),
                    'inputSchema' => filled($schema)
                        ? (new ObjectSchema($schema))->toSchema()
                        : ['type' => 'object', 'properties' => (object) []],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Throw the matching exception when the CLI reports a failed turn.
     *
     * @param  array<string, mixed>  $result
     *
     * @throws ClaudeCodeException|RateLimitedException|ProviderOverloadedException
     */
    protected function ensureSuccessful(array $result, TextProvider $provider): void
    {
        if (! ($result['is_error'] ?? false)) {
            return;
        }

        $message = (string) ($result['result'] ?? '') ?: implode(' ', (array) ($result['errors'] ?? [])) ?: 'Unknown error.';
        $status = (int) ($result['api_error_status'] ?? 0);

        if ($status === 401) {
            $exception = new InvalidTokenException($provider->name(), $message);

            $this->events->dispatch(new TokenRejected($provider->name(), $exception));

            throw $exception;
        }

        $exception = new ClaudeCodeException('Claude Code Error: '.$message, $status);

        throw match (true) {
            $status === 429 => RateLimitedException::forProvider($provider->name(), $status, $exception),
            in_array($status, [500, 502, 503, 504, 529], true) => ProviderOverloadedException::forProvider($provider->name(), $status, $exception),
            default => $exception,
        };
    }

    /**
     * Get the text content block for the given text, if it has any.
     *
     * @return array<int, array{type: string, text: string}>
     */
    protected function textBlock(?string $text): array
    {
        return filled($text) ? [['type' => 'text', 'text' => $text]] : [];
    }

    /**
     * Determine if the given content block calls one of the application's tools.
     *
     * @param  array<string, mixed>  $block
     */
    protected function isApplicationTool(array $block): bool
    {
        return ($block['type'] ?? null) === 'tool_use' && str_starts_with($block['name'] ?? '', ClaudeCodeProcess::TOOL_PREFIX);
    }

    /**
     * Get the application's name for the tool the given content block calls.
     *
     * @param  array<string, mixed>  $block
     */
    protected function toolName(array $block): string
    {
        return Str::after($block['name'] ?? '', ClaudeCodeProcess::TOOL_PREFIX);
    }

    /**
     * Convert the usage of an Anthropic message to Laravel's text usage.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function usageFrom(array $usage): TextUsage
    {
        $cacheRead = $usage['cache_read_input_tokens'] ?? null;
        $cacheWrite = $usage['cache_creation_input_tokens'] ?? null;

        // Anthropic reports input tokens exclusive of the cache buckets...
        return new TextUsage(
            inputTokens: ($usage['input_tokens'] ?? 0) + ($cacheRead ?? 0) + ($cacheWrite ?? 0),
            outputTokens: $usage['output_tokens'] ?? 0,
            cacheReadInputTokens: $cacheRead,
            cacheWriteInputTokens: $cacheWrite,
            reasoningTokens: $usage['output_tokens_details']['thinking_tokens'] ?? null,
        );
    }

    /**
     * Map the stop reason of Claude's last message to a finish reason.
     */
    protected function finishReason(?string $stopReason): FinishReason
    {
        return match ($stopReason) {
            // The CLI's own StructuredOutput tool is the only other tool a turn can end with...
            'end_turn', 'stop_sequence', 'tool_use' => FinishReason::Stop,
            'max_tokens', 'model_context_window_exceeded' => FinishReason::Length,
            'refusal' => FinishReason::ContentFilter,
            default => FinishReason::Unknown,
        };
    }

    /**
     * Generate a lowercase UUID v7 for use as a stream event ID.
     */
    protected function generateEventId(): string
    {
        return strtolower((string) Str::uuid7());
    }

    /**
     * @throws LogicException
     */
    public function generateImage(
        ImageProvider $provider,
        string $model,
        string $prompt,
        array $attachments = [],
        ?string $size = null,
        ?string $quality = null,
        ?int $timeout = null,
        array $providerOptions = [],
    ): ImageResponse {
        throw new LogicException('Claude Code does not support image generation.');
    }

    /**
     * @throws LogicException
     */
    public function generateAudio(
        AudioProvider $provider,
        string $model,
        string $text,
        string $voice,
        ?string $instructions = null,
        int $timeout = 30,
        array $providerOptions = [],
    ): AudioResponse {
        throw new LogicException('Claude Code does not support audio generation.');
    }

    /**
     * @throws LogicException
     */
    public function generateTranscription(
        TranscriptionProvider $provider,
        string $model,
        TranscribableAudio $audio,
        ?string $language = null,
        bool $diarize = false,
        int $timeout = 30,
        array $providerOptions = [],
    ): TranscriptionResponse {
        throw new LogicException('Claude Code does not support transcription generation.');
    }

    /**
     * @throws LogicException
     */
    public function generateEmbeddings(
        EmbeddingProvider $provider,
        string $model,
        array $inputs,
        int $dimensions,
        int $timeout = 30,
        array $providerOptions = [],
    ): EmbeddingsResponse {
        throw new LogicException('Claude Code does not support embedding generation.');
    }
}
