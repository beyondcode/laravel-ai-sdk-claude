<?php

namespace BeyondCode\ClaudeCode;

use BeyondCode\ClaudeCode\Exceptions\ClaudeCodeException;
use Generator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Runs one turn of the Claude Code CLI in headless stream-json mode.
 *
 * Every run starts from an empty, throwaway config directory, so the user's own Claude Code
 * settings, memory, hooks, and MCP servers never leak into a request. Earlier messages are
 * written to a session file in that directory and resumed, because each user message sent
 * on stdin starts a new turn. The application's tools are served over the CLI's in-process
 * MCP bridge; calls to them are left unanswered so the caller can end the step and let the
 * Laravel AI SDK run them.
 */
class ClaudeCodeProcess
{
    /**
     * The name of the MCP server that exposes the application's tools to the CLI.
     */
    public const MCP_SERVER = 'laravel';

    /**
     * The prefix the CLI gives the names of the application's tools.
     */
    public const TOOL_PREFIX = 'mcp__'.self::MCP_SERVER.'__';

    /**
     * Create a new process instance.
     *
     * @param  array<string, string|false>  $environment
     */
    public function __construct(
        protected string $binary,
        protected string $token,
        protected array $environment = [],
    ) {}

    /**
     * Run the turn and yield each message the CLI prints, except control requests, which are answered here.
     *
     * @param  array<int, array{role: string, content: array<int, array<string, mixed>>}>  $history  Earlier messages, in Anthropic Messages API format.
     * @param  array<int, array<string, mixed>>  $prompt  The content blocks of the user message that starts the turn.
     * @param  array<int, array{name: string, description: string, inputSchema: array<string, mixed>}>  $tools
     * @param  array<string, mixed>|null  $schema  The JSON schema the final answer must follow.
     * @param  array{allowed_domains?: array<int, string>, max_uses?: int}|null  $webSearch  Enables Claude Code's WebSearch tool, limited by these options.
     * @param  array<int, string>  $arguments  Additional CLI arguments.
     * @return Generator<int, array<string, mixed>>
     *
     * @throws ClaudeCodeException
     */
    public function run(
        string $model,
        ?string $instructions,
        array $history,
        array $prompt,
        array $tools = [],
        ?array $schema = null,
        ?int $timeout = null,
        array $arguments = [],
        ?array $webSearch = null,
    ): Generator {
        $directory = $this->makeTemporaryDirectory();
        $input = new InputStream;
        $process = null;

        try {
            File::put($directory.'/system-prompt.txt', (string) $instructions);

            $command = [
                $this->binary,
                '--print',
                '--input-format', 'stream-json',
                '--output-format', 'stream-json',
                '--verbose',
                '--include-partial-messages',
                // The CLI omits the text of Claude's thinking unless it is asked for summaries...
                '--thinking-display', 'summarized',
                '--model', $model,
                '--system-prompt-file', $directory.'/system-prompt.txt',
                '--tools', $webSearch === null ? '' : 'WebSearch',
                '--setting-sources', '',
                '--strict-mcp-config',
                '--disable-slash-commands',
                '--no-session-persistence',
            ];

            if ($history !== []) {
                array_push($command, '--resume', $this->writeSession($directory, $history));
            }

            // Each web search then asks this process for permission, which enforces the search options...
            if ($webSearch !== null) {
                array_push($command, '--permission-prompt-tool', 'stdio');
            }

            if ($tools !== []) {
                array_push(
                    $command,
                    '--mcp-config', (string) json_encode(['mcpServers' => [self::MCP_SERVER => ['type' => 'sdk', 'name' => self::MCP_SERVER]]]),
                    '--allowedTools', 'mcp__'.self::MCP_SERVER,
                );
            }

            if ($schema !== null) {
                array_push($command, '--json-schema', (string) json_encode($schema));
            }

            $process = new Process(
                [...$command, ...$arguments],
                $directory.'/work',
                $this->environmentFor($directory),
                $input,
                $timeout,
            );

            $process->start();

            $this->send($input, ['type' => 'control_request', 'request_id' => (string) Str::uuid(), 'request' => ['subtype' => 'initialize']]);
            $this->send($input, ['type' => 'user', 'message' => ['role' => 'user', 'content' => $prompt], 'parent_tool_use_id' => null]);

            $buffer = '';
            $errorOutput = '';
            $finished = false;
            $searches = 0;

            foreach ($process->getIterator() as $type => $chunk) {
                if ($type === Process::ERR) {
                    $errorOutput .= $chunk;

                    continue;
                }

                $buffer .= $chunk;

                while (($end = strpos($buffer, "\n")) !== false) {
                    $message = json_decode(substr($buffer, 0, $end), true);
                    $buffer = substr($buffer, $end + 1);

                    if (! is_array($message)) {
                        continue;
                    }

                    if (($message['type'] ?? null) === 'control_request') {
                        if (($message['request']['subtype'] ?? null) === 'can_use_tool') {
                            $this->answerPermissionRequest($input, $message, $webSearch, $searches);
                        } else {
                            $this->answer($input, $message, $tools);
                        }

                        continue;
                    }

                    // The CLI waits for another user message after each turn, so closing stdin lets it exit...
                    if (($message['type'] ?? null) === 'result') {
                        $finished = true;

                        $input->close();
                    }

                    yield $message;
                }
            }

            if (! $finished) {
                throw new ClaudeCodeException(sprintf(
                    'The Claude Code CLI exited with code %s before finishing the turn: %s',
                    $process->getExitCode() ?? 'unknown',
                    trim($errorOutput) ?: 'no error output',
                ));
            }
        } catch (ProcessTimedOutException $exception) {
            throw new ClaudeCodeException("The Claude Code CLI did not finish within {$timeout} seconds.", previous: $exception);
        } finally {
            $input->close();

            if ($process?->isRunning()) {
                $process->stop(0);
            }

            File::deleteDirectory($directory);
        }
    }

