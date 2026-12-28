<?php

declare(strict_types=1);

namespace App\Services\Variables;

use App\Data\Specs\EnvironmentSpec;
use App\Data\Specs\VariableSpec;
use App\Data\Variables\VariableTargetRow;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Enums\VariableType;
use App\Models\Environment;
use App\Models\EnvironmentRevision;
use App\Models\Project;
use App\Models\Variable;
use App\Models\VariableTarget;
use App\Services\Crypto\ProjectKeyring;
use App\Support\Variables\GeneratedValues;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Remembers every secret value production uses or used, as a MAC under the
 * project key (D182, docs/09 R9). Someone who may read secrets outside
 * production only must not get production's by copying, retargeting, promoting
 * or restoring a variable, so the value decides and not the row it sits in.
 *
 * VariableStore::write() records what it wrote. A project from before the
 * marks is read once, on the first question, from its variables and all of
 * production's revisions.
 */
#[Scoped]
final class ProductionSecretMarks
{
    /** An Amazon SES service makes its SMTP password from the secret key. */
    private const string SES_KEY = 'AWS_SECRET_ACCESS_KEY';

    private const string SES_PASSWORD = 'SMTP_PASSWORD';

    /** @var array<int, array<string, true>> project id => MACs */
    private array $marks = [];

    public function __construct(
        private readonly ProjectKeyring $keyring,
    ) {}

