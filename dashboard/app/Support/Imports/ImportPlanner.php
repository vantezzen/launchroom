<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Blueprints\BlueprintBuild;
use App\Data\Blueprints\BlueprintConnection;
use App\Data\Blueprints\BlueprintDatabase;
use App\Data\Blueprints\BlueprintDomain;
use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintOrigin;
use App\Data\Blueprints\BlueprintScaling;
use App\Data\Blueprints\BlueprintService;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Blueprints\ProjectBlueprint;
use App\Data\Forms\NumberRangeData;
use App\Data\Imports\DataAccess;
use App\Data\Imports\ImportChoices;
use App\Data\Imports\ImportPlan;
use App\Data\Imports\ImportServerData;
use App\Data\Imports\InferredLink;
use App\Data\Imports\NeedsYouAnswer;
use App\Data\Imports\NeedsYouQuestion;
use App\Data\Imports\PlanFit;
use App\Data\Imports\PlannedBucketItem;
use App\Data\Imports\PlannedDataItem;
use App\Data\Imports\PlannedDomainItem;
use App\Data\Imports\PlannedEnvironment;
use App\Data\Imports\PlannedLiteral;
use App\Data\Imports\PlannedProject;
use App\Data\Imports\PlannedService;
use App\Data\Imports\PlannedVolumeItem;
use App\Data\Imports\SameHostTarget;
use App\Data\Imports\SourceBackupFile;
use App\Data\Imports\SourceBucket;
use App\Data\Imports\SourceCompose;
use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceDatabaseUser;
use App\Data\Imports\SourceDomain;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceGit;
use App\Data\Imports\SourceImage;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceProject;
use App\Data\Imports\SourceSchedule;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceTemplate;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Data\Imports\SourceVolume;
use App\Data\Services\BucketSettings;
use App\Data\Services\ConfigFile;
use App\Data\Services\CronRequest;
use App\Data\Services\ExternalSource;
use App\Data\Services\HealthcheckSettings;
use App\Data\Services\ScalingSettings;
use App\Data\Services\ScheduleSettings;
use App\Drivers\DatabaseEngines\ConnectionPart;
use App\Drivers\DatabaseEngines\DatabaseEngineDriver;
use App\Enums\BlueprintNoteKind as Note;
use App\Enums\ConnectionStyle;
use App\Enums\DatabaseEngine;
use App\Enums\DatabaseFlavour;
use App\Enums\External\ExternalPreviewValues;
use App\Enums\Imports\DataPath;
use App\Enums\Imports\DataUnlock;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\LinkKind;
use App\Enums\Imports\NeedsYouChoice;
use App\Enums\Imports\NeedsYouType;
use App\Enums\Imports\PlannedServiceStatus;
use App\Enums\Imports\ReferencePart;
use App\Enums\Imports\SourceBucketKind;
use App\Enums\Imports\SourceBuilder;
use App\Enums\Imports\SourceServiceKind;
use App\Enums\Imports\SourceVolumeKind;
use App\Enums\Imports\UnsupportedFeature;
use App\Enums\ServiceKind;
use App\Enums\VariableExposure;
use App\Enums\VariableType;
use App\Exceptions\DomainRuleViolation;
use App\Support\Blueprints\BlueprintValidator;
use App\Support\Compose\CommandLine;
use App\Support\Compose\ComposeRejected;
use App\Support\Compose\ComposeTranslation;
use App\Support\Compose\ComposeTranslator;
use App\Support\Compose\TranslationOptions;
use App\Support\Cron\CronGrammar;
use App\Support\Cron\CronRequestRules;
use App\Support\External\ExternalMatcher;
use App\Support\External\ExternalPresetDefinition;
use App\Support\External\ExternalPresetVariables;
use App\Support\Git\GitRef;
use App\Support\Hostname;
use App\Support\Images\ImageReference;
use App\Support\Protocol\Grammar;
use App\Support\PublicId;
use App\Support\Services\ConfigFileRules;
use App\Support\Services\VolumeMountRules;
use App\Support\Slug;
use App\Support\Templates\TemplateCompiler;
use App\Support\Templates\TemplateInvalid;
use App\Support\Variables\EnvFileParser;
use App\Support\Variables\VariableKey;
use App\Support\Variables\VariableReference;
use App\Support\Variables\VariableReferences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Number;
use InvalidArgumentException;
use LogicException;

/**
 * Turns what a source holds into what launchroom creates (D134, docs/25 §3):
 * a pure function of the inventory, its values, the user's choices and the
 * team's context. No database, no HTTP; the same input gives the same plan,
 * so Review recomputes it on every change.
 *
 * Steps: hostname index → links with evidence → which items are imported →
 * grouping (source projects, joined by every link: a database used from
 * several source projects makes them one launchroom project, there are no
 * connections between projects) → one blueprint per project (variables
 * rewritten to references, the rest kept by ref) → data, volume and domain
 * items → Needs-you questions → fit check.
 */
final class ImportPlanner
{
    /** Disk kept free beyond the copied data, and the share added for indexes and growth. */
    private const int DISK_MARGIN_MB = 1024;

    private const float DISK_GROWTH = 1.2;

    /**
     * The engines' own databases a copy never writes into, by `db_import`
     * engine (launchroomd and App\Services\Transfers\TransferTasks refuse them too).
     */
    public const array SYSTEM_DATABASES = [
        'postgres' => ['template0', 'template1'],
        'mysql' => ['mysql', 'information_schema', 'performance_schema', 'sys'],
        'mariadb' => ['mysql', 'information_schema', 'performance_schema', 'sys'],
        'mongodb' => ['admin', 'config', 'local'],
    ];

    private readonly HostnameIndex $index;

    private readonly SealedValues $values;

    /** @var array<string, array{item: SourceService|SourceDatabase, project: SourceProject, environment: SourceEnvironment}> */
    private array $items = [];

    /** @var array<string, PlannedServiceStatus> */
    private array $status = [];

    /** @var array<string, string> */
    private array $reasons = [];

    /** @var array<string, string> ref => name of the consumer that pulled it in */
    private array $pulledIn = [];

    /** @var list<InferredLink> */
    private array $links = [];

    /** @var array<string, VariableLink> owner|key|previews => link */
    private array $rewrites = [];

    /** @var array<string, NeedsYouQuestion> */
    private array $questions = [];

    /** @var array<string, array{project: string, key: string}> */
    private array $placed = [];

    /** @var list<PlannedDataItem> */
    private array $data = [];

    /** @var list<PlannedVolumeItem> */
    private array $volumes = [];

    /** @var list<PlannedDomainItem> */
    private array $domains = [];

    /** @var list<PlannedBucketItem> */
    private array $buckets = [];

    /** @var list<PlannedEnvironment> */
    private array $environments = [];

    /** @var list<string> */
    private array $plannedNames = [];

    /** @var list<string> */
    private array $plannedHostnames = [];

    private function __construct(
        private readonly SourceInventory $inventory,
        SealedValues $values,
        private readonly ImportChoices $choices,
        private readonly PlannerContext $context,
    ) {
        $this->values = $values->copy();
        $this->index = HostnameIndex::of($inventory);
    }

    public static function plan(SourceInventory $inventory, SealedValues $values, ImportChoices $choices, PlannerContext $context): PlanResult
    {
        return new self($inventory, $values, $choices, $context)->run();
    }

    private function run(): PlanResult
    {
        $this->collect();
        $this->analyze();
        $this->select();
        $this->pullIn();

        $projects = [];

        foreach ($this->groups() as $members) {
            $project = $this->project($members);

            if ($project instanceof PlannedProject) {
                $projects[] = $project;
            }
        }

        $services = [];

        foreach ($this->items as $ref => ['item' => $item, 'project' => $sourceProject]) {
            $status = $this->status[$ref];
            $placed = $this->placed[$ref] ?? null;

            if ($status->isImported() && $placed === null) {
                $status = $this->waitsOnQuestion($ref) ? PlannedServiceStatus::NeedsYou : PlannedServiceStatus::CantImport;
                $this->reasons[$ref] ??= 'It can’t be imported.';
            }

            $services[] = new PlannedService(
                ref: $ref,
                name: $item->name,
                sourceProject: $sourceProject->ref,
                status: $status === PlannedServiceStatus::Ready && $this->waitsOnQuestion($ref) ? PlannedServiceStatus::NeedsYou : $status,
                database: $item instanceof SourceDatabase,
                project: $status->isImported() ? $placed['project'] ?? null : null,
                key: $status->isImported() ? $placed['key'] ?? null : null,
                reason: $this->reasons[$ref] ?? null,
            );
        }

        return new PlanResult(new ImportPlan(
            projects: $projects,
            services: $services,
            data: $this->data,
            volumes: $this->volumes,
            domains: $this->domains,
            links: $this->links,
            questions: array_values($this->questions),
            warnings: $this->inventory->warnings,
            environments: $this->environments,
            buckets: $this->buckets,
        ), $this->values);
    }

    // ── 1. What there is ───────────────────────────────────────────────

    private function collect(): void
    {
        foreach ($this->inventory->projects as $project) {
            $environment = $project->production();

            if (! $environment instanceof SourceEnvironment) {
                continue;
            }

            foreach ([...$environment->databases, ...$environment->services] as $item) {
                $this->items[$item->ref] ??= ['item' => $item, 'project' => $project, 'environment' => $environment];
            }
        }
    }

    // ── 2. Links ───────────────────────────────────────────────────────

    private function analyze(): void
    {
        $shared = [];

        foreach ($this->inventory->projects as $project) {
            $environment = $project->production();

            if ($environment instanceof SourceEnvironment) {
                $shared[$environment->ref] = $this->analyzeVariables('shared:'.$environment->ref, $environment->sharedVariables);
            }
        }

        foreach ($this->items as $ref => ['item' => $item, 'environment' => $environment]) {
            if (! $item instanceof SourceService) {
                continue;
            }

            foreach ($this->analyzeVariables($ref, $item->variables) as [$key, $link, $evidence]) {
                $this->link($ref, $link, $key, $evidence);
            }

            foreach ($item->dependsOn as $target) {
                if (isset($this->items[$target]) && $target !== $ref) {
                    $this->addLink(new InferredLink($ref, $target, LinkKind::Explicit, "{$item->name} depends on {$this->items[$target]['item']->name} at the source."));
                }
            }

            // A service reading a shared variable uses what that variable points at.
            foreach ($item->variables as $variable) {
                foreach ($variable->references as $reference) {
                    foreach ($reference->shared ? $shared[$environment->ref] ?? [] : [] as [$key, $link, $evidence]) {
                        if ($key === $reference->key) {
                            $this->link($ref, $link, $variable->key, "{$variable->key} in {$item->name} reads the shared {$key}: {$evidence}");
                        }
                    }
                }
            }
        }
    }

    /**
     * Links of one set of variables (a service's, or an environment's shared
     * ones), remembered per variable for the translation.
     *
     * @param  list<SourceVariable>  $variables
     * @return list<array{string, VariableLink, string}> key, link, evidence
     */
    private function analyzeVariables(string $owner, array $variables): array
    {
        $found = [];
        $name = isset($this->items[$owner]) ? $this->items[$owner]['item']->name : 'the shared variables';
        $byKey = [];

        foreach ($variables as $variable) {
            $byKey[(int) $variable->preview][$variable->key] = $variable;
        }

        $remember = function (SourceVariable $variable, VariableLink $link, string $evidence) use ($owner, &$found): void {
            $this->rewrites[$owner.'|'.$variable->key.'|'.(int) $variable->preview] = $link;
            $found[] = [$variable->key, $link, $evidence];
        };

        // Host keys first, so their siblings (port, user, password, database) follow them.
        foreach ($variables as $variable) {
            $value = $variable->readable && $variable->references === [] ? $this->values->reveal($variable->value) : null;

            if ($value === null || preg_match('/^(.*?)(HOST|HOSTNAME)$/D', $variable->key, $m) !== 1 || ($target = $this->index->findHost($value)) === null) {
                continue;
            }

            $remember($variable, VariableLink::part($target, ReferencePart::Host, withPort: str_contains($value, ':')), "{$variable->key} in {$name} names {$this->items[$target]['item']->name}.");

            foreach ([[ReferencePart::Port, ['PORT']], [ReferencePart::User, ['USER', 'USERNAME']], [ReferencePart::Password, ['PASSWORD', 'PASS']], [ReferencePart::Database, ['DATABASE', 'NAME', 'DB']]] as [$part, $suffixes]) {
                foreach ($suffixes as $suffix) {
                    $sibling = $byKey[(int) $variable->preview][$m[1].$suffix] ?? null;

                    if ($sibling instanceof SourceVariable && $sibling->readable && $sibling->references === []) {
                        $database = $part === ReferencePart::Database ? $this->values->reveal($sibling->value) : null;
                        $this->rewrites[$owner.'|'.$sibling->key.'|'.(int) $sibling->preview] = VariableLink::part($target, $part, $database);

                        break;
                    }
                }
            }
        }

        foreach ($variables as $variable) {
            if (isset($this->rewrites[$owner.'|'.$variable->key.'|'.(int) $variable->preview])) {
                continue;
            }

            if ($variable->references !== []) {
                if ($variable->readable && $variable->template !== null) {
                    $this->rewrites[$owner.'|'.$variable->key.'|'.(int) $variable->preview] = VariableLink::template($variable->template, $variable->references);
                }

                foreach ($variable->references as $reference) {
                    if ($reference->target !== null && isset($this->items[$reference->target])) {
                        $found[] = [$variable->key, VariableLink::part($reference->target, $reference->part, kind: LinkKind::Explicit), "{$variable->key} in {$name} references {$this->items[$reference->target]['item']->name}."];
                    }
                }

                continue;
            }

            $value = $variable->readable ? $this->values->reveal($variable->value) : null;
            $url = $value === null ? null : ConnectionString::parse($value);

            if (! $url instanceof ConnectionString) {
                continue;
            }

            $target = $this->index->find($url->host, $url->port);

            if ($target !== null) {
                $remember($variable, VariableLink::url($target, LinkKind::Hostname, $url), "{$variable->key} in {$name} points at {$this->items[$target]['item']->name}.");

                continue;
            }

            $target = $this->credentialsMatch($url);

            if ($target !== null) {
                $remember($variable, VariableLink::url($target, LinkKind::Credentials, $url), "{$variable->key} in {$name} uses {$this->items[$target]['item']->name}’s user and password at another address.");
            }
        }

        return $found;
    }

    /** The database whose login a URL at an unknown address uses (an IP, a public proxy). */
    private function credentialsMatch(ConnectionString $url): ?string
    {
        $login = $url->login();
        $secret = $url->secret();

        if ($login === null || $secret === null || $secret === '') {
            return null;
        }

        foreach ($this->items as $ref => ['item' => $item]) {
            if (! $item instanceof SourceDatabase || ($url->database() !== null && $item->databases !== [] && ! in_array($url->database(), $item->databases, true))) {
                continue;
            }

            foreach ($item->users as $user) {
                $password = $this->values->reveal($user->password);

                if ($user->name === $login && $password !== null && hash_equals($password, $secret)) {
                    return $ref;
                }
            }
        }

        return null;
    }

    private function link(string $from, VariableLink $link, string $variable, string $evidence): void
    {
        if ($link->target === null || $link->target === $from || ! isset($this->items[$link->target])) {
            return;
        }

        $this->addLink(new InferredLink($from, $link->target, $link->kind ?? LinkKind::Explicit, $evidence, $variable, $link->database));
    }

    /** One link per pair, the strongest evidence kept; other databases on the same server are kept too. */
    private function addLink(InferredLink $link): void
    {
        $order = array_flip(array_map(static fn (LinkKind $kind): string => $kind->value, LinkKind::cases()));

        foreach ($this->links as $index => $existing) {
            if ($existing->from === $link->from && $existing->to === $link->to && $existing->database === $link->database) {
                if ($order[$link->kind->value] < $order[$existing->kind->value]) {
                    $this->links[$index] = $link;
                }

                return;
            }
        }

        $this->links[] = $link;
    }

    // ── 3. What is imported ────────────────────────────────────────────

    private function select(): void
    {
        foreach ($this->items as $ref => ['item' => $item, 'project' => $project]) {
            [$status, $reason] = match (true) {
                ! $this->choices->chooses($project->ref) => [PlannedServiceStatus::LeftOut, 'Its project isn’t chosen.'],
                in_array($ref, $this->choices->leaveOut, true) => [PlannedServiceStatus::LeftOut, 'Left out.'],
                in_array($ref, $this->context->imported, true) && ! in_array($project->ref, $this->choices->importAgain, true) => [PlannedServiceStatus::AlreadyImported, 'An earlier import created it.'],
                default => $this->importability($item),
            };

            $this->status[$ref] = $status;

            if ($reason !== null) {
                $this->reasons[$ref] = $reason;
            }
        }
    }

