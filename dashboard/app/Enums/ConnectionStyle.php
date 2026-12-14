<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Framework-aware naming of the variables a connection injects (docs/06 §3.2).
 */
enum ConnectionStyle: string
{
    /** One URL variable: DATABASE_URL / REDIS_URL / <SLUG>_URL (Prisma, Node, Django). */
    case Url = 'url';

    /** Laravel names: DB_CONNECTION, DB_HOST, … / REDIS_HOST, … / MAIL_* for email (D159). */
    case Laravel = 'laravel';

    /** Separate parts: <PREFIX>_HOST, _PORT, _USER, _PASSWORD, … */
    case Parts = 'parts';

    /**
     * A Next.js app's shared cache (D155): LAUNCHROOM_NEXT_CACHE=redis at
     * build (the adapter installs its cache handlers) and
     * LAUNCHROOM_NEXT_CACHE_URL at runtime. Valkey and Redis targets only.
     */
    case NextCache = 'next-cache';

    /**
     * An external service's own names (D159): the provider's API key under
     * its documented name plus the aliases libraries read
     * (POSTMARK_API_TOKEN, AUTH_RESEND_KEY, …), or a key/values preset's
     * keys as written.
     */
    case Api = 'api';

    /**
     * An email service over SMTP (D159): SMTP_URL and its parts, Django's
     * EMAIL_URL (django-environ) and EMAIL_SERVER (Auth.js, Nodemailer).
     */
    case Smtp = 'smtp';
}
