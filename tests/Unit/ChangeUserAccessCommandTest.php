<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\ChangeUserAccessCommand;
use App\Domain\Role;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryUserRepository;
use Tests\Support\InlineTransaction;
use Tests\Support\RecordingAuditTrail;

/**
 * Suspension is an account-takeover defence, so the refusals are what is asserted.
 *
 * Before this was a class, `--actor` being required was a property somebody had read in the
 * source and trusted. The rule is not decoration: an audit row that says "cli" instead of a
 * person cannot be followed up, and a command that suspends without one is indistinguishable,
 * later, from an account that was never suspended on purpose.
 */
final class ChangeUserAccessCommandTest extends TestCase
{
    private InMemoryUserRepository $users;
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->users = new InMemoryUserRepository();
        $this->audit = new RecordingAuditTrail();
    }

    public function testItRefusesWithoutAnActor(): void
    {
        $this->users->seed('target@example.test', 'Target', Role::Staff, 'hash');

        [$code] = $this->invoke(false, ['target@example.test']);

        self::assertSame(1, $code, 'A suspension must name who decided it.');
        self::assertSame([], $this->audit->entries(), 'A refusal must not write an audit row.');
        self::assertTrue(
            $this->user('target@example.test')->active,
            'A refused command must leave the account exactly as it was.',
        );
    }

    public function testItRefusesWithoutATarget(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke(false, ['--actor=admin@example.test']);

        self::assertSame(1, $code);
        self::assertSame([], $this->audit->entries());
    }

    public function testItRefusesAnActorThatDoesNotExist(): void
    {
        $this->users->seed('target@example.test', 'Target', Role::Staff, 'hash');

        [$code] = $this->invoke(false, ['target@example.test', '--actor=nobody@example.test']);

        self::assertSame(1, $code);
        self::assertTrue($this->user('target@example.test')->active);
    }

    public function testASuspendedActorCannotSuspendAnybody(): void
    {
        $id = $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $this->users->setActive($id, false);
        $this->users->seed('target@example.test', 'Target', Role::Staff, 'hash');

        [$code] = $this->invoke(false, ['target@example.test', '--actor=admin@example.test']);

        self::assertSame(1, $code, 'Suspending an account must remove its power, not just its access.');
        self::assertTrue($this->user('target@example.test')->active);
        self::assertSame([], $this->audit->entries());
    }

    public function testItSuspendsForAnAuthorisedActorAndRecordsWho(): void
    {
        $adminId = $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $targetId = $this->users->seed('target@example.test', 'Target', Role::Staff, 'hash');

        [$code, $output] = $this->invoke(false, ['target@example.test', '--actor=admin@example.test']);

        self::assertSame(0, $code);
        self::assertStringContainsString('suspended', $output);
        self::assertFalse($this->user('target@example.test')->active);

        $entries = $this->audit->entries();
        self::assertCount(1, $entries, 'A suspension is an auditable act, not a silent update.');
        self::assertSame((string) $targetId, (string) $entries[0]->objectRef);
        self::assertSame((string) $adminId, (string) $entries[0]->actorUserId);
    }

    public function testItRestoresThroughTheSameRules(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $targetId = $this->users->seed('target@example.test', 'Target', Role::Staff, 'hash');
        $this->users->setActive($targetId, false);

        [$code, $output] = $this->invoke(true, ['target@example.test', '--actor=admin@example.test']);

        self::assertSame(0, $code);
        self::assertStringContainsString('restored', $output);
        self::assertTrue($this->user('target@example.test')->active);
        self::assertCount(1, $this->audit->entries());
    }

    /**
     * Runs one of the two verbs with stdout buffered.
     *
     * Refusals write to STDERR, which this cannot capture; the exit code is what the assertion
     * uses, and the message reaches the run's output the same way it reaches an operator's terminal.
     *
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function invoke(bool $active, array $options): array
    {
        $command = new ChangeUserAccessCommand(
            $this->users,
            $this->audit,
            new InlineTransaction(),
            $active,
        );

        ob_start();

        try {
            $code = $command->execute($options);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$code, $output];
    }

    private function user(string $email): \App\Domain\User
    {
        $user = $this->users->findCredentialsByEmail($email)['user'] ?? null;

        self::assertNotNull($user, "The fixture user {$email} must exist.");

        return $user;
    }
}
