<?php

declare(strict_types=1);

namespace App\Data\LiveMoment;

use App\Data\SitePreviews\SitePreviewData;
use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * "Site is live" on the canvas (D166, docs/08 §3.1): a site that just went
 * live for the first time in a new project, from a template or from an
 * import. The picture of its home page, the address, how long it took and
 * the next steps that still apply.
 */
final class LiveMomentData extends Data
{
    /**
     * @param  list<string>  $alsoLive  other services that went live in the same moment (a template's), by name
     */
    public function __construct(
        public string $deploymentId,
        public string $projectId,
        public string $projectName,
        public string $environmentId,
        public string $serviceId,
        public string $serviceName,
        public string $logo,
        /** Why it is a moment: the project's first site, a template's or an import's. */
        #[LiteralTypeScriptType("'project' | 'template' | 'import'")]
        public string $reason,
        /** The address: the first custom domain, else the generated one. */
        public string $host,
        public CarbonInterface $wentLiveAt,
        /** From the start of the deploy to traffic switching. */
        public ?int $tookSeconds,
        /** The picture (null until the capture starts, a minute after going live). */
        public ?SitePreviewData $preview,
        /** Site previews are on: a null preview is still coming. */
        public bool $previewsOn,
        public array $alsoLive = [],
        /** Next steps that no longer apply are left out. */
        public bool $hasCustomDomain = false,
        /** Built from a public URL: pushes aren't observed, so "Deploy on every push" is offered. */
        public bool $suggestGit = false,
        public bool $hasBackupStorage = false,
    ) {}
}
