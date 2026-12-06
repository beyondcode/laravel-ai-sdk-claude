# Changelog

All notable changes to `laravel-ai-sdk-claude` will be documented in this file.

## v0.1.0 - 2026-12-06

First release of the `claude-code` driver for the [Laravel AI SDK](https://github.com/laravel/ai). It runs your agents through the Claude Code CLI, using the subscription token from `claude setup-token`, instead of the Anthropic API.

- Text generation and streaming, with instructions, conversation history, and remembered conversations
- Your agent's tools, served to Claude over the CLI's MCP bridge, including tool approvals
- Structured output and Claude's reasoning
- Image and document attachments
- Web search with the SDK's `WebSearch` tool, with `max()` and `allow()` enforced and linked results returned as citations
- Failover: rate limits, overloads, and rejected tokens throw the SDK's failoverable exceptions
- A `TokenRejected` event when Claude rejects an expired, revoked, or invalid token

Requires PHP 8.3+, Laravel 12 or 13, `laravel/ai` ^1.5, and the Claude Code CLI.
