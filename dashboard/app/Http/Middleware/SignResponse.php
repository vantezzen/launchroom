<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Crypto\Signer;
use App\Services\Daemon\ResponseBinding;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Adds `X-LR-Signature: kid=…, sig=…` to every 2xx daemon response with a
 * body (protocol/SIGNING.md §3). Bodiless (204/304) and error responses are
 * not signed; the daemon never acts on them.
 *
 * When launchroomd asked for response binding (§3.1, every current
 * version), the signature covers the bound message: the request it answers
 * (method, path, query, keyid, nonce) plus the exact body bytes, so it is
 * valid for nothing else. Older launchroomd versions get the body alone,
 * and only for JSON documents the dashboard rendered: bytes someone else
 * chose (a transfer chunk) are never signed that way, so the key never
 * signs a document an uploader wrote (PROTOCOL-1).
 *
 * The move receiver (routes/moves.php, scope MOVE) is not launchroomd: its
 * answers are `kind: launchroom-move/1` documents and hand-over chunks the
 * dashboard sealed itself, signed over the body as the new machine expects
 * (docs/14 §13.4).
 *
 * Must stay the outermost middleware of the daemon group so nothing changes
 * the body after it is signed.
 */
final readonly class SignResponse
{
    public const string DAEMON = 'daemon';

    public const string MOVE = 'move';

    public function __construct(
        private Signer $signer,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $scope = self::DAEMON): Response
    {
        $response = $next($request);

        if (! $response->isSuccessful()
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse) {
            return $response;
        }

        $body = $response->getContent();

        if (! is_string($body) || $body === '') {
            return $response;
        }

        if ($scope === self::MOVE) {
            $response->headers->set(Signer::HEADER, $this->signer->signatureHeader($body));

            return $response;
        }

        $binding = AuthenticateDaemon::responseBinding($request);

        if ($binding instanceof ResponseBinding) {
            $response->headers->set(Signer::HEADER, $this->signer->boundSignatureHeader($binding, $body));
            $response->headers->set(ResponseBinding::HEADER, ResponseBinding::V1);
        } elseif ($this->isJsonDocument($response, $body)) {
            $response->headers->set(Signer::HEADER, $this->signer->signatureHeader($body));
        }

        return $response;
    }

    private function isJsonDocument(Response $response, string $body): bool
    {
        return str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')
            && str_starts_with($body, '{');
    }
}
