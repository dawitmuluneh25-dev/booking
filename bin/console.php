<?php

/**
 * The operator console.
 *
 * This file exists, with this extension, because the style gate cannot read a file
 * called `bin/console`: `phpcs` derives the extension from the name, finds none, and
 * silently skips it. The entry point itself stays where the host expects it — see
 * `bin/console`, which requires this file and nothing else.
 *
 * It is a script rather than a class: the commands are one-shot process runs, `exit()`
 * is the return channel, and wrapping them in methods would add indirection without
 * making any of them testable. Function declarations and executable statements in the
 * same file are therefore deliberate, and the side-effect sniff is disabled below for
 * the same reason it is disabled in `bin/ci-status.php`.
 *
 * phpcs:disable PSR1.Files.SideEffects
 */

declare(strict_types=1);

use App\Bootstrap\Application;
use App\Bootstrap\Config;
use App\Bootstrap\ConfigurationCheck;
use App\Console\ChangeBookingStatusCommand;
use App\Console\ChangeUserAccessCommand;
use App\Console\IssueResetTokenCommand;
use App\Console\ListAccountRequestsCommand;
use App\Console\ListBookingsCommand;
use App\Console\ListOutboxCommand;
use App\Console\ListUsersCommand;
use App\Console\PruneLogsCommand;
use App\Console\RecordReceiptCommand;
use App\Console\ShowBookingCommand;
use App\Console\BackupKeyCheckCommand;
use App\Console\Command;
use App\Console\CreateUserCommand;
use App\Console\SeedEscalationRegisterCommand;
use App\Console\NotificationDispatchCheckCommand;
use App\Console\NotificationPreflightCommand;
use App\Console\NotificationQueueHealthCommand;
use App\Console\DemoSeedCommand;
use App\Console\ProvisionTestSchemaCommand;
use App\Console\RetentionPurgeCommand;
use App\Console\WithdrawContentCommand;
use App\Console\AssignOperationalAppointmentCommand;
use App\Console\PublishContentCommand;
use App\Console\RecordEscalationRouteCommand;
use App\Console\VerifyEscalationRouteCommand;
use App\Validation\Validator;
use App\Database\DemoSeedGuard;
use App\Database\DemoSeeder;
use App\Database\Migrator;
use App\Domain\ContentSource;
use App\Domain\SeedEscalationRegister;
use App\Domain\ValidationException;
use App\Domain\RetentionPolicy;
use App\Domain\RetentionService;
use App\Security\PasswordHasher;
use App\Support\BackupAlert;
use App\Support\KeyCustody;
use App\Support\BackupCipher;

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "Dependencies are not installed. Run: composer install\n");
    exit(1);
}

require $autoload;

$command = $argv[1] ?? 'help';
$options = array_slice($argv, 2);

// `db:backup --key` is answered before the application boots, because booting connects to the
// database — and the moment an operator needs a key is the moment a new installation has no data
// in it yet. A generator that requires a working database cannot be used to set up a backup.
if ($command === 'db:backup' && in_array('--key', $options, true)) {
    echo BackupCipher::generateKey() . PHP_EOL;
    echo 'Set BACKUP_ENCRYPTION_KEY to this value, then re-run without --key.' . PHP_EOL;
    exit(0);
}

// `config:check` is answered before the application boots, for the same reason `db:backup --key` is:
// it exists to explain why a boot would refuse. A command that reported configuration errors only
// after the configuration had been accepted would be useless on exactly the host that needs it.
if ($command === 'config:check') {
    exit(configurationCheck($root));
}

// `db:provision-test-schemas` is answered before the application boots, for a third version of the
// same reason: it creates the schema the test suite runs in, and booting connects to `DB_NAME`. On a
// fresh clone that database is one of the things that may not exist yet, so a provisioning command
// behind the boot would die on the only checkout that needs it.
if ($command === 'db:provision-test-schemas') {
    \App\Bootstrap\Env::load($root . '/.env');

    exit((new ProvisionTestSchemaCommand(new Config($root)))->execute($options));
}

// `help` is answered before the application boots, for the same reason `config:check` is. Booting
// connects to the database, so the first command anyone types on a host that will not start used to
// be the one that died: `php bin/console` with no argument resolved to `help`, which was behind the
// boot, and an unreachable database produced an uncaught PDOException with a stack trace and the
// absolute paths of the installation. The list of commands that work is exactly what is wanted at
// that moment, and it is the one thing that does not need a database to print.
if ($command === 'help') {
    echo helpText();

    exit(0);
}

// A backup that cannot boot is still a scheduled backup that failed. Booting connects to the database
// and builds the router, so an unreachable database once produced a PHP fatal (exit 255, stack trace,
// no alert) instead of the exit 1 an operator or a cron wrapper can act on. D-09 asks for the failure
// to be recorded and alerted; "the process died" satisfies neither.
//
// Every other command now gets the same treatment, with a different answer: one line naming the
// problem and exit 2, rather than a trace. Exit 2 means "could not start, or refused before touching
// anything" — the meaning `db:backup --require-encryption` already gave it when the key was missing.
// Exit 1 stays what it always was: the command ran and reported failure.
try {
    $app = Application::boot($root);
} catch (Throwable $bootFailure) {
    if ($command === 'db:backup') {
        BackupAlert::record(
            (new \App\Bootstrap\Config($root))->backupDirectory(),
            'boot-failed',
            $bootFailure->getMessage(),
        );
        fwrite(STDERR, 'Backup failed before it could start: ' . $bootFailure->getMessage() . PHP_EOL);

        exit(1);
    }

    fwrite(STDERR, 'Cannot start `' . $command . '`: ' . $bootFailure->getMessage() . PHP_EOL);
    fwrite(STDERR, 'The application could not boot, so the command did not run and nothing was'
        . ' changed.' . PHP_EOL);
    fwrite(STDERR, 'Run `php bin/console config:check` for the configuration report, and'
        . ' `php bin/console help` for the commands that work without a database.' . PHP_EOL);

    exit(2);
}

