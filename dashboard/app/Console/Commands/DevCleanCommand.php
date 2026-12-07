<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Api\RevokeApiToken;
use App\Actions\Imports\CancelImportRun;
use App\Actions\Imports\RemoveImportSource;
use App\Actions\Projects\DeleteProject;
use App\Data\Audit\AuditActor;
use App\Data\Projects\DeleteProjectData;
use App\Enums\Backups\DeletionOutcome;
use App\Enums\VolumeRetirementStatus;
use App\Models\ApiToken;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportSource;
use App\Models\Project;
use App\Models\VolumeRetirement;
use App\Services\Imports\ImportVault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Local dev only (`make dev-clean`, AGENTS.md "Tooling"): removes what
 * end-to-end runs leave in the dev dashboard, through launchroom's own delete
 * paths so the fake servers drop the workloads, volumes and images too.
 *
 *   - projects named like an e2e run (`e2e-…`, `…-e2e-…`, the sample-app
 *     runs' `apps-…`, the git e2e's `forgejo-<n>`), every project an import
 *     created (dev imports read the dev source containers or the replay
 *     server only), and the projects named with --project; their volumes
 *     skip the retention period (docs/05 §1.1) and go right away;
 *   - every import run (open ones are cancelled first; the vault is purged)
 *     and every connected import source;
 *   - API tokens whose name contains "e2e".
 *
 * --dry-run lists what would go. Refuses outside `local`.
 */
#[Signature('launchroom:dev:clean {--project=* : Also delete these projects (name or slug)} {--dry-run : Only list what would be removed}')]
#[Description('Local dev only: delete e2e projects, import runs and sources, and e2e API tokens')]
final class DevCleanCommand extends Command
{
    private const string E2E_SLUG = '/^(e2e-|apps-|forgejo-\d+$)|(^|-)e2e(-|$)/';

    public function handle(DeleteProject $deleteProject, CancelImportRun $cancel, RemoveImportSource $removeSource, RevokeApiToken $revoke, ImportVault $vault): int
    {
        if (! app()->environment('local')) {
            $this->components->error('This command only runs in the local dev environment.');

            return self::FAILURE;
        }

        $dry = $this->option('dry-run') === true;
        $actor = AuditActor::system();
        $failed = false;

        $runs = ImportRun::query()->orderBy('id')->get();
        $projects = $this->projects($runs);

        foreach ($runs as $run) {
            if ($run->status->isOpen() && ! $dry) {
                $cancel->handle($run, $actor);
            }
        }

        /** @var list<string> $environments */
        $environments = DB::table('environments')->whereIn('project_id', array_map(static fn (Project $p): int => $p->id, $projects))->pluck('public_id')->all();

        foreach ($projects as $project) {
            $this->line(($dry ? 'would delete' : 'deleting').' project '.$project->name.' ('.$project->public_id.')');

            if ($dry) {
                continue;
            }

            try {
                $outcome = $deleteProject->handle($project, new DeleteProjectData($project->name, skipFinalBackup: true), $actor);
            } catch (Throwable $e) {
                $outcome = null;
                $this->components->warn("  {$project->name}: {$e->getMessage()}");
            }

            if ($outcome !== DeletionOutcome::Deleted) {
                $failed = true;
            }
        }

        if (! $dry && $environments !== []) {
            $retired = VolumeRetirement::query()
                ->whereIn('environment_public_id', $environments)
                ->where('status', VolumeRetirementStatus::Retained->value)
                ->update(['retain_until' => now()->subMinute(), 'confirmed_at' => DB::raw('COALESCE(confirmed_at, NOW())')]);
            Artisan::call('launchroom:volumes:retire');
            $this->line("removing {$retired} volume(s) of the deleted projects");
        }

        foreach ($runs as $run) {
            $this->line(($dry ? 'would delete' : 'deleting').' import run '.$run->public_id.' ('.$run->status->value.')');

            if (! $dry) {
                DB::transaction(static function () use ($run, $vault): void {
                    $vault->purge($run);
                    $run->delete();
                });
            }
        }

        foreach (ImportSource::query()->orderBy('id')->get() as $source) {
            $this->line(($dry ? 'would remove' : 'removing').' import source '.$source->label.' ('.$source->public_id.')');

            if (! $dry) {
                $removeSource->handle($source, $actor);
            }
        }

        foreach (ApiToken::query()->where('name', 'ilike', '%e2e%')->orderBy('id')->get() as $token) {
            $this->line(($dry ? 'would revoke' : 'revoking').' API token "'.$token->name.'"');

            if (! $dry) {
                $revoke->handle($token, $actor);
            }
        }

        if ($projects === [] && $runs->isEmpty()) {
            $this->line('No e2e projects or imports.');
        }

        if ($failed) {
            $this->components->warn('Some projects are not gone yet (a backup or restore is running, or the deletion waits for its servers): run it again later.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, ImportRun>  $runs
     * @return list<Project>
     */
    private function projects(Collection $runs): array
    {
        /** @var list<string> $named */
        $named = array_values(array_filter((array) $this->option('project'), is_string(...)));
        $imported = DB::table('import_run_items')->whereIn('import_run_id', $runs->modelKeys())->whereNotNull('project_id')->pluck('project_id')->all();

        return array_values(Project::query()->orderBy('id')->get()
            ->filter(static fn (Project $p): bool => preg_match(self::E2E_SLUG, $p->slug) === 1
                || in_array($p->id, $imported, true)
                || in_array($p->name, $named, true)
                || in_array($p->slug, $named, true))
            ->all());
    }
}
