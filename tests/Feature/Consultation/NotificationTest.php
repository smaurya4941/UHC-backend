<?php

namespace Tests\Feature\Consultation;

use App\Models\AppNotification;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use ConsultsOnline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    private function sentMails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->all();
    }

    public function test_intents_become_in_app_notifications_and_an_email_pointing_to_the_signed_in_page(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor);
        $this->assertSame(0, AppNotification::count());

        Artisan::call('uhc:dispatch-notifications');
        $this->assertSame(0, DB::table('notification_intents')->whereNull('processed_at')->count());

        $this->sign($patient);
        $list = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.event', 'appointment.confirmed')
            ->assertJsonPath('data.0.link', '/dashboard/appointments/'.$ref)->assertJsonPath('data.0.read', false);
        $this->assertStringNotContainsString('reason', strtolower($list->getContent()));

        $toPatient = array_values(array_filter($this->sentMails(), fn ($m) => $m->getEnvelope()->getRecipients()[0]->getAddress() === $patient->email));
        $this->assertCount(1, $toPatient);
        $text = $toPatient[0]->getOriginalMessage()->getBody()->bodyToString();
        $this->assertStringContainsString($ref, $text);
        $this->assertStringContainsString('/dashboard/appointments/'.$ref, $text);
        $this->assertSame(['in_app' => 'sent', 'email' => 'sent'], NotificationDelivery::whereHas('notification', fn ($q) => $q->where('user_id', $patient->id))->orderBy('id')->pluck('status', 'channel')->all());

        // The doctor was told about the new request (not about their own confirmation).
        $this->sign($this->doctor->user);
        $this->getJson('/api/v1/notifications')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.event', 'appointment.created')
            ->assertJsonPath('data.0.link', '/doctor/appointments/'.$ref);
    }

    public function test_one_notification_per_user_and_event_even_if_the_dispatcher_runs_twice(): void
    {
        $this->confirmed($this->patient(), $this->doctor);
        Artisan::call('uhc:dispatch-notifications');
        $count = AppNotification::count();
        $this->assertGreaterThan(0, $count);
        DB::table('notification_intents')->update(['processed_at' => null]); // simulate a crash before marking
        Artisan::call('uhc:dispatch-notifications');
        $this->assertSame($count, AppNotification::count());
        $this->assertSame($count, NotificationDelivery::where('channel', 'email')->count());
        $this->assertCount($count, $this->sentMails());
    }

    public function test_read_and_read_all_only_touch_the_callers_notifications(): void
    {
        $patient = $this->patient();
        $this->confirmed($patient, $this->doctor);
        Artisan::call('uhc:dispatch-notifications');
        $mine = AppNotification::where('user_id', $patient->id)->firstOrFail();
        $theirs = AppNotification::where('user_id', $this->doctor->user_id)->firstOrFail();

        $this->sign($patient);
        $this->postJson('/api/v1/notifications/'.$theirs->id.'/read')->assertErrorCode('NOT_FOUND', 404);
        $this->postJson('/api/v1/notifications/not-a-uuid/read')->assertNotFound();
        $this->postJson('/api/v1/notifications/'.$mine->id.'/read')->assertOk()->assertJsonPath('data.read', true);
        $this->getJson('/api/v1/notifications?unread=1')->assertJsonPath('meta.total', 0);
        $this->postJson('/api/v1/notifications/read-all')->assertOk();
        $this->assertNull($theirs->fresh()->read_at);
        $this->sign($this->doctor->user);
        $this->postJson('/api/v1/notifications/read-all')->assertOk()->assertJsonPath('data.marked', 1);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
    }

    public function test_a_delivery_failure_never_undoes_the_business_action(): void
    {
        $patient = $this->patient();
        $ref = $this->booked($patient, $this->doctor);
        $this->sign($this->doctor->user);
        $this->act($ref, 'confirm')->assertOk();

        Mail::shouldReceive('raw')->andThrow(new RuntimeException('SMTP connection refused'));
        Artisan::call('uhc:dispatch-notifications');

        $this->assertSame('confirmed', \App\Models\Appointment::where('reference', $ref)->firstOrFail()->status->value);
        $this->assertSame(0, DB::table('notification_intents')->whereNull('processed_at')->count());
        $this->assertGreaterThan(0, AppNotification::count()); // the in-app notification exists
        $failed = NotificationDelivery::where('channel', 'email')->get();
        $this->assertTrue($failed->every(fn ($d) => $d->status === 'failed' && $d->attempts === 1 && str_contains($d->last_error, 'SMTP')));
    }

    public function test_unverified_or_inactive_recipients_get_no_email(): void
    {
        $unverified = $this->patient();
        $this->confirmed($unverified, $this->doctor);
        $unverified->forceFill(['email_verified_at' => null])->save();
        Artisan::call('uhc:dispatch-notifications');
        $this->assertSame('skipped', NotificationDelivery::whereHas('notification', fn ($q) => $q->where('user_id', $unverified->id))->where('channel', 'email')->value('status'));
        $this->assertSame(1, AppNotification::where('user_id', $unverified->id)->count());
    }
}