    /**
     * @return array{PlannedServiceStatus, string|null}
     */
    private function importability(SourceService|SourceDatabase $item): array
    {
        foreach ($item->unsupported as $unsupported) {
            if ($unsupported->kind->blocksImport()) {
                return [PlannedServiceStatus::CantImport, $unsupported->detail];
            }
        }

        $keep = fn (NeedsYouType $type): bool => $this->answer($type->value.':'.$item->ref, $type)?->choice === NeedsYouChoice::KeepAtSource;
        $source = $this->inventory->source->label();

        if ($item instanceof SourceDatabase) {
            return match (true) {
                ! $item->engine->managed() instanceof DatabaseEngine => [PlannedServiceStatus::CantImport, "launchroom has no managed {$item->engine->label()}."],
                $keep(NeedsYouType::PersistentRedis), $keep(NeedsYouType::UnsupportedExtension) => [PlannedServiceStatus::LeftOut, "Stays on {$source} for now."],
                default => [PlannedServiceStatus::Ready, null],
            };
        }

        return match (true) {
            $item->kind === SourceServiceKind::Compose && ! $item->compose instanceof SourceCompose => [PlannedServiceStatus::CantImport, 'The Compose file couldn’t be read.'],
            $item->kind === SourceServiceKind::Template && ! isset($this->context->templates[$item->template->id ?? '']) => [PlannedServiceStatus::CantImport, 'launchroom has no template for it.'],
            ! in_array($item->kind, [SourceServiceKind::Compose, SourceServiceKind::Template], true) && ! $item->git instanceof SourceGit && ! $item->image instanceof SourceImage => [PlannedServiceStatus::CantImport, 'It has no repository or image to build from again.'],
            $item->kind === SourceServiceKind::Cron && $keep(NeedsYouType::CronSchedule) => [PlannedServiceStatus::LeftOut, "Stays on {$source} for now."],
            default => [PlannedServiceStatus::Ready, null],
        };
    }

    /** A database a chosen app uses comes along, even from a project that isn't chosen. */
    private function pullIn(): void
    {
        foreach ($this->links as $link) {
            $target = $this->items[$link->to]['item'];

            if ($this->status[$link->from]->isImported() && $target instanceof SourceDatabase
                && $this->status[$link->to] === PlannedServiceStatus::LeftOut && ($this->reasons[$link->to] ?? '') === 'Its project isn’t chosen.') {
                $this->status[$link->to] = PlannedServiceStatus::Ready;
                unset($this->reasons[$link->to]);
                $this->pulledIn[$link->to] = $this->items[$link->from]['item']->name;
            }
        }
    }

    // ── 4. Grouping ────────────────────────────────────────────────────

    /**
     * Imported items joined by source project and by every link (union-find),
     * in inventory order.
     *
     * @return list<list<string>>
     */
    private function groups(): array
    {
        $parent = [];
        $find = static function (string $ref) use (&$parent, &$find): string {
            if ($parent[$ref] === $ref) {
                return $ref;
            }

            return $parent[$ref] = $find($parent[$ref]);
        };
        $union = static function (string $a, string $b) use (&$parent, $find): void {
            [$ra, $rb] = [$find($a), $find($b)];

            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };

        $firstOfProject = [];

        foreach ($this->items as $ref => ['project' => $project]) {
            if (! $this->status[$ref]->isImported()) {
                continue;
            }

            $parent[$ref] = $ref;

            if (isset($firstOfProject[$project->ref])) {
                $union($firstOfProject[$project->ref], $ref);
            } else {
                $firstOfProject[$project->ref] = $ref;
            }
        }

        foreach ($this->links as $link) {
            if (isset($parent[$link->from], $parent[$link->to])) {
                $union($link->from, $link->to);
            }
        }

        $groups = [];

        foreach (array_keys($parent) as $ref) {
            $groups[$find($ref)][] = $ref;
        }

        return array_values($groups);
    }

    // ── 5. One project ─────────────────────────────────────────────────

    /**
     * @param  list<string>  $members
     */
    private function project(array $members): ?PlannedProject
    {
        $sourceProjects = $this->sourceProjects($members);
        $anchor = $this->projectByRef($sourceProjects[0]);
        $key = $anchor->ref;
        $state = new ProjectState($key, $members);

        // Keys first, in inventory order, so references can point anywhere in the project.
        foreach ($members as $ref) {
            $state->keys[$ref] = $state->freeKey($this->items[$ref]['item']->name);
        }

        $services = [];
        $translated = [];

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if ($item instanceof SourceDatabase) {
                $services[] = $this->database($item, $state);
            }
        }

