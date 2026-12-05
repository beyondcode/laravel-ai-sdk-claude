<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Claude Code OAuth Token
    |--------------------------------------------------------------------------
    |
    | The long-lived token that `claude setup-token` prints. It authenticates
    | the Claude Code CLI with your Claude subscription, so requests count
    | against your plan's usage limits instead of an API account.
    |
    */

    'token' => env('CLAUDE_CODE_OAUTH_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Claude Code Binary
    |--------------------------------------------------------------------------
    |
    | The path to the `claude` executable. Set an absolute path when your web
    | server or queue worker runs with a PATH that does not include it.
    |
    */

    'binary' => env('CLAUDE_CODE_BINARY', 'claude'),

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    |
    | Model aliases or full model names passed to `claude --model`. Aliases
    | always resolve to the latest model of that family.
    |
    */

    'models' => [
        'text' => [
            'default' => env('CLAUDE_CODE_MODEL', 'sonnet'),
            'cheapest' => 'haiku',
            'smartest' => 'opus',
        ],
    ],

];
