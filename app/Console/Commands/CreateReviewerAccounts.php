<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Creates the two accounts the reviewers log in with: a normal user and an
 * admin (an email listed in ADMIN_EMAILS).
 *
 * Passwords are random and printed once. They are only stored hashed, so the
 * output is the one place they appear: copy them into the submission form.
 * Running it again leaves existing accounts alone unless --reset-passwords
 * is given.
 */
#[Signature('app:reviewer-accounts
    {--reviewer=reviewer@example.com : Email of the normal reviewer account}
    {--admin= : Email of the admin account (default: the first ADMIN_EMAILS entry)}
    {--reset-passwords : Give existing accounts new passwords}')]
#[Description('Create the reviewer and admin accounts and print their passwords once')]
class CreateReviewerAccounts extends Command
{
    public const PASSWORD_LENGTH = 20;

    public function handle(): int
    {
        /** @var list<string> $admins */
        $admins = config('pixelforge.admin_emails');

        $reviewer = strtolower(trim((string) $this->option('reviewer')));
        $admin = strtolower(trim((string) ($this->option('admin') ?: ($admins[0] ?? ''))));

        if ($admin === '') {
            $this->error('Set ADMIN_EMAILS (or pass --admin) first: the admin account must be one of those emails.');

            return self::FAILURE;
        }

        foreach ([$reviewer, $admin] as $email) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->error("Not a valid email: {$email}");

                return self::FAILURE;
            }
        }

        if ($reviewer === $admin) {
            $this->error('The reviewer and admin accounts need different emails.');

            return self::FAILURE;
        }

        if (! in_array($admin, $admins, true)) {
            $this->warn("{$admin} is not in ADMIN_EMAILS, so it won't see the admin report until you add it.");
        }

        $rows = [
            $this->account('Reviewer', $reviewer),
            $this->account('Admin', $admin),
        ];

        $this->table(['Account', 'Email', 'Password'], $rows);

        if (collect($rows)->contains(fn (array $row) => ! str_starts_with($row[2], '('))) {
            $this->warn('These passwords are shown once and stored only as hashes. Copy them now.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{string, string, string}
     */
    private function account(string $label, string $email): array
    {
        $user = User::query()->where('email', $email)->first();

        if ($user !== null && ! $this->option('reset-passwords')) {
            return [$label, $email, '(exists, unchanged: use --reset-passwords)'];
        }

        // Letters and numbers only (about 119 bits), so it survives being
        // pasted into a form or an email without escaping.
        $password = Str::password(self::PASSWORD_LENGTH, symbols: false);

        $user ??= new User(['name' => $label, 'email' => $email]);
        $user->password = $password;
        $user->email_verified_at ??= now();
        $user->save();

        return [$label, $email, $password];
    }
}