// Commands are being extracted from the switch below one at a time, and this map is where they
// land: a command appears here, its `case` and its function are deleted, and the switch shrinks.
// Destructive commands go first, because their refusals are safety properties and a class can be
// constructed with in-memory doubles, so the refusal becomes an assertion rather than a procedure.
/** @var array<string, \Closure(Application): Command> $extracted */
$extracted = [
    'content:withdraw' => static fn (Application $app): Command => new WithdrawContentCommand(
        $app->users(),
        $app->content(),
    ),
    'user:deactivate' => static fn (Application $app): Command => new ChangeUserAccessCommand(
        $app->users(),
        $app->auditTrail(),
        $app->transaction(),
        false,
    ),
    'user:reactivate' => static fn (Application $app): Command => new ChangeUserAccessCommand(
        $app->users(),
        $app->auditTrail(),
        $app->transaction(),
        true,
    ),
    'logs:prune' => static fn (Application $app): Command => new PruneLogsCommand(
        $app->logReader(),
        $app->config()->logDirectory(),
    ),
    'accounts:requests' => static fn (Application $app): Command => new ListAccountRequestsCommand(
        $app->accountRequests(),
        $app->auditTrail(),
    ),
    'booking:show' => static fn (Application $app): Command => new ShowBookingCommand($app->bookings()),
    'user:reset-token' => static fn (Application $app): Command => new IssueResetTokenCommand($app->auth()),
    'outbox:receipt' => static fn (Application $app): Command => new RecordReceiptCommand($app->outbox()),
    'bookings:list' => static fn (Application $app): Command => new ListBookingsCommand($app->bookings()),
    'user:list' => static fn (Application $app): Command => new ListUsersCommand($app->users()),
    'outbox:list' => static fn (Application $app): Command => new ListOutboxCommand($app->outbox()),
    'booking:confirm' => static fn (Application $app): Command => new ChangeBookingStatusCommand(
        $app->bookings(),
        'confirm',
    ),
    'booking:cancel' => static fn (Application $app): Command => new ChangeBookingStatusCommand(
        $app->bookings(),
        'cancel',
    ),
    'booking:complete' => static fn (Application $app): Command => new ChangeBookingStatusCommand(
        $app->bookings(),
        'complete',
    ),
    'retention:purge' => static fn (Application $app): Command => new RetentionPurgeCommand(
        $app,
        $app->accountRequests(),
        $app->accountRequestAttempts(),
        $app->auditTrail(),
    ),
    'notify:preflight' => static fn (Application $app): Command => new NotificationPreflightCommand($app->config()),
    'notify:queue-health' => static fn (Application $app): Command => new NotificationQueueHealthCommand(
        $app->notificationQueue(),
    ),
    'notify:dispatch-check' => static fn (Application $app): Command => new NotificationDispatchCheckCommand(
        $app->dispatchRuns(),
    ),
    'escalation:seed-register' => static fn (Application $app): Command => new SeedEscalationRegisterCommand(
        new SeedEscalationRegister($app->escalationRoutes()),
    ),

    // The four commands R-18 adds. Each one is the console twin of an administration screen, because four
    // of the seven release gates are closed from screens that only exist once the release is published,
    // and stage 6 of the deploy refuses to publish while a gate is unmet. Without these, a first deploy
    // cannot pass the check that gates it — the same circle `--bootstrap` breaks for the schema, one stage
    // later and with no schema to blame (deploy-rehearsal.md §6.3, 02-stabilization-action-plan.md §2.1).
    //
    // They are twins, not shortcuts: every rule, permission, validation and audit entry belongs to the
    // use-case each one calls, so a page published here carries the same approver and effective date, and
    // a route verified here carries the same named verifier, as one published or verified on the screen.
    'content:publish' => static fn (Application $app): Command => new PublishContentCommand(
        $app->users(),
        $app->content(),
    ),
    'escalation:record' => static function (Application $app): Command {
        return new RecordEscalationRouteCommand(
            $app->users(),
            $app->escalationRoutes(),
            new Validator(),
            $app->transaction(),
            $app->auditTrail(),
        );
    },
    'escalation:verify' => static function (Application $app): Command {
        return new VerifyEscalationRouteCommand(
            $app->users(),
            $app->escalationRoutes(),
            $app->transaction(),
            $app->auditTrail(),
        );
    },
    'appointments:assign' => static function (Application $app): Command {
        return new AssignOperationalAppointmentCommand(
            $app->users(),
            $app->operationalAppointments(),
            new Validator(),
            $app->transaction(),
            $app->auditTrail(),
        );
    },
    'backup:key-check' => static function (Application $app): Command {
        // KeyCustody is assembled here, at the composition root, with the same Config the
        // application booted with. The command used to build its own from dirname(__DIR__).
        $config = $app->config();

        return new BackupKeyCheckCommand(new KeyCustody(
            $config->publicRoot(),
            $config->backupDirectory(),
            is_file($config->envFile()) ? $config->envFile() : null,
            $config->backupRecoveryKeyFile(),
            $config->backupEncryptionKey() !== null,
        ));
    },
    'user:create' => static fn (Application $app): Command => new CreateUserCommand(
        $app->users(),
        new PasswordHasher(),
    ),
    'demo:seed' => static function (Application $app): Command {
        $guard = new DemoSeedGuard($app->config()->environment());

        // The seeder takes the same guard, so the environment is checked once and the check that
        // the command performed is the check the seeder relies on.
        return new DemoSeedCommand($guard, new DemoSeeder($app, $guard), stream_isatty(STDIN));
    },
];

if (isset($extracted[$command])) {
    exit($extracted[$command]($app)->execute($options));
}

switch ($command) {
    case 'doctor':
        exit(doctor($app));

    case 'migrate':
        exit(runMigrations($app, in_array('--dry-run', $options, true)));

    case 'migrate:status':
        exit(migrationStatus($app));

    case 'outbox:dispatch':
        exit(dispatchOutbox($app, $options));

    case 'db:backup':
        exit(createBackup($app, $options));

    case 'db:backups':
        exit(listBackups($app));

    case 'db:restore-drill':
        exit(restoreDrill($app, $options));

    case 'logs:review':
        exit(reviewLogs($app, $options));

    case 'diag':
        exit(printDiagnostics($app, $options));

    case 'retention:plan':
        exit(retentionPlan($app));

    case 'content:sync':
        exit(syncContent($app));

    case 'security:credentials':
        exit(reportCredentials($app, $options));

    case 'release:gates':
        exit(reportReleaseGates($app, $options));

    default:
        fwrite(STDERR, 'Unknown command `' . $command . '`.' . PHP_EOL . PHP_EOL);
        echo helpText();

        exit(1);
}

/**
 * The command list, printed without booting.
 *
 * It is a function rather than a `case` so that `help` can be answered before `Application::boot()`.
 * Booting connects to the database, so a `case` meant the first command an operator types on a host
 * that will not start was the one that produced a stack trace — and the list of commands that work
 * is precisely what is wanted at that moment.
 *
 * It also says which commands need no database, because the reader who needs that answer is reading
 * this list on a host whose database is already unreachable.
 */
function helpText(): string
{
    $lines = [
        'Booking console',
        '',
        '  These work on a host whose database is unreachable:',
        '  php bin/console help                This list',
        '  php bin/console config:check        Validate configuration before a boot',
        '  php bin/console db:backup --key     Print a new BACKUP_ENCRYPTION_KEY and exit',
        '  php bin/console db:provision-test-schemas  Create the schemas the test suite needs',
        '',
        '  These boot the application and therefore need a database:',
        '  php bin/console doctor              Check runtime, configuration and database',
        '  php bin/console migrate             Apply pending migrations',
        '  php bin/console migrate --dry-run   Show what would be applied',
        '  php bin/console migrate:status      List migrations and their state',
        '  php bin/console bookings:list       Print the next 20 bookings',
        '  php bin/console booking:show BK-…   Show one booking',
        '  php bin/console booking:confirm BK-… [--actor=you]',
        '  php bin/console booking:cancel BK-… [--actor=you] [--reason="…"]',
        '  php bin/console booking:complete BK-… [--actor=you]',
        '',
        '  php bin/console user:create <email> <name> <admin|staff> [--password=…]',
        '  php bin/console user:list',
        '  php bin/console user:reset-token <email>',
        '  php bin/console user:deactivate <email> --actor=<email>',
        '  php bin/console user:reactivate <email> --actor=<email>',
        '',
        '  php bin/console outbox:list [--limit=20]',
        '  php bin/console outbox:dispatch [--limit=20]',
        '  php bin/console outbox:receipt <provider-message-id> [--at="2026-11-13 09:00:00"]',
        '',
        '  php bin/console diag                  Print the operational checks',
        '  php bin/console db:backup [--prune=14] [--require-encryption]',
        '  php bin/console db:backups',
        '  php bin/console db:restore-drill [--file=…] [--database=…_drill] [--keep]',
        '  php bin/console logs:review [--level=error] [--limit=30]',
        '',
        '  php bin/console retention:plan',
        '  php bin/console retention:purge [--days=2557] [--yes] [--limit=500]',
        '',
        '  php bin/console accounts:requests [--expire]',
        '',
        'accounts:requests lists the referring-account queue and, with --expire,',
        'closes anything nobody answered in 60 days. Receiving no answer is not a',
        'decision, so it is recorded as expiry rather than approval or refusal.',
        '',
        '  php bin/console demo:seed [--yes] [--password=…]',
        '  php bin/console content:sync        Import the service and policy pages as drafts',
        '  php bin/console content:withdraw <content-key> --actor=<email> --yes',
        '                                      Take a published page down, and say who decided it',
        '  php bin/console backup:key-check     Check the backup key\'s custody against D-08',
        '  php bin/console security:credentials [--require-recorded] [--today=YYYY-MM-DD]',
        '                                      Print the D-10 credential register and what is overdue',
        '  php bin/console notify:preflight         Can the configured driver actually deliver?',
        '  php bin/console notify:queue-health      Is the outbox being drained?',
        '  php bin/console notify:dispatch-check [--interval=5]',
        '                                      Did the dispatcher run at all, and recently?',
        '  php bin/console release:gates [--json] [--target=staging]',
        '                                      Print the seven §3.2 release gates and their evidence.',
        '                                      No target means production, which is the strict answer;',
        '                                      staging differs only against a signed acceptance record.',
        '  php bin/console escalation:seed-register',
        '                                      Create the five D-06 route categories, empty and inactive',
        '  php bin/console escalation:record <kind> --label=<x> --contact-name=<x> --contact-phone=<x>',
        '                                      Fill in one route. Counts toward nothing until verified',
        '  php bin/console escalation:verify <kind> [--id=<n>] --note="…" --actor=<email> --yes',
        '                                      Record that a named person confirmed the route is answered',
        '  php bin/console appointments:assign <role> --holder=<name> --deputy=<name>',
        '                                      Name the holder and deputy for one D-07 appointment',
        '  php bin/console content:publish <content-key> [--version=<v>] --actor=<email> --yes',
        '                                      Publish a synced draft. It cannot supply an approval:',
        '                                      the approver and dates come from the approved source file',
        '',
        'user:create prints a generated password once when --password is omitted.',
        'outbox:dispatch is meant to run from cron, never from a web request.',
        'outbox:receipt records that the provider reported delivery; it sends nothing,',
        'and refuses an id belonging to a message this system never handed over.',
        'demo:seed fills an empty development database with fictional records and',
        'refuses to run in production. It prints one password for every demo account.',
    ];

    return implode(PHP_EOL, $lines) . PHP_EOL;
}

