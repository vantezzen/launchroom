<?php

declare(strict_types=1);

namespace App\Services\Databases;

use App\Enums\Crypto\ProjectCiphertext;
use App\Models\Databases\DatabasePasswordRun;
use App\Models\Project;
use App\Services\Crypto\ProjectKeyring;

/**
 * `database_password_runs.passwords` (D180): both passwords while the run is
 * open, afterwards only the one that no longer works. Encrypted under the
 * project's key, bound to the run.
 */
final readonly class PasswordVault
{
    public function __construct(
        private ProjectKeyring $keyring,
    ) {}

    /** Doesn't save. */
    public function store(DatabasePasswordRun $run, RunPasswords $passwords): void
    {
        $this->write($run, ['target' => $passwords->target, 'other' => $passwords->other]);
    }

    /** Only the password that no longer works stays. Doesn't save. */
    public function retire(DatabasePasswordRun $run): void
    {
        $retired = $this->retired($run);
        $retired === null ? $run->forceFill(['passwords' => null]) : $this->write($run, ['other' => $retired]);
    }

    public function open(DatabasePasswordRun $run): ?RunPasswords
    {
        $values = $this->read($run);

        return isset($values['target'], $values['other']) ? new RunPasswords($values['target'], $values['other']) : null;
    }

    /** The password $run takes out of use. */
    public function retired(DatabasePasswordRun $run): ?string
    {
        return $this->read($run)['other'] ?? null;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function write(DatabasePasswordRun $run, #[\SensitiveParameter] array $values): void
    {
        $run->forceFill(['passwords' => $this->keyring->encrypt(ProjectCiphertext::DatabasePasswords, $this->project($run), $run->public_id, json_encode($values, JSON_THROW_ON_ERROR))]);
    }

    /**
     * @return array<string, string>
     */
    private function read(DatabasePasswordRun $run): array
    {
        if ($run->passwords === null) {
            return [];
        }

        $values = json_decode($this->keyring->decrypt(ProjectCiphertext::DatabasePasswords, $this->project($run), $run->public_id, $run->passwords), true, 4, JSON_THROW_ON_ERROR);

        $passwords = [];

        foreach (is_array($values) ? $values : [] as $name => $password) {
            if (is_string($password)) {
                $passwords[(string) $name] = $password;
            }
        }

        return $passwords;
    }

    private function project(DatabasePasswordRun $run): Project
    {
        $run->loadMissing('serviceInstance.environment.project');

        return $run->serviceInstance->environment->project;
    }
}
