<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Data\Blueprints\BlueprintConnection;
use App\Data\Blueprints\BlueprintNote;
use App\Data\Blueprints\BlueprintVariable;
use App\Data\Imports\PlannedLiteral;
use App\Support\Slug;

/**
 * What the planner builds up while it translates one launchroom project
 * (docs/25 §3.4): blueprint keys, the services it emitted, values kept by
 * ref, shared variables and project notes.
 */
final class ProjectState
{
    /** @var array<string, string> source ref => blueprint key */
    public array $keys = [];

    /** @var list<BlueprintNote> */
    public array $notes = [];

    /** @var list<PlannedLiteral> */
    public array $literals = [];

    /** @var array<string, array{several: bool, names: list<string>, targets: array<string, string>}> database ref => its logical databases and the databases they are copied into */
    public array $databases = [];

    /** @var array<string, BlueprintVariable> shared variables translated so far, by key */
    public array $shared = [];

    /** @var array<string, array<string, string>> environment ref => source key => shared key the services reference */
    public array $needShared = [];

    /** @var array<string, array<string, string>> template service ref => template service => blueprint key */
    public array $templateServices = [];

    /** @var array<string, array<string, string>> service ref => variable key => the value pointing at the Bucket service (D144) */
    public array $bucketVariables = [];

    /** @var array<string, list<BlueprintVariable>> service ref => variables added for its Bucket service (an endpoint plain AWS didn't need) */
    public array $bucketExtras = [];

    /** @var array<string, array<string, string>> service ref => variable key => the reference to its external service (D159) */
    public array $externalVariables = [];

    /** @var array<string, array<string, BlueprintConnection>> service ref => external service key => its connection (D159) */
    public array $externalConnections = [];

    /** @var array<string, true> */
    private array $taken = [];

    /** @var array<string, true> */
    private array $emitted = [];

    /** @var array<string, string> owner|source key => shared key */
    private array $sharedKeys = [];

    /**
     * @param  list<string>  $members  the source refs it joins
     */
    public function __construct(
        public readonly string $project,
        public readonly array $members,
    ) {
        foreach (Slug::RESERVED as $reserved) {
            $this->taken[$reserved] = true;
        }
    }

    /** A blueprint key for $name no other service of the project has. */
    public function freeKey(string $name): string
    {
        $key = Slug::unique(Slug::from($name, 'service'), array_keys($this->taken));
        $this->taken[$key] = true;

        return $key;
    }

    public function emit(string $key): void
    {
        $this->emitted[$key] = true;
    }

    public function emitted(string $key): bool
    {
        return isset($this->emitted[$key]);
    }

    /**
     * The project key of a shared variable of one source environment (or
     * Compose stack); a key another one already took gets a suffix.
     */
    public function sharedKey(string $owner, string $key): string
    {
        if (isset($this->sharedKeys[$owner.'|'.$key])) {
            return $this->sharedKeys[$owner.'|'.$key];
        }

        $used = array_values($this->sharedKeys);
        $candidate = $key;

        for ($i = 2; in_array($candidate, $used, true); $i++) {
            $candidate = $key.'_'.$i;
        }

        return $this->sharedKeys[$owner.'|'.$key] = $candidate;
    }

    /** Keeps a value of the blueprint by ref (PlannedLiteral). */
    public function literal(?string $service, string $kind, string $name, string $valueRef, bool $previews = false): void
    {
        $this->literals[] = new PlannedLiteral($service, $kind, $name, $valueRef, $previews);
    }
}
