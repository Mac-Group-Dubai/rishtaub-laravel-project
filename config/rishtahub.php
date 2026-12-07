<?php

return [
    // Where the website lives. Used to send people back after they verify their email.
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:8080'),

    // true  = like the live site: register sends a verification email, no token until the link is clicked.
    // false = register verifies the email itself and returns a token (handy for local testing and Postman).
    'require_email_verification' => (bool) env('REQUIRE_EMAIL_VERIFICATION', true),

    // Tries per minute per IP on register and login. 5 on a server. Raise it in a local .env (for example 1000)
    // to run the whole Postman collection without waiting.
    'auth_attempts' => (int) env('AUTH_RATE_LIMIT', 5),
];
