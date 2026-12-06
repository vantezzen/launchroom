<?php

declare(strict_types=1);

namespace App\Services\Imports\Readers\Render;

use App\Data\Imports\SourceDatabase;
use App\Data\Imports\SourceEnvironment;
use App\Data\Imports\SourceInventory;
use App\Data\Imports\SourceService;
use App\Data\Imports\SourceVariable;
use App\Data\Imports\SourceVariableReference;
use App\Enums\Imports\ReferencePart;
use App\Enums\VariableType;
use App\Support\Imports\ConfigFiles\ConfigFileInvalid;
use App\Support\Imports\ConfigFiles\RenderYaml;
use App\Support\Imports\ConfigFiles\RenderYamlService;
use App\Support\Imports\ConfigFiles\RenderYamlVariable;
use App\Support\Imports\SealedValues;

/**
 * What a `render.yaml` adds that Render's API doesn't say (docs/25 §2.2):
 * which variable reads which database or service (`fromDatabase`,
 * `fromService`), so the variable becomes a launchroom reference instead
 * of a copied value, and preview values (`previewValue`). Services and
 * databases are matched by name, in the service's own environment first.
 */
final readonly class RenderBlueprintConfig
{
    /** render.yaml property => what it reads, for databases. */
    private const array DATABASE_PARTS = ['connectionString' => ReferencePart::Url, 'host' => ReferencePart::Host, 'port' => ReferencePart::Port, 'user' => ReferencePart::User, 'password' => ReferencePart::Password, 'database' => ReferencePart::Database];

    /** render.yaml property => what it reads, for services. */
    private const array SERVICE_PARTS = ['host' => ReferencePart::PrivateHost, 'port' => ReferencePart::Port];

    public function __construct(
        private SealedValues $values,
    ) {}

    /**
     * @param  array<string, string>  $files
     */
    public function apply(SourceInventory $inventory, array $files): void
    {
        if (! isset($files[RenderYaml::FILE])) {
            return;
        }

        try {
            $blueprint = RenderYaml::parse($files[RenderYaml::FILE]);
        } catch (ConfigFileInvalid $e) {
            $inventory->warnings[] = $e->getMessage();

            return;
        }

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $environment) {
                foreach ($environment->services as $service) {
                    $declared = $blueprint->service($service->name);

                    if (! $declared instanceof RenderYamlService) {
                        continue;
                    }

                    foreach ($declared->variables as $variable) {
                        if ($variable->key !== null) {
                            $this->variable($inventory, $environment, $service, $variable);
                        }
                    }
                }
            }
        }
    }

    private function variable(SourceInventory $inventory, SourceEnvironment $environment, SourceService $service, RenderYamlVariable $declared): void
    {
        $key = (string) $declared->key;

        if ($declared->previewValue !== null && ! array_any($service->variables, static fn (SourceVariable $variable): bool => $variable->preview && $variable->key === $key)) {
            $service->variables[] = new SourceVariable(key: $key, value: $this->values->seal($declared->previewValue), secret: VariableType::suggestFor($key) === VariableType::Secret, preview: true);
        }

        $current = array_find($service->variables, static fn (SourceVariable $variable): bool => ! $variable->preview && $variable->key === $key);

        if (! $current instanceof SourceVariable || $current->references !== [] || ($declared->fromDatabase === null && $declared->fromService === null)) {
            return;
        }

        $references = $this->references($inventory, $environment, $declared);

        if ($references === null) {
            return;
        }

        $template = implode(':', array_map(static fn (SourceVariableReference $reference): string => $reference->placeholder, $references));
        $current->template = $this->values->seal($template);
        $current->references = $references;
    }

    /**
     * @return list<SourceVariableReference>|null
     */
    private function references(SourceInventory $inventory, SourceEnvironment $environment, RenderYamlVariable $declared): ?array
    {
        $key = (string) $declared->key;
        $property = $declared->property ?? 'connectionString';
        $database = $declared->fromDatabase ?? (in_array($declared->fromServiceType, ['keyvalue', 'redis'], true) ? $declared->fromService : null);

        if ($database !== null) {
            $target = $this->find($inventory, $environment, $database, true);
            $part = self::DATABASE_PARTS[$property] ?? null;

            return $target === null || $part === null ? null : [new SourceVariableReference('${{'.$target.'.'.$property.'}}', $part, $key, $target)];
        }

        $target = $this->find($inventory, $environment, (string) $declared->fromService, false);

        if ($target === null) {
            return null;
        }

        if ($declared->envVarKey !== null) {
            return [new SourceVariableReference('${{'.$target.'.'.$declared->envVarKey.'}}', ReferencePart::Value, $declared->envVarKey, $target)];
        }

        if ($property === 'hostport') {
            return [
                new SourceVariableReference('${{'.$target.'.host}}', ReferencePart::PrivateHost, 'host', $target),
                new SourceVariableReference('${{'.$target.'.port}}', ReferencePart::Port, 'port', $target),
            ];
        }

        $part = self::SERVICE_PARTS[$property] ?? null;

        return $part === null ? null : [new SourceVariableReference('${{'.$target.'.'.$property.'}}', $part, $property, $target)];
    }

    /** The ref of the database (or service) named $name, in $environment first. */
    private function find(SourceInventory $inventory, SourceEnvironment $environment, string $name, bool $database): ?string
    {
        $match = static fn (SourceEnvironment $in): ?string => (array_find($database ? $in->databases : $in->services, static fn (SourceDatabase|SourceService $item): bool => $item->name === $name))?->ref;

        if (($ref = $match($environment)) !== null) {
            return $ref;
        }

        foreach ($inventory->projects as $project) {
            foreach ($project->environments as $other) {
                if (($ref = $match($other)) !== null) {
                    return $ref;
                }
            }
        }

        return null;
    }
}
