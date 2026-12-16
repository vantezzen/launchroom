<?php

declare(strict_types=1);

namespace App\Http\OAuth;

use App\Exceptions\OAuthError;
use App\Http\Routing\RouteFamily;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Errors of the OAuth endpoints apps call (docs/16 §7.7): `{"error",
 * "error_description"}` (RFC 6749 §5.2), never internals. The consent page
 * is a dashboard page and answers its own errors.
 */
final class OAuthExceptionRenderer
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->dontReport([OAuthError::class]);

        $exceptions->render(static fn (Throwable $e, Request $request): ?JsonResponse => RouteFamily::of($request) === RouteFamily::OAuth ? self::render($e) : null);
    }

    private static function render(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof OAuthError => self::error($e->status, $e->errorCode, $e->getMessage()),
            $e instanceof ValidationException => self::error(400, 'invalid_request', $e->getMessage()),
            $e instanceof HttpExceptionInterface => self::http($e),
            default => self::error(500, 'server_error', 'Something went wrong on the server. It has been logged.'),
        };
    }

    private static function http(HttpExceptionInterface $e): JsonResponse
    {
        /** @var array<string, string> $headers */
        $headers = $e->getHeaders();
        $status = $e->getStatusCode();

        return match (true) {
            $status === 429 => self::error(429, 'temporarily_unavailable', 'Too many requests. Wait a moment and try again.', $headers),
            $status >= 500 => self::error($status, 'server_error', 'Something went wrong on the server.', $headers),
            default => self::error($status, 'invalid_request', 'The request could not be handled.', $headers),
        };
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function error(int $status, string $code, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'error_description' => $message], $status, [...$headers, 'Cache-Control' => 'no-store']);
    }
}
