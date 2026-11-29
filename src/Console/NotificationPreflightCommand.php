<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Config;
use App\Notifications\NotificationSettings;

/**
 * `notify:preflight` — state whether the configured driver would accept a message.
 *
 * The readiness verdict comes from the same object the transport factory asks, so this command
 * cannot report a rule the factory does not apply. Only the fields the chosen driver actually reads
 * are printed: showing a Brevo key on an http deployment invites an operator to paste one and
 * conclude the path is configured, and the reverse wastes a check on four empty variables.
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

        echo PHP_EOL;

        if ($readiness['ok']) {
            echo 'READY: messages will be handed to the driver.' . PHP_EOL;
        } else {
            echo 'NOT READY: ' . $readiness['reason'] . PHP_EOL;
        }

        foreach ($readiness['warnings'] as $warning) {
            echo 'warning: ' . $warning . PHP_EOL;
        }

        return $readiness['ok'] ? 0 : 1;
    }
}