/**
 * Import the §17.1–§17.4 service pages (§17.5) and the three HR-WEB-CONTENT-R1-001 policy pages
 * as drafts.
 *
 * This is an import, not a publish. It exists so the approved words live in a
 * row that carries their provenance instead of in a template, and it refuses to
 * invent the fields the package does not supply: a page whose clinical reviewer,
 * approver or dates are unknown is imported as a draft that says so, and the
 * publish command will name them rather than quietly letting the page through.
 *
 * Idempotent on (content key, version, language). Running it twice imports nothing the second
 * time, but it is not a no-op: an existing *draft* is rewritten from the source, which is how a
 * corrected paragraph on a page that has no dates yet reaches the row it will eventually be
 * published from. A *published* row is never touched — an import must not rewrite words under an
 * approval someone signed.
 */
function syncContent(Application $app): int
{
    $source = dirname(__DIR__) . '/database/content/service-pages.php';

    if (!is_file($source)) {
        fwrite(STDERR, "Content source not found: {$source}\n");
        return 1;
    }

    $pages = require $source;

    if (!is_array($pages)) {
        fwrite(STDERR, "Content source did not return a list of pages.\n");
        return 1;
    }

    // The three public policy pages are a separate document and a separate file. They import
    // the same way and land as drafts; without approver and dates they cannot be published,
    // which is deliberate while those values are outstanding.
    $policySource = dirname(__DIR__) . '/database/content/policy-pages.php';

    if (is_file($policySource)) {
        $policyPages = require $policySource;

        if (is_array($policyPages)) {
            $pages = array_merge($pages, $policyPages);
        }
    }

    $repository = $app->content();
    $contentSource = new ContentSource();
    $now = gmdate('Y-m-d H:i:s');
    $created = 0;
    $existing = 0;
    $failures = 0;
    $unpublishable = 0;

    foreach ($pages as $index => $page) {
        if (!is_array($page)) {
            fwrite(STDERR, "Entry {$index} is not a page.\n");
            $failures++;
            continue;
        }

        // Decoded from a JSON object, so the keys are strings; `toDraft()` validates every
        // required key and refuses the entry if one is missing, which is what makes the
        // annotation true rather than hopeful.
        /** @var array<string, mixed> $page */
        try {
            $draft = $contentSource->toDraft($page, $now);
        } catch (ValidationException $exception) {
            fwrite(STDERR, "Entry {$index}: " . implode(' ', $exception->errors) . "\n");
            $failures++;
            continue;
        }

        $key = $draft->contentKey;
        $version = $draft->version;
        $language = $draft->language;

        $already = $repository->findVersion($key, $version, $language);

        if ($already !== null) {
            $existing++;
            // A draft is brought in line with the source, so that supplying a
            // reviewer or a date later actually lands somewhere. A published row is
            // left alone: an import must not rewrite words under an approval.
            $state = $repository->reconcileDraft($already->id, $draft, $now)
                ? 'synchronised'
                : 'left as it was (not a draft)';
            $already = $repository->find($already->id);
        } else {
            $already = $repository->find($repository->importDraft($draft, $now));
            $created++;
            $state = 'imported';
        }

        if ($already === null) {
            fwrite(STDERR, "{$key}: import did not produce a record.\n");
            $failures++;
            continue;
        }

        $missing = $already->missingForPublication();

        if ($missing !== []) {
            $unpublishable++;
        }
        $verdict = $missing === []
            ? 'ready to publish'
            : 'not publishable yet — no ' . implode(', no ', $missing);

        printf(
            "%-28s %-4s %-16s %-9s %s\n",
            $already->contentKey,
            $already->version,
            $state,
            $already->status->label(),
            $verdict,
        );
    }

    $present = $created + $existing;

    printf("\n%d imported, %d already present, %d failed.\n", $created, $existing, $failures);

    // "Nothing to do" was the wrong sentence: a run that imports nothing can still rewrite every
    // draft it finds, because an existing draft is brought in line with the source. An operator
    // reading "nothing to do" would have no reason to look at the rows, so it says what happened
    // instead of how many rows it happened to.
    if ($created === 0 && $existing > 0) {
        echo "No page was imported: all {$existing} in the source are already present. Any draft among\n";
        echo "them was synchronised with the source; published rows were left untouched.\n";
    }

    if ($unpublishable > 0) {
        echo "These are drafts. For {$unpublishable} of {$present}, §17.5 is still short of at least one\n";
        echo "provenance field — clinical reviewer, approver, approval date, effective date, review\n";
        echo "date — and no command here will invent them.\n";
    } else {
        echo "All {$present} are complete by §17.5 and ready to publish. This command does not publish:\n";
        echo "that is a dated, attributed act, performed at /admin/content.\n";
    }

    return $failures === 0 ? 0 : 1;
}

/**
 * Put D-06's five route categories into the register, empty and inactive.
 *
 * This is the one console command that writes rows nobody signed, so it is also the most
 * constrained: it creates categories, never contacts, and an existing category is left untouched.
 * Operations fills the rows in through /admin/escalation-routes, where recording a contact and
 * verifying that somebody answers it are two separate acts.
 *
 * It prints what it found rather than what it did, because the interesting case is running it twice:
 * the second run must report five existing and create nothing.
 */


/**
 * Report whether the backup key is held the way D-08 requires (custody, not cryptography).
 *
 * Exit 1 on any failed check so a cron entry or a release script can act on it, 0 when the only
 * findings are warnings — a missing recovery copy is a warning because it cannot be created from this
 * host, and pretending otherwise would make the command always fail and therefore never be read.
 */


/**
 * Print the D-10 credential register: who owns each secret, when it was last rotated, and what is due.
 *
 * Exit 1 on an overdue or impossible rotation date, and — with `--require-recorded` — on any secret
 * that has no rotation on record or no named custodian. Without the flag those are warnings, because
 * every credential in this system is currently unrecorded: a command that failed on its first line
 * every run is a command an operator learns to ignore, which is the opposite of a control.
 *
 * The archive question is answered here rather than left to prose: D-10 forbids retiring a backup key
 * while archives it encrypted are still within retention, and the archives are on disk with their
 * timestamps in their names.
 *
 * @param list<string> $options
 */
function reportCredentials(Application $app, array $options): int
{
    $config = new \App\Bootstrap\Config(dirname(__DIR__));
    $path = $config->root('database/operations/credential-inventory.php');

    try {
        $inventory = \App\Support\CredentialInventory::fromFile($path);
    } catch (\InvalidArgumentException $invalid) {
        fwrite(STDERR, $invalid->getMessage() . PHP_EOL);

        return 1;
    }

    $today = gmdate('Y-m-d');

    foreach ($options as $option) {
        if (str_starts_with($option, '--today=')) {
            $today = substr($option, strlen('--today='));
        }
    }

    try {
        $report = $inventory->report($today, configuredEnvKeys($inventory->secretEnvKeys()));
    } catch (\InvalidArgumentException $invalid) {
        fwrite(STDERR, $invalid->getMessage() . PHP_EOL);

        return 1;
    }

    echo 'Credential register — HR-ENG-DEC-R1-003 D-10, ' . $config->root('') . PHP_EOL;
    echo 'Rotation interval: ' . \App\Support\CredentialInventory::ROTATION_INTERVAL_DAYS
        . ' days, as at ' . $today . ' (UTC)' . PHP_EOL . PHP_EOL;

    foreach ($report as $row) {
        $owner = $row['custodian'] === null
            ? $row['office'] . ' (custodian unassigned)'
            : $row['office'] . ' (' . $row['custodian'] . ')';

        printf(
            "[%-12s] %-24s %-12s %-40s %s\n",
            strtoupper($row['state']),
            $row['key'],
            $row['kind'],
            $owner,
            $row['detail'],
        );
    }

    $backupKeySection = backupKeySection($config, $inventory, $today);

    if ($backupKeySection !== []) {
        echo PHP_EOL . 'Backup key and the archives it unlocks' . PHP_EOL;

        foreach ($backupKeySection as $line) {
            echo '  ' . $line . PHP_EOL;
        }
    }

    $requireRecorded = in_array('--require-recorded', $options, true);

    echo PHP_EOL;

    if ($inventory->hasFailure($report, $requireRecorded)) {
        echo 'The register has findings that must be closed before a production release.';

        if (!$requireRecorded) {
            echo ' Run with --require-recorded to fail on an unrecorded rotation or an unnamed';
            echo ' custodian as well as on an overdue one.';
        }

        echo PHP_EOL;

        return 1;
    }

    echo 'Nothing is overdue. A rotation with no date on record is still a gap rather than a pass:';
    echo ' see docs/operations/credential-rotation.md.' . PHP_EOL;

    return 0;
}

