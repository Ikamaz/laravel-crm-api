<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Personal Access Token Expiration
    |--------------------------------------------------------------------------
    |
    | Sanctum personal access tokens do not expire by default. This application
    | applies a configurable lifetime so a lost token cannot remain valid
    | indefinitely. The value is expressed in minutes.
    |
    */

    'expiration' => (int) env('SANCTUM_TOKEN_EXPIRATION', 60 * 24 * 30),
];
