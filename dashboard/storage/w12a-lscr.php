<?php
use App\Actions\Deployments\DeployEnvironment;
use App\Actions\Projects\ImportImage;
use App\Data\Audit\AuditActor;
use App\Data\Projects\ImportImageData;
use App\Models\Project;
use App\Models\User;

$user = User::query()->orderBy('id')->firstOrFail();
$team = $user->currentTeam ?? $user->teams()->firstOrFail();
Project::query()->where('team_id', $team->id)->where('name', 'w12a-lscr')->get()->each->delete();
$project = app(ImportImage::class)->handle($team, new ImportImageData('w12a-lscr', 'lscr.io/linuxserver/nginx:latest', 'nginx', 80), $user, AuditActor::system());
app(DeployEnvironment::class)->handle($project->production()->sole(), $user, AuditActor::system(), 'w12a lscr', \App\Enums\DeploymentTrigger::Config);
echo $project->public_id, ' ', $project->services()->sole()->instances()->first()?->public_id, PHP_EOL;
