<?php

return [
    'year' => env('SHARP_YEAR', '2026'),

    'temp_password_prefix' => 'Sharp-',

    // SameSite of the web portal's sign-in cookie: "lax" when the portal and API share a site, "none" (HTTPS only) when they do not.
    'cookie_same_site' => env('SHARP_COOKIE_SAMESITE', 'lax'),

    'avatar_palette' => [
        '#0E7A4E', '#1B9AD6', '#C2186B', '#B4531B', '#6A4CB3',
        '#0A5B39', '#9A5B00', '#0C7C87', '#33449E',
    ],
];
