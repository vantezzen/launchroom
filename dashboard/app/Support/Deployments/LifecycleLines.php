<?php

declare(strict_types=1);

namespace App\Support\Deployments;

use App\Data\Protocol\V1\WorkloadEvent;
use App\Data\Services\HealthcheckSettings;
use App\Enums\HealthcheckType;
use App\Enums\WorkloadEventKind;
use App\Enums\WorkloadEventReason;
use App\Enums\WorkloadFailureCode;
use Illuminate\Support\Str;

/**
 * The deployment log's and the Logs tab's management entries for container
 * lifecycle events (D68, docs/15 §6): launchroomd reports typed events, the
 * dashboard owns the words. "Container started (replica 1, server-2)",
 * "Container exited with code 1 (replica 1, server-2)", "Health check
 * failed: GET / on :8000 → connection refused (3/3)", "Container stopped by
 * launchroom (replaced by deployment dpl_…)". Exit codes are worded by
 * ExitMeaning, typed start failures by failurePhrase().
 */
final readonly class LifecycleLines
{
    /**
     * @param  string|null  $replacedBy  the deployment that replaced this one (stops and removals)
     * @param  string|null  $removedBecause  why the workload left the desired state, in words ("the service was stopped")
     */
    public function __construct(
        public string $server,
        public ?int $replica,
        public ?int $port,
        public ?HealthcheckSettings $healthcheck,
        public ?string $replacedBy = null,
        public ?string $removedBecause = null,
    ) {}

    /**
     * @return array{text: string, level: string}
     */
    public function line(WorkloadEvent $event): array
    {
        $where = $this->where();
        $restarts = is_int($event->restarts) ? $event->restarts : 0;
        $failures = is_int($event->failures) ? $event->failures : 0;
        $message = is_string($event->message) ? trim($event->message) : '';
        $code = is_int($event->exitCode) ? $event->exitCode : null;
        $reason = $event->reason instanceof WorkloadEventReason ? $event->reason : null;

        $failure = $event->code instanceof WorkloadFailureCode ? self::failurePhrase($event->code) : null;
        $signal = is_int($event->signal) ? $event->signal : null;
        $byLaunchroom = $event->byLaunchroom === true;

        return match ($event->kind) {
            WorkloadEventKind::Created => $this->info("Container created ({$where})"),
            WorkloadEventKind::CreateFailed => $this->error("Couldn't start the container ({$where})".match (true) {
                $event->code === WorkloadFailureCode::StorageClaimed && $message !== '' => ': '.lcfirst(rtrim($message, '.')),
                $failure !== null && $message !== '' => ": {$failure} ({$message})",
                $failure !== null => ": {$failure}",
                $message !== '' => ": {$message}",
                default => '',
            }),
            WorkloadEventKind::Started => $this->info("Container started ({$where})"),
            WorkloadEventKind::Exited => match (true) {
                $event->oomKilled === true => $this->error("Out of memory: the container was killed ({$where}). Raise its memory limit in Settings → Scaling."),
                $code === 0 => $this->info("Container exited with code 0 ({$where})"),
                $failure !== null => $this->error('Container exited'.($code === null ? '' : " with code {$code}").": {$failure} ({$where})"),
                default => $this->exited($code, $signal, $byLaunchroom, $where),
            },
            WorkloadEventKind::Restarted => $reason === WorkloadEventReason::Health
                ? $this->warning('Restarted by launchroom'.($message === '' ? ': its health check kept failing' : ": {$message}")." ({$where})")
                : $this->warning('Container restarted (attempt '.($restarts + 1).", {$where})"),
            WorkloadEventKind::HealthPassing => $this->info('Health check passed'.$this->probe()." ({$where})"),
            WorkloadEventKind::HealthFailing => $this->error('Health check failed'.$this->probe().($message === '' ? '' : " → {$message}").' ('.$failures.'/'.max(1, $this->healthcheck->failureThreshold ?? 1).", {$where})"),
            WorkloadEventKind::Stopped => match ($reason) {
                WorkloadEventReason::Hibernated => $this->info("Container stopped by hibernation: nobody used it for a while ({$where})"),
                WorkloadEventReason::DataLoad => $this->info("Container stopped by launchroom to load data into it; it starts again after the load ({$where})"),
                WorkloadEventReason::TakenOver => $this->warning("Container stopped by launchroom: another server uses its data now ({$where})"),
                default => $this->info("Container stopped by launchroom ({$this->because($reason)}, {$where})"),
            },
            WorkloadEventKind::Removed => $this->info(match ($reason) {
                WorkloadEventReason::SpecChanged => "Container replaced by launchroom: its settings changed ({$where})",
                WorkloadEventReason::Duplicate => "Duplicate container removed by launchroom ({$where})",
                WorkloadEventReason::PortNotBound => "Container recreated by launchroom to publish its port on the private network ({$where})",
                default => "Container removed by launchroom ({$this->because($reason)}, {$where})",
            }),
        };
    }

    /**
     * Why a container couldn't start, from launchroomd's typed code
     * (WorkloadFailureCode); null for `other` (its message says it).
     */
    public static function failurePhrase(WorkloadFailureCode $code): ?string
    {
        return match ($code) {
            WorkloadFailureCode::CommandNotFound => 'the start command doesn’t exist in the image',
            WorkloadFailureCode::NotExecutable => 'the start command isn’t executable',
            WorkloadFailureCode::WrongPlatform => 'the image is built for a different processor',
            WorkloadFailureCode::MountFailed => 'a volume couldn’t be attached',
            WorkloadFailureCode::InvalidUser => 'the image’s user doesn’t exist',
            WorkloadFailureCode::ImageNotFound => 'the image doesn’t exist',
            WorkloadFailureCode::Unauthorized => 'the registry refused the image (it is private or doesn’t exist)',
            WorkloadFailureCode::RateLimited => 'the registry’s download limit was reached',
            WorkloadFailureCode::Network => 'the registry couldn’t be reached',
            WorkloadFailureCode::NoSpace => 'the server’s disk is full',
            WorkloadFailureCode::StorageMissing => 'it’s waiting for its disk',
            WorkloadFailureCode::StorageMismatch => 'another disk is connected in place of its own',
            WorkloadFailureCode::StorageClaimed => 'another server still uses its data',
            WorkloadFailureCode::Other => null,
        };
    }

    /**
     * "Container exited with code 137: it was killed (SIGKILL)". An exit
     * launchroom caused is a plain note, except a kill after the stop
     * timeout (the app didn't shut down in time).
     *
     * @return array{text: string, level: string}
     */
    private function exited(?int $code, ?int $signal, bool $byLaunchroom, string $where): array
    {
        $meaning = ExitMeaning::notable($code, false, $signal, $byLaunchroom);
        $text = 'Container exited'.($code === null ? '' : " with code {$code}").($meaning === null ? '' : ": {$meaning}")." ({$where})";

        return match (true) {
            ! $byLaunchroom => $this->error($text),
            ($signal ?? (($code ?? 0) - 128)) === 9 => $this->warning($text),
            default => $this->info($text),
        };
    }

    /**
     * "GET / on :8000", "TCP :5432", or none.
     */
    public static function probeLabel(?int $port, ?HealthcheckSettings $healthcheck): ?string
    {
        if ($port === null || ! $healthcheck instanceof HealthcheckSettings || $healthcheck->type === HealthcheckType::None) {
            return null;
        }

        return $healthcheck->type === HealthcheckType::Tcp ? "TCP :{$port}" : "GET {$healthcheck->path} on :{$port}";
    }

    private function probe(): string
    {
        $label = self::probeLabel($this->port, $this->healthcheck);

        return $label === null ? '' : ": {$label}";
    }

    private function because(?WorkloadEventReason $reason): string
    {
        return match (true) {
            $this->replacedBy !== null => "replaced by deployment {$this->replacedBy}",
            $this->removedBecause !== null => $this->removedBecause,
            $reason === WorkloadEventReason::Drained => 'its drain period ended',
            default => 'no longer needed',
        };
    }

    private function where(): string
    {
        return $this->replica === null ? $this->server : "replica {$this->replica}, {$this->server}";
    }

    /**
     * @return array{text: string, level: string}
     */
    private function info(string $text): array
    {
        return ['text' => Str::limit($text, 2000), 'level' => 'info'];
    }

    /**
     * @return array{text: string, level: string}
     */
    private function warning(string $text): array
    {
        return ['text' => Str::limit($text, 2000), 'level' => 'warning'];
    }

    /**
     * @return array{text: string, level: string}
     */
    private function error(string $text): array
    {
        return ['text' => Str::limit($text, 2000), 'level' => 'error'];
    }
}
