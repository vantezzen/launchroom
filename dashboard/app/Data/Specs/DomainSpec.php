<?php

declare(strict_types=1);

namespace App\Data\Specs;

use App\Data\Domains\DomainBotCheckData;
use App\Data\Domains\DomainHeaderData;
use App\Data\Domains\DomainPathData;
use App\Data\Domains\DomainRateLimitData;
use App\Data\Domains\DomainRedirectData;
use App\Enums\DomainKind;
use App\Models\Domain;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A domain in an environment revision (docs/05 §5): the hostname, its www
 * redirect target and its typed routing (D126-D128), rate limit (D147) and bot protection (D158). Routes are rendered
 * from the last applied revision.
 */
final class DomainSpec extends Data
{
    /**
     * @param  list<DomainHeaderData>  $headers
     * @param  list<string>  $allowFrom
     * @param  list<DomainPathData>  $paths
     */
    public function __construct(
        public string $id,
        public string $hostname,
        public DomainKind $kind,
        public ?string $redirectTo = null,
        public ?DomainRedirectData $redirect = null,
        public ?int $targetPort = null,
        #[DataCollectionOf(DomainHeaderData::class)]
        public array $headers = [],
        public array $allowFrom = [],
        #[DataCollectionOf(DomainPathData::class)]
        public array $paths = [],
        public ?DomainRateLimitData $rateLimit = null,
        public ?DomainBotCheckData $botCheck = null,
    ) {}

    public static function fromDomain(Domain $domain): self
    {
        /** @var list<DomainHeaderData> $headers */
        $headers = array_values($domain->headers?->all() ?? []);
        /** @var list<DomainPathData> $paths */
        $paths = array_values($domain->paths?->all() ?? []);

        return new self(
            $domain->public_id,
            $domain->hostname,
            $domain->kind,
            $domain->redirect_to,
            $domain->redirect,
            $domain->target_port,
            $headers,
            $domain->allow_from ?? [],
            $paths,
            $domain->rate_limit,
            $domain->bot_check,
        );
    }
}
