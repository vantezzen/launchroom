<?php

declare(strict_types=1);

namespace App\Support\OAuth;

/**
 * An app that asks for access over OAuth (docs/16 §7.7). Its name is its own
 * claim. `publishedBy` is the host that serves its metadata document, the
 * one thing launchroom checked; null for an app that registered itself.
 */
final readonly class OAuthClient
{
    /**
     * @param  non-empty-list<string>  $redirectUris
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $redirectUris,
        public ?string $publishedBy = null,
    ) {}

    public function allows(string $redirectUri): bool
    {
        return RedirectUri::isAllowed($redirectUri)
            && array_any($this->redirectUris, static fn (string $registered): bool => RedirectUri::matches($registered, $redirectUri));
    }
}