    /**
     * Whether $value is or was one of production's secrets, or a URL that
     * signs in with one. An empty value and one that only points at another
     * variable hold no secret themselves.
     */
    public function has(Project $project, #[SensitiveParameter] string $value): bool
    {
        if (! $this->holdsSecret($value)) {
            return false;
        }

        $this->markExisting($project);

        return $this->isKnown($project, $value);
    }

    /**
     * Whether a secret row is free of production: neither applied there nor
     * holding a value production uses or used.
     */
    public function outsideProduction(Variable $variable): bool
    {
        $variable->loadMissing('project');

        return ! $this->inProduction($variable->project)->whereKey($variable->id)->exists()
            && ! $this->has($variable->project, $this->plaintext($variable->project, $variable));
    }

    /**
     * Marks the secrets among $keys that apply to production, then the
     * credentials derived from a marked one.
     *
     * @param  list<string>  $keys
     */
    public function recordWritten(Project $project, array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $this->record($project, array_values($this->inProduction($project)->whereIn('key', $keys)->get()
            ->map(fn (Variable $row): string => $this->plaintext($project, $row))->all()));
        $this->markDerived($project);
    }

    /**
     * The marked values the project still stores anywhere, for a key
     * rotation: their MACs change with the key ({@see replace()}).
     *
     * @return list<string>
     */
    public function stored(Project $project): array
    {
        if ($this->known($project) === []) {
            return [];
        }

        $values = array_values(Variable::query()->where('project_id', $project->id)->get()
            ->map(fn (Variable $row): string => $this->plaintext($project, $row))->all());

        foreach ($this->revisions($project, null) as $spec) {
            array_push($values, ...$this->values($project, $spec));
        }

        return array_values(array_filter(array_unique($values), fn (string $value): bool => $this->isKnown($project, $value)));
    }

    /**
     * Replaces the project's marks by those of $values under the current key.
     *
     * @param  list<string>  $values
     */
    public function replace(Project $project, #[SensitiveParameter] array $values): void
    {
        DB::table('production_secret_marks')->where('project_id', $project->id)->delete();
        unset($this->marks[$project->id]);
        $this->record($project, $values);
    }

    /**
     * Marks what production used before the marks existed, once per project.
     */
    public function markExisting(Project $project): void
    {
        if (DB::table('projects')->where('id', $project->id)->whereNotNull('production_secrets_marked_at')->exists()) {
            return;
        }

        DB::transaction(function () use ($project): void {
            $values = array_values($this->inProduction($project)->get()->map(fn (Variable $row): string => $this->plaintext($project, $row))->all());

            foreach ($this->revisions($project, EnvironmentKind::Production) as $spec) {
                array_push($values, ...$this->values($project, $spec));
            }

            $this->record($project, $values);
            $this->markDerived($project);
            $this->markDerivedInRevisions($project);
            DB::table('projects')->where('id', $project->id)->update(['production_secrets_marked_at' => now()]);
        });
    }

    /**
     * A key derived from a secret (`jwt("service_role", JWT_SECRET)`, the SMTP
     * password of Amazon SES) is as good as the secret it is made from: marked
     * with it, a signed one also when the secret is gone and can't be compared.
     */
    private function markDerived(Project $project): void
    {
        $rows = Variable::query()->where('project_id', $project->id)->where('type', VariableType::Secret->value)->whereNull('connection_id')
            ->where(static fn (EloquentBuilder $query) => $query->whereNotNull('generator')->orWhere('key', self::SES_PASSWORD))
            ->with(['targets', 'service:id,kind'])->get()
            ->filter(fn (Variable $row): bool => $this->derivedFrom($row) !== null);

        if ($rows->isEmpty()) {
            return;
        }

        $signing = Variable::query()->where('project_id', $project->id)->whereNull('connection_id')
            ->whereIn('key', $rows->map($this->derivedFrom(...))->unique()->values()->all())
            ->with('targets')->get();
        $values = [];

        foreach ($rows as $row) {
            $from = $this->derivedFrom($row);
            $signedWith = $signing->filter(static fn (Variable $candidate): bool => $candidate->service_id === $row->service_id
                && $candidate->key === $from
                && $candidate->targets->contains(static fn (VariableTarget $target): bool => $row->targets->contains(
                    static fn (VariableTarget $own): bool => VariableTargetRow::of($own)->sameAs(VariableTargetRow::of($target)),
                )));

            if (($signedWith->isEmpty() && $from !== self::SES_KEY) || $signedWith->contains(fn (Variable $candidate): bool => $this->isKnown($project, $this->plaintext($project, $candidate)))) {
                $values[] = $this->plaintext($project, $row);
            }
        }

        $this->record($project, $values);
    }

    /**
     * The same for what other environments run now, which may be older than
     * their rows.
     */
    private function markDerivedInRevisions(Project $project): void
    {
        $signedBy = Variable::query()->where('project_id', $project->id)->whereNull('connection_id')
            ->where(static fn (EloquentBuilder $query) => $query->whereNotNull('generator')->orWhere('key', self::SES_PASSWORD))
            ->with('service:id,kind')->get()->keyBy('public_id')->map($this->derivedFrom(...))->filter()->all();

        if ($signedBy === []) {
            return;
        }

        $applied = Environment::query()->where('project_id', $project->id)->with('lastAppliedRevision')->get();
        $values = [];

        foreach ($applied as $environment) {
            $spec = $environment->lastAppliedRevision?->spec;

            foreach ($spec === null ? [] : $this->scopes($spec) as $variables) {
                $byKey = [];

                foreach ($variables as $variable) {
                    $byKey[$variable->key] = $variable;
                }

                foreach ($variables as $variable) {
                    $key = $signedBy[$variable->id] ?? null;

                    if ($key === null || $variable->type !== VariableType::Secret || $variable->withheld) {
                        continue;
                    }

                    if (isset($byKey[$key]) ? $this->isKnown($project, $this->decrypt($project, $byKey[$key])) : $key !== self::SES_KEY) {
                        $values[] = $this->decrypt($project, $variable);
                    }
                }
            }
        }

        $this->record($project, $values);
    }

    /** The key of the variable next to it that this one's value is made from. */
    private function derivedFrom(Variable $row): ?string
    {
        return $row->key === self::SES_PASSWORD && $row->service?->kind === ServiceKind::External
            ? self::SES_KEY
            : GeneratedValues::signingKey($row->generator);
    }

    private function isKnown(Project $project, #[SensitiveParameter] string $value): bool
    {
        [$user, $passwords] = $this->login($value);

        return array_any(
            [$value, ...($passwords === [] ? $user : $passwords)],
            fn (string $candidate): bool => $this->holdsSecret($candidate) && isset($this->known($project)[$this->mac($project, $candidate)]),
        );
    }

    /**
     * Who a URL signs in as and with which password, each as written and
     * decoded: `postgres://app:…@db` holds the same secret as a variable with
     * the password alone.
     *
     * @return array{list<string>, list<string>}
     */
    private function login(#[SensitiveParameter] string $value): array
    {
        if (preg_match('~^\s*[a-z][a-z0-9+.\-]*://([^/?#\s]+)@~i', $value, $match) !== 1) {
            return [[], []];
        }

        [$user, $password] = [...explode(':', $match[1], 2), ''];

        return [
            $user === '' ? [] : [$user, rawurldecode($user)],
            $password === '' ? [] : [$password, rawurldecode($password)],
        ];
    }

    /**
     * @return array<string, true>
     */
    private function known(Project $project): array
    {
        if (! isset($this->marks[$project->id])) {
            $this->marks[$project->id] = [];

            foreach (DB::table('production_secret_marks')->where('project_id', $project->id)->pluck('mac') as $mac) {
                if (is_string($mac)) {
                    $this->marks[$project->id][$mac] = true;
                }
            }
        }

        return $this->marks[$project->id];
    }

    /**
     * @param  list<string>  $values
     */
    private function record(Project $project, #[SensitiveParameter] array $values): void
    {
        $macs = [];

        foreach ($values as $value) {
            foreach ([$value, ...$this->login($value)[1]] as $secret) {
                if ($this->holdsSecret($secret)) {
                    $macs[$this->mac($project, $secret)] = true;
                }
            }
        }

        foreach (array_chunk(array_keys(array_diff_key($macs, $this->known($project))), 500) as $new) {
            DB::table('production_secret_marks')->insertOrIgnore(array_map(static fn (string $mac): array => ['project_id' => $project->id, 'mac' => $mac], $new));
        }

        // Read again: a rolled back write must not leave marks in memory.
        unset($this->marks[$project->id]);
    }

    /**
     * Secrets that apply to production.
     *
     * @return EloquentBuilder<Variable>
     */
    private function inProduction(Project $project): EloquentBuilder
    {
        return Variable::query()
            ->where('project_id', $project->id)
            ->where('type', VariableType::Secret->value)
            ->whereHas('targets', static fn (Builder $query) => $query->whereIn(
                'environment_id',
                Environment::query()->select('id')->where('project_id', $project->id)->where('kind', EnvironmentKind::Production->value),
            ));
    }

    /**
     * @return iterable<EnvironmentSpec>
     */
    private function revisions(Project $project, ?EnvironmentKind $kind): iterable
    {
        $environments = Environment::query()->select('id')->where('project_id', $project->id)
            ->when($kind instanceof EnvironmentKind, static fn ($query) => $query->where('kind', $kind?->value));

        foreach (EnvironmentRevision::query()->whereIn('environment_id', $environments)->lazyById(50) as $revision) {
            yield $revision->spec;
        }
    }

    /**
     * The secret values of a revision.
     *
     * @return list<string>
     */
    private function values(Project $project, EnvironmentSpec $spec): array
    {
        $values = [];

        foreach ($this->scopes($spec) as $variables) {
            foreach ($variables as $variable) {
                if ($variable->type === VariableType::Secret && ! $variable->withheld) {
                    $values[] = $this->decrypt($project, $variable);
                }
            }
        }

        return $values;
    }

    /**
     * @return list<list<VariableSpec>>
     */
    private function scopes(EnvironmentSpec $spec): array
    {
        $scopes = [array_values($spec->sharedVariables)];

        foreach ($spec->services as $service) {
            $scopes[] = [...array_values($service->variables), ...array_values($service->connectionVariables)];
        }

        return $scopes;
    }

    private function holdsSecret(#[SensitiveParameter] string $value): bool
    {
        return $value !== '' && preg_match('/^\s*\$\{\{[^{}]*\}\}\s*$/D', $value) !== 1;
    }

    private function plaintext(Project $project, Variable $variable): string
    {
        return $this->keyring->decryptVariable($project, $variable->public_id, $variable->version, $variable->value);
    }

    private function decrypt(Project $project, VariableSpec $variable): string
    {
        return $this->keyring->decryptVariable($project, $variable->id, $variable->version, $variable->ciphertext);
    }

    private function mac(Project $project, #[SensitiveParameter] string $value): string
    {
        return $this->keyring->mac($project, 'production-secret', $value);
    }
}
