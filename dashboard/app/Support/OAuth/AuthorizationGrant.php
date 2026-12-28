<?php

declare(strict_types=1);

namespace App\Support\OAuth;

use App\Enums\ApiAbility;

/**
 * What a person approved, kept behind an authorization code until the app
 * exchanges it: the token to create and what the exchange must prove.
 */
final readonly class AuthorizationGrant
{
    /**
     * @param  list<ApiAbility>  $abilities
     */
    public function __construct(
        public string $clientId,
        public string $clientName,
        public string $redirectUri,
        public string $codeChallenge,
        public int $userId,
        public int $sessionEpoch,
        public int $teamId,
        public array $abilities,
        public bool $fullAccess,
        public int $expiresInDays,
        public ?string $ip,
        public ?string $userAgent,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientName' => $this->clientName,
            'redirectUri' => $this->redirectUri,
            'codeChallenge' => $this->codeChallenge,
            'userId' => $this->userId,
            'sessionEpoch' => $this->sessionEpoch,
            'teamId' => $this->teamId,
            'abilities' => array_map(static fn (ApiAbility $ability): string => $ability->value, $this->abilities),
            'fullAccess' => $this->fullAccess,
            'expiresInDays' => $this->expiresInDays,
            'ip' => $this->ip,
            'userAgent' => $this->userAgent,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $stored
     */
    public static function fromArray(array $stored): ?self
    {
        $abilities = is_array($stored['abilities'] ?? null) ? $stored['abilities'] : [];

        if (! is_string($stored['clientId'] ?? null)
            || ! is_string($stored['clientName'] ?? null)
            || ! is_string($stored['redirectUri'] ?? null)
            || ! is_string($stored['codeChallenge'] ?? null)
            || ! is_int($stored['userId'] ?? null)
            || ! is_int($stored['sessionEpoch'] ?? null)
            || ! is_int($stored['teamId'] ?? null)
            || ! is_int($stored['expiresInDays'] ?? null)) {
            return null;
        }

        return new self(
            clientId: $stored['clientId'],
            clientName: $stored['clientName'],
            redirectUri: $stored['redirectUri'],
            codeChallenge: $stored['codeChallenge'],
            userId: $stored['userId'],
            sessionEpoch: $stored['sessionEpoch'],
            teamId: $stored['teamId'],
            abilities: array_values(array_filter(array_map(static fn (mixed $value): ?ApiAbility => is_string($value) ? ApiAbility::tryFrom($value) : null, $abilities))),
            fullAccess: ($stored['fullAccess'] ?? null) === true,
            expiresInDays: $stored['expiresInDays'],
            ip: is_string($stored['ip'] ?? null) ? $stored['ip'] : null,
            userAgent: is_string($stored['userAgent'] ?? null) ? $stored['userAgent'] : null,
        );
    }
}
