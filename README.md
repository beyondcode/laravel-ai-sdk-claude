# Use your Claude Code subscription with the Laravel AI SDK

[![Latest Version on Packagist](https://img.shields.io/packagist/v/mpociot/laravel-ai-sdk-claude.svg?style=flat-square)](https://packagist.org/packages/mpociot/laravel-ai-sdk-claude)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/mpociot/laravel-ai-sdk-claude/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/mpociot/laravel-ai-sdk-claude/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/mpociot/laravel-ai-sdk-claude.svg?style=flat-square)](https://packagist.org/packages/mpociot/laravel-ai-sdk-claude)

This package adds a `claude-code` driver to the [Laravel AI SDK](https://github.com/laravel/ai). Instead of calling the Anthropic HTTP API with an API key, the driver runs every request through the [Claude Code](https://code.claude.com) CLI, authenticated with the token from `claude setup-token`. Usage counts against your Claude Pro, Max, Team, or Enterprise subscription.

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
composer require mpociot/laravel-ai-sdk-claude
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

Tokens from `claude setup-token` are valid for one year. When Claude rejects the token because it expired, was revoked, or is invalid, the driver throws `Mpociot\ClaudeCode\Exceptions\InvalidTokenException` and dispatches the `Mpociot\ClaudeCode\Events\TokenRejected` event. The exception is failoverable, so an agent with a fallback provider keeps working, and the event still fires, so you can be told to renew the token:

```php
use Illuminate\Support\Facades\Event;
use Mpociot\ClaudeCode\Events\TokenRejected;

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

- The CLI runs in an empty, temporary config directory with Claude Code's built-in tools, skills, settings, and MCP servers turned off. It behaves like a plain model, not a coding agent with access to your server.
- `ANTHROPIC_API_KEY` and other credentials Claude Code would prefer are removed from the CLI's environment, so requests always use the subscription token.
- Your agent's instructions replace Claude Code's system prompt. The conversation history is written to a temporary session that the CLI resumes.
- Your tools are offered to Claude through the CLI's in-process MCP bridge. When Claude calls them, the step ends and the Laravel AI SDK runs them, as with any other provider.

## Limitations

- Only text generation is supported, not images, audio, transcription, or embeddings.
- The CLI ignores `temperature`, `top_p`, and forced tool choices. `ToolChoice::none` is honored.
- Provider tools such as `WebSearch` and `WebFetch` are not available yet.
- Starting the CLI adds about a second to each step.
- After tool results, the next step is started with a short "Continue." message, because the CLI needs a user message to start a turn.

Make sure your use of your subscription complies with Anthropic's terms.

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
