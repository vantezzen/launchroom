<?php

declare(strict_types=1);

namespace App\Services\Alerts\Senders;

use App\Data\Alerts\AlertMessage;
use App\Models\Alerts\AlertChannel;
use App\Notifications\AlertEmailNotification;
use App\Services\Alerts\DeliveryFailed;
use App\Services\Mail\InstanceMail;
use App\Support\Auth\OutgoingMail;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Email through the instance's mail settings (docs/15 §3.5): one message
 * per address, sent now (we already run in a queued job or a test request).
 */
final readonly class EmailSender implements AlertSender
{
    public function send(AlertChannel $channel, AlertMessage $message, string $deliveryId): void
    {
        $recipients = $channel->recipients ?? [];

        if ($recipients === []) {
            throw DeliveryFailed::because('This channel has no email addresses.');
        }

        if (! OutgoingMail::configured()) {
            throw DeliveryFailed::because('Email isn’t set up on this launchroom.');
        }

        foreach ($recipients as $address) {
            try {
                Notification::route('mail', $address)->notifyNow(new AlertEmailNotification($message));
            } catch (Throwable $e) {
                throw DeliveryFailed::because(InstanceMail::explain($e));
            }
        }
    }
}