/**
 * Print §3.2's seven release gates against what this host can observe.
 *
 * Exit 1 while any gate is not met. That is the true state today and it is the intended state: the
 * command exists so the number is visible and the responsible authority is named per row, not so it
 * can be made green. Nothing here approves anything, and no flag turns a gate green — see §3.3, which
 * says no item in the record authorises release by itself.
 *
 * @param list<string> $options
 */
function reportReleaseGates(Application $app, array $options): int
{
    $target = \App\Domain\ReleaseGates::TARGET_PRODUCTION;
    $requested = null;

    foreach ($options as $option) {
        if (str_starts_with($option, '--target=')) {
            $requested = substr($option, strlen('--target='));
        }
    }

    if ($requested !== null && $requested !== \App\Domain\ReleaseGates::TARGET_STAGING) {
        if ($requested !== \App\Domain\ReleaseGates::TARGET_PRODUCTION) {
            fwrite(STDERR, 'Unknown --target "' . $requested . '". Use production or staging.' . PHP_EOL);
            fwrite(STDERR, 'Staging is the only narrower target, and it needs a committed acceptance'
                . ' record to change any answer.' . PHP_EOL);

            return 2;
        }
    }

    if ($requested === \App\Domain\ReleaseGates::TARGET_STAGING) {
        $target = \App\Domain\ReleaseGates::TARGET_STAGING;
    }

    $facts = collectReleaseGateFacts($app);

    // One line on stderr, because this is the difference between "the gates were assessed and four
    // failed" and "four of them were never read". Both exit 1; only one of them is about the release.
    if ($facts->databaseUnavailable !== null) {
        fwrite(STDERR, 'Note: no database connection (' . $facts->databaseUnavailable . '). The gates that'
            . ' count rows could not be assessed and are reported open rather than as zero; the ones that'
            . ' read files still answered.' . PHP_EOL);
        fwrite(STDERR, 'Nothing was changed by this run. `php bin/console config:check` reports the'
            . ' configuration, and works without a database.' . PHP_EOL);
    }

    $report = (new \App\Domain\ReleaseGates($facts, $target))->assess();

    if (in_array('--json', $options, true)) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . PHP_EOL;

        return \App\Domain\ReleaseGates::blockedCount($report) === 0 ? 0 : 1;
    }

    echo 'Release gates — HR-ENG-DEC-R1-003 §3.2, ' . count($report) . ' gates, target: '
        . strtoupper($target) . PHP_EOL;

    if ($target === \App\Domain\ReleaseGates::TARGET_STAGING) {
        echo 'Staging is the narrower question: only the credential row may differ, and only against a'
            . ' signed acceptance record in this checkout. This result authorises nothing for production.'
            . PHP_EOL;
    }

    echo PHP_EOL;

    foreach ($report as $gate) {
        printf("[%-7s] %-36s %s\n", strtoupper($gate['state']), $gate['name'], $gate['authority']);
        echo '          evidence: ' . $gate['evidence'] . PHP_EOL;
        echo '          ' . $gate['detail'] . PHP_EOL . PHP_EOL;
    }

    $blocked = \App\Domain\ReleaseGates::blockedCount($report);

    if ($blocked === 0) {
        if ($target === \App\Domain\ReleaseGates::TARGET_STAGING) {
            echo 'All seven gates are met for staging. The credential row is met against the committed'
                . ' acceptance record, not against the register: the same register still assesses as'
                . ' partial for production. Run this command with no target to see that answer.'
                . ' §3.3 still requires documented authorisation.' . PHP_EOL;
        } else {
            echo 'All seven gates are met. §3.3 still requires documented release authorisation from the'
                . ' responsible owners: this command reports, it does not approve.' . PHP_EOL;
        }

        return 0;
    }

    echo $blocked . ' of ' . count($report) . ' gates are not met. Each names the authority that owns it;'
        . ' no flag or environment variable here can close one.' . PHP_EOL;

    return 1;
}

/**
 * The facts behind `release:gates`, gathered in one place.
 *
 * `restoreDrillRecorded` is null only where migration 0049 has not been applied. Since that migration
 * the drill writes its own row after the comparison passes, so the fact is a date rather than a hope —
 * and a null now means "this host cannot see the table", which is a different sentence from "no drill
 * has run".
 *
 * `appointmentsNamed` used to be null for the same reason. Since migration 0048 the five appointments
 * are rows, so the fact became observable and had to stop being an excuse: a gate that keeps saying
 * "cannot tell" after the data arrives is a gate that has stopped asking.
 */
