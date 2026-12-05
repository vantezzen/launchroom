<?php

declare(strict_types=1);

namespace App\Actions\Registry;

use App\Enums\Registry\RegistryCopyStatus;
use App\Enums\Registry\RegistryCredentialStatus;
use App\Models\Registry\RegistryCredential;
use App\Models\Registry\RegistryImageCopy;
use App\Services\Crypto\SealedColumns;
use App\Services\Registry\PrivateImageCopier;
use App\Services\Registry\UpstreamAuth;
use App\Services\Registry\UpstreamRegistryError;
use App\Support\Images\RegistryLayout;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Runs one queued image copy (CopyPrivateImageJob): pending → copying →
 * succeeded or failed with a message for the deployment. With the team's
 * sign-in details (D91) a refused sign-in also marks the credential as
 * failing; without them (a public registry host, D129) the copy is
 * anonymous and smaller (PrivateImageCopier::MAX_PUBLIC_BYTES), and a
 * registry that wants a sign-in says so. Idempotent: anything but a pending
 * copy is left alone.
 */
final readonly class RunPrivateImageCopy
{
    public function __construct(
        private SealedColumns $sealed,
        private PrivateImageCopier $copier,
    ) {}

    public function handle(int $copyId): void
    {
        $copy = DB::transaction(static function () use ($copyId): ?RegistryImageCopy {
            $copy = RegistryImageCopy::query()->whereKey($copyId)->lockForUpdate()->first();

            if (! $copy instanceof RegistryImageCopy || $copy->status !== RegistryCopyStatus::Pending) {
                return null;
            }

            $copy->transitionTo(RegistryCopyStatus::Copying);

            return $copy;
        });

        if (! $copy instanceof RegistryImageCopy) {
            return;
        }

        $credential = $copy->credential instanceof RegistryCredential && $copy->credential->team_id === $copy->team_id ? $copy->credential : null;
        [$host, $repository] = explode('/', $copy->source, 2);
        $anonymous = ! $credential instanceof RegistryCredential;

        if ($anonymous && ! RegistryLayout::copiesAnonymously($host)) {
            $copy->transitionTo(RegistryCopyStatus::Failed, 'The sign-in details for this registry were removed. Add them again in Settings → Private registries.');

            return;
        }

        $auth = $credential instanceof RegistryCredential
            ? new UpstreamAuth($host, $credential->username, (string) $this->sealed->reveal($credential, 'secret'))
            : UpstreamAuth::anonymous($host);

        try {
            $result = $this->copier->copy(
                $auth,
                $repository,
                $copy->reference,
                RegistryImageCopy::mirrorRepository($copy->team, $copy->source),
                $anonymous ? PrivateImageCopier::MAX_PUBLIC_BYTES : PrivateImageCopier::MAX_TOTAL_BYTES,
            );
        } catch (UpstreamRegistryError $e) {
            if ($anonymous && in_array($e->kind, [UpstreamRegistryError::UNAUTHORIZED, UpstreamRegistryError::FORBIDDEN], true)) {
                $copy->transitionTo(RegistryCopyStatus::Failed, "This registry needs a sign-in: {$host} didn’t let launchroom read {$repository} without one. Add sign-in details for {$host} in Settings → Private registries, then deploy again.");

                return;
            }

            if ($anonymous && $e->kind === UpstreamRegistryError::NOT_FOUND) {
                $copy->transitionTo(RegistryCopyStatus::Failed, "{$this->name($copy)} was not found. Check the name and tag, or add sign-in details for {$host} in Settings → Private registries if it’s private.");

                return;
            }

            if ($credential instanceof RegistryCredential && $e->isSignInProblem()) {
                $credential->markChecked(RegistryCredentialStatus::Failed, $e->getMessage());
            }

            $copy->transitionTo(RegistryCopyStatus::Failed, $e->getMessage());

            return;
        } catch (Throwable $e) {
            report($e);
            $copy->transitionTo(RegistryCopyStatus::Failed, "launchroom couldn’t copy {$copy->source}. Deploy again to retry.");

            return;
        }

        $copy->forceFill(['digest' => $result['digest'], 'bytes' => $result['bytes']]);
        $copy->transitionTo(RegistryCopyStatus::Succeeded);

        if ($credential instanceof RegistryCredential && $credential->status !== RegistryCredentialStatus::Ok) {
            $credential->markChecked(RegistryCredentialStatus::Ok);
        }
    }

    /** `lscr.io/linuxserver/nginx:latest` or `…@sha256:…`, for messages. */
    private function name(RegistryImageCopy $copy): string
    {
        return $copy->source.(str_starts_with($copy->reference, 'sha256:') ? '@' : ':').$copy->reference;
    }
}
