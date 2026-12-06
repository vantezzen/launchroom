<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The HTTP method of a request-path cron (D139). GET by default; POST for
 * apps whose job endpoint only answers posts (sent without a body).
 */
enum CronRequestMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
}