    /**
     * Write the given messages to a session file the CLI can resume, returning the session's ID.
     *
     * @param  array<int, array{role: string, content: array<int, array<string, mixed>>}>  $history
     */
    protected function writeSession(string $directory, array $history): string
    {
        $sessionId = (string) Str::uuid();
        $workingDirectory = $directory.'/work';

        // The CLI looks sessions up under the working directory's path with every other character replaced by a dash...
        $projectDirectory = $directory.'/config/projects/'.preg_replace('/[^a-zA-Z0-9]/', '-', $workingDirectory);

        File::ensureDirectoryExists($projectDirectory);

        $lines = [];
        $parentUuid = null;

        foreach ($history as $message) {
            $uuid = (string) Str::uuid();

            $lines[] = json_encode([
                'parentUuid' => $parentUuid,
                'isSidechain' => false,
                'type' => $message['role'],
                'message' => $message,
                'uuid' => $uuid,
                'timestamp' => now()->toISOString(),
                'sessionId' => $sessionId,
                'cwd' => $workingDirectory,
                'userType' => 'external',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

            $parentUuid = $uuid;
        }

        File::put($projectDirectory.'/'.$sessionId.'.jsonl', implode("\n", $lines)."\n");

        return $sessionId;
    }

    /**
     * Allow a web search within the given options, and deny any other tool the CLI asks to use.
     *
     * @param  array<string, mixed>  $message
     * @param  array{allowed_domains?: array<int, string>, max_uses?: int}|null  $webSearch
     */
    protected function answerPermissionRequest(InputStream $input, array $message, ?array $webSearch, int &$searches): void
    {
        $request = $message['request'];
        $toolInput = (array) ($request['input'] ?? []);

        $denial = match (true) {
            ($request['tool_name'] ?? null) !== 'WebSearch' || $webSearch === null => 'This tool is not available.',
            isset($webSearch['max_uses']) && $searches >= $webSearch['max_uses'] => "The limit of {$webSearch['max_uses']} web searches has been reached. Answer with the results you have.",
            default => null,
        };

        if ($denial === null) {
            $searches++;

            // The CLI rejects a search that sets both lists, so the application's allow list replaces any block list Claude chose...
            if (($allowedDomains = $webSearch['allowed_domains'] ?? []) !== []) {
                $toolInput = [...array_diff_key($toolInput, ['blocked_domains' => true]), 'allowed_domains' => $allowedDomains];
            }
        }

        $this->send($input, ['type' => 'control_response', 'response' => [
            'subtype' => 'success',
            'request_id' => $message['request_id'] ?? null,
            'response' => $denial === null
                ? ['behavior' => 'allow', 'updatedInput' => (object) $toolInput]
                : ['behavior' => 'deny', 'message' => $denial],
        ]]);
    }

    /**
     * Answer a control request from the CLI.
     *
     * @param  array<string, mixed>  $message
     * @param  array<int, array<string, mixed>>  $tools
     */
    protected function answer(InputStream $input, array $message, array $tools): void
    {
        $request = $message['request'] ?? [];

        if (($request['subtype'] ?? null) !== 'mcp_message') {
            $this->send($input, ['type' => 'control_response', 'response' => [
                'subtype' => 'error',
                'request_id' => $message['request_id'] ?? null,
                'error' => 'Unsupported control request ['.($request['subtype'] ?? 'unknown').'].',
            ]]);

            return;
        }

        $rpc = $request['message'] ?? [];

        // Tool calls stay unanswered: the step ends with them, and the Laravel AI SDK runs the tools...
        if (($rpc['method'] ?? null) === 'tools/call') {
            return;
        }

        $result = match ($rpc['method'] ?? null) {
            'initialize' => [
                'protocolVersion' => $rpc['params']['protocolVersion'] ?? '2025-06-18',
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => ['name' => self::MCP_SERVER, 'version' => '1.0.0'],
            ],
            'tools/list' => ['tools' => $tools],
            default => (object) [],
        };

        $this->send($input, ['type' => 'control_response', 'response' => [
            'subtype' => 'success',
            'request_id' => $message['request_id'] ?? null,
            'response' => ['mcp_response' => ['jsonrpc' => '2.0', 'id' => $rpc['id'] ?? null, 'result' => $result]],
        ]]);
    }

    /**
     * Get the environment the CLI runs with.
     *
     * @return array<string, string|false>
     */
    protected function environmentFor(string $directory): array
    {
        return [
            // Credentials Claude Code prefers over the OAuth token are removed so requests are billed to the subscription...
            'ANTHROPIC_API_KEY' => false,
            'ANTHROPIC_AUTH_TOKEN' => false,
            'CLAUDE_CODE_USE_BEDROCK' => false,
            'CLAUDE_CODE_USE_VERTEX' => false,
            'CLAUDE_CODE_USE_FOUNDRY' => false,
            ...$this->environment,
            'CLAUDE_CODE_OAUTH_TOKEN' => $this->token,
            'CLAUDE_CONFIG_DIR' => $directory.'/config',
        ];
    }

    /**
     * Write a message to the CLI's stdin.
     *
     * @param  array<string, mixed>  $message
     */
    protected function send(InputStream $input, array $message): void
    {
        $input->write(json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }

    /**
     * Create an empty directory holding the CLI's config, working directory, and session for one run.
     */
    protected function makeTemporaryDirectory(): string
    {
        $directory = (string) realpath(sys_get_temp_dir()).'/claude-code-'.Str::random(16);

        File::ensureDirectoryExists($directory.'/work');
        File::ensureDirectoryExists($directory.'/config');

        return $directory;
    }
}
