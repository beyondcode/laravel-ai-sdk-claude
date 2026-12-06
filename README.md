# Use your Claude Code subscription with the Laravel AI SDK

[![Latest Version on Packagist](https://img.shields.io/packagist/v/beyondcode/laravel-ai-sdk-claude.svg?style=flat-square)](https://packagist.org/packages/beyondcode/laravel-ai-sdk-claude)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/beyondcode/laravel-ai-sdk-claude/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/beyondcode/laravel-ai-sdk-claude/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/beyondcode/laravel-ai-sdk-claude.svg?style=flat-square)](https://packagist.org/packages/beyondcode/laravel-ai-sdk-claude)

This package adds a `claude-code` driver to the [Laravel AI SDK](https://github.com/laravel/ai). Instead of calling the Anthropic HTTP API with an API key, the driver runs every request through the [Claude Code](https://code.claude.com) CLI, authenticated with the token from `claude setup-token`. Usage counts against your Claude Pro, Max, Team, or Enterprise subscription.

> [!NOTE]
> This package never sends requests to Anthropic itself. It runs the official, unmodified Claude Code CLI (`claude -p`), which signs in with your own token. Anthropic's support article [Use the Claude Agent SDK with your Claude plan](https://support.claude.com/en/articles/15036540-use-the-claude-agent-sdk-with-your-claude-plan) confirms that `claude -p` and third-party apps draw from your subscription limits. It is meant for personal use; see [Usage policy](#usage-policy).

Your agents stay as they are. Instructions, conversation history, tools, tool approvals, middleware, streaming, structured output, and attachments all work the same way.

```php
use App\Ai\Agents\SalesCoach;

$response = (new SalesCoach)->prompt('Analyze this sales transcript...');
```

## Requirements

- PHP 8.3+ and Laravel 12 or 13 with `laravel/ai` 1.5+
- The [Claude Code CLI](https://code.claude.com/docs/en/setup) installed on the machine that runs your app and queue workers
- A Claude subscription that includes Claude Code

## Installation

Install the package via composer:

```bash
composer require beyondcode/laravel-ai-sdk-claude
```

Generate a long-lived token for your subscription. The command opens a browser to authorize and prints the token:

```bash
claude setup-token
```

Add it to your `.env` file:

```dotenv
CLAUDE_CODE_OAUTH_TOKEN=sk-ant-oat01-...

# Optional: when `claude` is not on the PATH of your web server or queue worker
CLAUDE_CODE_BINARY=/usr/local/bin/claude

# Optional: the default model, an alias such as sonnet, opus, or haiku, or a full model name
CLAUDE_CODE_MODEL=sonnet
```

## Usage

Make Claude Code the default provider in `config/ai.php`:

```php
'default' => 'claude-code',
```

Or use it for a single agent or prompt:

```php
use Laravel\Ai\Attributes\Provider;

#[Provider('claude-code')]
class SalesCoach implements Agent
{
    // ...
}

$response = (new SalesCoach)->prompt('...', provider: 'claude-code', model: 'opus');
```

### Swapping out the Anthropic provider

To route agents that already use the `anthropic` provider through your subscription, change only the driver of that provider in `config/ai.php`:

```php
'anthropic' => [
    'driver' => 'claude-code',
],
```

### Failover

When your subscription hits its usage limit, the driver throws the SDK's `RateLimitedException`, so you can fail over to the API:

```php
$response = (new SalesCoach)->prompt('...', provider: ['claude-code', 'anthropic']);
```

### Expired tokens

Tokens from `claude setup-token` are valid for one year. When Claude rejects the token because it expired, was revoked, or is invalid, the driver throws `BeyondCode\ClaudeCode\Exceptions\InvalidTokenException` and dispatches the `BeyondCode\ClaudeCode\Events\TokenRejected` event. The exception is failoverable, so an agent with a fallback provider keeps working, and the event still fires, so you can be told to renew the token:

```php
use Illuminate\Support\Facades\Event;
use BeyondCode\ClaudeCode\Events\TokenRejected;

Event::listen(function (TokenRejected $event) {
    // $event->provider, $event->exception->getMessage()
    Notification::route('mail', 'admin@example.com')->notify(new RenewClaudeToken);
});
```

### Effort

Pass Claude Code's effort level through the agent's provider options:

```php
public function providerOptions(Lab|string $provider): array
{
    return $provider === 'claude-code' ? ['effort' => 'high'] : [];
}
```

### Web search

Add the SDK's `WebSearch` provider tool to let Claude search the web with Claude Code's built-in WebSearch tool:

```php
use Laravel\Ai\Providers\Tools\WebSearch;

public function tools(): iterable
{
    return [
        (new WebSearch)->max(3)->allow(['laravel.com', 'php.net']),
    ];
}
```

No option is required. A plain `new WebSearch` lets Claude search any domain, and this package sets no limit on the number of searches.

| Option | Constructor argument | Default | Effect with this driver |
| --- | --- | --- | --- |
| `max(int $max)` | `maxSearches: ?int` | `null`, no limit | Claude may run at most this many searches per step. Further searches are denied, and Claude answers with the results it has. A step ends when Claude calls your own tools, so the count starts again after they run. |
| `allow(array $domains)` | `allowedDomains: array` | `[]`, all domains | Searches return results from these domains and their subdomains only, such as `www.php.net` for `php.net`. They replace any domains Claude picks itself. |
| `location(?string $city, ?string $region, ?string $country)` | none | no location | Ignored, because Claude Code cannot search from a location. |

The CLI asks this package for permission before each search, which is how `max()` and `allow()` are enforced.

Search progress streams as `ProviderToolEvent` events. The search results that Claude's answer links to are returned as citations, in `$response->meta->citations` and as `Citation` stream events.

### Conversation titles

When an agent that remembers conversations starts a new conversation, the Laravel AI SDK asks the same provider to write a title for it. With this driver, that is one more Claude Code CLI run per new conversation, which takes time and counts against your subscription's usage limits. To use the first words of the prompt as the title instead, add this to `config/ai.php`:

```php
'conversations' => [
    'generate_title' => false,
],
```

### Configuration

You can publish the config file with:

```bash
php artisan vendor:publish --tag="ai-sdk-claude-config"
```

These are its contents. Any of these keys can also be set on a provider entry in `config/ai.php`.

```php
return [
    'token' => env('CLAUDE_CODE_OAUTH_TOKEN'),
    'binary' => env('CLAUDE_CODE_BINARY', 'claude'),
    'models' => [
        'text' => [
            'default' => env('CLAUDE_CODE_MODEL', 'sonnet'),
            'cheapest' => 'haiku',
            'smartest' => 'opus',
        ],
    ],
];
```

## How it works

Each step of an agent run starts `claude --print` in stream-json mode:

- The CLI runs in an empty, temporary config directory with Claude Code's built-in tools, skills, settings, and MCP servers turned off, except WebSearch when your agent enables it. It behaves like a plain model, not a coding agent with access to your server.
- `ANTHROPIC_API_KEY` and other credentials Claude Code would prefer are removed from the CLI's environment, so requests always use the subscription token.
- Your agent's instructions replace Claude Code's system prompt. The conversation history is written to a temporary session that the CLI resumes.
- Your tools are offered to Claude through the CLI's in-process MCP bridge. When Claude calls them, the step ends and the Laravel AI SDK runs them, as with any other provider.

## Limitations

- Only text generation is supported, not images, audio, transcription, or embeddings.
- The CLI ignores `temperature`, `top_p`, and forced tool choices. `ToolChoice::none` is honored.
- `WebSearch` is the only supported provider tool. `WebFetch`, `FileSearch`, and other provider tools are not available yet.
- Starting the CLI adds about a second to each step.
- After tool results, the next step is started with a short "Continue." message, because the CLI needs a user message to start a turn.

## Usage policy

This package is meant for personal use: your own projects and experiments, running on your own Claude subscription. For commercial use, such as an app that serves other people, use the Laravel AI SDK's `anthropic` driver with an Anthropic API key instead. Anthropic does not allow developers to route requests through subscription credentials on behalf of their users.

See Anthropic's [Claude Code usage policy](https://code.claude.com/docs/en/legal-and-compliance#authentication-and-credential-use) and [Consumer Terms](https://www.anthropic.com/legal/consumer-terms).

## Testing

```bash
composer test
```

The tests run against a fake CLI. To also run them against the real Claude Code CLI, set your token:

```bash
CLAUDE_CODE_OAUTH_TOKEN=sk-ant-oat01-... composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Marcel Pociot](https://github.com/mpociot)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
