<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Sends ONE plain test email right now (no queue) so you can see the real SMTP result.
 *
 *   php artisan uhc:mail-test you@gmail.com
 *
 * Prints the mail settings in use (never the password) and the exact error when delivery fails.
 */
class MailTestCommand extends Command
{
    protected $signature = 'uhc:mail-test {to : Address that receives the test message}';

    protected $description = 'Send one test email through the configured mailer and report the result';

    public function handle(): int
    {
        $to = (string) $this->argument('to');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $this->error('That is not a valid email address.');

            return self::INVALID;
        }
        $mailer = config('mail.default');
        $c = config("mail.mailers.{$mailer}");
        $this->line(sprintf('Mailer: %s  Host: %s  Port: %s  Scheme: %s  User: %s  From: %s <%s>', $mailer, $c['host'] ?? '-', $c['port'] ?? '-', $c['scheme'] ?? 'auto',
            filled($c['username'] ?? null) ? $c['username'] : '-', config('mail.from.name'), config('mail.from.address')));
        if (in_array($mailer, ['log', 'array'], true)) {
            $this->warn("MAIL_MAILER={$mailer}: nothing is really sent. Set MAIL_MAILER=smtp in .env.");
        }

        try {
            Mail::raw("This is a test email from Unified Health Clinics.\n\nIf you can read it, outgoing email works.", fn ($m) => $m->to($to)->subject('UHC test email'));
        } catch (\Throwable $e) {
            $this->error('Sending failed: '.$e->getMessage());
            $this->line($this->hint($e->getMessage()));

            return self::FAILURE;
        }
        $this->info("Accepted by the mail server for {$to}. Check the inbox (and spam).");

        return self::SUCCESS;
    }

    private function hint(string $message): string
    {
        return match (true) {
            str_contains($message, '534') || str_contains($message, '535') || str_contains($message, 'Username and Password not accepted') => 'Gmail rejected the login. Use a 16-character App Password (not the normal password) and the full Gmail address as MAIL_USERNAME. App Passwords need 2-Step Verification on the account.',
            str_contains($message, 'Connection could not be established') || str_contains($message, 'timed out') => 'The server cannot reach smtp.gmail.com on this port. Try MAIL_PORT=587 with MAIL_SCHEME=smtp, or ask the host to open outgoing port 587/465.',
            default => 'Check MAIL_HOST, MAIL_PORT, MAIL_USERNAME and MAIL_PASSWORD in .env, then run php artisan config:clear.',
        };
    }
}
