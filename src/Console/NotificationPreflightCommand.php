<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Config;
use App\Notifications\DeliveryReadiness;
use App\Notifications\NotificationSettings;

/**
 * `notify:preflight` — state whether the configured driver would accept a message.
 *
 * The readiness verdict comes from the same object the transport factory asks, so this command
 * cannot report a rule the factory does not apply. Only the fields the chosen driver actually reads
 * are printed: showing a Brevo key on an http deployment invites an operator to paste one and
 * conclude the path is configured, and the reverse wastes a check on four empty variables.
 *
 * The log driver never passes, in any environment. `DeliveryReadiness` permits it outside production
 * because the factory must keep working on a laptop, but this command is asked "can this host put a
 * message in front of a person?" and a file cannot. Until 2 December 2026 it answered a different
 * question — "is the configured path internally consistent?" — and returned exit 0 while printing
 * that nothing reached anybody. A release check that certifies a transport which drops messages is
 * worse than no check, because it is the thing being relied on.
 */
final class NotificationPreflightCommand implements Command
{
    public function __construct(private readonly Config $config)
    {
    }

    public function execute(array $options): int
    {
        $driver = $this->config->notificationDriver();
        $production = $this->config->isProduction();
        $readiness = NotificationSettings::fromConfig($this->config)->readiness();

        printf("environment : %s\n", $production ? 'production' : 'not production');
        printf("driver      : %s\n", $driver);
        printf("approved    : %s\n", $this->config->mailActivationApproved() ? 'yes' : 'no');

        if ($driver === 'http') {
            printf(
                "bridge url  : %s\n",
                $this->config->notificationUrl() === '' ? '(unset)' : $this->config->notificationUrl(),
            );
            printf(
                "bridge token: %s\n",
                $this->config->notificationToken() === '' ? '(unset)' : 'set (value not shown)',
            );
            printf("timeout     : %ds\n", $this->config->notificationTimeout());
        } elseif ($driver === 'brevo') {
            printf(
                "sender      : %s\n",
                $this->config->brevoSender() === '' ? '(unset)' : $this->config->brevoSender(),
            );
            printf(
                "api key     : %s\n",
                $this->config->brevoApiKey() === '' ? '(unset)' : 'set (value not shown)',
            );
        }

        // The log driver is ready in the only sense `DeliveryReadiness` claims — the path is
        // consistent — and not ready in the one this command is asked about. It is checked here
        // rather than in `DeliveryReadiness` so the factory keeps working on a laptop, where
        // writing to a file is the correct behaviour.
        $deliversNothing = $driver === DeliveryReadiness::DRIVER_LOG;

        echo PHP_EOL;

        if (!$readiness['ok']) {
            echo 'NOT READY: ' . $readiness['reason'] . PHP_EOL;
        } elseif ($deliversNothing) {
            echo 'NOT READY: NOTIFY_DRIVER=log writes each message to var/logs/notifications.log and'
                . ' hands it to nobody. Preflight asks whether this host can deliver to a person, so'
                . ' the log driver does not pass here even outside production. Set NOTIFY_DRIVER=http'
                . ' (or brevo) and supply its credentials.' . PHP_EOL;
        } else {
            echo 'READY: messages will be handed to the driver.' . PHP_EOL;
        }

        // The log warning said the same thing the paragraph above now says; printing both would
        // read as two findings rather than one.
        foreach ($deliversNothing ? [] : $readiness['warnings'] as $warning) {
            echo 'warning: ' . $warning . PHP_EOL;
        }

        return $readiness['ok'] && !$deliversNothing ? 0 : 1;
    }
}
