<?php

declare(strict_types=1);

namespace App\Data\Security;

use Spatie\LaravelData\Data;

/**
 * "How to fix" at the top of a finding (docs/22 §9.3, D125): one step in a
 * sentence, built by App\Support\Security\FindingFix.
 *
 * Kinds: `redeploy` (an image service: pulling its tag again brings a
 * fixed build), `update_dependency` (a package in the app's lockfile, with
 * the command), `rebuild` (from the base image of an app launchroom
 * builds), `new_image` (a database or worker image: a newer image
 * version), `none` (no fixed version yet), `fixed` (resolved),
 * `automatic` (an automatic security fix is on its way, D140).
 */
final class FindingFixData extends Data
{
    public function __construct(
        public string $kind,
        public string $text,
        /** The command that updates the package (`npm install next@15.5.24`). */
        public ?string $command = null,
        /** POST target of Redeploy, when the user may deploy the service. */
        public ?string $redeployUrl = null,
        /** The service's settings page where the image version changes. */
        public ?string $settingsUrl = null,
    ) {}
}
