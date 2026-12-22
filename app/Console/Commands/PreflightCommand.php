<?php

namespace App\Console\Commands;

use App\Console\Concerns\WritesReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only go-live check. Run it on staging or production after every deploy:
 *
 *   php artisan uhc:preflight
 *
 * Prints PASS / WARN / FAIL per item and exits 1 when anything FAILs (WARN does not fail). It prints no secrets.
 * On a developer machine several items fail on purpose (debug on, http URLs, MFA off for screenshots).
 */
class PreflightCommand extends Command
{
    use WritesReport;

    protected $signature = 'uhc:preflight {--stderr : Print the report to the error stream (for panels that hide normal output)}';

    protected $description = 'Check this environment against the production checklist (read-only)';

    private int $failed = 0;

    public function handle(): int
    {
        // The command object can be reused within one process (tests, Artisan::call twice): start every run at zero.
        $this->failed = 0;
        $env = fn (string $k) => config($k);
        $https = fn (?string $u) => is_string($u) && str_starts_with(strtolower($u), 'https://');

        $this->check('APP_ENV is production', config('app.env') === 'production', 'Set APP_ENV=production.');
        $this->check('APP_DEBUG is off', config('app.debug') === false, 'APP_DEBUG=true shows stack traces and secrets to visitors.');
        $this->check('APP_KEY is set', filled(config('app.key')), 'Run php artisan key:generate (once; changing it later logs everyone out).');
        $this->check('APP_URL uses https', $https(config('app.url')), 'Set APP_URL to the public https URL.');
        $this->check('FRONTEND_URL uses https', $https($env('uhc.frontend_url')), 'Emails link to this address.');
        $this->check('Session cookie is Secure', config('session.secure') === true, 'Set SESSION_SECURE_COOKIE=true.');
        $this->check('Session data is encrypted', config('session.encrypt') === true, 'Set SESSION_ENCRYPT=true.');
        $this->check('Session cookie is HttpOnly', config('session.http_only') === true, 'Keep SESSION_HTTP_ONLY=true.');
        $this->check('Session SameSite is lax or strict', in_array(config('session.same_site'), ['lax', 'strict'], true), 'Set SESSION_SAME_SITE=lax.');
        $this->check('MFA is enforced', $env('uhc.mfa.enforce') === true, 'Set MFA_ENFORCED=true: staff and doctors would reach the app without two-step verification.');
        $this->check('Sanctum stateful domains list only the real site', ! preg_match('/localhost|127\.0\.0\.1|::1/', (string) implode(',', (array) config('sanctum.stateful'))), 'Set SANCTUM_STATEFUL_DOMAINS to the production frontend host only.');
        $this->check('Mail is really sent', ! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER=log means no email ever leaves the server.', warn: true);
        $from = (string) config('mail.from.address');
        $this->check('Mail "from" address is a real address', $from !== '' && ! str_ends_with($from, '.example.com') && ! str_ends_with($from, '@example.com'), 'Set MAIL_FROM_ADDRESS to the real sender (with Gmail it must be the Gmail account itself).', warn: true);
        $this->check('Gmail sender matches the SMTP login', ! str_contains((string) config('mail.mailers.smtp.host'), 'gmail') || strcasecmp($from, (string) config('mail.mailers.smtp.username')) === 0, 'Gmail rewrites any other From address to the login address; set MAIL_FROM_ADDRESS equal to MAIL_USERNAME.', warn: true);
        $this->check('Log level is not debug', config('logging.channels.daily.level') !== 'debug', 'Use LOG_LEVEL=warning or error in production.', warn: true);

        if (config('uhc.prepaid_booking')) {
            $key = (string) config('services.razorpay.key_id');
            $this->check('Razorpay keys are set', filled($key) && filled(config('services.razorpay.key_secret')), 'Prepaid booking is on: set RAZORPAY_KEY_ID and RAZORPAY_KEY_SECRET, or no patient can book.');
            $this->check('Razorpay webhook secret is set', filled(config('services.razorpay.webhook_secret')), 'Set RAZORPAY_WEBHOOK_SECRET; without the webhook a payment made just before the browser closes is not recorded.');
            $this->check('Razorpay uses live keys', str_starts_with($key, 'rzp_live_'), 'rzp_test_ keys take no real money. Use live keys on the production server.', warn: true);
        }

        $db = config('database.connections.'.config('database.default'));
        $this->check('Database user is not root', ($db['username'] ?? '') !== 'root', 'Create a dedicated database user with only the UHC schema.');
        $this->check('Database has a password', filled($db['password'] ?? null), 'An empty database password is never acceptable on a server.');
        $this->check('Queue and cache are persistent', ! in_array(config('queue.default'), ['sync', 'null'], true) && config('cache.default') !== 'array', 'QUEUE_CONNECTION=database and CACHE_STORE=database (see deployment-cron.md).');

        try {
            DB::connection()->getPdo();
            $pending = $this->pendingMigrations();
            $this->check('Database reachable, no pending migrations', $pending === 0, "{$pending} migration(s) not run: php artisan migrate --force.");
        } catch (\Throwable $e) {
            $this->check('Database reachable, no pending migrations', false, 'Cannot connect to the database.');
        }

        foreach ([storage_path(), base_path('bootstrap/cache')] as $dir) {
            $this->check('Writable: '.basename(dirname($dir)).'/'.basename($dir), is_writable($dir), 'The web user must be able to write here.');
        }
        $this->check('Private files are not web-served', ! is_dir(public_path('storage/clinic-images')) && ! is_dir(public_path('storage/prescriptions')), 'Clinic photos and prescriptions must live in storage/app/private only.');

        $this->say();
        $this->say($this->failed === 0 ? 'All required checks passed.' : "{$this->failed} required check(s) failed.", $this->failed === 0 ? 'info' : 'error');

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function check(string $label, bool $ok, string $fix, bool $warn = false): void
    {
        if ($ok) {
            $this->say("  <info>PASS</info>  {$label}");

            return;
        }
        if ($warn) {
            $this->say("  <comment>WARN</comment>  {$label}: {$fix}");

            return;
        }
        $this->failed++;
        $this->say("  <error>FAIL</error>  {$label}: {$fix}");
    }

    private function pendingMigrations(): int
    {
        $files = collect(glob(database_path('migrations/*.php')))->map(fn ($f) => basename($f, '.php'));
        $ran = DB::table('migrations')->pluck('migration');

        return $files->diff($ran)->count();
    }
}