        $forms = $this->forms($members, $state);

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if ($item instanceof SourceService) {
                $built = $this->service($item, $forms[$ref], $state);

                if ($built !== [] && ! in_array($forms[$ref]['form'], ['compose', 'template'], true)) {
                    $translated[] = [$item, $built[0]];
                }

                array_push($services, ...$built);
            }
        }

        $storage = $this->objectStorage($members, $state);

        if ($storage instanceof BlueprintService) {
            $services[] = $storage;
        }

        array_push($services, ...$this->externalServices($members, $state));

        // Variables and connections once every service exists, so a reference can point at any of them.
        foreach ($translated as [$item, $blueprint]) {
            $blueprint->variables = $this->variables($item, $blueprint->key, $state);
            $blueprint->connections = [...$this->connections($item->ref, $state), ...array_values($state->externalConnections[$item->ref] ?? [])];
        }

        if ($services === []) {
            return null;
        }

        foreach ($members as $ref) {
            if ($this->status[$ref]->isImported() && $state->emitted($state->keys[$ref])) {
                $this->placed[$ref] = ['project' => $key, 'key' => $state->keys[$ref]];
            }
        }

        $name = $this->name($key, $anchor->name);
        $blueprint = new ProjectBlueprint(
            name: $name,
            services: $services,
            sharedVariables: $this->sharedVariables($state),
        );

        $errors = BlueprintValidator::errors($blueprint);

        if ($errors !== []) {
            throw new LogicException('The import produced an invalid blueprint: '.implode(' ', $errors));
        }

        $this->environments($key, $sourceProjects, $members, $state, $blueprint);

        return new PlannedProject(
            key: $key,
            name: $name,
            blueprint: $blueprint,
            sourceProjects: $sourceProjects,
            fit: $this->fit($key, $blueprint, $members),
            literals: $state->literals,
            joinedBecause: $this->joinedBecause($sourceProjects, $members),
            notes: [...$this->projectNotes($sourceProjects, $members), ...$state->notes],
        );
    }

    /**
     * Environments left behind, databases that came along, databases nobody uses.
     *
     * @param  list<string>  $sourceProjects
     * @param  list<string>  $members
     * @return list<BlueprintNote>
     */
    private function projectNotes(array $sourceProjects, array $members): array
    {
        $notes = [];

        foreach ($sourceProjects as $sourceRef) {
            $project = $this->projectByRef($sourceRef);

            foreach ($project->environments as $environment) {
                if ($environment !== $project->production() && $this->isPreview($environment)) {
                    $notes[] = new BlueprintNote(Note::Ignored, "{$environment->name} of {$project->name} is a pull request’s environment: launchroom creates previews of pull requests automatically.");
                }
            }
        }

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if (isset($this->pulledIn[$ref])) {
                $notes[] = new BlueprintNote(Note::Translated, "{$item->name} comes along because {$this->pulledIn[$ref]} uses it.");
            }

            if ($item instanceof SourceDatabase && ! array_any($this->links, static fn (InferredLink $link): bool => $link->to === $ref)) {
                $notes[] = new BlueprintNote(Note::Warning, "No app uses {$item->name}.");
            }
        }

        return $notes;
    }

    /**
     * Source project refs of a group, the one with most members first (then inventory order).
     *
     * @param  list<string>  $members
     * @return list<string>
     */
    private function sourceProjects(array $members): array
    {
        $counts = [];

        // A database that only came along doesn't make its project the largest.
        foreach ($members as $ref) {
            $projectRef = $this->items[$ref]['project']->ref;
            $counts[$projectRef] = ($counts[$projectRef] ?? 0) + (isset($this->pulledIn[$ref]) ? 0 : 1);
        }

        $order = array_flip(array_map(static fn (SourceProject $project): string => $project->ref, $this->inventory->projects));
        $refs = array_keys($counts);
        usort($refs, static fn (string $a, string $b): int => [$counts[$b], $order[$a]] <=> [$counts[$a], $order[$b]]);

        return array_map(strval(...), $refs);
    }

    private function projectByRef(string $ref): SourceProject
    {
        foreach ($this->inventory->projects as $project) {
            if ($project->ref === $ref) {
                return $project;
            }
        }

        throw new LogicException("Unknown source project {$ref}.");
    }

    /**
     * @param  list<string>  $sourceProjects
     * @param  list<string>  $members
     */
    private function joinedBecause(array $sourceProjects, array $members): ?string
    {
        if (count($sourceProjects) < 2) {
            return null;
        }

        $shared = [];

        foreach ($this->links as $link) {
            if (in_array($link->from, $members, true) && in_array($link->to, $members, true)
                && $this->items[$link->from]['project']->ref !== $this->items[$link->to]['project']->ref) {
                $shared[$link->to] = $this->items[$link->to]['item']->name;
            }
        }

        $names = array_map(fn (string $ref): string => $this->projectByRef($ref)->name, $sourceProjects);

        return $this->sentenceList($names).' become one project because they share '.$this->sentenceList(array_values($shared)).'. launchroom has no connections between projects.';
    }

    private function name(string $key, string $default): string
    {
        $name = trim($this->choices->names[$key] ?? '') !== '' ? trim($this->choices->names[$key]) : $default;
        $name = mb_substr($name, 0, 100);
        $taken = array_map(mb_strtolower(...), [...$this->context->projectNames, ...$this->plannedNames]);

        if (in_array(mb_strtolower($name), $taken, true)) {
            $suggestion = $name;

            for ($i = 2; in_array(mb_strtolower($suggestion), $taken, true); $i++) {
                $suggestion = mb_substr($name, 0, 95).' '.$i;
            }

            $question = $this->ask(NeedsYouType::NameTaken, $key, "A project named {$name} exists", project: $key, suggestion: $suggestion);
            $answer = $question->answer;
            $name = $answer?->choice === NeedsYouChoice::Rename && trim((string) $answer->text) !== '' && ! in_array(mb_strtolower(trim((string) $answer->text)), $taken, true)
                ? mb_substr(trim((string) $answer->text), 0, 100)
                : $suggestion;
        }

        $this->plannedNames[] = $name;

        return $name;
    }

    // ── Persistent environments ────────────────────────────────────────

    /**
     * Lasting non-production environments of the group's source projects
     * (staging, docs/25 §3.5) become persistent environments of the
     * project, created from production at run time. Their items are matched
     * to production's by ref, else by name; only the values that differ
     * from production come along (references are environment-relative, so
     * a value production turned into a reference needs none), and each
     * database copies its own data when the source lets launchroom reach it.
     *
     * @param  list<string>  $sourceProjects
     * @param  list<string>  $members
     */
    private function environments(string $projectKey, array $sourceProjects, array $members, ProjectState $state, ProjectBlueprint $blueprint): void
    {
        $taken = ['production'];

        foreach ($sourceProjects as $sourceRef) {
            $project = $this->projectByRef($sourceRef);

            foreach ($project->environments as $environment) {
                if ($environment === $project->production() || $this->isPreview($environment) || in_array($environment->ref, $this->choices->leaveOut, true)) {
                    continue;
                }

                $notes = [];
                $matches = $this->matchEnvironment($project, $environment, $members, $notes);

                if ($matches === []) {
                    $state->notes[] = new BlueprintNote(Note::Ignored, "{$environment->name} of {$project->name} has nothing that is imported to production, so it isn’t created.");

                    continue;
                }

                $slug = Slug::unique(Slug::from(mb_substr($environment->name, 0, 63), 'environment'), $taken);
                $taken[] = $slug;
                $key = "env:{$projectKey}:{$slug}";
                $literals = [];

                foreach ($matches as [$item, $productionRef]) {
                    if ($item instanceof SourceService) {
                        array_push($literals, ...$this->environmentValues($item, $productionRef, $state, $blueprint, $environment->name, $notes));
                    } elseif ($item instanceof SourceDatabase) {
                        $this->environmentData($item, $productionRef, $state, $key, $environment->name, $notes);
                    }

                    if ($item instanceof SourceService && array_any($item->domains, static fn (SourceDomain $domain): bool => ! $domain->generated)) {
                        $notes[] = new BlueprintNote(Note::Ignored, "The domains of {$item->name} in {$environment->name} aren’t moved; launchroom gives the environment its own addresses.");
                    }
                }

                $this->environments[] = new PlannedEnvironment(
                    key: $key,
                    project: $projectKey,
                    name: $slug === Slug::from($environment->name, 'environment') ? mb_substr($environment->name, 0, 63) : $slug,
                    source: $environment->ref,
                    literals: $literals,
                    notes: $notes,
                );
            }
        }
    }

    /**
     * Items of $environment and the production members they stand for,
     * strongest evidence first: the same ref (Railway keeps a service's id
     * across environments, readers write it as `<id>@<environment>`), the
     * same name, the name without the environment's own name (Coolify and
     * Dokploy keep separate resources like `acme-web-staging`), or the only
     * production item built from the same repository and root directory
     * (or the same image, the same database engine). Matches by the last
     * two leave a note with the evidence; an item without a match leaves a
     * note too.
     *
     * @param  list<string>  $members
     * @param  list<BlueprintNote>  $notes
     * @return list<array{SourceService|SourceDatabase, string}>
     */
    private function matchEnvironment(SourceProject $project, SourceEnvironment $environment, array $members, array &$notes): array
    {
        $candidates = array_values(array_filter($members, fn (string $ref): bool => $this->items[$ref]['project']->ref === $project->ref && $this->status[$ref]->isImported()));
        $matches = [];
        $taken = [];
        $unmatched = [];

        foreach ([...$environment->services, ...$environment->databases] as $item) {
            $open = array_values(array_filter($candidates, fn (string $ref): bool => ! in_array($ref, $taken, true) && $this->items[$ref]['item'] instanceof $item));
            $base = $this->withoutEnvironment($item->name, $environment->name);
            $sameSource = array_values(array_filter($open, fn (string $ref): bool => $this->sameSource($this->items[$ref]['item'], $item)));
            [$match, $evidence] = match (true) {
                in_array(explode('@', $item->ref)[0], $open, true) => [explode('@', $item->ref)[0], null],
                ($byName = array_find($open, fn (string $ref): bool => mb_strtolower($this->items[$ref]['item']->name) === mb_strtolower($item->name))) !== null => [$byName, null],
                $base !== null && ($byBase = array_find($open, fn (string $ref): bool => mb_strtolower($this->items[$ref]['item']->name) === $base)) !== null => [$byBase, 'its name without “'.$environment->name.'”'],
                count($sameSource) === 1 => [$sameSource[0], $item instanceof SourceDatabase ? 'the only '.$item->engine->value.' database of production' : 'the same '.($item->git instanceof SourceGit ? 'repository' : 'image')],
                default => [null, null],
            };

            if ($match === null) {
                $unmatched[] = $item->name;

                continue;
            }

            $taken[] = $match;
            $matches[] = [$item, $match];

            if ($evidence !== null) {
                $notes[] = new BlueprintNote(Note::Translated, "{$item->name} in {$environment->name} is {$this->items[$match]['item']->name} there ({$evidence}).");
            }
        }

        if ($unmatched !== [] && $matches !== []) {
            $notes[] = new BlueprintNote(Note::Ignored, "{$this->sentenceList($unmatched)} of {$environment->name} match nothing imported to production, so the environment doesn’t get them.");
        }

        return $matches;
    }

    /** "acme-web-staging" in staging is "acme-web"; null when the name doesn't carry the environment's name. */
    private function withoutEnvironment(string $name, string $environment): ?string
    {
        $pattern = '/(^'.preg_quote(mb_strtolower($environment), '/').'[-_. ]+|[-_. ]+'.preg_quote(mb_strtolower($environment), '/').'$)/u';
        $stripped = preg_replace($pattern, '', mb_strtolower($name));

        return $stripped === null || $stripped === mb_strtolower($name) || $stripped === '' ? null : $stripped;
    }

    private function sameSource(SourceService|SourceDatabase $production, SourceService|SourceDatabase $item): bool
    {
        if ($production instanceof SourceDatabase && $item instanceof SourceDatabase) {
            return $production->engine === $item->engine;
        }

        if (! $production instanceof SourceService || ! $item instanceof SourceService || $production->kind !== $item->kind) {
            return false;
        }

        if ($production->git instanceof SourceGit && $item->git instanceof SourceGit) {
            return $production->git->lookupKey() === $item->git->lookupKey() && trim($production->git->rootDirectory, '/') === trim($item->git->rootDirectory, '/');
        }

        return $production->image instanceof SourceImage && $item->image instanceof SourceImage
            && preg_replace('/[:@].*$/', '', $production->image->reference) === preg_replace('/[:@].*$/', '', $item->image->reference);
    }

    /**
     * The values of an environment's service that differ from production's,
     * by ref, targeted at the environment.
     *
     * @param  list<BlueprintNote>  $notes
     * @return list<PlannedLiteral>
     */
    private function environmentValues(SourceService $service, string $productionRef, ProjectState $state, ProjectBlueprint $blueprint, string $environmentName, array &$notes): array
    {
        $key = $state->keys[$productionRef] ?? null;
        $production = $this->items[$productionRef]['item'];

        if ($key === null || ! $production instanceof SourceService) {
            return [];
        }

        $translated = array_find($blueprint->services, static fn (BlueprintService $candidate): bool => $candidate->key === $key);
        $productionValues = [];

        foreach ($production->variables as $variable) {
            $productionValues[$variable->key] = $variable;
        }

        $literals = [];
        $unreadable = [];

        foreach ($service->variables as $variable) {
            if ($variable->preview || ! VariableKey::isValid($variable->key)) {
                continue;
            }

            $current = array_find($translated->variables ?? [], static fn (BlueprintVariable $row): bool => $row->key === $variable->key && ! $row->previews);

            // A reference in production points at this environment's own services by itself.
            if ($current instanceof BlueprintVariable && $current->value !== '') {
                continue;
            }

            if (! $variable->readable || $variable->value === null) {
                $unreadable[] = $variable->key;

                continue;
            }

            $same = isset($productionValues[$variable->key]) && $productionValues[$variable->key]->value !== null
                && hash_equals((string) $this->values->reveal($productionValues[$variable->key]->value), (string) $this->values->reveal($variable->value));

            if (! $same) {
                $literals[] = new PlannedLiteral($key, PlannedLiteral::VARIABLE, $variable->key, $variable->value);
            }
        }

        if ($unreadable !== []) {
            $notes[] = new BlueprintNote(Note::Warning, "{$this->sentenceList($unreadable)} of {$service->name} in {$environmentName} can’t be read, so they start with production’s values. Change them after the import.");
        }

        return $literals;
    }

    /**
     * The data of an environment's database: copied into the environment's
     * own database service when the source lets launchroom reach it, else
     * it starts empty (the user can import it later on the Data tab).
     *
     * @param  list<BlueprintNote>  $notes
     */
    private function environmentData(SourceDatabase $database, string $productionRef, ProjectState $state, string $environmentKey, string $environmentName, array &$notes): void
    {
        $dumpEngine = $database->engine->dumpEngine();
        $key = $state->keys[$productionRef] ?? null;

        if ($dumpEngine === null || $key === null) {
            return;
        }

        $production = $state->databases[$productionRef] ?? ['several' => false, 'names' => [], 'targets' => []];
        $access = $database->access;
        $url = $access->url !== null && $this->opensTo($access, $state->project) ? ConnectionString::parse((string) $this->values->reveal($access->url)) : null;
        $names = $production['several'] ? array_values(array_filter($database->databases, static fn (string $name): bool => isset($production['targets'][$name]))) : [null];

        foreach ($names as $name) {
            $backup = array_find($access->backups, static fn ($file): bool => $file->database === $name || ($file->database === null && ! $production['several']));
            $path = match (true) {
                $url instanceof ConnectionString => DataPath::Url,
                $backup !== null => DataPath::BackupFile,
                default => DataPath::Empty,
            };
            $urlRef = $path === DataPath::Url
                ? ($name !== null && $url->database() !== $name ? $this->values->seal($url->withDatabase($name)) : $access->url)
                : null;

            if ($path === DataPath::Empty) {
                $notes[] = new BlueprintNote(Note::Warning, "The data of {$database->name} in {$environmentName} isn’t reachable from outside, so it starts empty. Import it on the database’s Data tab after the import.");
            }

            $this->data[] = new PlannedDataItem(
                key: 'data:'.$database->ref.':'.($name ?? '_').':'.$environmentKey,
                project: $state->project,
                service: $key,
                source: $database->ref,
                dumpEngine: $dumpEngine,
                path: $path,
                sourceDatabase: $name,
                targetDatabase: $name === null ? null : $production['targets'][$name] ?? null,
                urlRef: $urlRef,
                backup: $path === DataPath::BackupFile ? $backup : null,
                unlock: $access->unlock,
                expectedBytes: $path === DataPath::BackupFile ? $backup->sizeBytes : $database->sizeBytes,
                environment: $environmentKey,
            );
        }
    }

    /** A pull request's environment: it becomes preview settings, never a copy. */
    private function isPreview(SourceEnvironment $environment): bool
    {
        return $environment->ephemeral || preg_match('/^(pr|preview|review)([-_ #]?\d+)?$/i', trim($environment->name)) === 1;
    }

    // ── Databases ──────────────────────────────────────────────────────

    private function database(SourceDatabase $database, ProjectState $state): BlueprintService
    {
        $engine = $database->engine->managed() ?? throw new LogicException('Unmanaged engines are never imported.');
        $key = $state->keys[$database->ref];
        $notes = [];
        $flavour = null;
        $source = $this->inventory->source->label();

        if ($engine === DatabaseEngine::Postgres) {
            $hint = strtolower(($database->flavour ?? '').' '.($database->image ?? ''));
            $flavour = match (true) {
                str_contains($hint, 'pgvector') || str_contains($hint, 'vector') => DatabaseFlavour::Pgvector,
                str_contains($hint, 'postgis') => DatabaseFlavour::Postgis,
                default => null,
            };

            $extension = $flavour === null && $database->flavour !== null && trim($database->flavour) !== '' ? trim($database->flavour) : null;

            if ($extension === null && str_contains($hint, 'timescale')) {
                $extension = 'timescaledb';
            }

            if ($extension !== null) {
                $question = $this->ask(NeedsYouType::UnsupportedExtension, $database->ref, "{$database->name} uses {$extension}", project: $state->project, detail: "launchroom has no image with {$extension}. Import the data without it, or keep {$database->name} on {$source} for now.", extension: $extension);

                if ($question->answer?->choice === NeedsYouChoice::WithoutExtension) {
                    $notes[] = new BlueprintNote(Note::Warning, "Imported without {$extension}: tables that need it fail to restore.");
                }
            }
        }

        if ($database->engine->isCache()) {
            $this->cacheData($database, $engine, $state, $notes);
        }

        if ($this->sameEngine($database) !== $engine) {
            $notes[] = new BlueprintNote(Note::Translated, "{$database->engine->label()} becomes managed {$engine->value}.");
        }

        if ($engine === DatabaseEngine::ClickHouse) {
            $notes[] = new BlueprintNote(Note::Warning, 'Its data isn’t copied yet: it starts empty.');
        }

        if ($engine === DatabaseEngine::Meilisearch) {
            $notes[] = new BlueprintNote(Note::Warning, 'Its indexes aren’t copied: it starts empty. Import a dump on its Backups page, or let your app index again.');
        }

        $version = $this->version($database, $engine, $flavour, $notes);

        if (count($database->users) > 1) {
            $names = array_map(static fn (SourceDatabaseUser $user): string => $user->name, $database->users);
            $notes[] = new BlueprintNote(Note::Warning, 'Extra logins aren’t recreated ('.implode(', ', $names).'): one launchroom user owns every imported database.');
        }

        $this->dataItems($database, $state);

        $state->emit($key);

        return new BlueprintService(
            key: $key,
            name: $this->serviceName($database->name),
            kind: ServiceKind::Database,
            database: new BlueprintDatabase($engine, $version, $flavour),
            notes: $notes,
            origin: $this->origin($database->ref, $database->ref),
        );
    }

    /**
     * The data of a Redis-like database (docs/25 §4): its keys are copied
     * with db_import into the managed Redis or Valkey (every database of
     * it, from its redis:// URL) when launchroom can reach it. A cache
     * starts empty unless the user asks for its keys (`redis_data`, default
     * start empty); one that keeps its data asks (`persistent_redis`): copy
     * it when reachable, else upload an RDB file, start it empty, or keep it
     * at the source.
     *
     * @param  list<BlueprintNote>  $notes
     */
    private function cacheData(SourceDatabase $database, DatabaseEngine $engine, ProjectState $state, array &$notes): void
    {
        $source = $this->inventory->source->label();
        $access = $database->access;
        $url = $access->url === null ? null : ConnectionString::parse((string) $this->values->reveal($access->url));
        $redis = $url instanceof ConnectionString && in_array($url->scheme, ['redis', 'rediss'], true);
        // On the same server launchroomd reads its keys itself (D142).
        $same = $redis ? $this->sameHostTarget($database, $url, $state->project) : null;
        $reachable = $same instanceof SameHostTarget || ($redis && $this->opensTo($access, $state->project));

        if ($database->persistent) {
            $question = $this->ask(NeedsYouType::PersistentRedis, $database->ref, "{$database->name} keeps its data", project: $state->project, detail: $reachable
                ? "Copy its keys from {$source}, start it empty, or keep it on {$source} for now."
                : "launchroom can’t reach it from outside {$source}. Upload an RDB file of it after the import, start it empty, or keep it on {$source} for now.", unlock: $reachable ? null : $access->unlock);
            $question->choices = array_values(array_filter($question->choices, static fn (NeedsYouChoice $choice): bool => $choice !== ($reachable ? NeedsYouChoice::Upload : NeedsYouChoice::Copy)));
            // Reachable data is copied, as for every other database the
            // source opens; the question stays to start empty or keep it.
            // Unreachable: the user decides between an upload and empty.
            $question->default = $reachable ? NeedsYouChoice::Copy : null;
            $choice = $question->answer?->choice;

            if ($choice === NeedsYouChoice::StartEmpty) {
                $notes[] = new BlueprintNote(Note::Warning, 'It starts empty.');

                return;
            }

            $path = $reachable && $choice !== NeedsYouChoice::Upload ? DataPath::Url : DataPath::Upload;
            $this->cacheItem($database, $engine, $state, $path, $url, $choice instanceof NeedsYouChoice ? null : $question->id, $same);

            return;
        }

        if (! $reachable) {
            $notes[] = new BlueprintNote(Note::Translated, 'Used as a cache, so it starts empty.');

            return;
        }

        $question = $this->ask(NeedsYouType::RedisData, $database->ref, "Copy the keys of {$database->name}?", project: $state->project, detail: "It looks like a cache, so it starts empty. Copy its keys from {$source} if your apps keep data there, such as sessions or queues.");

        if ($question->choice() !== NeedsYouChoice::Copy) {
            $notes[] = new BlueprintNote(Note::Translated, 'Used as a cache, so it starts empty.');

            return;
        }

        $this->cacheItem($database, $engine, $state, DataPath::Url, $url, null, $same);
    }

    private function cacheItem(SourceDatabase $database, DatabaseEngine $engine, ProjectState $state, DataPath $path, ?ConnectionString $url, ?string $question, ?SameHostTarget $same = null): void
    {
        $urlRef = null;

        if ($path === DataPath::Url && $same instanceof SameHostTarget) {
            $path = DataPath::SameHost;
        }

        if (($path === DataPath::Url || $path === DataPath::SameHost) && $url instanceof ConnectionString) {
            // Heroku Key-Value Store serves TLS with a self-signed certificate.
            $urlRef = $this->inventory->source === ImportSourceKind::Heroku && $url->scheme === 'rediss' && ! isset($url->query['ssl_cert_reqs'])
                ? $this->values->seal($url->withQuery(['ssl_cert_reqs' => 'none']))
                : $database->access->url;
        }

        $this->data[] = new PlannedDataItem(
            key: 'data:'.$database->ref.':_',
            project: $state->project,
            service: $state->keys[$database->ref],
            source: $database->ref,
            dumpEngine: $engine->value,
            path: $path,
            urlRef: $urlRef,
            unlock: $database->access->unlock,
            expectedBytes: $database->sizeBytes,
            question: $question,
            sameHost: $path === DataPath::SameHost ? $same : null,
        );
    }

    /** The managed engine a source engine maps to only when it is the same product (KeyDB → Valkey is a change). */
    private function sameEngine(SourceDatabase $database): ?DatabaseEngine
    {
        return DatabaseEngine::tryFrom($database->engine->value);
    }

    /**
     * @param  list<BlueprintNote>  $notes
     */
    private function version(SourceDatabase $database, DatabaseEngine $engine, ?DatabaseFlavour $flavour, array &$notes): string
    {
        $available = $this->context->engines->versions($engine, $flavour);
        $default = $available[0] ?? throw new LogicException("No versions configured for {$engine->value}.");

        if ($database->version === null || preg_match('/^(\d+)(?:\.(\d+))?/', $database->version, $m) !== 1 || $database->engine->managed() !== $this->sameEngine($database)) {
            return $default;
        }

        foreach ([$m[1].'.'.($m[2] ?? ''), $m[1]] as $candidate) {
            if (in_array($candidate, $available, true)) {
                return $candidate;
            }
        }

        $newest = (int) $default;

        if ((int) $m[1] > $newest) {
            $notes[] = new BlueprintNote(Note::Warning, "Version {$m[1]} is newer than launchroom’s newest ({$default}); a dump that needs it is refused.");
        } else {
            $notes[] = new BlueprintNote(Note::Translated, "Version {$database->version} becomes {$default}.");
        }

        return $default;
    }

    /**
     * One data item per logical database (D134): a server with several
     * becomes one database service, each copied into its own named database.
     */
    private function dataItems(SourceDatabase $database, ProjectState $state): void
    {
        $dumpEngine = $database->engine->dumpEngine();

        if ($dumpEngine === null) {
            return;
        }

        $logical = $database->databases;

        foreach ($this->links as $link) {
            if ($link->to === $database->ref && $link->database !== null && in_array($link->from, $state->members, true) && ! in_array($link->database, $logical, true)) {
                $logical[] = $link->database;
            }
        }

        $logical = array_values(array_filter($logical, static fn (string $name): bool => $name !== '' && strlen($name) <= 255));
        $several = count($logical) > 1;
        $targets = $several ? $this->targetNames($logical, $dumpEngine, $database, $state) : [];
        $state->databases[$database->ref] = ['several' => $several, 'names' => $logical, 'targets' => $targets];

        $reach = $this->answer(NeedsYouType::ReachDatabase->value.':'.$database->ref, NeedsYouType::ReachDatabase);
        $access = $database->access;
        $url = $access->url === null ? null : ConnectionString::parse((string) $this->values->reveal($access->url));
        // On the same server as the old platform the copy goes through the
        // server's import relay (D142): nothing is opened to the internet.
        $same = $reach instanceof NeedsYouAnswer || ! $url instanceof ConnectionString ? null : $this->sameHostTarget($database, $url, $state->project);
        // A database the source doesn't open to the internet is copied from
        // its newest backup at the source; only one without either asks.
        $backupOf = static fn (?string $name): ?SourceBackupFile => array_find($access->backups, static fn (SourceBackupFile $file): bool => $file->database === $name || ($file->database === null && ! $several));
        $reachable = $url instanceof ConnectionString && $this->opensTo($access, $state->project);
        $needsReach = ! $same instanceof SameHostTarget && ! $reach instanceof NeedsYouAnswer && ! $reachable && array_any($logical === [] ? [null] : $logical, static fn (?string $name): bool => ! $backupOf($name) instanceof SourceBackupFile);
        $question = null;

        if ($needsReach || $reach instanceof NeedsYouAnswer) {
            $source = $this->inventory->source->label();
            $asked = $this->ask(NeedsYouType::ReachDatabase, $database->ref, "Let launchroom reach {$database->name}", project: $state->project, detail: "{$database->name} isn’t reachable from outside {$source} yet. Open it to the internet for the copy, paste a link to a dump, upload a dump instead, or start it empty.", unlock: $access->unlock);

            // A link holds the dump of one database; Check again only where
            // reading the source again can find the database opened.
            $asked->choices = array_values(array_filter($asked->choices, static fn (NeedsYouChoice $choice): bool => match ($choice) {
                NeedsYouChoice::BackupLink => ! $several,
                NeedsYouChoice::CheckAgain => $access->unlock?->canRecheck() ?? true,
                default => true,
            }));

            $question = $asked->id;
        }

        foreach ($logical === [] ? [null] : $logical as $name) {
            $backup = $backupOf($name);
            $path = match (true) {
                $same instanceof SameHostTarget => DataPath::SameHost,
                $reach?->choice === NeedsYouChoice::Upload => DataPath::Upload,
                $reach?->choice === NeedsYouChoice::StartEmpty => DataPath::Empty,
                $reach?->choice === NeedsYouChoice::BackupLink => DataPath::BackupLink,
                $url instanceof ConnectionString && ($reachable || $reach?->choice === NeedsYouChoice::CheckAgain) => DataPath::Url,
                $backup instanceof SourceBackupFile => DataPath::BackupFile,
                $url instanceof ConnectionString => DataPath::Url,
                default => DataPath::Upload,
            };

            if ($path === DataPath::BackupFile && ! $reachable) {
                $state->notes[] = new BlueprintNote(Note::Translated, "{$database->name}".($name !== null ? " ({$name})" : '')." isn’t open to the internet at {$this->inventory->source->label()}, so its data comes from its newest backup".($backup->takenAt !== null ? ' of '.CarbonImmutable::parse($backup->takenAt)->utc()->format('j M Y, H:i').' UTC' : '').'.');
            }

            $urlRef = null;

            if ($path === DataPath::Url || $path === DataPath::SameHost) {
                $urlRef = $name !== null && $url->database() !== $name ? $this->values->seal($url->withDatabase($name)) : $access->url;
            }

            if ($path === DataPath::BackupLink) {
                $urlRef = $reach->valueRef;
            }

            $this->data[] = new PlannedDataItem(
                key: 'data:'.$database->ref.':'.($name ?? '_'),
                project: $state->project,
                service: $state->keys[$database->ref],
                source: $database->ref,
                dumpEngine: $dumpEngine,
                path: $path,
                sourceDatabase: $name,
                targetDatabase: $name === null ? null : $targets[$name] ?? null,
                urlRef: $urlRef,
                backup: $path === DataPath::BackupFile ? $backup : null,
                unlock: $access->unlock,
                expectedBytes: $path === DataPath::BackupFile ? $backup->sizeBytes : ($several ? null : $database->sizeBytes),
                question: $path === DataPath::Empty || $path === DataPath::BackupLink || $path === DataPath::Upload && $reach instanceof NeedsYouAnswer ? null : $question,
                sameHost: $path === DataPath::SameHost ? $same : null,
            );
        }

        if ($same instanceof SameHostTarget) {
            $state->notes[] = new BlueprintNote(Note::Translated, "{$database->name} is copied on the server itself, from the container {$same->name}, through launchroom’s import relay.");
        }
    }

    /**
     * Where a same-server copy of $database reads (D142): the source runs on
     * one of the team's servers whose host switch allows it, and the project
     * goes to that server (no other server was picked for it).
     */
    private function sameHostTarget(SourceDatabase $database, ConnectionString $url, string $project): ?SameHostTarget
    {
        $server = $this->sameHostServer($project);

        if (! $server instanceof ImportServerData || ! $server->importRelay) {
            return null;
        }

        return SameHostRules::target($database, $url, $this->inventory->source, $server->id);
    }

    /** The team's server that is the old platform's machine, when the project goes there. */
    private function sameHostServer(string $project): ?ImportServerData
    {
        $id = $this->context->sameHostServer;
        $chosen = $this->answer(NeedsYouType::ChooseServer->value.':'.$project, NeedsYouType::ChooseServer)?->serverId;

        if ($id === null || ($chosen !== null && $chosen !== $id)) {
            return null;
        }

        return array_find($this->context->servers, static fn (ImportServerData $server): bool => $server->id === $id);
    }

    /**
     * Whether launchroom can read a database from outside its source: open
     * to the internet, or behind an IP allow list (Render) that lets in the
     * servers the copy may run on: the one picked for the project, else
     * every server the import could pick. No server with a known address:
     * an allow list stays closed.
     */
    private function opensTo(DataAccess $access, string $project): bool
    {
        if ($access->public || $access->allowList === null) {
            return $access->public;
        }

        $chosen = $this->answer(NeedsYouType::ChooseServer->value.':'.$project, NeedsYouType::ChooseServer)?->serverId;
        $ips = array_values(array_filter(array_map(
            static fn (ImportServerData $server): ?string => $chosen === null || $server->id === $chosen ? $server->publicIp : null,
            $this->context->servers,
        ), is_string(...)));

        return $access->letsIn($ips);
    }

    // ── Services ───────────────────────────────────────────────────────

    /**
     * What each service becomes: an app, an image, a compose stack, or a
     * worker or cron of an app of the same project built from the same code
     * (one build, D101), else its own app; a cron with its own command that
     * runs the image of an image service of the project becomes its cron
     * (D152).
     *
     * @param  list<string>  $members
     * @return array<string, array{form: string, parent: string|null}>
     */
    private function forms(array $members, ProjectState $state): array
    {
        $forms = [];
        $apps = [];
        $images = [];

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if (! $item instanceof SourceService) {
                continue;
            }

            // Config files ride along on a child (D65); a volume needs a service of its own.
            $child = in_array($item->kind, [SourceServiceKind::Worker, SourceServiceKind::Cron], true)
                && array_all($item->volumes, static fn (SourceVolume $volume): bool => $volume->kind === SourceVolumeKind::File)
                && $this->customDomains($item) === [];
            $forms[$ref] = ['form' => match (true) {
                $item->kind === SourceServiceKind::Compose => 'compose',
                $item->kind === SourceServiceKind::Template => 'template',
                $item->git instanceof SourceGit => $child ? 'child' : 'app',
                default => 'image',
            }, 'parent' => null];

            if ($forms[$ref]['form'] === 'app') {
                $apps[$ref] = $this->buildSignature($item);
            }

            if ($forms[$ref]['form'] === 'image' && $item->kind !== SourceServiceKind::Cron && $item->image instanceof SourceImage) {
                $images[$ref] = $item->image->reference;
            }
        }

        // A cron running the image of an image service of the project, with
        // a command of its own, becomes that service's cron (D152).
        foreach ($forms as $ref => $form) {
            $item = $this->items[$ref]['item'];

            if ($form['form'] !== 'image' || ! $item instanceof SourceService || $item->kind !== SourceServiceKind::Cron || ! $item->image instanceof SourceImage
                || $item->start === null || trim($item->start) === '' || $this->customDomains($item) !== []
                || ! array_all($item->volumes, static fn (SourceVolume $volume): bool => $volume->kind === SourceVolumeKind::File)) {
                continue;
            }

            $parent = array_search($item->image->reference, $images, true);

            if ($parent !== false) {
                $forms[$ref] = ['form' => 'child', 'parent' => $state->keys[$parent]];
            }
        }

        foreach ($forms as $ref => $form) {
            if ($form['form'] !== 'child' || $form['parent'] !== null) {
                continue;
            }

            $item = $this->items[$ref]['item'];

            if (! $item instanceof SourceService) {
                continue;
            }

            $parent = array_search($this->buildSignature($item), $apps, true);

            if ($parent !== false) {
                $forms[$ref]['parent'] = $state->keys[$parent];
            } elseif ($item->kind === SourceServiceKind::Cron) {
                $forms[$ref]['form'] = 'orphan_cron';
            } else {
                $forms[$ref]['form'] = 'app';
            }
        }

        return $forms;
    }

    private function buildSignature(SourceService $service): string
    {
        return implode('|', [$service->git?->lookupKey(), $service->git?->branch, trim((string) $service->git?->rootDirectory, '/'), $service->build?->builder->value, $service->build?->dockerfile, $service->build?->target]);
    }

    /**
     * @return list<SourceDomain>
     */
    private function customDomains(SourceService $service): array
    {
        return array_values(array_filter($service->domains, static fn (SourceDomain $domain): bool => ! $domain->generated));
    }

    /**
     * One source service as a blueprint service (variables and connections
     * follow once the whole project exists), plus the crons its scheduled
     * commands become.
     *
     * @param  array{form: string, parent: string|null}  $form
     * @return list<BlueprintService>
     */
    private function service(SourceService $service, array $form, ProjectState $state): array
    {
        if ($form['form'] === 'compose') {
            return $this->compose($service, $state);
        }

        if ($form['form'] === 'template') {
            return $this->fromTemplate($service, $state);
        }

        if ($form['form'] === 'orphan_cron') {
            $this->status[$service->ref] = PlannedServiceStatus::CantImport;
            $this->reasons[$service->ref] = 'It runs on a schedule, and launchroom runs scheduled jobs as crons of an app built from the same code. No such app is imported.';

            return [];
        }

        $key = $state->keys[$service->ref];
        $notes = [];
        $parent = $form['parent'];
        $startCommand = $this->argv($service->start, 'start command', $notes);
        $kind = match (true) {
            $form['form'] === 'image', ! $service->git instanceof SourceGit && $startCommand === null => ServiceKind::Image,
            $parent !== null && $startCommand !== null => $service->kind === SourceServiceKind::Cron ? ServiceKind::Cron : ServiceKind::Worker,
            default => ServiceKind::App,
        };
        $web = $kind === ServiceKind::App || $kind === ServiceKind::Image;
        $parent = $web ? null : $parent;

        foreach ($service->unsupported as $unsupported) {
            $notes[] = new BlueprintNote($unsupported->kind === UnsupportedFeature::Other ? Note::Warning : Note::Refused, $unsupported->detail);
        }

        $schedule = null;

        if ($kind === ServiceKind::Cron) {
            $schedule = $this->schedule($service->ref, $service->schedule, $service->timeZone, null, $service->start ?? $service->name, $state);

            if (! $schedule instanceof ScheduleSettings) {
                return [];
            }
        } elseif ($service->kind === SourceServiceKind::Cron) {
            $notes[] = new BlueprintNote(Note::Warning, "It runs on a schedule on {$this->inventory->source->label()}. Here it runs all the time: a cron runs the image of an app or image service, and none of this project runs the same code.");
        }

        $image = null;

        if ($kind === ServiceKind::Image) {
            $image = $this->image($service, $state);

            if ($image === null) {
                $this->status[$service->ref] = PlannedServiceStatus::CantImport;
                $this->reasons[$service->ref] = 'Its image reference can’t be read.';

                return [];
            }
        }

        $build = $kind === ServiceKind::App ? $this->build($service, $state, $notes) : null;
        [$volumes, $files] = $this->mounts($service, $key, $state, $notes, filesOnly: ! $web, files: $kind !== ServiceKind::Cron);

        if (! $web && array_any($service->volumes, static fn (SourceVolume $volume): bool => $volume->kind !== SourceVolumeKind::File)) {
            $notes[] = new BlueprintNote(Note::Ignored, 'Its volumes aren’t imported: it shares its app’s build.');
        }

        if (! $web && $this->customDomains($service) !== []) {
            $notes[] = new BlueprintNote(Note::Ignored, 'Its domains aren’t imported: it has no address of its own here.');
        }

        $healthcheck = null;

        if ($web && $service->healthPath !== null) {
            if (preg_match(HealthcheckSettings::PATH_PATTERN, $service->healthPath) === 1) {
                $healthcheck = new HealthcheckSettings(path: $service->healthPath);
            } else {
                $notes[] = new BlueprintNote(Note::Ignored, "The health check path {$service->healthPath} can’t be used.");
            }
        }

        $scaling = null;

        if ($service->replicas !== null && $service->replicas > 1) {
            [$min, $max] = NumberRangeData::bounds(ScalingSettings::class, 'replicas');
            $scaling = new BlueprintScaling(replicas: (int) max($min, min($max, $service->replicas)));
        }

        $releaseCommand = $this->argv($service->release, 'release command', $notes);
        $domains = $web ? $this->blueprintDomains($service, $key, $state, $notes) : [];
        $state->emit($key);

        $blueprint = new BlueprintService(
            key: $key,
            name: $this->serviceName($service->name),
            kind: $kind,
            image: $image,
            build: $build,
            parent: $parent,
            port: $web && $service->port !== null && $service->port >= 1 && $service->port <= 65535 ? $service->port : null,
            public: $web && ($service->domains !== [] || $service->kind === SourceServiceKind::StaticSite),
            startCommand: $startCommand,
            healthcheck: $healthcheck,
            scaling: $scaling,
            volumes: $volumes,
            notes: $notes,
            files: $files,
            releaseCommand: $releaseCommand,
            schedule: $schedule,
            domains: $domains,
            origin: $this->origin($service->ref, $service->ref),
        );

        return [$blueprint, ...$this->tasks($service, $kind === ServiceKind::App || $kind === ServiceKind::Image ? $key : null, $service->tasks, $state)];
    }

    /**
     * The picker id of the service's repository: one the team's git
     * connections reach, else the one the user picked, else null with a
     * pick_repository question.
     */
    private function repository(SourceService $service, ProjectState $state): ?string
    {
        $git = $service->git ?? throw new LogicException('Only services with a repository have one.');
        $repository = $this->context->repositories[$git->lookupKey()] ?? null;

        if ($repository === null) {
            // A provider named like the source is the platform's own git (Heroku's `git push heroku`): it names no repository.
            $detail = $git->provider === $this->inventory->source->value
                ? "{$this->inventory->source->label()} doesn’t say which repository {$service->name} deploys from. Pick the repository that holds its code, or connect its provider first."
                : "launchroom’s git connections don’t reach {$git->repository}. Pick the repository that holds the same code, or connect its provider first.";
            $question = $this->ask(NeedsYouType::PickRepository, $service->ref, "Pick the repository of {$service->name}", project: $state->project, detail: $detail, repository: $git->repository);
            $repository = $question->answer?->repositoryId;
        }

        return $repository !== null && (PublicId::isValid($repository, 'ghr') || PublicId::isValid($repository, 'gir')) ? $repository : null;
    }

    /**
     * @param  list<BlueprintNote>  $notes
     */
    private function build(SourceService $service, ProjectState $state, array &$notes): BlueprintBuild
    {
        $git = $service->git ?? throw new LogicException('Apps are built from git.');
        $repository = $this->repository($service, $state);

        $builder = match ($service->build?->builder) {
            SourceBuilder::Dockerfile => 'dockerfile',
            SourceBuilder::StaticFiles => 'static',
            SourceBuilder::Railpack => 'railpack',
            default => $service->kind === SourceServiceKind::StaticSite ? 'static' : null,
        };

        if ($service->build?->builder === SourceBuilder::Nixpacks) {
            $notes[] = new BlueprintNote(Note::Translated, 'Built with launchroom’s detection instead of Nixpacks.');
        }

        if ($service->build?->builder === SourceBuilder::Buildpacks) {
            $notes[] = new BlueprintNote(Note::Warning, 'Buildpacks aren’t used here: launchroom detects how to build it. Check the first build.');
        }

        $branch = $git->branch !== null && GitRef::isValid('refs/heads/'.$git->branch) ? $git->branch : null;

        return new BlueprintBuild(
            context: trim($git->rootDirectory, '/'),
            dockerfile: $service->build?->dockerfile,
            target: $service->build?->target !== null && preg_match(Grammar::STAGE_NAME, $service->build->target) === 1 ? $service->build->target : null,
            repository: $repository,
            branch: $branch,
            builder: $builder,
            installCommand: $service->build?->installCommand,
            buildCommand: $service->build?->buildCommand,
        );
    }

    private function image(SourceService $service, ProjectState $state): ?string
    {
        $image = $service->image;
        $parsed = $image instanceof SourceImage ? ImageReference::tryParse($image->reference) : null;

        if (! $image instanceof SourceImage || ! $parsed instanceof ImageReference) {
            return null;
        }

        if ($image->private && ! in_array($parsed->registry, $this->context->registries, true)) {
            $this->ask(NeedsYouType::RegistryCredentials, $service->ref, "Sign in to {$parsed->registry}", project: $state->project, detail: "{$service->name} runs a private image. Add the registry’s sign-in in Settings, then confirm here.", registry: $parsed->registry);
        }

        return $image->reference;
    }

    /**
     * Volumes (created empty, with an upload offered) and file mounts
     * (config files with their content kept by ref). A worker or cron
     * ($filesOnly) gets its config files only; a cron gets none ($files
     * false: D65 writes them into long-running containers).
     *
     * @param  list<BlueprintNote>  $notes
     * @return array{list<string>, list<ConfigFile>}
     */
    private function mounts(SourceService $service, string $key, ProjectState $state, array &$notes, bool $filesOnly = false, bool $files = true): array
    {
        $volumes = [];
        $mounted = [];

        foreach ($service->volumes as $volume) {
            if ($filesOnly && $volume->kind !== SourceVolumeKind::File) {
                continue;
            }

            if (! $files && $volume->kind === SourceVolumeKind::File) {
                $notes[] = new BlueprintNote(Note::Ignored, "The file at {$volume->mountPath} isn’t imported: crons run without config files here. Add what it holds as variables, or as a config file on its app.");

                continue;
            }

            if ($volume->kind === SourceVolumeKind::File) {
                $content = $volume->content;
                $file = new ConfigFile($volume->mountPath, '');

                if ($content === null || ConfigFileRules::errors([new ConfigFile($volume->mountPath, (string) $this->values->reveal($content))], $volumes) !== []) {
                    $notes[] = new BlueprintNote(Note::Ignored, "The file at {$volume->mountPath} can’t be a config file here.");

                    continue;
                }

                $mounted[] = $file;
                $state->literal($key, PlannedLiteral::FILE, $volume->mountPath, $content);

                continue;
            }

            if (! VolumeMountRules::isMountable($volume->mountPath) || in_array($volume->mountPath, $volumes, true)) {
                $notes[] = new BlueprintNote(Note::Refused, "{$volume->mountPath} can’t be a mount path.");

                continue;
            }

            $volumes[] = $volume->mountPath;

            if ($volume->kind === SourceVolumeKind::Bind) {
                $notes[] = new BlueprintNote(Note::Translated, "The host folder at {$volume->mountPath} becomes a volume.");
            }

            // On the same server the old platform's volume can be copied
            // while its containers are stopped (D142).
            $server = $this->sameHostServer($state->project);
            $foreign = $server instanceof ImportServerData && $server->foreignVolumeCopy ? SameHostRules::volume($volume, $this->inventory->source) : null;
            $allowable = $server instanceof ImportServerData && ! $server->foreignVolumeCopy && SameHostRules::volume($volume, $this->inventory->source) !== null;
            $question = $this->ask(NeedsYouType::VolumeData, $service->ref.':'.$volume->mountPath, "Files for {$service->name} at {$volume->mountPath}", project: $state->project, detail: $foreign === null
                ? ($allowable ? "launchroom may not read volumes on {$server->name}. Allow it there with LR_HOST_INSPECTION=on,volumes to copy the files, or upload an archive of them, or start it empty." : 'No platform hands out volume contents. Upload an archive of it, or start it empty.')
                : "Copy the volume {$foreign} on {$server->name} once the old platform’s containers that use it are stopped, upload an archive of it, or start it empty.", mountPath: $volume->mountPath, volume: $foreign);

            if ($foreign === null) {
                $question->choices = array_values(array_filter($question->choices, static fn (NeedsYouChoice $choice): bool => $choice !== NeedsYouChoice::CopyFromServer));
            }

            $copy = $foreign !== null && $question->answer?->choice === NeedsYouChoice::CopyFromServer;

            if ($question->answer?->choice !== NeedsYouChoice::StartEmpty) {
                $this->volumes[] = new PlannedVolumeItem('volume:'.$service->ref.':'.$volume->mountPath, $state->project, $key, $service->ref, $volume->mountPath, $question->id, $volume->sizeBytes, $copy ? $foreign : null, $copy ? $server->id : null);
            }
        }

        return [$volumes, $mounted];
    }

    /**
     * @param  list<BlueprintNote>  $notes
     * @return list<BlueprintDomain>
     */
    private function blueprintDomains(SourceService $service, string $key, ProjectState $state, array &$notes): array
    {
        $hostnames = [];
        $generated = 0;

        foreach ($service->domains as $domain) {
            $hostname = Hostname::normalize($domain->hostname);

            if ($domain->generated) {
                $generated++;

                continue;
            }

            if (! Hostname::isValid($hostname) || Hostname::isLocal($hostname)) {
                $notes[] = new BlueprintNote(Note::Refused, "{$domain->hostname} isn’t a domain launchroom can serve.");

                continue;
            }

            if (! in_array($domain->path, [null, '', '/'], true)) {
                $notes[] = new BlueprintNote(Note::Warning, "{$hostname} serves only {$domain->path} at the source; here it serves the whole domain.");
            }

            if (in_array($hostname, array_map(strtolower(...), $this->context->hostnames), true) || in_array($hostname, $this->plannedHostnames, true)) {
                $question = $this->ask(NeedsYouType::DomainTaken, $hostname, "{$hostname} is in use", project: $state->project, detail: 'Another launchroom service has this domain. Leave it there, or move it to the imported service.', suggestion: $hostname);

                if ($question->choice() !== NeedsYouChoice::MoveHere) {
                    continue;
                }
            }

            $hostnames[$hostname] = $domain;
        }

        if ($generated > 0) {
            $notes[] = new BlueprintNote(Note::Ignored, 'The platform’s own address is dropped; launchroom gives the service its own.');
        }

        $domains = [];

        foreach ($hostnames as $hostname => $domain) {
            $redirect = $domain->redirectTo === null ? null : Hostname::normalize($domain->redirectTo);

            // www.example.com → example.com becomes example.com with its www redirect.
            if ($redirect !== null && $hostname === 'www.'.$redirect && isset($hostnames[$redirect])) {
                continue;
            }

            $www = $domain->www || isset($hostnames['www.'.$hostname]) && Hostname::normalize((string) $hostnames['www.'.$hostname]->redirectTo) === $hostname;

            if ($redirect !== null && ! isset($hostnames[$redirect])) {
                $notes[] = new BlueprintNote(Note::Warning, "{$hostname} redirects to {$redirect} at the source; here it serves the app. Add the redirect on the domain after the import.");
                $redirect = null;
            }

            if ($www && str_starts_with($hostname, 'www.')) {
                $www = false;
            }

            // Response headers ride along on a domain that serves the app (a redirect sends nothing else).
            $headers = $redirect === null ? $domain->headers : [];
            $domains[] = new BlueprintDomain($hostname, $redirect, $www, $headers);
            $this->plannedHostnames[] = $hostname;
            $this->domains[] = new PlannedDomainItem('domain:'.$hostname, $state->project, $key, $hostname, $service->ref, $domain->dnsAtSource, $redirect, $headers, $domain->sourceRecords);

            if ($www) {
                $this->plannedHostnames[] = 'www.'.$hostname;
                $wwwAtSource = $hostnames['www.'.$hostname] ?? null;
                $this->domains[] = new PlannedDomainItem('domain:www.'.$hostname, $state->project, $key, 'www.'.$hostname, $service->ref, $domain->dnsAtSource, $hostname, sourceRecords: $wwwAtSource instanceof SourceDomain ? $wwwAtSource->sourceRecords : []);
            }
        }

        return $domains;
    }

    /**
     * Scheduled commands of an app or image service become its crons (D152:
     * a cron of an image runs the same pinned image); a database's can't.
     *
     * @param  list<SourceSchedule>  $tasks
     * @return list<BlueprintService>
     */
    private function tasks(SourceService $service, ?string $parent, array $tasks, ProjectState $state): array
    {
        $crons = [];

        foreach ($tasks as $task) {
            $subject = $service->ref.':'.$task->name;

            if (! $task->enabled) {
                $state->notes[] = new BlueprintNote(Note::Ignored, "{$task->name} of {$service->name} is paused at the source, so it isn’t imported.");

                continue;
            }

            if ($parent === null) {
                $state->notes[] = new BlueprintNote(Note::Refused, "{$task->name} of {$service->name}: scheduled jobs run as crons of an app or image service.");

                continue;
            }

            $shell = in_array($task->shell, ['sh', 'bash'], true) ? $task->shell : 'sh';
            $schedule = $this->schedule($subject, $task->cron, $task->timeZone, $task->timeoutSeconds, $task->command, $state);

            if (! $schedule instanceof ScheduleSettings) {
                continue;
            }

            $key = $state->freeKey($service->name.'-'.$task->name);
            $state->emit($key);

            // A request-path cron (D139, Vercel crons): the same request on the app's private address.
            if ($task->request instanceof CronRequest) {
                $problems = CronRequestRules::errors($task->request);

                if ($problems !== []) {
                    $state->notes[] = new BlueprintNote(Note::Refused, "{$task->name} of {$service->name}: ".reset($problems));

                    continue;
                }

                $schedule->request = $task->request;
                $crons[] = new BlueprintService(
                    key: $key,
                    name: $this->serviceName($task->name),
                    kind: ServiceKind::Cron,
                    parent: $parent,
                    notes: [new BlueprintNote(Note::Translated, "Requests {$task->request->label()} on {$service->name} at its private address on every run"
                        .($task->request->sendsCronSecret() ? ', with its CRON_SECRET as the bearer token' : '').'.')],
                    schedule: $schedule,
                    origin: $this->origin($subject, $service->ref),
                );

                continue;
            }

            $crons[] = new BlueprintService(
                key: $key,
                name: $this->serviceName($task->name),
                kind: ServiceKind::Cron,
                parent: $parent,
                startCommand: [$shell, '-c', $task->command],
                notes: [new BlueprintNote(Note::Translated, "Runs `{$task->command}` with {$shell} in a new container of {$service->name}’s image, not inside the running one.")],
                schedule: $schedule,
                origin: $this->origin($subject, $service->ref),
            );
        }

        return $crons;
    }

    private function schedule(string $subject, ?string $cron, string $timeZone, ?int $timeout, string $command, ProjectState $state): ?ScheduleSettings
    {
        // Coolify writes macros without the @ (`daily`).
        $cron = $cron === null ? null : (isset(CronGrammar::MACROS['@'.strtolower(trim($cron))]) ? '@'.trim($cron) : trim($cron));
        $expanded = $cron === null ? null : CronGrammar::expand($cron);
        $valid = $expanded !== null && CronGrammar::error($expanded) === null;

        if (! $valid) {
            $question = $this->ask(NeedsYouType::CronSchedule, $subject, 'Add a schedule', project: $state->project, detail: $cron === null ? 'The source has no schedule launchroom can read.' : "“{$cron}” isn’t a schedule launchroom can read.", command: $command);
            $answer = $question->answer;
            $expanded = $answer?->choice === NeedsYouChoice::SetSchedule && $answer->text !== null ? CronGrammar::expand(trim($answer->text)) : null;

            if ($expanded === null || CronGrammar::error($expanded) !== null) {
                return null;
            }
        }

        return new ScheduleSettings(
            cron: $expanded,
            timeZone: CronGrammar::timeZoneError($timeZone) === null ? $timeZone : 'UTC',
            timeoutSeconds: $timeout === null ? null : max(ScheduleSettings::MIN_TIMEOUT_SECONDS, min(ScheduleSettings::MAX_TIMEOUT_SECONDS, $timeout)),
        );
    }

    /**
     * A source command string as argv: split like Compose, or run through
     * `sh -c` as the source runs it when it uses shell syntax.
     *
     * @param  list<BlueprintNote>  $notes
     * @return list<string>|null
     */
    private function argv(?string $command, string $label, array &$notes): ?array
    {
        if ($command === null || trim($command) === '') {
            return null;
        }

        try {
            $argv = CommandLine::split($command);
        } catch (InvalidArgumentException) {
            $notes[] = new BlueprintNote(Note::Translated, "The {$label} uses shell syntax, so it runs through sh -c as on {$this->inventory->source->label()}.");

            return ['sh', '-c', $command];
        }

        return $argv === [] || count($argv) > 256 ? null : $argv;
    }

    /**
     * A Compose stack through launchroom's Compose import (D44), its
     * services renamed into the project and its values kept by ref.
     *
     * @return list<BlueprintService>
     */
    private function compose(SourceService $service, ProjectState $state): array
    {
        $yaml = (string) $this->values->reveal($service->compose?->file);
        $env = [];
        // .env values that point at something imported become references; the
        // Compose import sees a placeholder, swapped back after it translated.
        $placeholders = [];

        foreach ($service->variables as $variable) {
            $value = $variable->readable && ! $variable->preview ? $this->values->reveal($variable->value) : null;
            $link = $this->rewrites[$service->ref.'|'.$variable->key.'|0'] ?? null;
            $rewritten = $value !== null && $link instanceof VariableLink ? $this->rewrite($link, $service->ref, $state) : null;

            if ($rewritten !== null) {
                $placeholder = 'lrimport'.count($placeholders).'value';
                $placeholders[$placeholder] = $rewritten[0];
                $value = $placeholder;
            }

            if ($value !== null) {
                $env[$variable->key] = $value;
            }
        }

        try {
            $translation = ComposeTranslator::translate($yaml, new TranslationOptions(
                engines: $this->context->engines,
                values: $env,
                repository: $service->git instanceof SourceGit,
                name: $service->name,
            ));
        } catch (ComposeRejected $e) {
            $this->status[$service->ref] = PlannedServiceStatus::CantImport;
            $this->reasons[$service->ref] = 'Its Compose file can’t be imported: '.$e->getMessage();

            return [];
        }

        return $this->stack($service, $translation, $state, $placeholders)[0];
    }

    /**
     * A translated stack (a Compose file or a template) renamed into the
     * project: the first service takes the source service's key, references
     * and shared variables follow the new names, values are kept by ref.
     *
     * @param  array<string, string>  $placeholders  stand-ins for rewritten .env values => their references
     * @return array{list<BlueprintService>, array<string, string>} the services, and stack key => project key
     */
    private function stack(SourceService $service, ComposeTranslation $translation, ProjectState $state, array $placeholders): array
    {
        $repository = $service->git instanceof SourceGit && array_any($translation->blueprint->services, static fn (BlueprintService $translated): bool => $translated->kind === ServiceKind::App)
            ? $this->repository($service, $state)
            : null;

        // Compose keys → project keys; the stack's first service takes the source service's key.
        $renamed = [];

        foreach ($translation->blueprint->services as $index => $translated) {
            $renamed[$translated->key] = $index === 0 ? $state->keys[$service->ref] : $state->freeKey($translated->key);
        }

        $sharedRenamed = [];

        foreach ($translation->blueprint->sharedVariables as $variable) {
            $sharedRenamed[$variable->key] = $state->sharedKey('compose:'.$service->ref, $variable->key);
        }

        $rewrite = static fn (string $value): string => strtr(VariableReferences::replace($value, static fn (VariableReference $reference): ?string => match (true) {
            $reference->scope === 'shared' && isset($sharedRenamed[$reference->key]) => '${{shared.'.$sharedRenamed[$reference->key].'}}',
            $reference->scope !== null && isset($renamed[$reference->scope]) => '${{'.$renamed[$reference->scope].'.'.$reference->key.'}}',
            default => null,
        }), $placeholders);

        foreach ($translation->blueprint->sharedVariables as $variable) {
            $state->shared[$sharedRenamed[$variable->key]] = $this->keep(null, new BlueprintVariable($sharedRenamed[$variable->key], $rewrite($variable->value), $variable->secret), $state);
        }

        $services = [];
        $root = trim((string) $service->git?->rootDirectory, '/');

        foreach ($translation->blueprint->services as $index => $translated) {
            $key = $renamed[$translated->key];
            $copy = clone $translated;
            $copy->key = $key;
            $copy->parent = $translated->parent === null ? null : $renamed[$translated->parent] ?? null;
            $copy->connections = array_map(static fn (BlueprintConnection $connection): BlueprintConnection => new BlueprintConnection($renamed[$connection->to] ?? $connection->to, $connection->style), $translated->connections);
            $copy->provides = array_map(static fn (BlueprintVariable $variable): BlueprintVariable => new BlueprintVariable($variable->key, $rewrite($variable->value), $variable->secret), $translated->provides);
            $copy->variables = array_map(fn (BlueprintVariable $variable): BlueprintVariable => $this->keep($key, new BlueprintVariable($variable->key, $rewrite($variable->value), $variable->secret), $state), $translated->variables);
            $copy->files = array_map(function (ConfigFile $file) use ($key, $state): ConfigFile {
                $state->literal($key, PlannedLiteral::FILE, $file->path, $this->values->seal($file->content));

                return new ConfigFile($file->path, '');
            }, $translated->files);
            $copy->origin = $this->origin($service->ref.'#'.$translated->key, $service->ref);

            if ($copy->build instanceof BlueprintBuild) {
                $copy->build = new BlueprintBuild(
                    context: trim($root.'/'.$copy->build->context, '/'),
                    dockerfile: $copy->build->dockerfile,
                    target: $copy->build->target,
                    repository: $repository,
                    branch: $service->git?->branch,
                );
            }

            if ($index === 0) {
                $copy->notes = [...$translation->notes, ...$copy->notes];
            }

            $composeDomains = array_values(array_filter($service->domains, static fn (SourceDomain $domain): bool => $domain->composeService !== null && Slug::from($domain->composeService) === $translated->key || ($domain->composeService === null && $index === 0)));

            if ($composeDomains !== [] && $copy->kind->isWeb()) {
                // A stack service often publishes no port: the platform's domain names the one it routes to.
                $copy->port ??= array_find(array_map(static fn (SourceDomain $domain): ?int => $domain->port, $composeDomains), static fn (?int $port): bool => $port !== null);
                $notes = $copy->notes;
                $copy->domains = $this->blueprintDomains(new SourceService($service->ref, $service->name, SourceServiceKind::App, domains: $composeDomains), $key, $state, $notes);
                $copy->notes = $this->withoutImportedLabelHosts($notes, $composeDomains);
                $copy->public = true;
            }

            $state->emit($key);
            $services[] = $copy;

            $tasks = array_values(array_filter($service->tasks, static fn (SourceSchedule $task): bool => ($task->composeService === null ? $index === 0 : Slug::from($task->composeService) === $translated->key)));
            array_push($services, ...$this->tasks($service, $copy->kind === ServiceKind::App || $copy->kind === ServiceKind::Image ? $key : null, $tasks, $state));
        }

        foreach ($translation->skipped as $skipped) {
            $state->notes[] = new BlueprintNote(Note::Refused, "{$skipped->name} ({$service->name}): {$skipped->reason}");
        }

        foreach ($services as $translated) {
            $this->stackData($service, $translated, $state);
        }

        return [$services, $renamed];
    }

    /**
     * The translator asks to add a proxy label's hosts as domains after the
     * import; the hosts the source's own domains bring are left out of that
     * note, and the note goes when nothing is left.
     *
     * @param  list<BlueprintNote>  $notes
     * @param  list<SourceDomain>  $domains
     * @return list<BlueprintNote>
     */
    private function withoutImportedLabelHosts(array $notes, array $domains): array
    {
        $imported = array_map(static fn (SourceDomain $domain): string => strtolower($domain->hostname), $domains);
        $kept = [];

        foreach ($notes as $note) {
            $hosts = ComposeTranslator::labelDomainHosts($note);

            if ($hosts === null) {
                $kept[] = $note;

                continue;
            }

            $left = array_values(array_filter($hosts, static fn (string $host): bool => ! in_array(strtolower($host), $imported, true)));

            if ($left !== []) {
                $kept[] = new BlueprintNote($note->kind, ComposeTranslator::labelDomainsNote($left), $note->field, $note->line);
            }
        }

        return $kept;
    }

    /**
     * The data of a database inside a Compose stack: no platform opens it
     * to the outside or backs it up, so the user uploads a dump of it or
     * lets it start empty, never silently empty.
     */
    private function stackData(SourceService $stack, BlueprintService $translated, ProjectState $state): void
    {
        $dumpEngine = match ($translated->database?->engine) {
            DatabaseEngine::Postgres => 'postgres',
            DatabaseEngine::MySql => 'mysql',
            DatabaseEngine::MariaDb => 'mariadb',
            DatabaseEngine::MongoDb => 'mongodb',
            default => null,
        };

        if ($translated->kind !== ServiceKind::Database || $dumpEngine === null) {
            return;
        }

        $subject = $stack->ref.'#'.$translated->key;
        $reach = $this->answer(NeedsYouType::ReachDatabase->value.':'.$subject, NeedsYouType::ReachDatabase);
        $question = $this->ask(NeedsYouType::ReachDatabase, $subject, "Data of {$translated->name}", project: $state->project, detail: "{$translated->name} runs inside the Compose stack {$stack->name}, so launchroom can’t reach it from outside {$this->inventory->source->label()}. Upload a dump of it, or start it empty.");
        $question->choices = [NeedsYouChoice::Upload, NeedsYouChoice::StartEmpty];

        $this->data[] = new PlannedDataItem(
            key: 'data:'.$subject.':_',
            project: $state->project,
            service: $translated->key,
            source: $subject,
            dumpEngine: $dumpEngine,
            path: $reach?->choice === NeedsYouChoice::StartEmpty ? DataPath::Empty : DataPath::Upload,
            question: $reach instanceof NeedsYouAnswer ? null : $question->id,
        );
    }

    /**
     * A backend that becomes one of launchroom's templates (a Supabase
     * project, docs/25 §2.4): the template as it ships, renamed into the
     * project like a stack, with the source's values set on its services
     * and one data item for its database.
     *
     * @return list<BlueprintService>
     */
    private function fromTemplate(SourceService $service, ProjectState $state): array
    {
        $source = $service->template ?? throw new LogicException('A template service without its template.');
        $definition = $this->context->templates[$source->id] ?? throw new LogicException("The planner has no template {$source->id}.");

        try {
            $translation = TemplateCompiler::compile($definition, [], $this->context->engines, name: $service->name);
        } catch (TemplateInvalid $e) {
            $this->status[$service->ref] = PlannedServiceStatus::CantImport;
            $this->reasons[$service->ref] = 'The template can’t be used: '.implode(' ', $e->problems);

            return [];
        }

        [$services, $renamed] = $this->stack($service, $translation, $state, []);
        $state->templateServices[$service->ref] = $renamed;
        $byKey = [];

        foreach ($services as $index => $translated) {
            $byKey[$translated->key] = $index;
            // A built-in template is curated: how its lines translate isn't news.
            $translated->notes = array_values(array_filter($translated->notes, static fn (BlueprintNote $note): bool => $note->kind !== Note::Translated));
        }

        foreach ($source->variables as $override) {
            $index = $byKey[$renamed[$override->service] ?? ''] ?? null;

            if ($index === null) {
                $state->notes[] = new BlueprintNote(Note::Ignored, "{$override->variable->key}: the template has no service {$override->service}.");

                continue;
            }

            $target = $services[$index];
            $key = $target->key;
            $original = array_find($target->variables, static fn (BlueprintVariable $variable): bool => $variable->key === $override->variable->key);
            $target->variables = array_values(array_filter($target->variables, static fn (BlueprintVariable $variable): bool => $variable->key !== $override->variable->key));
            $state->literals = array_values(array_filter($state->literals, static fn (PlannedLiteral $literal): bool => ! ($literal->service === $key && $literal->kind === PlannedLiteral::VARIABLE && $literal->name === $override->variable->key)));

            if ($override->expression !== null) {
                $value = VariableReferences::replace($override->expression, static fn (VariableReference $reference): ?string => $reference->scope !== null && isset($renamed[$reference->scope]) ? '${{'.$renamed[$reference->scope].'.'.$reference->key.'}}' : null);
                $target->variables[] = new BlueprintVariable($override->variable->key, $value, $override->variable->secret);

                continue;
            }

            $translated = $this->variable($service->ref, $key, $override->variable, $state, $service->name);

            if ($translated instanceof BlueprintVariable) {
                // A value the template keeps as config (Supabase's anon key) stays config,
                // unless the value kept from the source has a credential's shape.
                $kept = $override->variable->readable && $translated->value === '' ? $this->values->reveal($override->variable->value) : null;
                $credential = is_string($kept) && ! VariableExposure::isBrowserInlined($translated->key) && EnvFileParser::looksSecret($kept);
                $secret = $original instanceof BlueprintVariable ? $original->secret || $override->variable->secret || $credential : $translated->secret;
                $target->variables[] = new BlueprintVariable($translated->key, $translated->value, $secret, $translated->previews);
            }
        }

        $first = $services[0] ?? null;

        if ($first instanceof BlueprintService) {
            $notes = array_map(static fn (string $note): BlueprintNote => new BlueprintNote(Note::Translated, $note), $source->notes);

            // What stays at the source doesn't stop the template: warnings, not refusals.
            foreach ($service->unsupported as $unsupported) {
                $notes[] = new BlueprintNote(Note::Warning, $unsupported->detail);
            }

            $first->notes = [...$first->notes, ...$notes];
        }

        $this->templateData($service, $source, $renamed, $state);

        return $services;
    }

    /**
     * Object storage (D144, docs/25 §4.5): the buckets the project's
     * services use. S3 buckets (found in their variables) are copied into
     * one Bucket service of the project, and the variables that pointed at
     * the source point at it; Supabase Storage goes into the template's own
     * storage, after its database (the file records) arrived; a blob store's
     * public files are fetched from the URLs the imported database holds.
     * Keys the source doesn't hand out are a bucket_keys question; "Keep it
     * there" leaves the files and the variables as they were.
     *
     * @param  list<string>  $members
     */
    private function objectStorage(array $members, ProjectState $state): ?BlueprintService
    {
        /** @var array<string, array{bucket: SourceBucket, roles: array<string, array<string, string>>}> $found */
        $found = [];

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if (! $item instanceof SourceService || ! $this->status[$ref]->isImported()) {
                continue;
            }

            foreach ($this->items[$ref]['environment']->buckets as $bucket) {
                $found[$bucket->ref] ??= ['bucket' => $bucket, 'roles' => []];
            }

            foreach (EnvBuckets::detect($ref, $item->variables, $this->values) as $detected) {
                $known = $found[$detected['bucket']->ref] ?? ['bucket' => $detected['bucket'], 'roles' => []];
                $known['roles'][$ref] = $detected['roles'];

                if (! in_array($ref, $known['bucket']->usedBy, true)) {
                    $known['bucket']->usedBy[] = $ref;
                }

                $found[$detected['bucket']->ref] = $known;
            }
        }

        if ($found === []) {
            return null;
        }

        $label = $this->inventory->source->label();
        $storageKey = null;
        /** @var list<BucketSettings> $targets */
        $targets = [];
        $relational = array_find($this->data, static fn (PlannedDataItem $data): bool => $data->project === $state->project
            && $data->path !== DataPath::Empty && in_array($data->dumpEngine, ['postgres', 'mysql', 'mariadb'], true));

        foreach ($found as ['bucket' => $bucket, 'roles' => $roles]) {
            $size = $bucket->objects === null ? '' : ' ('.number_format($bucket->objects).' '.($bucket->objects === 1 ? 'file' : 'files').($bucket->sizeBytes !== null ? ', '.Number::fileSize($bucket->sizeBytes, 1) : '').')';

            if ($bucket->kind === SourceBucketKind::Urls && ! $relational instanceof PlannedDataItem) {
                $state->notes[] = new BlueprintNote(Note::Warning, "The {$bucket->name} files stay at {$label}: launchroom copies them from the links in the project’s database, and none is imported with it.");

                continue;
            }

            $question = null;

            if ($bucket->kind !== SourceBucketKind::Urls && ($bucket->accessKey === null || $bucket->secretKey === null)) {
                $asked = $this->ask(NeedsYouType::BucketKeys, $bucket->ref, "Add keys to copy the files of {$bucket->name}", project: $state->project, detail: $bucket->kind === SourceBucketKind::Supabase
                    ? 'Supabase hands out S3 keys only in its dashboard: create an access key under Project Settings, Storage, S3 access keys, and paste it here. Or keep the files at Supabase for now.'
                    : "{$label} doesn’t hand out this bucket’s keys. Paste an access key that can read it, or keep the files there for now.");

                if ($asked->answer?->choice === NeedsYouChoice::KeepAtSource) {
                    $state->notes[] = new BlueprintNote(Note::Warning, "The files of {$bucket->name}{$size} stay at {$label}, as you chose.");

                    continue;
                }

                $question = $asked->id;
            }

            // An S3 bucket may stay where it is (D150): production uses it from
            // there, previews get their own bucket on the server.
            $atProvider = $bucket->kind === SourceBucketKind::S3 && self::providerEndpoint($bucket) !== null
                && $this->ask(NeedsYouType::BucketHome, $bucket->ref, "Storage location for the files of {$bucket->name}", project: $state->project, detail: 'Copy them to your server, or keep them where they are and use them from there in production. Previews get their own bucket on your server either way.')->choice() === NeedsYouChoice::UseAtProvider;

            if ($bucket->kind === SourceBucketKind::Supabase) {
                $owner = $bucket->usedBy[0] ?? '';
                $target = $state->templateServices[$owner]['storage'] ?? null;

                if ($target === null) {
                    continue;
                }

                $this->buckets[] = new PlannedBucketItem(
                    key: 'bucket:'.$bucket->ref,
                    project: $state->project,
                    source: $bucket->ref,
                    name: $bucket->name,
                    from: $bucket,
                    kind: $bucket->kind,
                    service: $target,
                    targetBucket: (string) $bucket->bucket,
                    question: $question,
                    dataItem: 'data:'.$owner.':_',
                    objects: $bucket->objects,
                    expectedBytes: $bucket->sizeBytes,
                    publicUrl: $bucket->publicUrl,
                    public: $bucket->public,
                    publicVia: $state->templateServices[$owner]['kong'] ?? null,
                );
                $state->notes[] = new BlueprintNote(Note::Translated, "The files of {$bucket->name}{$size} are copied into Storage after the database: its file records come with the data.");

                continue;
            }

            $storageKey ??= $state->freeKey('storage');
            // At the provider the bucket keeps its name, so apps that name it work in previews too.
            $name = $atProvider ? (string) $bucket->bucket : EnvBuckets::targetName($bucket->bucket ?? $bucket->name);

            for ($i = 2; array_any($targets, static fn (BucketSettings $taken): bool => $taken->name === $name); $i++) {
                $name = EnvBuckets::targetName(substr($name, 0, 58).'-'.$i);
            }

            $targets[] = new BucketSettings($name, $bucket->public);
            $this->buckets[] = new PlannedBucketItem(
                key: 'bucket:'.$bucket->ref,
                project: $state->project,
                source: $bucket->ref,
                name: $bucket->name,
                from: $bucket,
                kind: $bucket->kind,
                service: $storageKey,
                targetBucket: $name,
                question: $question,
                database: $bucket->kind === SourceBucketKind::Urls ? $relational->service : null,
                dataItem: $bucket->kind === SourceBucketKind::Urls ? $relational->key : null,
                objects: $bucket->objects,
                expectedBytes: $bucket->sizeBytes,
                publicUrl: $bucket->publicUrl,
                public: $bucket->public,
                publicVia: $storageKey,
                atProvider: $atProvider,
            );
            $state->notes[] = new BlueprintNote(Note::Translated, match (true) {
                $atProvider => "The files of {$bucket->name}{$size} stay where they are: production’s Bucket service {$storageKey} uses them from there, and previews get their own bucket on your server.",
                $bucket->kind === SourceBucketKind::Urls => "The public {$bucket->name} files the database links to are copied into the bucket {$name} after the data. Private ones stay at {$label}.",
                default => "The files of {$bucket->name}{$size} are copied into the bucket {$name} once the project runs. Nothing at {$label} is deleted.",
            });

            foreach ($roles as $consumer => $byKey) {
                $prefix = $bucket->prefix === null ? '' : '/'.rtrim($bucket->prefix, '/');

                foreach ($byKey as $variable => $role) {
                    $state->bucketVariables[$consumer][$variable] = match ($role) {
                        'endpoint' => '${{'.$storageKey.'.S3_ENDPOINT}}',
                        'access' => '${{'.$storageKey.'.S3_ACCESS_KEY_ID}}',
                        'secret' => '${{'.$storageKey.'.S3_SECRET_ACCESS_KEY}}',
                        'region' => '${{'.$storageKey.'.S3_REGION}}',
                        default => $name.$prefix,
                    };
                }

                // Plain AWS needed no endpoint: the SDKs read this one.
                if (! in_array('endpoint', $byKey, true)) {
                    $state->bucketExtras[$consumer][] = new BlueprintVariable('AWS_ENDPOINT_URL_S3', '${{'.$storageKey.'.S3_ENDPOINT}}');
                }
            }
        }

        if ($storageKey === null || $targets === []) {
            return null;
        }

        $state->emit($storageKey);
        $state->notes[] = new BlueprintNote(Note::Translated, 'The Bucket service '.$storageKey.' serves the files on the private network. Apps that used the buckets point at it now; set your S3 client to path-style addressing if it isn’t already.');

        return new BlueprintService(
            key: $storageKey,
            name: $storageKey,
            kind: ServiceKind::Bucket,
            logo: 's3',
            buckets: $targets,
        );
    }

    /**
     * Things the project keeps using where they are (D159, D162): what
     * ExternalMatcher finds in a service's variables, complete: a database
     * URL at an address nothing of the import serves (a managed database
     * at a provider, or a source database left behind), email providers
     * with a from address, Stripe, Sentry and the other presets. Each becomes an external service holding
     * production's values; the apps' variables reference it and connect
     * to it. Previews leave it out: the importer can't make safe preview
     * values.
     *
     * @param  list<string>  $members
     * @return list<BlueprintService>
     */
    private function externalServices(array $members, ProjectState $state): array
    {
        $presets = new ExternalPresetVariables($this->context->engines);
        /** @var array<string, array{key: string, preset: ExternalPresetDefinition, rows: array<string, array{string, VariableType}>, host: ?string}> $nodes */
        $nodes = [];

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];

            if (! $item instanceof SourceService || ! $this->status[$ref]->isImported()) {
                continue;
            }

            /** @var array<string, string> $plain production's readable literal values, by key */
            $plain = [];

            foreach ($item->variables as $variable) {
                if (! $variable->preview && $variable->readable && $variable->references === [] && $variable->value !== null) {
                    $plain[$variable->key] = (string) $this->values->reveal($variable->value);
                }
            }

            foreach (ExternalMatcher::match($plain) as $match) {
                $preset = $match->preset;
                $source = new ExternalSource($preset->id);

                // Pointing at something imported with it: a reference to that instead.
                if (! $match->complete() || array_any(array_keys($match->refs), fn (string $key): bool => $this->importedTarget($ref, $key, $state))) {
                    continue;
                }

                try {
                    $rows = $presets->rows($source, $match->fields);
                } catch (DomainRuleViolation) {
                    continue;
                }

                $fields = $match->fields;
                ksort($fields);
                $fingerprint = $preset->id.'|'.hash('sha256', serialize($fields));

                $nodes[$fingerprint] ??= [
                    'key' => $state->freeKey($preset->defaultName()),
                    'preset' => $preset,
                    'rows' => $rows,
                    'host' => ExternalPresetVariables::host($source, array_map(static fn (array $row): string => $row[0], $rows)),
                ];

                $node = $nodes[$fingerprint];

                foreach ($match->refs as $key => $row) {
                    $state->externalVariables[$ref][$key] = '${{'.$node['key'].'.'.$row.'}}';
                }

                $style = match (true) {
                    $preset->sendsEmail() => isset($plain['MAIL_MAILER']) ? ConnectionStyle::Laravel : ConnectionStyle::Api,
                    $preset->engine() instanceof DatabaseEngine => isset($plain['DB_CONNECTION']) ? ConnectionStyle::Laravel : ConnectionStyle::Url,
                    default => ExternalPresetVariables::styles($source)[0],
                };
                $state->externalConnections[$ref][$node['key']] ??= new BlueprintConnection($node['key'], $style);
            }
        }

        $services = [];

        foreach ($nodes as $node) {
            $variables = [];

            foreach ($node['rows'] as $rowKey => [$value, $type]) {
                $variables[] = new BlueprintVariable($rowKey, '', $type === VariableType::Secret);
                $state->literal($node['key'], PlannedLiteral::VARIABLE, $rowKey, $this->values->seal($value));
            }

            $state->emit($node['key']);
            $where = $node['host'] ?? $node['preset']->label();
            $state->notes[] = new BlueprintNote(Note::Translated, "{$node['key']} stays at {$where}: an external service holds production’s values, and the apps that used it connect to it. Previews leave it out until you give it preview values in its settings.");
            $services[] = new BlueprintService(
                key: $node['key'],
                name: $node['key'],
                kind: ServiceKind::External,
                logo: $node['preset']->logo(),
                variables: $variables,
                external: new ExternalSource($node['preset']->id, [], ExternalPreviewValues::None),
            );
        }

        return $services;
    }

    /** Whether this variable points at something imported with it (then it becomes a reference to that). */
    private function importedTarget(string $ref, string $key, ProjectState $state): bool
    {
        $link = $this->rewrites[$ref.'|'.$key.'|0'] ?? null;
        $target = $link?->target === null ? null : ($state->keys[$link->target] ?? null);

        return $target !== null && $state->emitted($target);
    }

    /**
     * The data of a template's database: a restore with the template's
     * profile (db_import `profile`) from the source's connection URL, after
     * the project's first deploy. Without a URL that reaches it: a
     * reach_database question (open it, or start empty).
     *
     * @param  array<string, string>  $renamed
     */
    private function templateData(SourceService $service, SourceTemplate $source, array $renamed, ProjectState $state): void
    {
        $key = $source->database === null ? null : $renamed[$source->database] ?? null;

        if ($key === null || $source->profile === null) {
            return;
        }

        $access = $source->data ?? new DataAccess;
        $url = $access->url === null ? null : ConnectionString::parse((string) $this->values->reveal($access->url));
        $reachable = $url instanceof ConnectionString && $this->opensTo($access, $state->project);
        $reach = $this->answer(NeedsYouType::ReachDatabase->value.':'.$service->ref, NeedsYouType::ReachDatabase);
        $question = null;

        if (! $reachable || $reach instanceof NeedsYouAnswer) {
            $label = $this->inventory->source->label();
            $asked = $this->ask(NeedsYouType::ReachDatabase, $service->ref, "Let launchroom reach the database of {$service->name}", project: $state->project, detail: $url instanceof ConnectionString
                ? "{$label} only lets listed addresses reach this database. Add your launchroom servers to the list for the copy, or start it empty."
                : "launchroom couldn’t open a database login at {$label}. Give the token database access, or start it empty.", unlock: $access->unlock);
            $asked->choices = [NeedsYouChoice::CheckAgain, NeedsYouChoice::StartEmpty];
            $question = $asked->id;
        }

        $path = match (true) {
            $reach?->choice === NeedsYouChoice::StartEmpty => DataPath::Empty,
            $url instanceof ConnectionString => DataPath::Url,
            default => DataPath::Empty,
        };

        if ($path === DataPath::Url && $source->dataVersion !== null) {
            $state->notes[] = new BlueprintNote(Note::Translated, "The data of {$service->name} (Postgres {$source->dataVersion}) is copied once the project runs: roles, schemas, data, sign-in users and storage records.");
        }

        $this->data[] = new PlannedDataItem(
            key: 'data:'.$service->ref.':_',
            project: $state->project,
            service: $key,
            source: $service->ref,
            dumpEngine: 'postgres',
            path: $path,
            urlRef: $path === DataPath::Url ? $access->url : null,
            unlock: $access->unlock,
            expectedBytes: $source->dataBytes,
            question: $path === DataPath::Empty ? null : $question,
            profile: $source->profile,
        );
    }

    /**
     * A translated variable whose value isn't only launchroom expressions is
     * kept by ref, so the plan carries none of the stack's values.
     */
    private function keep(?string $service, BlueprintVariable $variable, ProjectState $state): BlueprintVariable
    {
        if ($this->onlyExpressions($variable->value)) {
            return $variable;
        }

        $state->literal($service, PlannedLiteral::VARIABLE, $variable->key, $this->values->seal($variable->value), $variable->previews);

        return new BlueprintVariable($variable->key, '', $variable->secret, $variable->previews);
    }

    private function onlyExpressions(string $value): bool
    {
        return trim((string) preg_replace('/\$\{\{.*?\}\}/s', '', $value)) === '';
    }

    // ── Variables ──────────────────────────────────────────────────────

    /**
     * @return list<BlueprintVariable>
     */
    private function variables(SourceService $service, string $key, ProjectState $state): array
    {
        $variables = [];

        foreach ($service->variables as $variable) {
            $pointed = $variable->preview ? null : ($state->bucketVariables[$service->ref][$variable->key] ?? $state->externalVariables[$service->ref][$variable->key] ?? null);

            if ($pointed !== null) {
                $variables[] = new BlueprintVariable($variable->key, $pointed, false);

                continue;
            }

            $translated = $this->variable($service->ref, $key, $variable, $state, $service->name);

            if ($translated instanceof BlueprintVariable) {
                $variables[] = $translated;
            }
        }

        $this->usesSupabase($service, $state);

        return [...$variables, ...($state->bucketExtras[$service->ref] ?? [])];
    }

    /**
     * An app of another platform that calls a Supabase project's API keeps
     * calling it there: Supabase moves with its own import (docs/25 §2.4),
     * after which the app connects to it on the canvas.
     */
    private function usesSupabase(SourceService $service, ProjectState $state): void
    {
        if ($this->inventory->source === ImportSourceKind::Supabase) {
            return;
        }

        $keys = [];

        foreach ($service->variables as $variable) {
            $value = $variable->readable ? (string) $this->values->reveal($variable->value) : '';

            if (preg_match('#^https://[a-z]{20}\.supabase\.co/?$#', trim($value)) === 1) {
                $keys[] = $variable->key;
            }
        }

        if ($keys !== []) {
            $state->notes[] = new BlueprintNote(Note::Warning, "{$service->name} calls a Supabase project (".implode(', ', array_unique($keys)).'). It keeps using Supabase. To move it too, import the Supabase project, then connect '.$service->name.' to it: launchroom’s Supabase provides NEXT_PUBLIC_SUPABASE_URL and the keys.');
        }
    }

    /**
     * One variable in launchroom's terms: a reference when it points at
     * something imported with it, else its value by ref, else empty with a
     * value_unknown question.
     */
    private function variable(string $owner, ?string $key, SourceVariable $variable, ProjectState $state, string $ownerName, ?string $as = null): ?BlueprintVariable
    {
        $name = $as ?? $variable->key;

        if (! VariableKey::isValid($name)) {
            $state->notes[] = new BlueprintNote(Note::Ignored, "{$variable->key} of {$ownerName} isn’t a valid variable name here.");

            return null;
        }

        $secret = $variable->secret || VariableType::suggestFor($name) === VariableType::Secret;
        // A literal kept as it is (not rewritten to plain references) is a
        // secret when its value has a credential's shape, such as a URL with
        // a password (docs/25 §5): the source's flag and the key name miss
        // `DATABASE_URL=postgres://app:…@external/db`.
        $make = static fn (string $value, ?string $literal = null): BlueprintVariable => new BlueprintVariable(
            $name,
            $value,
            $secret || ($literal !== null && ! VariableExposure::isBrowserInlined($name) && EnvFileParser::looksSecret($literal)),
            $variable->preview,
        );

        if (! $variable->readable) {
            $question = $this->ask(NeedsYouType::ValueUnknown, $owner.':'.$variable->key.($variable->preview ? ':preview' : ''), "Paste the value of {$variable->key}".($variable->preview ? ' for previews' : ''), project: $state->project, detail: "{$this->inventory->source->label()} doesn’t hand out this value. Copy it from where you keep it.", variable: $variable->key, service: $key);
            $answer = $question->answer;

            if ($answer?->choice === NeedsYouChoice::ProvideValue && $this->values->has($answer->valueRef)) {
                $state->literal($key, PlannedLiteral::VARIABLE, $name, (string) $answer->valueRef, $variable->preview);

                return $make('', (string) $this->values->reveal($answer->valueRef));
            }

            return $make('');
        }

        $link = $this->rewrites[$owner.'|'.$variable->key.'|'.(int) $variable->preview] ?? null;
        $rewritten = $link instanceof VariableLink ? $this->rewrite($link, $owner, $state) : null;

        if ($rewritten !== null) {
            [$value, $plain] = $rewritten;

            if ($plain) {
                return $make($value);
            }

            $state->literal($key, PlannedLiteral::VARIABLE, $name, $this->values->seal($value), $variable->preview);

            return $make('', $value);
        }

        $valueRef = $variable->value;

        if ($valueRef === null) {
            return $make('');
        }

        $this->stillAtSource($variable, $ownerName, $link, $state);
        $state->literal($key, PlannedLiteral::VARIABLE, $name, $valueRef, $variable->preview);

        return $make('', (string) $this->values->reveal($valueRef));
    }

    /**
     * The value in launchroom references, and whether it is plain (only
     * references and names, safe in the plan) or must be kept by ref.
     * Null: it points at something not imported with it.
     *
     * @return array{string, bool}|null
     */
    private function rewrite(VariableLink $link, string $owner, ProjectState $state): ?array
    {
        if ($link->form === VariableLink::TEMPLATE) {
            return $this->template($link, $owner, $state);
        }

        $target = $link->target === null ? null : $state->keys[$link->target] ?? null;

        if ($target === null || ! $state->emitted($target)) {
            return null;
        }

        $item = $this->items[$link->target]['item'];

        if ($item instanceof SourceService) {
            return $this->serviceValue($link, $target);
        }

        $driver = $this->context->engines->for($item->engine->managed() ?? throw new LogicException('Unmanaged engines are never imported.'));
        $ref = static fn (ConnectionPart $part): ?string => ($exported = $driver->exportedKey($part)) === null ? null : '${{'.$target.'.'.$exported.'}}';

        if ($link->form === VariableLink::URL && $link->url instanceof ConnectionString) {
            return $this->databaseUrl($link->url, $target, $driver, $this->targetDatabase($state, $link->target, $link->database));
        }

        $database = $this->targetDatabase($state, $link->target, $link->database);

        return match ($link->part) {
            ReferencePart::Host => [$ref(ConnectionPart::Host).($link->withPort ? ':'.$ref(ConnectionPart::Port) : ''), true],
            ReferencePart::Port => [(string) $ref(ConnectionPart::Port), true],
            ReferencePart::User => [$ref(ConnectionPart::User) ?? 'default', true],
            ReferencePart::Password => $ref(ConnectionPart::Password) === null ? null : [$ref(ConnectionPart::Password), true],
            ReferencePart::Database => [$database ?? $ref(ConnectionPart::Database) ?? '0', true],
            ReferencePart::Url => $database === null
                ? [(string) $ref(ConnectionPart::Url), true]
                : $this->databaseUrl(ConnectionString::parse($this->scheme($driver->engine()).'://host/'.$database) ?? throw new LogicException('A database name always parses.'), $target, $driver, $database),
            default => null,
        };
    }

    /**
     * The source's own template with every placeholder resolved, or null
     * when one points at something not imported with it.
     *
     * @return array{string, bool}|null
     */
    private function template(VariableLink $link, string $owner, ProjectState $state): ?array
    {
        $template = $this->values->reveal($link->template);

        if ($template === null) {
            return null;
        }

        $result = $template;

        foreach ($link->references as $reference) {
            $replacement = $this->placeholder($reference, $owner, $state);

            if ($replacement === null) {
                return null;
            }

            $result = str_replace($reference->placeholder, $replacement, $result);
        }

        return [$result, $this->onlyExpressions($result)];
    }

    /**
     * @return list<SourceVariable>
     */
    private function sharedOf(string $owner): array
    {
        foreach ($this->inventory->projects as $project) {
            $environment = $project->production();

            if ($environment instanceof SourceEnvironment && 'shared:'.$environment->ref === $owner) {
                return $environment->sharedVariables;
            }
        }

        return [];
    }

    private function placeholder(SourceVariableReference $reference, string $owner, ProjectState $state): ?string
    {
        if ($reference->shared) {
            $environment = isset($this->items[$owner]) ? $this->items[$owner]['environment']->ref : substr($owner, strlen('shared:'));
            $key = $state->sharedKey($environment, $reference->key);
            $state->needShared[$environment][$reference->key] = $key;

            return '${{shared.'.$key.'}}';
        }

        if ($reference->target === null) {
            return match ($reference->part) {
                ReferencePart::PrivateHost => '${{PRIVATE_HOST}}',
                ReferencePart::PublicHost => '${{DOMAIN}}',
                ReferencePart::Port => '${{PORT}}',
                default => VariableKey::isValid($reference->key) ? '${{'.$reference->key.'}}' : null,
            };
        }

        $link = $reference->part === ReferencePart::Url
            ? VariableLink::part($reference->target, ReferencePart::Url)
            : VariableLink::part($reference->target, $reference->part);
        $item = $this->items[$reference->target]['item'] ?? null;

        if ($item instanceof SourceService) {
            $target = $state->keys[$reference->target] ?? null;

            if ($target === null || ! $state->emitted($target)) {
                return null;
            }

            return match ($reference->part) {
                ReferencePart::PrivateHost, ReferencePart::Host => '${{'.$target.'.PRIVATE_HOST}}',
                ReferencePart::PublicHost => '${{'.$target.'.DOMAIN}}',
                ReferencePart::Port => '${{'.$target.'.PORT}}',
                ReferencePart::Url => '${{'.$target.'.PRIVATE_URL}}',
                default => VariableKey::isValid($reference->key) ? '${{'.$target.'.'.$reference->key.'}}' : null,
            };
        }

        $value = $this->rewrite($link, $owner, $state);

        return $value === null ? null : $value[0];
    }

    /**
     * A URL to another app (`http://api-x:3000/v1`) at its launchroom address.
     *
     * @return array{string, bool}|null
     */
    private function serviceValue(VariableLink $link, string $target): ?array
    {
        if ($link->form === VariableLink::PART) {
            return match ($link->part) {
                ReferencePart::Host, ReferencePart::PrivateHost => ['${{'.$target.'.PRIVATE_HOST}}'.($link->withPort ? ':${{'.$target.'.PORT}}' : ''), true],
                default => null,
            };
        }

        $url = $link->url;

        if (! $url instanceof ConnectionString || ! in_array($url->scheme, ['http', 'https', 'ws', 'wss', 'grpc'], true)) {
            return null;
        }

        $value = $url->scheme.'://${{'.$target.'.PRIVATE_HOST}}'.($url->port === null ? '' : ':'.$url->port).$url->path.ConnectionString::queryString($url->query);

        return [$value, $url->user === null && $url->query === []];
    }

    /**
     * A connection URL to an imported database in launchroom references:
     * its credentials, host and port, the target database's name, and the
     * source's query without TLS and replica-set settings.
     *
     * @return array{string, bool}
     */
    private function databaseUrl(ConnectionString $url, string $target, DatabaseEngineDriver $driver, ?string $database): array
    {
        $ref = static fn (ConnectionPart $part): ?string => ($exported = $driver->exportedKey($part)) === null ? null : '${{'.$target.'.'.$exported.'}}';
        $query = array_filter($url->query, static fn (string $name): bool => ! in_array(strtolower($name), ConnectionString::DROPPED_QUERY, true) && ! in_array(strtolower($name), ['user', 'password'], true), ARRAY_FILTER_USE_KEY);
        $plain = $query === [];

        foreach ($driver->urlQuery() as $name => $value) {
            $query[$name] = $value;
        }

        $port = in_array($url->scheme, $driver->nativeSchemes(), true) ? $ref(ConnectionPart::NativePort) : null;
        $name = $database ?? $ref(ConnectionPart::Database);
        $path = $name === null ? (preg_match('#^/\d+$#', $url->path) === 1 ? $url->path : '') : '/'.$name;

        if ($url->jdbc) {
            $login = ['user' => (string) $ref(ConnectionPart::User), 'password' => (string) $ref(ConnectionPart::Password)];

            return ['jdbc:'.$url->scheme.'://'.$ref(ConnectionPart::Host).':'.($port ?? $ref(ConnectionPart::Port)).$path.ConnectionString::queryString([...$query, ...$login]), $plain];
        }

        if ($database === null && $query === [] && $url->scheme === $this->scheme($driver->engine()) && ! in_array($driver->engine(), [DatabaseEngine::MongoDb, DatabaseEngine::Redis, DatabaseEngine::Valkey], true) && $url->path !== '' && ($exported = $ref(ConnectionPart::Url)) !== null) {
            return [$exported, true];
        }

        return [$url->scheme.'://'.($ref(ConnectionPart::User) ?? 'default').':'.$ref(ConnectionPart::Password).'@'.$ref(ConnectionPart::Host).':'.($port ?? $ref(ConnectionPart::Port)).$path.ConnectionString::queryString($query), $plain];
    }

    /** The scheme of the engine's own DATABASE_URL. */
    private function scheme(DatabaseEngine $engine): string
    {
        return match ($engine) {
            DatabaseEngine::Postgres => 'postgresql',
            DatabaseEngine::MySql, DatabaseEngine::MariaDb => 'mysql',
            DatabaseEngine::MongoDb => 'mongodb',
            DatabaseEngine::Redis, DatabaseEngine::Valkey => 'redis',
            DatabaseEngine::ClickHouse => 'clickhouse',
            DatabaseEngine::Meilisearch => 'http',
        };
    }

    /** The named database a consumer's logical database lands in, or null for the service's default one. */
    private function targetDatabase(ProjectState $state, string $databaseRef, ?string $logical): ?string
    {
        $info = $state->databases[$databaseRef] ?? null;

        if ($info === null || ! $info['several']) {
            return null;
        }

        return $info['targets'][$logical !== null && isset($info['targets'][$logical]) ? $logical : $info['names'][0]] ?? null;
    }

    /**
     * The database each logical database is copied into (D134.2): its own
     * name when it is a valid identifier (letters, digits, underscores, not
     * a system database), else a derived one, each used once, with a note.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function targetNames(array $names, string $dumpEngine, SourceDatabase $database, ProjectState $state): array
    {
        $targets = [];

        foreach ($names as $name) {
            $target = substr((string) preg_replace('/[^A-Za-z0-9_]/', '_', $name), 0, 63);

            if (trim($target, '_') === '') {
                $target = 'db';
            }

            if (in_array(strtolower($target), self::SYSTEM_DATABASES[$dumpEngine] ?? [], true)) {
                $target = substr($target, 0, 60).'_db';
            }

            $candidate = $target;

            for ($i = 2; in_array($candidate, $targets, true); $i++) {
                $candidate = substr($target, 0, 63 - strlen('_'.$i)).'_'.$i;
            }

            $targets[$name] = $candidate;

            if ($candidate !== $name) {
                $state->notes[] = new BlueprintNote(Note::Translated, "{$name} on {$database->name} is copied into {$candidate}: database names here use letters, digits and underscores.");
            }
        }

        return $targets;
    }

    /** A value left as it is that still names the source: a warning, never a silent break. */
    private function stillAtSource(SourceVariable $variable, string $ownerName, ?VariableLink $link, ProjectState $state): void
    {
        if ($link?->target !== null && isset($this->items[$link->target])) {
            $state->notes[] = new BlueprintNote(Note::Warning, "{$variable->key} of {$ownerName} points at {$this->items[$link->target]['item']->name}, which isn’t imported with it, so it keeps its old value.");

            return;
        }

        $value = (string) $this->values->reveal($variable->value);

        foreach ($this->inventory->sourceHosts as $host) {
            $pattern = str_starts_with($host, '.') ? '/[a-z0-9-]+'.preg_quote($host, '/').'/i' : '/(?<![a-z0-9.-])'.preg_quote($host, '/').'(?![a-z0-9-])/i';

            if (preg_match($pattern, $value, $m) === 1) {
                $state->notes[] = new BlueprintNote(Note::Warning, "{$variable->key} of {$ownerName} still points at {$this->inventory->source->label()} ({$m[0]}). Change it once that part is moved.");

                return;
            }
        }
    }

    /**
     * Shared variables the project's services reference, under the keys
     * they got (a key two source projects both use is renamed).
     *
     * @return list<BlueprintVariable>
     */
    private function sharedVariables(ProjectState $state): array
    {
        $variables = array_values($state->shared);
        // Resolving one shared variable can need another; repeat until nothing new is asked for.
        $done = [];

        while (($pending = array_diff_key($this->flatten($state->needShared), $done)) !== []) {
            foreach ($pending as $id => [$environmentRef, $sourceKey, $key]) {
                $done[$id] = true;

                foreach ($this->sharedOf('shared:'.$environmentRef) as $variable) {
                    if ($variable->key === $sourceKey) {
                        $translated = $this->variable('shared:'.$environmentRef, null, $variable, $state, 'the shared variables', $key);

                        if ($translated instanceof BlueprintVariable) {
                            $variables[] = $translated;
                        }
                    }
                }
            }
        }

        return $variables;
    }

    /**
     * @param  array<string, array<string, string>>  $needed
     * @return array<string, array{string, string, string}>
     */
    private function flatten(array $needed): array
    {
        $flat = [];

        foreach ($needed as $environment => $keys) {
            foreach ($keys as $sourceKey => $key) {
                $flat[$environment.'|'.$sourceKey] = [(string) $environment, (string) $sourceKey, $key];
            }
        }

        return $flat;
    }

    /**
     * @return list<BlueprintConnection>
     */
    private function connections(string $ref, ProjectState $state): array
    {
        $connections = [];

        foreach ($this->links as $link) {
            $target = $state->keys[$link->to] ?? null;

            if ($link->from === $ref && $target !== null && $this->items[$link->to]['item'] instanceof SourceDatabase && $state->emitted($target) && ! isset($connections[$target])) {
                $connections[$target] = new BlueprintConnection($target);
            }
        }

        return array_values($connections);
    }

    // ── Fit ────────────────────────────────────────────────────────────

    /**
     * @param  list<string>  $members
     */
    private function fit(string $key, ProjectBlueprint $blueprint, array $members): PlanFit
    {
        $memory = 0;
        $platform = null;

        foreach ($blueprint->services as $service) {
            if ($service->kind !== ServiceKind::Cron) {
                $memory += $this->context->replicaMemoryMb * ($service->scaling->replicas ?? 1);
            }

            if ($service->database?->flavour === DatabaseFlavour::Postgis) {
                $platform = 'linux/amd64';
            }
        }

        $bytes = 0;

        foreach ($members as $ref) {
            $item = $this->items[$ref]['item'];
            $bytes += $item instanceof SourceDatabase ? $item->sizeBytes ?? 0 : array_sum(array_map(static fn (SourceVolume $volume): int => $volume->sizeBytes ?? 0, $item->volumes));
        }

        $disk = $bytes === 0 ? 0 : (int) ceil($bytes / 1048576 * self::DISK_GROWTH) + self::DISK_MARGIN_MB;
        $servers = array_values(array_filter($this->context->servers, static fn (ImportServerData $server): bool => $platform === null || $server->platform === null || $server->platform === $platform));
        usort($servers, static fn (ImportServerData $a, ImportServerData $b): int => ($b->freeMemoryMb ?? PHP_INT_MAX) <=> ($a->freeMemoryMb ?? PHP_INT_MAX));
        $fits = static fn (ImportServerData $server): bool => ($server->freeMemoryMb === null || $server->freeMemoryMb >= $memory) && ($server->freeDiskMb === null || $server->freeDiskMb >= $disk);

        $chosenId = $this->answer(NeedsYouType::ChooseServer->value.':'.$key, NeedsYouType::ChooseServer)?->serverId;
        $chosen = null;

        foreach ($this->context->servers as $server) {
            if ($server->id === $chosenId) {
                $chosen = $server;
            }
        }

        // The old platform's own server first: its data is copied there
        // (D142). Without room there, the user picks another one, and the
        // data then takes the usual way.
        $same = $chosen === null ? $this->sameHostServer($key) : null;

        if ($same instanceof ImportServerData) {
            $chosen = $same;

            if (! $fits($same)) {
                $this->ask(NeedsYouType::ChooseServer, $key, 'Pick a server with room', project: $key, detail: implode(' ', $this->fitProblems($same, $memory, $disk)), servers: $this->context->servers);
            }
        }

        $chosen ??= array_values(array_filter($servers, $fits))[0] ?? null;

        if ($chosen !== null) {
            return new PlanFit($memory, $disk, $platform, $chosen->id, $chosen->name, $fits($chosen), $fits($chosen) ? [] : $this->fitProblems($chosen, $memory, $disk));
        }

        if ($this->context->servers === []) {
            return new PlanFit($memory, $disk, $platform, fits: false, problems: ['No server runs apps yet. Add one before the import starts.']);
        }

        $best = $servers[0] ?? $this->context->servers[0];
        $problems = $platform !== null && $servers === [] ? ['PostGIS runs on amd64 servers only, and none is online.'] : $this->fitProblems($best, $memory, $disk);
        $this->ask(NeedsYouType::ChooseServer, $key, 'Pick a server with room', project: $key, detail: implode(' ', $problems), servers: $this->context->servers);

        return new PlanFit($memory, $disk, $platform, fits: false, problems: $problems);
    }

    /**
     * @return list<string>
     */
    private function fitProblems(ImportServerData $server, int $memory, int $disk): array
    {
        $problems = [];

        if ($server->freeMemoryMb !== null && $server->freeMemoryMb < $memory) {
            $problems[] = 'Needs about '.$this->size($memory)." of memory; {$server->name} has ".$this->size($server->freeMemoryMb).' free.';
        }

        if ($server->freeDiskMb !== null && $server->freeDiskMb < $disk) {
            $problems[] = 'Needs about '.$this->size($disk)." of disk for its data; {$server->name} has ".$this->size($server->freeDiskMb).' free.';
        }

        return $problems;
    }

    private function size(int $mb): string
    {
        return $mb >= 1024 ? rtrim(rtrim(number_format($mb / 1024, 1), '0'), '.').' GB' : "{$mb} MB";
    }

    // ── Questions ──────────────────────────────────────────────────────

    /**
     * The question with this id, asked once, with the user's answer when it
     * is one the type offers.
     *
     * @param  list<ImportServerData>  $servers
     */
    private function ask(NeedsYouType $type, string $subject, string $title, ?string $project = null, ?string $detail = null, ?string $variable = null, ?string $service = null, ?string $suggestion = null, array $servers = [], ?DataUnlock $unlock = null, ?string $registry = null, ?string $mountPath = null, ?string $extension = null, ?string $command = null, ?string $repository = null, ?string $volume = null): NeedsYouQuestion
    {
        $id = $type->value.':'.$subject;

        return $this->questions[$id] ??= new NeedsYouQuestion(
            id: $id,
            type: $type,
            wait: $type->wait(),
            subject: $subject,
            title: $title,
            choices: $type->choices(),
            project: $project,
            detail: $detail,
            answer: $this->answer($id, $type),
            variable: $variable,
            service: $service,
            suggestion: $suggestion,
            servers: $servers,
            unlock: $unlock,
            registry: $registry,
            mountPath: $mountPath,
            volume: $volume,
            extension: $extension,
            command: $command,
            repository: $repository,
        );
    }

    /** The user's answer to $id, when its choice is one $type offers and carries what that choice needs. */
    private function answer(string $id, NeedsYouType $type): ?NeedsYouAnswer
    {
        $answer = $this->choices->answer($id);

        if (! $answer instanceof NeedsYouAnswer || ! in_array($answer->choice, $type->choices(), true)) {
            return null;
        }

        $complete = match ($answer->choice) {
            NeedsYouChoice::ProvideValue, NeedsYouChoice::BackupLink, NeedsYouChoice::ProvideKeys => $this->values->has($answer->valueRef),
            NeedsYouChoice::Rename, NeedsYouChoice::SetSchedule, NeedsYouChoice::CopyFromServer => $answer->text !== null && trim($answer->text) !== '',
            NeedsYouChoice::UseServer => $answer->serverId !== null,
            NeedsYouChoice::PickRepository => $answer->repositoryId !== null,
            default => true,
        };

        return $complete ? $answer : null;
    }

    private function waitsOnQuestion(string $ref): bool
    {
        return array_any($this->questions, fn (NeedsYouQuestion $question): bool => ! $question->isSettled() && ($question->subject === $ref || str_starts_with($question->subject, $ref.':')));
    }

    /** Where a planned service came from: $ref is the source item, or `item:task` / `item#composeService` for what it brought along. */
    private function origin(string $ref, string $item): BlueprintOrigin
    {
        return new BlueprintOrigin($this->inventory->source, $this->items[$item]['project']->ref, $ref, $this->context->scope);
    }

    private function serviceName(string $name): string
    {
        $name = trim($name);

        return mb_substr($name === '' ? 'service' : $name, 0, 63);
    }

    /**
     * @param  list<string>  $items
     */
    private function sentenceList(array $items): string
    {
        return match (count($items)) {
            0 => '',
            1 => $items[0],
            default => implode(', ', array_slice($items, 0, -1)).' and '.$items[count($items) - 1],
        };
    }

    /**
     * Where an S3 bucket the import found is reached, when its files may
     * stay there (D150): its endpoint (plain AWS: the region's), and only
     * for a bucket whose name works as a Bucket service bucket.
     */
    public static function providerEndpoint(SourceBucket $bucket): ?string
    {
        $endpoint = $bucket->endpoint ?? ($bucket->region === null ? null : "https://s3.{$bucket->region}.amazonaws.com");

        if ($endpoint === null || $bucket->bucket === null || $bucket->prefix !== null || ! str_starts_with($endpoint, 'https://') || $bucket->path !== null) {
            return null;
        }

        return EnvBuckets::targetName($bucket->bucket) === $bucket->bucket ? rtrim($endpoint, '/') : null;
    }
}
