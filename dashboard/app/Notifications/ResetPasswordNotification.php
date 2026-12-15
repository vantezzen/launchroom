<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The forgot-password link, sent from the queue (docs/09 R10): sending it
 * inside the request would make the answer for an existing account
 * measurably slower than for an unknown address, which the uniform answer
 * (UniformPasswordResetLinkResponse) is there to hide. Encrypted on the
 * queue, since it carries the reset token.
 */
final class ResetPasswordNotification extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
}
