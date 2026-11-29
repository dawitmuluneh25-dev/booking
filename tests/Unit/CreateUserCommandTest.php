<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Command;
use App\Console\CreateUserCommand;
use App\Domain\Role;
use App\Security\PasswordHasher;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryUserRepository;
use Tests\Support\ThrowingCreateUserRepository;

/**
 * `user:create`.
 *
 * The only console command that mints a credential, so the assertions are about what must not happen:
 * a supplied password must not be echoed, an invalid one must not reach the repository, and a refusal
 * must leave no account behind. The generated-password case is the one that prints — once.
 */
final class CreateUserCommandTest extends TestCase
{
    public function testAnAccountIsCreatedAndTheGeneratedPasswordIsPrintedOnce(): void
    {
        $users = new InMemoryUserRepository();

        [$code, $output] = $this->invoke($this->command($users), ['a@example.test', 'A Person', 'staff']);

        self::assertSame(0, $code);
        self::assertStringContainsString('created  #1  a@example.test  (staff)', $output);
        self::assertSame(1, substr_count($output, 'password: '), 'The generated password is shown once.');
        self::assertStringContainsString('This is shown once', $output);

        // The printed password is the one that was stored, hashed: a generated credential nobody can
        // read back is worse than no credential, because the account exists and nobody can sign in.
        preg_match('/^password: (\S+)$/m', $output, $matches);
        $printed = $matches[1] ?? '';
        self::assertGreaterThanOrEqual(PasswordHasher::MIN_LENGTH, strlen($printed));

        $credentials = $users->findCredentialsByEmail('a@example.test');
        self::assertIsArray($credentials);
        self::assertTrue(
            (new PasswordHasher())->verify($printed, (string) $credentials['hash']),
            'The printed password must be the password that was stored.',
        );
    }

    public function testASuppliedPasswordIsNeverEchoed(): void
    {
        $users = new InMemoryUserRepository();

        [$code, $output] = $this->invoke(
            $this->command($users),
            ['b@example.test', 'B Person', 'admin', '--password=correct-horse-battery'],
        );

        self::assertSame(0, $code);
        self::assertStringNotContainsString(
            'correct-horse-battery',
            $output,
            'The operator typed it; repeating it puts it in the scrollback and the shell history.',
        );
        self::assertStringNotContainsString('password:', $output);

        $credentials = $users->findCredentialsByEmail('b@example.test');
        self::assertIsArray($credentials);
        self::assertTrue((new PasswordHasher())->verify('correct-horse-battery', (string) $credentials['hash']));
    }

    public function testTheEmailIsNormalisedBeforeItIsStored(): void
    {
        $users = new InMemoryUserRepository();

        $this->invoke($this->command($users), ['  MiXeD@Example.TEST  ', 'C Person', 'staff']);

        self::assertIsArray($users->findCredentialsByEmail('mixed@example.test'));
    }

    public function testTooFewArgumentsRefusesAndCreatesNothing(): void
    {
        $users = new InMemoryUserRepository();

        [$code] = $this->invoke($this->command($users), ['only@example.test', 'One Argument']);

        self::assertSame(1, $code);
        self::assertSame([], $users->all(), 'A usage error must not leave a half-made account.');
    }

    public function testAnInvalidEmailIsRefused(): void
    {
        $users = new InMemoryUserRepository();

        [$code] = $this->invoke($this->command($users), ['not-an-email', 'A Person', 'staff']);

        self::assertSame(1, $code);
        self::assertSame([], $users->all());
    }

    public function testAnUnknownRoleIsRefused(): void
    {
        $users = new InMemoryUserRepository();

        [$code] = $this->invoke($this->command($users), ['d@example.test', 'D Person', 'superuser']);

        self::assertSame(1, $code);
        self::assertSame([], $users->all());
    }

    public function testABlankNameIsRefused(): void
    {
        $users = new InMemoryUserRepository();

        [$code] = $this->invoke($this->command($users), ['e@example.test', '   ', 'staff']);

        self::assertSame(1, $code);
        self::assertSame([], $users->all());
    }

    public function testAPasswordBelowThePolicyNeverReachesTheRepository(): void
    {
        $users = new InMemoryUserRepository();

        [$code] = $this->invoke($this->command($users), ['f@example.test', 'F Person', 'staff', '--password=short']);

        self::assertSame(1, $code);
        self::assertSame(
            [],
            $users->all(),
            'Refusing after creating the account would leave a user nobody can sign in as.',
        );
    }

    /**
     * Both database failures are pinned by exit code and by the call being attempted, not by wording.
     *
     * The message goes to `STDERR`, which `ob_start()` cannot capture, so an assertion on the sentence
     * would pass or fail on whether the harness buffered a stream it does not own. What is testable here
     * is that the failure reaches the operator as a refusal (exit 1) *after* the repository was asked —
     * a validation refusal would return the same code without ever calling `create()`, and that is the
     * difference this asserts. The sentences themselves were confirmed once against the real binary.
     */
    public function testADuplicateEmailRefusesAfterTryingToCreate(): void
    {
        $users = ThrowingCreateUserRepository::duplicate();

        [$code] = $this->invoke(
            new CreateUserCommand($users, new PasswordHasher()),
            ['g@example.test', 'G Person', 'staff'],
        );

        self::assertSame(1, $code);
        self::assertSame(1, $users->attempts, 'The 1062 path is only reachable after create() is called.');
    }

    public function testAnyOtherDatabaseFailureAlsoRefuses(): void
    {
        $users = ThrowingCreateUserRepository::other('server has gone away');

        [$code] = $this->invoke(
            new CreateUserCommand($users, new PasswordHasher()),
            ['h@example.test', 'H Person', 'staff'],
        );

        self::assertSame(1, $code);
        self::assertSame(1, $users->attempts);
    }

    private function command(InMemoryUserRepository $users): CreateUserCommand
    {
        return new CreateUserCommand($users, new PasswordHasher());
    }

    /**
     * @param array<int, string> $options
     * @return array{0: int, 1: string}
     */
    private function invoke(Command $command, array $options): array
    {
        ob_start();

        try {
            $code = $command->execute($options);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }
}
