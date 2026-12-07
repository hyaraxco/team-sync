<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseHelper;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replay-safe writes for the "Idempotency-Key" request header.
 *
 * A client that retries a POST because the network dropped must not create a
 * second record. The first response is cached under the key and replayed, and a
 * key reused with a different payload is rejected instead of silently
 * overwriting the original answer.
 *
 * Requests without the header pass straight through, so nothing changes for
 * existing clients.
 */
class EnsureIdempotentRequest
{
    private const TTL_MINUTES = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '') {
            return $next($request);
        }

        if (strlen($key) > 255) {
            return ResponseHelper::jsonResponse(false, 'Idempotency-Key must be 255 characters or fewer.', null, 422);
        }

        $user = $request->user();
        $cacheKey = 'idempotency:'.sha1(implode('|', [
            $user?->id ?? 'guest',
            $request->method(),
            $request->path(),
            $key,
        ]));
        $fingerprint = sha1($request->getContent());

        // Two concurrent requests with one key both miss the cache; the lock
        // makes the second wait and replay instead of writing twice.
        $lock = Cache::lock($cacheKey.':lock', 10);
        $lock->block(10);

        try {
            $stored = Cache::get($cacheKey);

            if ($stored !== null) {
                if ($stored['fingerprint'] !== $fingerprint) {
                    return ResponseHelper::jsonResponse(
                        false,
                        'This Idempotency-Key was already used with a different request body.',
                        null,
                        409
                    );
                }

                return response($stored['body'], $stored['status'])
                    ->withHeaders($stored['headers'])
                    ->header('Idempotent-Replayed', 'true');
            }

            $response = $next($request);

            // Only successful writes are worth replaying. A validation error or
            // server fault must stay retryable with the same key.
            if ($response->getStatusCode() < 400) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'headers' => $response->headers->all(),
                    'body' => $response->getContent(),
                ], now()->addMinutes(self::TTL_MINUTES));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