function collectReleaseGateFacts(Application $app): \App\Domain\ReleaseGateFacts
{
    // HI-01. `Application::boot()` does not connect — deliberately, so `help`, `config:check` and
    // `db:backup --key` work on a host whose database is down. This function is the first thing that
    // asks for a connection, and it used to ask without a net: an unreachable server produced an
    // uncaught PDOException, exit 255, a stack trace and the absolute paths of the installation. The
    // deploy script treats a non-zero exit as a refusal, so the *decision* was right and the *report*
    // was useless — the operator got a crash where they needed a reason.
    //
    // The connection attempt is therefore the one place that catches. Everything downstream keeps
    // working on facts that say "not observed", which is exactly what the gate is built to render.
    $databaseUnavailable = null;

    try {
        $pdo = $app->pdo();
    } catch (PDOException $failure) {
        $pdo = null;
        $databaseUnavailable = \App\Support\DatabaseFailure::summarise($failure);
    }

    $config = new \App\Bootstrap\Config(dirname(__DIR__));

    // "Approved and published", not "in force". D-01's evidence is an approver, an approval date and a
    // publication — the effective date determines when a reader can see the page, which is a separate
    // question and, for this release, a date in December. Counting `effective_on <= CURDATE()` here
    // made a correctly approved set read as unmet until the new year.
    // A table that does not exist yet is not something to die on mid-deployment. It is a fact about the
    // environment, and `ReleaseGates` turns it into a refusal that names the table rather than into a
    // count of zero, which would be indistinguishable from a gate that was actually assessed and failed.
    $schemaGaps = [];
    $query = static function (
        string $table,
        string $sql,
    ) use (
        $pdo,
        &$schemaGaps,
        &$databaseUnavailable
): PDOStatement|false {
        if ($pdo === null) {
            // No connection was ever opened. Every table this collector asks about is unread, and the
            // sentence for that is the connection one rather than a different table name per gate.
            $schemaGaps[] = $table;

            return false;
        }

        try {
            return $pdo->query($sql);
        } catch (PDOException $failure) {
            // A connection that was open and then was not. Same class of fact as never having one, and
            // the same report: the rows were not read, and the reason is the driver's first line.
            $databaseUnavailable ??= \App\Support\DatabaseFailure::summarise($failure);
            $schemaGaps[] = $table;

            return false;
        } catch (Throwable) {
            $schemaGaps[] = $table;

            return false;
        }
    };

    $policy = ['total' => 0, 'published' => 0];
    $statement = $query(
        'published_content',
        "SELECT content_key,
                MAX(
                    status = 'published'
                    AND effective_on IS NOT NULL
                    AND approver IS NOT NULL
                    AND approved_on IS NOT NULL
                ) AS is_live
           FROM published_content
          WHERE content_key LIKE 'policy.%'
          GROUP BY content_key"
    );

    if ($statement !== false) {
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $policy['total']++;

            $live = $row['is_live'] ?? 0;

            if (is_numeric($live) && (int) $live === 1) {
                $policy['published']++;
            }
        }
    }

    $intussusception = $query(
        'published_content',
        "SELECT COUNT(*) FROM published_content
          WHERE content_key = 'service.intussusception' AND status = 'published'"
    );
    $publishedCount = $intussusception === false ? 0 : $intussusception->fetchColumn();
    $intussusceptionPublished = is_numeric($publishedCount) && (int) $publishedCount > 0;

    $routes = ['total' => 0, 'verified' => 0];
    $statement = $query(
        'escalation_routes',
        "SELECT COUNT(*) AS total,
                SUM(is_active = 1 AND verified_at IS NOT NULL
                    AND contact_name <> '' AND contact_phone <> '') AS verified
           FROM escalation_routes"
    );

    if ($statement !== false) {
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $total = $row['total'] ?? 0;
            $verified = $row['verified'] ?? 0;

            $routes['total'] = is_numeric($total) ? (int) $total : 0;
            $routes['verified'] = is_numeric($verified) ? (int) $verified : 0;
        }
    }

    // "Covered" means a holder and a deputy, which is the rule the Operations screen states. A row with
    // a holder and no deputy is an appointment with no cover, and counting it as covered would make the
    // gate greener than the page a coordinator reads.
    $appointments = ['named' => 0];
    $statement = $query(
        'operational_appointments',
        "SELECT COUNT(*) AS named FROM operational_appointments
           WHERE holder_name IS NOT NULL AND deputy_name IS NOT NULL"
    );

    if ($statement !== false) {
        $named = $statement->fetchColumn();
        $appointments['named'] = is_numeric($named) ? (int) $named : 0;
    }

    // A drill older than 90 days is a memory rather than evidence: the archive it proved may since have
    // been pruned and the schema has moved on. Ninety days matches the rotation ceiling D-10 sets for
    // credentials, so the two clocks agree about what "recent" means.
    $drills = ['recorded' => null];

    try {
        $latestDrill = $app->restoreDrills()->latestSuccessful();

        $drills['recorded'] = $latestDrill !== null && (new \DateTimeImmutable(
            $latestDrill['verifiedAt'],
            new \DateTimeZone('UTC'),
        ))->modify('+90 days') > new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    } catch (Throwable) {
        // No `restore_drills` table on this host (0049 not applied). "Cannot tell" — not "no drills".
        $drills['recorded'] = null;
    }

    $archives = 0;
    $directory = $config->backupDirectory();

    if (is_dir($directory)) {
        foreach (scandir($directory) ?: [] as $entry) {
            if (preg_match('/\Abooking-\d{8}-\d{6}(?:-\d+)?\.sql\.gz\.enc\z/', $entry) === 1) {
                $archives++;
            }
        }
    }

    // The counts are what the gate prints; the lists are what a staging acceptance has to name. Both
    // come from the same pass, because a record that accepted "3 of 7" without saying which three would
    // be an acceptance of arithmetic rather than of secrets.
    $credentials = ['total' => 0, 'rotated' => 0, 'issued' => 0, 'named' => 0];
    $unrotated = [];
    $uncustodied = [];
    $overdue = [];
    // Named rather than counted: a deferral does not appear in the outstanding tally, so the report has
    // to say which secret was left out of it and under what authority. A number that drops without a
    // name attached is how a gap becomes invisible.
    $deferred = [];
    // Deferrals whose own condition has come true: counted again, and named with the setting that
    // ended them. Empty on most runs, which is why the gate prints the sentence only when it is not.
    $deferralEnded = [];
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $registerPath = $config->root('database/operations/credential-inventory.php');

    if (is_file($registerPath)) {
        $inventory = \App\Support\CredentialInventory::fromFile($registerPath);

        foreach ($inventory->credentials() as $entry) {
            $credentials['total']++;

            // A date is what the gate asks for, and either date answers it: issuance is the first day
            // in service, which is the fact the 90-day interval is measured against. A row with
            // neither, and no deferral, is the provenance gap the gate counts.
            $since = $entry['rotated_on'] ?? $entry['issued_on'];

            if ($entry['rotated_on'] !== null) {
                $credentials['rotated']++;
            } elseif ($entry['issued_on'] !== null) {
                $credentials['issued']++;
            } elseif ($entry['deferred'] !== null) {
                // A deferral is honoured only while nothing uses the secret. The register names the
                // setting that ends it, this reads that setting, and a deferral whose condition has
                // come true is counted as the gap it now is — on the run that sets the value, not on
                // the review date up to three months later. `release:gates` runs before the migrate on
                // every deploy, so this is the moment somebody sets NOTIFY_DRIVER.
                $conditions = [];

                foreach (array_keys($entry['deferred']['ends_when']) as $setting) {
                    $conditions[$setting] = (string) \App\Bootstrap\Env::get($setting, '');
                }

                if (\App\Support\CredentialInventory::deferralEnded($entry['deferred'], $conditions)) {
                    $unrotated[] = $entry['key'];
                    $deferralEnded[] = $entry['key'] . ' ('
                        . implode(', ', array_map(
                            static fn (string $k, string $v): string => $k . '=' . $v,
                            array_keys($conditions),
                            array_values($conditions),
                        )) . ')';
                } else {
                    $deferred[] = $entry['key'] . ' (' . $entry['deferred']['decision'] . ', review by '
                        . $entry['deferred']['review_by'] . ')';
                }
            } else {
                $unrotated[] = $entry['key'];
            }

            if ($entry['custodian'] !== null) {
                $credentials['named']++;
            } else {
                $uncustodied[] = $entry['key'];
            }

            // A future date or a lapsed interval, computed here rather than in the gate so that the
            // gate stays a pure function of the facts it is handed.
            if ($since !== null) {
                $rotated = \DateTimeImmutable::createFromFormat('!Y-m-d', $since);

                if ($rotated === false || $rotated > $now) {
                    $overdue[] = $entry['key'];
                } elseif (
                    $entry['interval_days'] !== null
                    && $rotated->modify('+' . $entry['interval_days'] . ' days') < $now
                ) {
                    $overdue[] = $entry['key'];
                }
            }
        }
    }

    // Read whether or not the target is staging: the record's own state is a fact about the checkout,
    // and a production assessment that hid it would be the report that cannot explain why staging and
    // production disagree.
    $acceptance = \App\Support\StagingCredentialAcceptance::fromFile(
        $config->root('database/operations/staging-credential-acceptance.php'),
        $now->format('Y-m-d'),
    );

    // The number of policy pages is a property of the source, not of what happens to be in this
    // database: a development schema that a test has swept should not make the gate look closer to
    // met than the release candidate is. Published pages still come from the database, because
    // publication is a database fact.
    $policySource = $config->root('database/content/policy-pages.php');

    if (is_file($policySource)) {
        /** @var mixed $policyPages */
        $policyPages = require $policySource;

        if (is_array($policyPages)) {
            $policy['total'] = max($policy['total'], count($policyPages));
        }
    }

    $recovery = $config->backupRecoveryKeyFile();

    // Read from the register, not from the environment: D-02's condition is a validation, and the flag
    // only says the periods run. A checkout with no record reports `unrecorded`, which the gate treats
    // as `partial` — the safe direction, and the one that does not require a file to exist to be honest.
    $validation = \App\Support\RetentionValidationRecord::fromFile(
        $app->root('database/operations/retention-validation.php'),
    );

    return new \App\Domain\ReleaseGateFacts(
        policyPagesTotal: $policy['total'],
        policyPagesPublished: $policy['published'],
        retentionActive: $config->retentionScheduleActive(),
        intussusceptionPublished: $intussusceptionPublished,
        escalationRoutesTotal: $routes['total'],
        escalationRoutesVerified: $routes['verified'],
        appointmentsDefined: count(\App\Domain\OperationalAppointment::cases()),
        // Observable since migration 0048: the five appointments are rows, and a row counts only when
        // both a holder and a deputy are named. That is the same rule the screen states, so the gate
        // and the page cannot disagree about what "covered" means.
        appointmentsNamed: $appointments['named'],
        backupKeyConfigured: $config->backupEncryptionKey() !== null,
        encryptedArchives: $archives,
        restoreDrillRecorded: $drills['recorded'],
        credentialsTotal: $credentials['total'],
        credentialsWithRotation: $credentials['rotated'],
        credentialsWithIssuance: $credentials['issued'],
        credentialsWithCustodian: $credentials['named'],
        recoveryKeyPresent: $recovery !== null && is_file($recovery),
        retentionValidation: $validation->state,
        retentionValidationDetail: $validation->summary(),
        credentialsUnrotated: $unrotated,
        credentialsUncustodied: $uncustodied,
        credentialsOverdue: $overdue,
        credentialsDeferred: $deferred,
        credentialsDeferralEnded: $deferralEnded,
        stagingAcceptance: $acceptance->state,
        stagingAcceptanceDetail: $acceptance->summary(),
        stagingAcceptanceCovered: $acceptance->covered,
        stagingAcceptanceCoversRecovery: $acceptance->recoveryCopyAccepted,
        schemaGaps: array_values(array_unique($schemaGaps)),
        databaseUnavailable: $databaseUnavailable,
    );
}

/**
 * @param list<string> $keys
 *
 * @return list<string> the keys that currently hold a non-empty value
 */
