<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\External\SmtpProbeOutcome;
use App\Services\Http\ResolvedTarget;
use SensitiveParameter;

/**
 * A read-only SMTP login (D159): greeting, EHLO, TLS, AUTH, QUIT. Nothing
 * is ever sent. Connects only to the vetted address in $target.
 */
interface SmtpProbe
{
    public function probe(ResolvedTarget $target, bool $implicitTls, string $username, #[SensitiveParameter] string $password): SmtpProbeOutcome;
}
