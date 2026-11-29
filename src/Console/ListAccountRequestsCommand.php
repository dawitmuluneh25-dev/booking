<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\AccountRequestRepository;
use App\Domain\AuditAction;
use App\Domain\AuditEntry;
use App\Domain\AuditTrail;
use Throwable;

/**
 * `accounts:requests [--expire]`
 *
 * With `--expire`, anything nobody answered in 60 days is closed — and recorded as expiry, not as
 * approval or refusal. Silence is not a decision, and a queue that quietly treats it as one is how
 * an account gets created for somebody who never asked twice.
 *
 * The audit row is written only when something actually expired: a nightly cron that logged "0
 * expired" would bury the nights that mattered.
 */
final class ListAccountRequestsCommand implements Command
{
    private const EXPIRE_AFTER_DAYS = 60;

    public function __construct(
        private readonly AccountRequestRepository $requests,
        private readonly AuditTrail $audit,
    ) {
    }

    public function execute(array $options): int
    {
        $expire = in_array('--expire', $options, true);

        try {
            if ($expire) {
                $expired = $this->requests->expirePendingOlderThan(
                    gmdate('Y-m-d H:i:s', time() - (self::EXPIRE_AFTER_DAYS * 86400)),
                );
                printf("expired %d request(s) older than 60 days\n", $expired);

                if ($expired > 0) {
                    $this->audit->record(new AuditEntry(
                        action: AuditAction::AccountRequestExpired,
                        objectType: 'account_request',
                        objectRef: 'batch',
                        after: ['expired' => $expired, 'after_days' => self::EXPIRE_AFTER_DAYS],
                    ));
                }
            }

            $pending = $this->requests->pending();
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Requests unavailable: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($pending === []) {
            echo 'No account request is waiting for a decision.' . PHP_EOL;

            return 0;
        }

        printf("%d request(s) waiting:\n", count($pending));

        foreach ($pending as $request) {
            printf(
                "  %s  %-28s %-32s %s\n",
                $request->reference,
                $request->fullName,
                $request->practiceName,
                $request->createdAtUtc . ' UTC',
            );
        }

        echo PHP_EOL . 'Decide them at /admin/account-requests.' . PHP_EOL;

        return 0;
    }
}