function configuredEnvKeys(array $keys): array
{
    $set = [];

    foreach ($keys as $key) {
        $value = \App\Bootstrap\Env::get($key);

        if ($value !== null && trim($value) !== '') {
            $set[] = $key;
        }
    }

    return $set;
}

/**
 * The D-10 archive rule, stated against the files that are actually on disk.
 *
 * @return list<string>
 */
function backupKeySection(
    \App\Bootstrap\Config $config,
    \App\Support\CredentialInventory $inventory,
    string $today,
): array {
    $archives = [];
    $directory = $config->backupDirectory();

    if (!is_dir($directory)) {
        return ['The backup directory does not exist yet (' . $directory . '), so no archive depends on a key.'];
    }

    foreach (scandir($directory) ?: [] as $entry) {
        if (preg_match('/\Abooking-\d{8}-\d{6}(?:-\d+)?\.sql\.gz(?:\.enc)?\z/', $entry) === 1) {
            $archives[] = $entry;
        }
    }

    $rotatedOn = null;

    foreach ($inventory->credentials() as $entry) {
        if ($entry['kind'] === 'backup-key') {
            $rotatedOn = $entry['rotated_on'];
        }
    }

    if ($archives === []) {
        return ['No archive is on disk, so there is nothing the current key has to stay for.'];
    }

    $lines = [count($archives) . ' archive(s) on disk under ' . $directory . '.'];

    if ($rotatedOn === null) {
        $lines[] = 'No backup-key rotation is on record. Any rotation must keep the previous key until';
        $lines[] = 'every archive above has expired or has been re-encrypted and verified (D-10).';

        return $lines;
    }

    $predating = \App\Support\CredentialInventory::archivesPredating($archives, $rotatedOn);

    if ($predating === []) {
        $lines[] = 'Every archive postdates the rotation recorded on ' . $rotatedOn
            . ', so nothing here depends on the previous key.';

        return $lines;
    }

    $lines[] = count($predating) . ' archive(s) predate the rotation recorded on ' . $rotatedOn
        . ' and were written under the previous key:';
    $lines[] = 'oldest: ' . $predating[0];
    $lines[] = 'The previous key must not be destroyed while any of them is within retention (D-10).';

    if ($today < $rotatedOn) {
        $lines[] = 'The recorded rotation is dated in the future; check the register.';
    }

    return $lines;
}

/**
 * The configuration facts `Application::boot()` refuses to start without.
 *
 * Runs before boot, so it is the command an operator can still use on a host that will not start —
 * which is the only moment the answer is worth having. Warnings are printed and do not fail the
 * command: `APP_SECRET` unset is weaker, not broken, and a check that fails on it would be silenced
 * with a fake value.
 */
function configurationCheck(string $root): int
{
    // Loaded here rather than by `Application::boot()`, which this command deliberately does not
    // call: the whole point is to report the environment before anything accepts it.
    \App\Bootstrap\Env::load($root . '/.env');

    $config = new Config($root);
    $findings = ConfigurationCheck::inspect($config);

    printf("%-22s %-12s %s\n", 'APP_ENV', 'resolved', $config->environment());

    foreach ($findings as $finding) {
        printf(
            "[%-7s] %-22s %s\n",
            strtoupper($finding['level']),
            $finding['name'],
            $finding['detail'],
        );
    }

    $errors = ConfigurationCheck::errors($findings);

    if ($errors !== []) {
        echo PHP_EOL . count($errors) . ' error(s): the application will not boot until these are fixed.' . PHP_EOL;

        return 1;
    }

    echo PHP_EOL . 'Configuration is acceptable for ' . $config->environment() . '.' . PHP_EOL;

    return 0;
}

function doctor(Application $app): int
{
    $failures = 0;

    $report = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
        if (!$ok) {
            $failures++;
        }
        printf("[%s] %-18s %s\n", $ok ? ' OK ' : 'FAIL', $label, $detail);
    };

    // Compared against a value rather than a literal 80300: `composer.json` already
    // requires PHP ^8.3, so a literal test is dead code that PHPStan rightly flags —
    // and a diagnostic that cannot fail is not a diagnostic.
    $requiredPhp = '8.3.0';
    $report('php', version_compare(PHP_VERSION, $requiredPhp, '>='), PHP_VERSION);

    foreach (['pdo', 'pdo_mysql', 'mbstring', 'json', 'openssl'] as $extension) {
        $report('ext-' . $extension, extension_loaded($extension), extension_loaded($extension) ? 'loaded' : 'missing');
    }

    $envFile = $app->root('.env');
    $report('.env', is_file($envFile), is_file($envFile) ? $envFile : 'copy .env.example to .env');

    $config = $app->config()->database();
    $report(
        'db-config',
        $config['database'] !== '' && $config['username'] !== '',
        $config['database'] . ' @ ' . $config['host'],
    );

    try {
        $pdo = $app->pdo();
        // `query()` returns false when the statement fails, which is not null — the
        // nullsafe operator did not cover it, and the next line would have fataled
        // instead of reporting the database as unreachable.
        $statement = $pdo->query('SELECT VERSION()');
        $version = $statement === false ? null : $statement->fetchColumn();
        $report('db-connect', true, is_string($version) ? $version : 'connected');

        $migrator = new Migrator($pdo, $app->root('database/migrations'));
        $pending = 0;
        foreach ($migrator->status() as $migration) {
            if (!$migration['applied']) {
                $pending++;
            } elseif (!$migration['checksum_ok']) {
                $report('migration-' . $migration['version'], false, 'checksum drift');
            }
        }
        $report('migrations', $pending === 0, $pending === 0 ? 'up to date' : $pending . ' pending');
    } catch (Throwable $exception) {
        $report('db-connect', false, $exception->getMessage());
    }

    echo PHP_EOL . ($failures === 0 ? "Environment looks ready.\n" : $failures . " check(s) failed.\n");

    return $failures === 0 ? 0 : 1;
}

function runMigrations(Application $app, bool $dryRun): int
{
    try {
        $migrator = new Migrator($app->pdo(), $app->root('database/migrations'));
        $applied = $migrator->migrate($dryRun);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Migration failed: ' . $exception->getMessage() . PHP_EOL);
        fwrite(STDERR, "MySQL DDL may have partially applied. Inspect the schema before retrying.\n");

        return 1;
    }

    if ($applied === []) {
        echo "Nothing to apply.\n";

        return 0;
    }

    foreach ($applied as $name) {
        echo ($dryRun ? 'would apply ' : 'applied ') . $name . PHP_EOL;
    }

    return 0;
}

