<?php

return [
    'year' => env('SHARP_YEAR', '2026'),

    'temp_password_prefix' => 'Sharp-',

    // SameSite of the web portal's sign-in cookie: "lax" when the portal and API share a site, "none" (HTTPS only) when they do not.
    'cookie_same_site' => env('SHARP_COOKIE_SAMESITE', 'lax'),

    // Where the web portal (Angular app) is served. A certificate's QR code opens {frontend_url}/certificate/{qr_token}, and the public check
    // page is {frontend_url}/verify/{number}: the same links the portal builds (environment.frontendBaseUrl). Set SHARP_FRONTEND_URL
    // (live: https://zelorainfotech.com/sharp/frontend). Without it, it is APP_URL with a trailing /backend or /api removed, plus /frontend.
    'frontend_url' => rtrim((string) env(
        'SHARP_FRONTEND_URL',
        preg_replace('#/(backend|api)(/.*)?$#', '', rtrim((string) env('APP_URL', ''), '/')).'/frontend',
    ), '/'),

    'avatar_palette' => [
        '#0E7A4E', '#1B9AD6', '#C2186B', '#B4531B', '#6A4CB3',
        '#0A5B39', '#9A5B00', '#0C7C87', '#33449E',
    ],
];
