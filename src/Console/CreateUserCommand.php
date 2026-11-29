<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Role;
use App\Domain\UserRepository;
use App\Security\Auth;
use App\Security\PasswordHasher;
use App\Support\GeneratedPassword;
use PDOException;

/**
 * `user:create <email> <name> <admin|staff> [--password=…]`
 *
 * The one console command that mints a credential. Two rules follow from that: a supplied password is
 * never echoed back (it is already in the operator's hands, and a terminal that repeats it puts it in
 * the scrollback), and a generated one is printed exactly once, because there is nowhere else to
 * retrieve it — the hash is not reversible and the reset flow needs a working address.
 *
 * The length lives in `GeneratedPassword`, shared with `CreateUserAccount`, so the console no longer
 * carries a second copy of the alphabet and a second opinion about how long a password should be.
 */
final class CreateUserCommand implements Command
{
    private const GENERATED_LENGTH = 20;

    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
    ) {
    }

    public function execute(array $options): int
    {
        $positional = array_values(array_filter(
            $options,
            static fn (string $option): bool => !str_starts_with($option, '--'),
        ));

        if (count($positional) < 3) {
            // The role list is generated from the enum rather than written out: the previous text said
            // "admin|staff" while the parser accepted all nine cases, so the usage understated what the
            // command does. A generated list cannot drift from the thing it describes.
            $roles = implode(', ', array_map(
                static fn (Role $role): string => $role->value,
                Role::cases(),
            ));

            fwrite(STDERR, "Usage: user:create <email> <name> <role> [--password=…]\n");
            fwrite(STDERR, "Roles: {$roles}\n");

            return 1;
        }

        $email = Auth::normalizeEmail($positional[0]);
        $name = trim($positional[1]);
        $role = Role::tryFrom($positional[2]);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            fwrite(STDERR, "That email address is not valid.\n");

            return 1;
        }

        if ($name === '') {
            fwrite(STDERR, "A name is required.\n");

            return 1;
        }

        if ($role === null) {
            fwrite(STDERR, "Role must be admin or staff.\n");

            return 1;
        }

        $password = null;

        foreach ($options as $option) {
            if (str_starts_with($option, '--password=')) {
                $password = substr($option, 11);
            }
        }

        $generated = $password === null;
        $password ??= GeneratedPassword::make(self::GENERATED_LENGTH);

        $errors = $this->hasher->policyErrors($password);

        if ($errors !== []) {
            fwrite(STDERR, implode(' ', $errors) . PHP_EOL);

            return 1;
        }

        try {
            $id = $this->users->create($email, $name, $role, $this->hasher->hash($password));
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1062) {
                fwrite(STDERR, "A user with that email already exists.\n");

                return 1;
            }

            fwrite(STDERR, 'Could not create the user: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        printf("created  #%d  %s  (%s)\n", $id, $email, $role->value);

        if ($generated) {
            echo "password: {$password}\n";
            echo "This is shown once; store it in the password manager now.\n";
        }

        return 0;
    }
}
