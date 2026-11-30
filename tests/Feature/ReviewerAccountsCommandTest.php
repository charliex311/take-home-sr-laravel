<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ReviewerAccountsCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{int, string}
     */
    private function runCommand(array $options = []): array
    {
        $code = Artisan::call('app:reviewer-accounts', $options);

        return [$code, Artisan::output()];
    }

    private function passwordFor(string $email, string $output): ?string
    {
        return preg_match('/'.preg_quote($email, '/').'\s*\|\s*([A-Za-z0-9]{20})\s*\|/', $output, $m) ? $m[1] : null;
    }

    public function test_creates_both_accounts_and_prints_each_password_once()
    {
        [$code, $output] = $this->runCommand();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('shown once', $output);

        foreach (['reviewer@example.com', 'admin@example.com'] as $email) {
            $password = $this->passwordFor($email, $output);
            $this->assertNotNull($password, "no password printed for {$email}");
            $this->assertSame(1, substr_count($output, $password));

            $user = User::where('email', $email)->sole();
            $this->assertTrue(Hash::check($password, $user->password));
            $this->assertNotSame($password, $user->password);
            $this->assertNotNull($user->email_verified_at);
        }

        $this->assertNotSame(
            $this->passwordFor('reviewer@example.com', $output),
            $this->passwordFor('admin@example.com', $output),
        );
    }

    public function test_the_accounts_can_log_in()
    {
        [, $output] = $this->runCommand();

        $this->post(route('login.store'), [
            'email' => 'reviewer@example.com',
            'password' => $this->passwordFor('reviewer@example.com', $output),
        ])->assertRedirect(route('generations.create'));

        $this->assertAuthenticated();
    }

    public function test_running_again_leaves_passwords_alone()
    {
        $this->runCommand();
        $hash = User::where('email', 'reviewer@example.com')->value('password');

        [$code, $second] = $this->runCommand();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('unchanged', $second);
        $this->assertNull($this->passwordFor('reviewer@example.com', $second));
        $this->assertSame($hash, User::where('email', 'reviewer@example.com')->value('password'));
        $this->assertSame(2, User::count());
    }

    public function test_reset_passwords_rotates_them()
    {
        [, $first] = $this->runCommand();
        [, $second] = $this->runCommand(['--reset-passwords' => true]);

        $old = $this->passwordFor('reviewer@example.com', $first);
        $new = $this->passwordFor('reviewer@example.com', $second);

        $this->assertNotNull($new);
        $this->assertNotSame($old, $new);
        $this->assertTrue(Hash::check($new, User::where('email', 'reviewer@example.com')->value('password')));
        $this->assertSame(2, User::count());
    }

    public function test_custom_emails_and_a_warning_when_the_admin_is_not_listed()
    {
        [$code, $output] = $this->runCommand(['--reviewer' => 'Grader@Example.org', '--admin' => 'boss@example.org']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('boss@example.org is not in ADMIN_EMAILS', $output);
        $this->assertTrue(User::where('email', 'grader@example.org')->exists());
        $this->assertTrue(User::where('email', 'boss@example.org')->exists());
    }

    public function test_refuses_without_an_admin_email()
    {
        config(['pixelforge.admin_emails' => []]);

        [$code, $output] = $this->runCommand();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Set ADMIN_EMAILS', $output);
        $this->assertSame(0, User::count());
    }

    public function test_refuses_bad_or_identical_emails()
    {
        $this->assertSame(1, $this->runCommand(['--reviewer' => 'not-an-email'])[0]);
        $this->assertSame(1, $this->runCommand(['--reviewer' => 'admin@example.com'])[0]);
        $this->assertSame(0, User::count());
    }

    public function test_requests_through_the_load_balancer_keep_the_visitor_ip_and_https()
    {
        Route::get('/_proxy-probe', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]);

        $this->get('/_proxy-probe', [
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Proto' => 'https',
        ])->assertExactJson(['ip' => '203.0.113.7', 'secure' => true]);
    }
}
