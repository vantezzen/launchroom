<?php

declare(strict_types=1);

namespace App\Services\Daemon;

/**
 * The signed request a response answers (protocol/SIGNING.md §3.1).
 * launchroomd asks for it with `X-Lr-Response-Binding: v1`; SignResponse
 * then signs
 *
 *     launchroom-response/v1\n<method>\n<@path>\n<@query>\n<keyid>\n<nonce>\n<body>
 *
 * instead of the body alone, so a signature only verifies as the answer to
 * that request of that server on that endpoint: no replayed lease, no
 * transfer chunk (bytes someone uploaded) passing as a NodeState.
 * AuthenticateDaemon records it once the request signature and nonce
 * checked out (AuthenticateDaemon::responseBinding); requests without it
 * come from launchroomd versions before response binding (the control
 * plane is updated first, docs/03 §10).
 */
final readonly class ResponseBinding
{
    public const string HEADER = 'X-Lr-Response-Binding';

    public const string V1 = 'v1';

    public const string PREFIX = "launchroom-response/v1\n";

    private function __construct(
        public string $method,
        public string $path,
        public string $query,
        public string $keyId,
        public string $nonce,
    ) {}

    /**
     * The binding of a verified request that asked for one (its
     * `X-Lr-Response-Binding` header), or null.
     */
    public static function requested(?string $header, SignedRequest $signed, ParsedSignature $parsed): ?self
    {
        if ($header !== self::V1) {
            return null;
        }

        $binding = new self($signed->method, $signed->path(), $signed->query(), $parsed->keyId, $parsed->nonce);

        return $binding->valid() ? $binding : null;
    }

    public function message(string $body): string
    {
        return self::PREFIX.implode("\n", [$this->method, $this->path, $this->query, $this->keyId, $this->nonce])."\n".$body;
    }

    /**
     * One line each (the message is unambiguous), by the grammar launchroomd
     * checks too (state.ResponseBinding.Validate).
     */
    private function valid(): bool
    {
        return preg_match('/^[A-Z]{1,16}$/D', $this->method) === 1
            && preg_match('/^\/[^\r\n]{0,2047}$/D', $this->path) === 1
            && preg_match('/^\?[^\r\n]{0,4095}$/D', $this->query) === 1
            && preg_match('/^[A-Za-z0-9_]{1,64}$/D', $this->keyId) === 1
            && preg_match('/^[A-Za-z0-9_-]{22}$/D', $this->nonce) === 1;
    }
}
