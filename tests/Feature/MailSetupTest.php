<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\StaffInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Rentals\BuildsRentals;
use Tests\TestCase;

/** Outgoing email: the invitation message and the uhc:mail-test command. */
class MailSetupTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    public function test_a_doctor_invitation_is_personal_and_states_the_expiry(): void
    {
        $doctor = $this->seedDoctors()->user;
        $mail = (new StaffInvitation('tok123', 72))->toMail($doctor);

        $this->assertStringContainsString('doctor account', $mail->subject);
        $this->assertSame('Hello '.$doctor->name.',', $mail->greeting);
        $this->assertStringContainsString('/set-password#tok123', $mail->actionUrl);
        $this->assertStringContainsString('72 hours', implode(' ', $mail->outroLines));
    }

    public function test_a_staff_invitation_uses_staff_wording(): void
    {
        $mail = (new StaffInvitation('tok', 48))->toMail(User::factory()->receptionist()->create());
        $this->assertStringContainsString('staff account', $mail->subject);
    }

    public function test_onboarding_a_doctor_queues_the_invitation_email(): void
    {
        Notification::fake();
        $this->admin();
        $this->postJson('/api/v1/admin/doctors', ['name' => 'Dr Mail Test', 'email' => 'dr-mail@example.com'])->assertCreated();
        Notification::assertSentTo(User::where('email', 'dr-mail@example.com')->firstOrFail(), StaffInvitation::class);
    }

    public function test_mail_test_command_validates_the_address_and_reports_a_log_mailer(): void
    {
        $this->artisan('uhc:mail-test', ['to' => 'not-an-email'])->assertExitCode(2);

        config(['mail.default' => 'log']);
        $this->artisan('uhc:mail-test', ['to' => 'someone@example.com'])->expectsOutputToContain('nothing is really sent')->assertSuccessful();
    }

    public function test_mail_test_command_explains_a_gmail_login_failure(): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.username' => 'x@gmail.com']);
        $this->artisan('uhc:mail-test', ['to' => 'someone@example.com'])->expectsOutputToContain('Sending failed')->assertFailed();
    }
}
