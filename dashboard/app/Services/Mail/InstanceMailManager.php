<?php

declare(strict_types=1);

namespace App\Services\Mail;

use App\Models\Mail\MailSettings;
use Illuminate\Mail\MailManager;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Laravel's mail manager with Settings → Email in front (D175): mail
 * without a named mailer goes out through the saved provider, else through
 * the `.env` mailer. The saved settings are read for every message, so queue
 * workers follow a change without a restart.
 */
final class InstanceMailManager extends MailManager
{
    /**
     * @param  \UnitEnum|string|null  $name
     */
    #[\Override]
    public function mailer($name = null)
    {
        $settings = $name === null || $name === '' ? MailSettings::active() : null;

        if (! $settings instanceof MailSettings) {
            return parent::mailer($name);
        }

        $mailer = $this->build(['name' => 'instance', 'transport' => 'instance', 'settings' => $settings]);
        $mailer->alwaysFrom($settings->from_address, $settings->from_name);

        return $mailer;
    }

    /**
     * An older `.env` may still say `log`. Production never writes mail to a
     * log: its links are secrets (docs/09 R12).
     */
    #[\Override]
    public function getDefaultDriver()
    {
        $driver = parent::getDefaultDriver();

        return $driver === 'log' && $this->app->isProduction() ? 'array' : $driver;
    }

    /**
     * @param  array{settings: MailSettings}  $config
     */
    protected function createInstanceTransport(array $config): TransportInterface
    {
        return $this->app->make(InstanceMail::class)->transport($config['settings']);
    }
}
