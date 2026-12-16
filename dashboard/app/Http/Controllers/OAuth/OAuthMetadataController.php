<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Services\OAuth\OAuthEndpoints;
use Illuminate\Http\JsonResponse;

/**
 * How an AI app finds its way from `/mcp` to the sign-in (docs/16 §7.7).
 */
final class OAuthMetadataController extends Controller
{
    public function protectedResource(OAuthEndpoints $endpoints): JsonResponse
    {
        return $this->document($endpoints->protectedResource());
    }

    public function authorizationServer(OAuthEndpoints $endpoints): JsonResponse
    {
        return $this->document($endpoints->authorizationServer());
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function document(array $document): JsonResponse
    {
        return new JsonResponse($document, 200, ['Cache-Control' => 'public, max-age=300'], JSON_UNESCAPED_SLASHES);
    }
}
