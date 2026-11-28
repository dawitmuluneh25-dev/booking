<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\WithdrawContentCommand;
use App\Domain\ContentStatus;
use App\Domain\PublishedContent;
use App\Domain\Role;
use PHPUnit\Framework\TestCase;
use Tests\Support\ContentFactory;
use Tests\Support\InMemoryContentRepository;
use Tests\Support\InMemoryUserRepository;

/**
 * The refusals are the point of this command, so they are what is asserted.
 *
 * `content:withdraw` changes what the public site shows. Before it was extracted from the console,
 * "it refuses without --yes" was a property somebody had verified by running it and reading the
 * terminal. Now it is a test that fails if the guard is dropped, which is the difference between a
 * safety property and a habit.
 */
final class WithdrawContentCommandTest extends TestCase
{
    private const KEY = 'service.fnac';

    private InMemoryContentRepository $content;
    private InMemoryUserRepository $users;
    private WithdrawContentCommand $command;

    protected function setUp(): void
    {
        $this->content = new InMemoryContentRepository();
        $this->users = new InMemoryUserRepository();
        $this->command = new WithdrawContentCommand($this->users, $this->content);
    }

    public function testItRefusesWithoutTheConfirmationFlag(): void
    {
        $this->content->seed(ContentFactory::published(self::KEY));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke(['service.fnac', '--actor=admin@example.test']);

        self::assertSame(1, $code, 'A destructive command must not run without --yes.');
        self::assertSame(
            [self::KEY],
            array_map(static fn (PublishedContent $page): string => $page->contentKey, $this->content->all()),
            'Nothing may be withdrawn when the confirmation flag is missing.',
        );
        self::assertNull(
            $this->content->published(self::KEY, 'en')?->withdrawnAtUtc,
            'The page must still be live.',
        );
    }

    public function testItRefusesWhenTheArgumentsAreIncomplete(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke(['--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'Without a content key there is nothing to withdraw.');
    }

    public function testItRefusesAnActorThatDoesNotExist(): void
    {
        $this->content->seed(ContentFactory::published(self::KEY));

        [$code] = $this->invoke(['service.fnac', '--actor=nobody@example.test', '--yes']);

        self::assertSame(1, $code);
        self::assertNull($this->content->published(self::KEY, 'en')?->withdrawnAtUtc);
    }

    public function testItRefusesASuspendedActor(): void
    {
        $this->content->seed(ContentFactory::published(self::KEY));
        $id = $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $this->users->setActive($id, false);

        [$code] = $this->invoke(['service.fnac', '--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'A suspended account cannot act, and must not be able to.');
        self::assertNull($this->content->published(self::KEY, 'en')?->withdrawnAtUtc);
    }

    public function testItWithdrawsThePageForAnAuthorisedActor(): void
    {
        $seeded = $this->content->seed(ContentFactory::published(self::KEY));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke(['service.fnac', '--actor=admin@example.test', '--yes']);

        self::assertSame(0, $code);
        self::assertStringContainsString('Withdrawn: ' . self::KEY, $output);

        // Read back by id, not through `published()`: that method answers "what is live", and the
        // point of this assertion is the opposite — the row is still there, dated, and no longer live.
        self::assertNull(
            $this->content->published(self::KEY, 'en'),
            'A withdrawn page must stop being served.',
        );

        $withdrawn = $this->content->find($seeded->id);
        self::assertNotNull($withdrawn, 'The record is kept; withdrawal is not deletion.');
        self::assertNotNull($withdrawn->withdrawnAtUtc, 'A withdrawal carries the date it happened.');
        self::assertSame(ContentStatus::Withdrawn, $withdrawn->status);
    }

    /**
     * Runs the command with stdout buffered.
     *
     * The success path prints, and PHPUnit's `beStrictAboutOutputDuringTests` treats stray output
     * as a risky test. Refusals write to STDERR, which this cannot capture — they appear in the
     * run's output, which is what a refusal looks like to an operator anyway.
     *
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function invoke(array $options): array
    {
        ob_start();

        try {
            $code = $this->command->execute($options);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$code, $output];
    }
}
