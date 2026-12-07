<?php

return [
    /*
     * Requests per minute allowed for authenticated API traffic. Keyed per user
     * so one heavy client cannot consume the budget of a colleague behind the
     * same office NAT address.
     */
    'authenticated_per_minute' => env('API_RATE_LIMIT_AUTHENTICATED', 120),

    /*
     * Login attempts per minute, keyed by email plus IP. Keying on email alone
     * would let anyone lock a colleague out; keying on IP alone would let one
     * shared NAT address block every user behind it.
     *
     * E2E_LOGIN_ATTEMPTS keeps the existing E2E contract that raises the limit
     * so the browser suite is not throttled while signing in repeatedly.
     */
    'login_per_minute' => env('E2E_LOGIN_ATTEMPTS') !== null
        ? (int) env('E2E_LOGIN_ATTEMPTS')
        : (int) env('API_RATE_LIMIT_LOGIN', 5),
];
