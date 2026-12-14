<?php

declare(strict_types=1);

namespace App\Enums\External;

/**
 * What an SMTP login said (D159, App\Contracts\SmtpProbe).
 */
enum SmtpProbeOutcome: string
{
    /** AUTH succeeded (235). */
    case Accepted = 'accepted';

    /** No username: the server greeted and spoke TLS. */
    case Reachable = 'reachable';

    /** AUTH failed (535 and friends). */
    case Refused = 'refused';

    /** No connection, no greeting or a timeout. */
    case Unreachable = 'unreachable';

    /** The TLS handshake failed (certificate, protocol). */
    case TlsFailed = 'tls_failed';

    /** The server offers no STARTTLS: launchroom never sends a password unencrypted. */
    case NoTls = 'no_tls';

    /** The server offers no AUTH mechanism launchroom speaks (PLAIN, LOGIN). */
    case NoAuth = 'no_auth';
}
