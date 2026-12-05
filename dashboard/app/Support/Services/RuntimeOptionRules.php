<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Data\Services\TmpfsMount;
use App\Support\Protocol\Grammar;
use App\Support\Protocol\Limits;

/**
 * Shared memory, in-memory folders and the container user (D130): the
 * limits launchroomd enforces as its policy floor (docs/03 §8,
 * `policy.CheckContainer`), checked early so a save fails with a sentence
 * instead of a refused NodeState. /dev/shm and every tmpfs live in memory,
 * so together they stay within the memory limit. Pure.
 */
final class RuntimeOptionRules
{
    /**
     * @param  list<TmpfsMount>  $tmpfs
     * @param  list<string>  $mounts  volume mount paths of the service: a tmpfs never sits on or inside one
     * @return array<string, string> field (`shmSizeMb`, `tmpfs`, `user`) => the first problem with it
     */
    public static function errors(?int $shmSizeMb, array $tmpfs, ?string $user, int $memoryMb, array $mounts = []): array
    {
        $errors = [];

        if ($shmSizeMb !== null && ($shmSizeMb < 1 || $shmSizeMb > $memoryMb)) {
            $errors['shmSizeMb'] = "Shared memory lives in memory: use 1 to {$memoryMb} MB (the memory limit), or leave it empty for Docker’s 64 MB.";
        }

        if ($user !== null && preg_match(Grammar::CONTAINER_USER, $user) !== 1) {
            $errors['user'] = 'Use a user name (like node) or a numeric uid, optionally with a group (1000:1000).';
        }

        if (count($tmpfs) > Limits::TMPFS_MOUNTS) {
            $errors['tmpfs'] = 'A service has at most '.Limits::TMPFS_MOUNTS.' in-memory folders.';

            return $errors;
        }

        $total = $shmSizeMb ?? 0;
        $seen = [];

        foreach ($tmpfs as $folder) {
            $problem = self::targetProblem($folder->target, $mounts);

            if ($problem === null && isset($seen[$folder->target])) {
                $problem = "{$folder->target} is listed twice.";
            }

            if ($problem === null && ($folder->sizeMb < 1 || $folder->sizeMb > $memoryMb)) {
                $problem = "{$folder->target}: use a size from 1 to {$memoryMb} MB.";
            }

            if ($problem !== null) {
                $errors['tmpfs'] ??= $problem;
            }

            $seen[$folder->target] = true;
            $total += $folder->sizeMb;
        }

        if (! isset($errors['tmpfs']) && ! isset($errors['shmSizeMb']) && $total > $memoryMb) {
            $errors[$tmpfs === [] ? 'shmSizeMb' : 'tmpfs'] = "Shared memory and in-memory folders add up to {$total} MB, more than the memory limit of {$memoryMb} MB. Make them smaller or raise the memory limit.";
        }

        return $errors;
    }

    /**
     * @param  list<string>  $mounts
     */
    private static function targetProblem(string $target, array $mounts): ?string
    {
        if (preg_match(Grammar::CONTAINER_PATH, $target) !== 1 || strlen($target) > VolumeMountRules::MAX_LENGTH || ! VolumeMountRules::isClean($target)) {
            return "“{$target}” isn’t a valid folder: use an absolute path like /tmp/cache.";
        }

        if (VolumeMountRules::isForbidden($target)) {
            return "{$target} can’t be an in-memory folder: Docker and the kernel manage it.";
        }

        foreach ($mounts as $mount) {
            $mount = rtrim($mount, '/');

            if ($target === $mount || str_starts_with($target, $mount.'/') || str_starts_with($mount, $target.'/')) {
                return "{$target} overlaps the volume at {$mount}: in-memory folders never sit on volumes.";
            }
        }

        return null;
    }
}
