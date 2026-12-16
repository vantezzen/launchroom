<?php

declare(strict_types=1);

namespace App\Data\OAuth;

use App\Enums\ApiAbility;
use App\Support\OAuth\AuthorizationRequest;
use App\Support\OAuth\RedirectUri;
use App\Support\Origin;
use Spatie\LaravelData\Data;

/**
 * An AI app's sign-in as the consent page shows it. The name is the app's
 * own claim; where the answer goes is checked. Exactly one of
 * `returnsToHost`, `returnsToScheme` and `returnsToThisComputer` is set.
 */
final class AppSignInData extends Data
{
    /**
     * @param  list<ApiAbility>  $suggestedAbilities  asked for and part of the Deploy preset, so preselected
     * @param  list<ApiAbility>  $requestedAbilities  asked for, only mentioned
     */
    public function __construct(
        public string $name,
        /** The host that publishes the app's metadata; null when it registered itself. */
        public ?string $publishedBy,
        public ?string $returnsToHost,
        public ?string $returnsToScheme,
        public bool $returnsToThisComputer,
        public array $suggestedAbilities,
        public array $requestedAbilities,
    ) {}

    public static function for(AuthorizationRequest $request): self
    {
        $uri = $request->redirectUri;
        $loopback = RedirectUri::isLoopback($uri);
        $web = ! $loopback && Origin::isHttps($uri);
        $defaults = ApiAbility::defaults();

        return new self(
            name: $request->client->name,
            publishedBy: $request->client->publishedBy,
            returnsToHost: $web ? Origin::host($uri) : null,
            returnsToScheme: $loopback || $web ? null : strtolower((string) parse_url($uri, PHP_URL_SCHEME)),
            returnsToThisComputer: $loopback,
            suggestedAbilities: array_values(array_filter($request->requested, static fn (ApiAbility $ability): bool => in_array($ability, $defaults, true))),
            requestedAbilities: array_values(array_filter($request->requested, static fn (ApiAbility $ability): bool => ! in_array($ability, $defaults, true))),
        );
    }
}
