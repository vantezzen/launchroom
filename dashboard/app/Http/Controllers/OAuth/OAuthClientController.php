<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Data\OAuth\RegisterClientInput;
use App\Http\Controllers\Controller;
use App\Services\OAuth\OAuthClients;
use Illuminate\Http\JsonResponse;

/**
 * Dynamic client registration (RFC 7591) for AI apps without a published
 * metadata document (docs/16 §7.7). Grants nothing and stores nothing: the
 * client id is the signed registration itself.
 */
final class OAuthClientController extends Controller
{
    public function __invoke(RegisterClientInput $input, OAuthClients $clients): JsonResponse
    {
        $client = $clients->register($input->clientName, $input->redirectUris);

        return new JsonResponse([
            'client_id' => $client->id,
            'client_id_issued_at' => now()->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES);
    }
}
