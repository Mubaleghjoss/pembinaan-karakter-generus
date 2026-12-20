<?php

use App\Exceptions\BusinessException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Set timezone to Indonesia (Asia/Jakarta) - UTC+7
// Force set timezone directly since env() may not be available during bootstrap
date_default_timezone_set('Asia/Jakarta');

return Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        \App\Providers\RepositoryServiceProvider::class,
        \App\Providers\ServiceLayerServiceProvider::class,
        \App\Providers\RateLimitServiceProvider::class,
        \App\Providers\SettingsServiceProvider::class,
        \App\Providers\BladeServiceProvider::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: ['127.0.0.1']);

        $middleware->alias([
            'role.permission' => \App\Http\Middleware\RolePermission::class,
            'sanitize' => \App\Http\Middleware\SanitizeInput::class,
            'auth.siswa' => \App\Http\Middleware\AuthenticateSiswa::class,
            'auth.ortu' => \App\Http\Middleware\AuthenticateOrtu::class,
            'pamong.permission' => \App\Http\Middleware\CheckPamongPermission::class,
            'log.pamong' => \App\Http\Middleware\LogPamongActivity::class,
            'admin.only' => \App\Http\Middleware\EnsureAdminUser::class,
            'guru.profile' => \App\Http\Middleware\EnsureTeacherPortalAccess::class,
            'guru.password' => \App\Http\Middleware\EnsureTeacherPasswordChanged::class,
            'abilities' => \Laravel\Sanctum\Http\Middleware\CheckAbilities::class,
            'ability' => \Laravel\Sanctum\Http\Middleware\CheckForAnyAbility::class,
        ]);

        // Apply sanitize middleware to all API routes
        $middleware->api(append: [
            \App\Http\Middleware\RestrictGuruApi::class,
            \App\Http\Middleware\SanitizeInput::class,
        ]);

        // Update last_login_at once per day for authenticated web users
        $middleware->web(append: [
            \App\Http\Middleware\UpdateLastActivity::class,
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\RestrictGuruToPortal::class,
        ]);
        
        // Exclude QR scan endpoint from CSRF verification (public endpoint)
        $middleware->validateCsrfTokens(except: [
            'qr/scan',
            'api/*',
            'security/csp-report',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Use respond() to handle all API exceptions in one place
        $exceptions->respond(function ($response, Throwable $e, Request $request) {
            // Race or retired identity on a legacy writer: never expose SQL or bindings.
            if ($e instanceof \Illuminate\Database\QueryException
                && str_contains($e->errorInfo[2] ?? '', 'reserved student login')) {
                $message = 'Identitas sudah digunakan atau dicadangkan.';
                return $request->expectsJson() || $request->is('api/*')
                    ? response()->json(['success' => false, 'message' => $message], 422)
                    : back()->withErrors(['identity' => $message]);
            }
            // Only handle API requests
            if (! $request->expectsJson() && ! $request->is('api/*')) {
                return $response;
            }

            // Handle ValidationException
            if ($e instanceof ValidationException) {
                return response()->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $e->errors(),
                ], 422);
            }

            // Handle ModelNotFoundException
            if ($e instanceof ModelNotFoundException) {
                $modelName = class_basename($e->getModel());

                return response()->json([
                    'success' => false,
                    'error' => 'Not found',
                    'message' => "{$modelName} tidak ditemukan",
                    'code' => 'NOT_FOUND',
                ], 404);
            }

            // Handle NotFoundHttpException (for route not found)
            if ($e instanceof NotFoundHttpException) {
                return response()->json([
                    'success' => false,
                    'error' => 'Not found',
                    'message' => 'Resource tidak ditemukan',
                    'code' => 'NOT_FOUND',
                ], 404);
            }

            // Handle AuthenticationException
            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized',
                    'message' => 'Autentikasi diperlukan',
                    'code' => 'UNAUTHORIZED',
                ], 401);
            }

            // Handle authorization failures, including Sanctum abilities.
            if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
                $previous = $e->getPrevious();
                $missingAbility = $e instanceof MissingAbilityException
                    || $previous instanceof MissingAbilityException;

                return response()->json([
                    'success' => false,
                    'error' => 'Forbidden',
                    'message' => $missingAbility ? 'Invalid ability provided.' : 'Akses ditolak',
                    'code' => 'FORBIDDEN',
                ], 403);
            }

            if ($e instanceof MissingAbilityException) {
                return response()->json([
                    'success' => false,
                    'error' => 'Forbidden',
                    'message' => 'Token tidak memiliki akses chat mobile.',
                    'code' => 'MISSING_ABILITY',
                ], 403);
            }

            // Handle BusinessException
            if ($e instanceof BusinessException) {
                $responseData = [
                    'success' => false,
                    'error' => $e->getMessage(),
                    'code' => $e->getErrorCode(),
                ];

                $additionalData = $e->getAdditionalData();
                if (! empty($additionalData)) {
                    $responseData = array_merge($responseData, $additionalData);
                }

                return response()->json($responseData, $e->getHttpStatus());
            }

            // Preserve HTTP status for controller aborts not covered above.
            if ($e instanceof HttpExceptionInterface) {
                $isServerError = $e->getStatusCode() >= 500;
                $message = $isServerError && app()->environment('production')
                    ? 'Terjadi kesalahan pada server'
                    : $e->getMessage();

                return response()->json([
                    'success' => false,
                    'error' => $e->getStatusCode() === 403 ? 'Forbidden' : 'HTTP error',
                    'message' => $message,
                    'code' => $e->getStatusCode() === 403 ? 'FORBIDDEN' : 'HTTP_ERROR',
                ], $e->getStatusCode(), $e->getHeaders());
            }

            // Handle generic exceptions (production mode)
            if (app()->environment('production')) {
                return response()->json([
                    'success' => false,
                    'error' => 'Server error',
                    'message' => 'Terjadi kesalahan pada server',
                    'code' => 'SERVER_ERROR',
                ], 500);
            }

            // Di development, tampilkan detail error
            return response()->json([
                'success' => false,
                'error' => 'Server error',
                'message' => $e->getMessage(),
                'code' => 'SERVER_ERROR',
                'trace' => $e->getTrace(),
            ], 500);
        });
    })->create();
