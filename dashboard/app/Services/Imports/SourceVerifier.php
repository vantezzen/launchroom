<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Data\Imports\MissingScope;
use App\Data\Imports\SourceAccount;
use App\Enums\Imports\ImportSourceKind;
use App\Enums\Imports\SourceFailureReason;
use App\Exceptions\Imports\SourceReaderFailed;
use App\Services\Imports\Readers\SignsIn;
use App\Services\Imports\Readers\SourceReaderRegistry;
use App\Support\Imports\SourceConnection;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Checks a source token with one read before anything is stored (docs/25
 * §2.2, §8.1 Connect): whose it is, and, failing that, a field error with
 * the reader's sentence; each missing scope by its name (`scopes.<n>`).
 */
final readonly class SourceVerifier
{
    public function __construct(
        private SourceReaderRegistry $readers,
    ) {}

    /**
     * What launchroom stores for the source: the token as typed, or, for a
     * platform that only has a dashboard login (SignsIn), the session it
     * signs in for with the password and an optional two-factor code. The
     * password and the code are never kept.
     *
     * @throws ValidationException
     */
    public function credential(ImportSourceKind $kind, #[SensitiveParameter] string $token, ?string $baseUrl, bool $allowPrivateNetwork, #[SensitiveParameter] ?string $code = null): string
    {
        $reader = $this->readers->for($kind);

        if (! $reader instanceof SignsIn) {
            return $token;
        }

        try {
            return $reader->signIn(new SourceConnection($kind, $token, $baseUrl, null, $allowPrivateNetwork), $code === null || trim($code) === '' ? null : trim($code));
        } catch (SourceReaderFailed $e) {
            throw ValidationException::withMessages([match ($e->reason) {
                SourceFailureReason::Unauthorized, SourceFailureReason::RateLimited, SourceFailureReason::MissingScope => 'token',
                default => 'baseUrl',
            } => [$e->getMessage()]]);
        }
    }

    /**
     * @throws ValidationException
     */
    public function verify(ImportSourceKind $kind, #[SensitiveParameter] string $token, ?string $baseUrl, bool $allowPrivateNetwork, ?string $scope = null): SourceAccount
    {
        $field = $kind->selfHosted() ? 'baseUrl' : 'token';

        try {
            $account = $this->readers->for($kind)->verify(new SourceConnection($kind, $token, $baseUrl, $scope, $allowPrivateNetwork));
        } catch (SourceReaderFailed $e) {
            throw ValidationException::withMessages(match ($e->reason) {
                SourceFailureReason::Unauthorized, SourceFailureReason::RateLimited => ['token' => [$e->getMessage()]],
                SourceFailureReason::MissingScope => $this->scopeMessages($e->getMessage(), $e->missing),
                SourceFailureReason::Unreachable, SourceFailureReason::ApiDisabled, SourceFailureReason::UnexpectedResponse => [$field => [$e->getMessage()]],
            });
        }

        if ($account->missing !== []) {
            throw ValidationException::withMessages($this->scopeMessages("The token lacks what the import needs to read {$kind->label()}.", $account->missing));
        }

        return $account;
    }

    /**
     * @param  list<MissingScope>  $missing
     * @return array<string, list<string>>
     */
    private function scopeMessages(string $message, array $missing): array
    {
        $messages = ['token' => [$message]];

        foreach ($missing as $i => $scope) {
            $messages["scopes.{$i}"] = ["{$scope->scope}: {$scope->reason}"];
        }

        return $messages;
    }
}
