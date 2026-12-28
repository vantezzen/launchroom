<?php

declare(strict_types=1);

namespace App\Actions\Domains;

use App\Actions\Audit\RecordAuditEvent;
use App\Data\Audit\AuditActor;
use App\Data\Audit\AuditEntryData;
use App\Data\Domains\EnvironmentProtectionData;
use App\Enums\AuditAction;
use App\Enums\EnvironmentKind;
use App\Events\NodeStateInvalidated;
use App\Exceptions\DomainRuleViolation;
use App\Models\Environment;
use App\Support\Audit\AuditNames;
use App\Support\Ingress\RouteRules;
use Illuminate\Support\Facades\DB;

/**
 * "Only team members" for an environment's domains (D128, docs/06 §5):
 * every request is checked by the dashboard's forward auth, like a
 * protected preview's; members sign in, everyone else is sent to the login.
 * `exceptions` are path prefixes that pass without sign-in (webhooks from
 * Stripe or Slack, which can't log in). Previews keep their project's
 * preview protection. Takes effect at once: the edges re-render.
 */
final readonly class SetEnvironmentProtection
{
    public function __construct(
        private RecordAuditEvent $audit,
    ) {}

    /**
     * @param  list<string>  $exceptions
     */
    public function handle(Environment $environment, bool $enabled, array $exceptions, AuditActor $actor): EnvironmentProtectionData
    {
        if ($environment->kind === EnvironmentKind::Preview) {
            throw DomainRuleViolation::on('enabled', 'Previews follow the project’s preview protection (Settings → Previews).');
        }

        $protection = new EnvironmentProtectionData($enabled, RouteRules::exceptions($exceptions));

        DB::transaction(function () use ($environment, $protection, $actor): void {
            $locked = Environment::query()->whereKey($environment->id)->lockForUpdate()->firstOrFail();

            if ($locked->protection?->toArray() === $protection->toArray()) {
                return;
            }

            $locked->forceFill(['protection' => $protection])->save();

            $this->audit->handle(new AuditEntryData(
                action: AuditAction::EnvironmentProtectionChanged,
                actor: $actor,
                teamId: $environment->team_id,
                subjectType: 'environment',
                subjectId: $environment->public_id,
                meta: [...AuditNames::environment($environment), 'enabled' => $protection->enabled, 'exceptions' => $protection->exceptions],
            ));

            NodeStateInvalidated::edges($environment->team_id);
        });

        return $protection;
    }
}
