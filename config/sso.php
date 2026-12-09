<?php

return [
    'issuer' => env('SSO_TENANT'),
    'audience' => env('SSO_AUDIENCE'),
    'origins' => array_values(array_filter(array_map(fn ($origin) => rtrim(trim($origin), '/'), explode(',', (string) env('SSO_ORIGIN'))))),
    'public_keys' => array_filter(explode(',', (string) env('SSO_PUBLIC_KEYS'))),
    'email_column' => 'email',
];
