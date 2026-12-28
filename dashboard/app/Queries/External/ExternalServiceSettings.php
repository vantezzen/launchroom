<?php

declare(strict_types=1);

namespace App\Queries\External;

use App\Data\External\ExternalFieldValueData;
use App\Data\External\ExternalSettingsData;
use App\Data\External\ExternalStyleData;
use App\Data\Services\ExternalSource;
use App\Enums\ConnectionStyle;
use App\Enums\EnvironmentKind;
use App\Enums\ServiceKind;
use App\Enums\VariableType;
use App\Models\Connection;
use App\Models\ServiceInstance;
use App\Models\User;
use App\Services\External\ExternalValues;
use App\Services\Variables\ProductionSecretPolicy;
use App\Support\External\ExternalPresetVariables;
use Illuminate\Support\Facades\Gate;

/**
 * The props of an external service's Connection settings (D159). Secret
 * values are decrypted only to tell whether they are set; they never
 * leave this class.
 */
final readonly class ExternalServiceSettings
{
    public function __construct(
        private ExternalValues $values,
        private ExternalPresetVariables $presets,
        private ProductionSecretPolicy $policy,
    ) {}

    public function for(ServiceInstance $instance, User $user): ?ExternalSettingsData
    {
        $instance->loadMissing(['service.project', 'environment']);
        $service = $instance->service;
        $source = $service->source;

        if ($service->kind !== ServiceKind::External || ! $source instanceof ExternalSource) {
            return null;
        }

        $current = $this->values->current($instance);
        $stored = $this->values->stored($instance);
        $fields = [];

        foreach (ExternalPresetVariables::fields($source) as $field) {
            $value = $current[$field->key] ?? null;
            // Stored as a secret, it stays one, also in a field the preset shows.
            $field->secret = $field->secret || ($stored[$field->key] ?? null)?->type === VariableType::Secret;
            $fields[] = new ExternalFieldValueData($field, $field->secret ? null : $value, $value !== null && $value !== '');
        }

        $styles = array_map(
            fn (ConnectionStyle $style): ExternalStyleData => new ExternalStyleData($style, array_keys($this->presets->connectionVariables($source, $style, $service->slug))),
            ExternalPresetVariables::styles($source),
        );

        $connectedTo = array_values(Connection::query()
            ->where('to_service_id', $service->id)
            ->with('from:id,name')
            ->orderBy('id')
            ->get()
            ->map(static fn (Connection $connection): string => $connection->from->name)
            ->all());

        return new ExternalSettingsData(
            preset: $source->preset,
            label: $source->definition()->label(),
            logo: $source->definition()->logo(),
            checkable: $source->definition()->isCheckable(),
            provider: $source->definition()->isProvider(),
            fields: $fields,
            configured: $current !== [],
            check: $instance->external_check,
            styles: $styles,
            connectedTo: $connectedTo,
            previews: $source->previews,
            previewSource: $this->values->previewSource($service, $source, $service->project)?->name,
            productionLocked: $this->policy->enabled($service->project),
            canManage: $instance->removed_at === null && Gate::forUser($user)->allows('manageExternal', $instance),
            isPreview: $instance->environment->kind === EnvironmentKind::Preview,
        );
    }
}