function migrationStatus(Application $app): int
{
    try {
        $migrator = new Migrator($app->pdo(), $app->root('database/migrations'));
        $rows = $migrator->status();
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Cannot read migration status: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    if ($rows === []) {
        echo "No migration files found.\n";

        return 0;
    }

    printf("%-8s %-40s %-9s %s\n", 'VERSION', 'FILE', 'APPLIED', 'CHECKSUM');
    foreach ($rows as $row) {
        printf(
            "%-8s %-40s %-9s %s\n",
            $row['version'],
            $row['name'],
            $row['applied'] ? 'yes' : 'no',
            $row['checksum_ok'] ? 'ok' : 'DRIFT',
        );
    }

    return 0;
}

/**
 * @param array<int, string> $options Arguments after the command name.
 */
function dispatchOutbox(Application $app, array $options): int
{
    $limit = 20;
    foreach ($options as $option) {
        if (str_starts_with($option, '--limit=')) {
            $limit = max(1, min((int) substr($option, 8), 100));
        }
    }

    if ($app->config()->notificationDriver() === 'http' && $app->config()->notificationUrl() === '') {
        fwrite(STDERR, "NOTIFY_DRIVER=http but NOTIFY_HTTP_URL is empty. Set it in .env.\n");

        return 1;
    }

    $startedAt = gmdate('Y-m-d H:i:s');

    try {
        $result = $app->dispatcher()->dispatch($limit);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Dispatch failed: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    // Written after the work, not before it. A row here means the process reached
    // its own end, which is what `notify:dispatch-check` is asking; a row written
    // on entry would let a run that dies halfway report a healthy schedule.
    try {
        $app->dispatchRuns()->record(new \App\Domain\DispatchRun(
            startedAtUtc: $startedAt,
            finishedAtUtc: gmdate('Y-m-d H:i:s'),
            claimed: $result['sent'] + $result['retrying'] + $result['dead'],
            sent: $result['sent'],
            retrying: $result['retrying'],
            dead: $result['dead'],
            host: (string) gethostname(),
        ));
    } catch (Throwable $exception) {
        // The messages went out; failing the command now would make the schedule
        // look broken for a bookkeeping problem. Say so loudly instead.
        fwrite(STDERR, 'Dispatch succeeded but the run could not be recorded: '
            . $exception->getMessage() . PHP_EOL);
    }

    printf(
        "sent %d, retrying %d, dead %d\n",
        $result['sent'],
        $result['retrying'],
        $result['dead'],
    );

    return $result['dead'] > 0 ? 1 : 0;
}


/**
 * @param array<int, string> $options Arguments after the command name.
 */
function createBackup(Application $app, array $options): int
{
    // `--key` is handled before the application boots (see the dispatch block at the top of this
    // file), because it must work on an installation that has no database yet. Reaching here with
    // it set means the dispatch was changed; say so rather than print a key from the wrong place.
    if (in_array('--key', $options, true)) {
        fwrite(STDERR, "db:backup --key is answered before boot; this path should be unreachable.\n");

        return 1;
    }

    $prune = null;
    $requireEncryption = false;
    foreach ($options as $option) {
        if (str_starts_with($option, '--prune=')) {
            $prune = max(1, (int) substr($option, 8));
        }
        if ($option === '--require-encryption') {
            $requireEncryption = true;
        }
    }

    if ($requireEncryption && $app->config()->backupEncryptionKey() === null) {
        fwrite(STDERR, "Backup refused: --require-encryption was given but BACKUP_ENCRYPTION_KEY is not set.\n");
        fwrite(STDERR, "No file was written. Generate a key with: php bin/console db:backup --key\n");

        // D-09: a scheduled backup that fails must leave something an operator can act on. The exit
        // code is for the cron wrapper; this record is for the person who reads `diag` tomorrow.
        BackupAlert::record(
            $app->backups()->directory(),
            'key-missing',
            '--require-encryption was given but BACKUP_ENCRYPTION_KEY is empty or unset',
        );

        // 2 rather than 1: "refused for want of a key" is a different condition from "the dump
        // failed", and a cron wrapper that only sees an exit code should be able to tell them apart.
        return 2;
    }

    try {
        $file = $app->backups()->create();
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Backup failed: ' . $exception->getMessage() . PHP_EOL);

        BackupAlert::record(
            $app->backups()->directory(),
            'dump-failed',
            $exception->getMessage(),
        );

        return 1;
    }

    printf(
        "written %s (%s, %d tables, %d rows, %s)\n",
        $file->name,
        $file->humanSize(),
        $file->tables,
        $file->rows,
        $file->encrypted ? 'encrypted' : 'NOT ENCRYPTED',
    );

    if (!$file->encrypted) {
        fwrite(STDERR, "WARNING: this dump is unencrypted. It is a complete copy of the clinical database,\n");
        fwrite(STDERR, "readable by anyone who obtains the file. §9 of HR-OPS-REF-R1-001 requires encrypted\n");
        fwrite(STDERR, "backups; set BACKUP_ENCRYPTION_KEY (php bin/console db:backup --key) to comply.\n");
    }

    try {
        if ($prune !== null) {
            printf("pruned %d old backup(s), keeping %d\n", $app->backups()->prune($prune), $prune);
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Prune failed: ' . $exception->getMessage() . PHP_EOL);
    }

    return 0;
}

function listBackups(Application $app): int
{
    $files = $app->backups()->all(50);

    if ($files === []) {
        echo "No backups yet. Run: php bin/console db:backup\n";

        return 0;
    }

    printf("%-38s %-10s %-5s %s\n", 'FILE', 'SIZE', 'ENC', 'WRITTEN (UTC)');
    foreach ($files as $file) {
        printf(
            "%-38s %-10s %-5s %s\n",
            $file->name,
            $file->humanSize(),
            $file->encrypted ? 'yes' : 'no',
            gmdate('Y-m-d H:i', $file->modifiedAt),
        );
    }

    $plain = array_filter($files, static fn ($file): bool => !$file->encrypted);
    if ($plain !== []) {
        printf(
            "\n%d of %d listed backup(s) are unencrypted and remain so until `prune` removes them.\n",
            count($plain),
            count($files),
        );
    }

    return 0;
}

/**
 * @param array<int, string> $options Arguments after the command name.
 */
function restoreDrill(Application $app, array $options): int
{
    $path = '';
    $target = null;
    $keep = false;
    $record = false;
    $file = null;

    foreach ($options as $option) {
        if (str_starts_with($option, '--file=')) {
            $path = substr($option, 7);
        }
        if (str_starts_with($option, '--database=')) {
            $target = substr($option, 11);
        }
        if ($option === '--keep') {
            $keep = true;
        }
        if ($option === '--record') {
            $record = true;
        }
    }

    try {
        $file = $path === '' ? $app->backups()->latest() : $app->backups()->open($path);

        if ($file === null) {
            fwrite(STDERR, "No backup found. Run: php bin/console db:backup\n");

            return 1;
        }

        echo 'restoring ' . $file->name . ' (' . ($file->encrypted ? 'encrypted' : 'unencrypted') . ')' . PHP_EOL;
        $result = $app->backups()->verify($file, $target, $keep);
    } catch (Throwable $exception) {
        if ($record) {
            // A drill that could not run is evidence too: the archive did not restore, and the next
            // reader needs to know that rather than inferring it from an empty table.
            recordRestoreDrill($app, "(unknown)", false, [
                'target' => $target ?? '(none)',
                'tables' => 0,
                'rows' => 0,
                'mismatches' => [],
                'dropped' => false,
            ], 'failed');
        }

        fwrite(STDERR, 'Restore drill failed: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    printf(
        "%s: %d tables, %d rows\n",
        $result['target'],
        $result['tables'],
        $result['rows'],
    );

    if ($result['mismatches'] !== []) {
        // A failed drill is evidence too: "we tried and it did not match" is what a reader needs, and
        // an absence cannot express it.
        if ($record) {
            recordRestoreDrill($app, $file->name, $file->encrypted, $result, 'failed');
        }

        fwrite(STDERR, "Row counts do not match:\n");
        foreach ($result['mismatches'] as $mismatch) {
            fwrite(STDERR, '  ' . $mismatch . PHP_EOL);
        }

        return 1;
    }

    if ($record) {
        recordRestoreDrill($app, $file->name, $file->encrypted, $result, 'ok');
    }

    echo $result['dropped'] ? "scratch database dropped\n" : "scratch database left in place\n";
    echo "backup verified: the file restores to identical row counts\n";

    return 0;
}

/**
 * Write the drill's verdict where the release gate can read it (0049).
 *
 * Called after the comparison, never before: the row is the evidence, so writing it first would make the
 * table a claim about intent rather than a record of what happened.
 *
 * @param array{target: string, tables: int, rows: int, mismatches: list<string>, dropped: bool} $result
 */
function recordRestoreDrill(
    Application $app,
    string $archive,
    bool $encrypted,
    array $result,
    string $verdict,
): void {
    $app->restoreDrills()->record([
        'archive' => $archive,
        'encrypted' => $encrypted,
        'target' => $result['target'],
        'tables' => $result['tables'],
        'rows' => $result['rows'],
        'verdict' => $verdict,
        'actor' => 'cli:restore-drill',
    ], gmdate('Y-m-d H:i:s'));

    echo 'recorded in restore_drills: ' . $verdict . PHP_EOL;
}

/**
 * @param array<int, string> $options Arguments after the command name.
 */
function reviewLogs(Application $app, array $options): int
{
    $level = 'error';
    $limit = 30;

    foreach ($options as $option) {
        if (str_starts_with($option, '--level=')) {
            $level = strtolower(substr($option, 8));
        }
        if (str_starts_with($option, '--limit=')) {
            $limit = max(1, min((int) substr($option, 8), 200));
        }
    }

    $records = $app->logReader()->recent($level, $limit);

    if ($records === []) {
        echo 'No ' . $level . ' entries in the retained logs.' . PHP_EOL;

        return 0;
    }

    foreach ($records as $record) {
        printf(
            "%s  %-7s %s  %s\n",
            str_replace('T', ' ', substr($record->timestamp, 0, 19)),
            strtoupper($record->level),
            $record->message,
            $record->contextLine(),
        );
    }

    return 0;
}

/**
 * @param array<int, string> $options Arguments after the command name.
 */
function retentionService(Application $app, array $options): RetentionService
{
    // With the schedule active, the class period is the period — not `retentionDays()`. The two agree
    // today (both seven years), and that agreement is exactly why the difference used to be invisible;
    // reading the schedule here means a future change to D-02's table takes effect without another
    // code change, and an operator's `--days` override still wins because it is a deliberate act.
    $schedule = $app->retentionSchedule();
    $days = $schedule->isActive()
        ? $schedule->daysFor('appointment_and_administrative')
        : $app->config()->retentionDays();

    foreach ($options as $option) {
        if (str_starts_with($option, '--days=')) {
            $days = (int) substr($option, 7);
        }
    }

    return new RetentionService($app->retentionRepository(), new RetentionPolicy($days));
}

function retentionPlan(Application $app): int
{
    try {
        $plan = retentionService($app, [])->plan();
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);

        return 1;
    }

    $referrals = $app->referralRetention()->plan();
    $schedule = $app->retentionSchedule();

    printf("retention : %d days\n", $plan['days']);
    printf("cutoff    : %s (UTC)\n", $plan['cutoff']);
    printf("eligible  : %d booking(s) still holding personal data\n", $plan['eligible']);
    printf("referrals : %d referral(s) with documents on the same schedule\n", $referrals['eligible']);

    // The notification class only has a period when the schedule is active. Printing a zero while it
    // is inactive would read as "nothing to do" rather than "nothing is watching", which is the exact
    // misreading that let the outbox sit unpurged in the first place.
    $notifications = null;

    if ($schedule->isActive()) {
        $notifications = $app->notificationRetention(
            $schedule->daysFor('notification_and_outbox')
        )->plan();

        printf(
            "notify    : %d outbox row(s) past %d days\n",
            $notifications['eligible'],
            $notifications['days'],
        );
    }

    // The dispatch ledger followed the same path: a period on 26 November, no code applying it until
    // now. Printed only under an active schedule, because a zero here while the schedule is off would
    // read as "nothing to remove" instead of "nothing is watching".
    $dispatchRuns = null;

    if ($schedule->isActive()) {
        $dispatchRuns = $app->dispatchRunRetention(
            $schedule->daysFor('dispatch_runs')
        )->plan();

        printf(
            "dispatch  : %d run row(s) past %d days\n",
            $dispatchRuns['eligible'],
            $dispatchRuns['days'],
        );
    }

    // Documents on their own clock. The referral line above counts referrals whose documents go with
    // them; this counts the ones that expire while their referral is still inside its own period, which
    // is a population the referral sweep can never reach. Two lines because they are two acts.
    $uploads = null;

    if ($schedule->isActive()) {
        $uploads = $app->clinicalDocumentRetention(
            $schedule->daysFor('uploaded_clinical_documents')
        )->plan();

        printf(
            "uploads   : %d document(s) past %d days on their own period\n",
            $uploads['eligible'],
            $uploads['days'],
        );
    }

    // Procedure consents: the last class that was declared-only. A consent is redacted on its own
    // 1,825-day clock while the appointment it supports is still inside the seven-year period, so this
    // line counts a population none of the sweeps above can reach.
    $consents = null;

    if ($schedule->isActive()) {
        $consents = $app->procedureConsentRetention(
            $schedule->daysFor('clinical_and_procedure')
        )->plan();

        printf(
            "consents  : %d consent(s) past %d days to redact\n",
            $consents['eligible'],
            $consents['days'],
        );
    }

    $pending = $plan['eligible'] > 0
        || $referrals['eligible'] > 0
        || ($notifications !== null && $notifications['eligible'] > 0)
        || ($dispatchRuns !== null && $dispatchRuns['eligible'] > 0)
        || ($uploads !== null && $uploads['eligible'] > 0)
        || ($consents !== null && $consents['eligible'] > 0);

    if ($pending) {
        echo PHP_EOL . "Run: php bin/console retention:purge --yes" . PHP_EOL;
    }

    retentionScheduleReport($app);

    return 0;
}

/**
 * D-02's per-class schedule, printed beside the window that actually runs.
 *
 * The point of this report is the gap, not the table. A reader who runs `retention:plan` should see
 * both what was adopted and what is executing, because the alternative — a schedule in a decision
 * document and a different number in the code — is how the retention period came to contradict the
 * privacy notice for three weeks (§23.2).
 *
 * Nothing is counted for the classes here. Counting what would be deleted under a schedule that has
 * not been validated would invite somebody to read the number as a plan of record; the table states
 * the adopted periods and the state of the gate, and says which classes are unmanaged today.
 */
function retentionScheduleReport(Application $app): void
{
    $schedule = $app->retentionSchedule();

    echo PHP_EOL . 'D-02 schedule by record class' . PHP_EOL;

    foreach ($schedule->classes() as $recordClass => $days) {
        printf("  %-32s %5d days\n", $recordClass, $days);
    }

    printf(
        "  %-32s %5d days max, %d copies\n",
        'encrypted_backups',
        $schedule->backupMaxAgeDays(),
        $schedule->backupCopyCap(),
    );

    if ($schedule->isActive()) {
        // "Legal validation is recorded" was this line's claim before there was anything to record. The
        // flag says the schedule runs; whether it was validated is a different question, answered below
        // by the record — and the old sentence was the kind of confidence that outlives its evidence.
        echo PHP_EOL . 'The schedule is ACTIVE: these periods run.' . PHP_EOL;
    } else {
        echo PHP_EOL . 'The schedule is NOT ACTIVE. ' . wordwrap($schedule->inactiveReason(), 100) . PHP_EOL;
    }

    // The validation D-02 requires, as a record rather than a paragraph. Printed here because this is
    // where a person reads the table the validation is about: whoever fills the register in needs the
    // fingerprint that is on screen next to the periods they are confirming.
    $validation = \App\Support\RetentionValidationRecord::fromFile(
        $app->root('database/operations/retention-validation.php'),
    );

    echo PHP_EOL . 'D-02 validation — who confirmed this table' . PHP_EOL;
    echo '  ' . wordwrap($validation->summary(), 96, PHP_EOL . '  ') . PHP_EOL;
    echo '  schedule fingerprint ' . \App\Domain\RetentionSchedule::fingerprintShort()
        . '; the record must carry this value to count as current.' . PHP_EOL;

    // A period and a purge path are different things, and the table above cannot
    // show the difference: a class with a declared period and no code reads exactly
    // like a class being emptied on schedule.
    $rows = \App\Domain\RetentionCoverage::gaps($schedule->classes());

    echo PHP_EOL . 'Coverage — does anything apply the period?' . PHP_EOL;

    foreach ($rows as $row) {
        printf(
            "  %-32s %-16s %s\n",
            $row['class'],
            $row['status'],
            $row['days'] === null ? '' : $row['days'] . ' days',
        );

        if ($row['status'] !== \App\Domain\RetentionCoverage::ENFORCED) {
            echo '  ' . str_repeat(' ', 32) . wordwrap($row['note'], 84, PHP_EOL . str_repeat(' ', 51)) . PHP_EOL;
        }
    }

    $problems = \App\Domain\RetentionCoverage::problems($rows);

    if ($problems === []) {
        echo PHP_EOL . 'Every declared class has a purge path.' . PHP_EOL;

        return;
    }

    echo PHP_EOL . 'Not covered: ' . implode(', ', $problems) . PHP_EOL;
    echo 'These are known and recorded in docs/operations/retention-validation.md; they are not a'
        . ' code defect to fix silently, because the period is a legal decision.' . PHP_EOL;
}
/**
 * The referring-account queue, from the console.
 *
 * Exists so the queue is observable from cron's log rather than only in a browser:
 * an unanswered request is a clinician who cannot refer, and nobody sees a web page
 * they do not open.
 */
/**
 * @param array<int, string> $options Arguments after the command name.
 */


/**
 * `diag` prints everything; `diag --quiet` prints only what is wrong.
 *
 * The cron entry runs the quiet form so that cron's own mail — which fires on any output from a
 * successful run — means something. A daily mail that always arrives is a mail nobody reads, and
 * that is how a failing backup stays invisible for a month. The exit code is unchanged: 1 when a
 * check fails, either way.
 *
 * @param list<string> $options
 */
function printDiagnostics(Application $app, array $options = []): int
{
    $quiet = in_array('--quiet', $options, true);
    $failed = 0;

    try {
        $checks = $app->diagnostics()->checks();
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Diagnostics unavailable: ' . $exception->getMessage() . PHP_EOL);

        return 1;
    }

    foreach ($checks as $check) {
        $isFailure = $check['state'] === 'fail';

        if ($isFailure) {
            $failed++;
        }

        if ($quiet && !$isFailure) {
            continue;
        }

        printf("[%-4s] %-22s %s\n", strtoupper($check['state']), $check['label'], $check['value']);
    }

    if (!$quiet) {
        echo PHP_EOL . ($failed === 0 ? "No failing checks.\n" : $failed . " check(s) failing.\n");
    } elseif ($failed !== 0) {
        echo PHP_EOL . $failed . " check(s) failing.\n";
    }

    return $failed === 0 ? 0 : 1;
}
