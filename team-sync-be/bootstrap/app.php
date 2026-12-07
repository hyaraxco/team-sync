<?php

use App\Helpers\ResponseHelper;
use App\Http\Middleware\EnsureIdempotentRequest;
use App\Http\Middleware\EnsureProjectMembership;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'idempotent' => EnsureIdempotentRequest::class,
            'project.member' => EnsureProjectMembership::class,
        ]);

        // This is an API-only Laravel app — there is no 'login' web route.
        // Override the default Authenticate redirect so it never tries to call
        // route('login'). Returning null causes Laravel to throw AuthenticationException
        // and the renderer below converts it to a JSON 401 response.
        $middleware->redirectGuestsTo(fn (Request $request) => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return ResponseHelper::jsonResponse(false, 'Unauthenticated.', null, 401);
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if ($request->expectsJson()) {
                return ResponseHelper::jsonResponse(false, 'Resource not found.', null, 404);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return ResponseHelper::jsonResponse(false, 'Route not found.', null, 404);
            }
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if ($request->expectsJson()) {
                return ResponseHelper::jsonResponse(false, 'Forbidden.', null, 403);
            }
        });

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return ResponseHelper::jsonResponse(false, 'Too many requests. Please try again later.', null, 429)
                    ->withHeaders($e->getHeaders());
            }
        });
    })->create();
