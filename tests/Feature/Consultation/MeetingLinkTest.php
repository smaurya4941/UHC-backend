<?php

namespace Tests\Feature\Consultation;

use App\Models\AuditLog;
use App\Models\MeetingLink;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MeetingLinkTest extends TestCase
{
    use ConsultsOnline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    public function test_only_https_links_from_allowed_hosts_are_accepted(): void
    {
        $patient = $this->patient();
        $ref = $this->confirmed($patient, $this->doctor);
        $this->sign($this->doctor->user);

        foreach ([
            'http://meet.google.com/abc', 'https://evil.example.com/abc', 'https://zoom.us.evil.com/j/1', 'https://notzoom.us/j/1',
            'https://user:pw@zoom.us/j/1', 'https://zoom.us:8443/j/1', 'javascript:alert(1)', 'https://zoom.us/j/1 2', 'meet.google.com/abc',
        ] as $bad) {
            $this->setLink($ref, $bad)->assertErrorCode('INVALID_MEETING_URL', 422);
        }
        $this->assertDatabaseCount('meeting_links', 0);
        $this->setLink($ref, 'https://acme.zoom.us/j/123456?pwd=abc')->assertOk()->assertJsonPath('data.provider', 'zoom');
        $this->setLink($ref)->assertOk()->assertJsonPath('data.provider', 'google_meet')->assertJsonPath('data.url', self::URL);
        $this->assertDatabaseCount('meeting_links', 1);

        // The allowlist is a setting: the client can change it without code.
        Settings::set('meeting.allowed_hosts', ['meet.jit.si']);
        $this->setLink($ref)->assertErrorCode('INVALID_MEETING_URL', 422);
        $this->setLink($ref, 'https://meet.jit.si/room-1')->assertOk()->assertJsonPath('data.provider', 'other');
    }

    public function test_stored_encrypted_and_only_the_assigned_doctor_may_write(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->sign($patient);
        $this->setLink($ref)->assertErrorCode('FORBIDDEN', 403);
        $this->sign($this->receptionist());
        $this->setLink($ref)->assertErrorCode('FORBIDDEN', 403);
        $this->sign($this->patient()); // someone unrelated
        $this->setLink($ref)->assertErrorCode('NOT_FOUND', 404);
        $this->getJson('/api/v1/appointments/'.$ref.'/meeting-link')->assertErrorCode('NOT_FOUND', 404);

        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk();
        $this->assertStringNotContainsString('meet.google.com', (string) DB::table('meeting_links')->value('url'));
        $this->assertSame(self::URL, MeetingLink::first()->url);
        $this->assertArrayNotHasKey('url', MeetingLink::first()->toArray());
    }

    public function test_patient_sees_the_link_only_inside_the_join_window_and_never_after_the_end_grace(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk();
        $url = '/api/v1/appointments/'.$ref.'/meeting-link';
        $this->sign($patient);

        $this->at('2026-12-14 09:44');
        $this->getJson($url)->assertOk()->assertJsonPath('data.state', 'not_open')->assertJsonPath('data.url', null);
        $this->at('2026-12-14 09:45');
        $this->getJson($url)->assertOk()->assertJsonPath('data.state', 'open')->assertJsonPath('data.url', self::URL)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->at('2026-12-14 11:20');
        $this->getJson($url)->assertJsonPath('data.state', 'open');
        $this->at('2026-12-14 11:21');
        $this->getJson($url)->assertJsonPath('data.state', 'closed')->assertJsonPath('data.url', null);

        // The doctor may extend by up to 60 minutes; not more.
        $this->sign($this->doctor->user);
        $this->postJson($url.'/extend', ['minutes' => 61])->assertErrorCode('INVALID_EXTENSION', 422);
        $this->at('2026-12-14 11:00');
        $this->postJson($url.'/extend', ['minutes' => 30])->assertOk();
        $this->postJson($url.'/extend', ['minutes' => 30])->assertOk(); // repeating does not stretch it further
        $this->sign($patient);
        $this->at('2026-12-14 11:50');
        $this->getJson($url)->assertJsonPath('data.state', 'open')->assertJsonPath('data.url', self::URL);
        $this->at('2026-12-14 11:51');
        $this->getJson($url)->assertJsonPath('data.state', 'closed')->assertJsonPath('data.url', null);
    }

    public function test_the_url_never_appears_anywhere_else(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk();
        $this->at('2026-12-14 10:00');

        $everything = [];
        foreach ([$this->doctor->user, $patient, $this->receptionist(), $this->admin()] as $user) {
            $this->sign($user);
            $everything[] = $this->getJson('/api/v1/appointments/'.$ref)->assertOk()->getContent();
            $everything[] = $this->getJson('/api/v1/appointments')->assertOk()->getContent();
            $everything[] = $this->getJson('/api/v1/appointments/'.$ref.'/history')->assertOk()->getContent();
            $everything[] = $this->getJson('/api/v1/notifications')->assertOk()->getContent();
        }
        Artisan::call('uhc:dispatch-notifications');
        foreach ([$patient, $this->doctor->user] as $user) {
            $this->sign($user);
            $everything[] = $this->getJson('/api/v1/notifications')->assertOk()->getContent();
        }
        $everything[] = json_encode(AuditLog::all()->toArray());
        $everything[] = json_encode(DB::table('notification_intents')->get()->toArray());
        $everything[] = json_encode(DB::table('notifications')->get()->toArray());
        foreach ($everything as $blob) {
            $this->assertStringNotContainsString('abc-defg-hij', $blob);
            $this->assertStringNotContainsString('meet.google.com/', $blob);
        }

        // Staff get a flag only, from the link endpoint too.
        $this->sign($this->receptionist());
        $this->getJson('/api/v1/appointments/'.$ref.'/meeting-link')->assertOk()->assertJsonPath('data.set', true)->assertJsonMissingPath('data.url');
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.meeting_link.set', true);
    }

    public function test_in_clinic_has_no_link_and_a_finished_appointment_closes_it(): void
    {
        $inClinic = $this->confirmed($this->patient(), $this->doctor, self::MON_1020, 'in_clinic');
        $this->sign($this->doctor->user);
        $this->setLink($inClinic)->assertErrorCode('NOT_ONLINE', 409);

        $ref = $this->confirmed($patient = $this->patient(), $this->doctor, self::MON_11);
        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk();
        $this->act($ref, 'cancel', ['reason' => 'Doctor unwell'])->assertOk();
        $this->setLink($ref)->assertErrorCode('INVALID_TRANSITION', 409);
        $this->getJson('/api/v1/appointments/'.$ref.'/meeting-link')->assertJsonPath('data.url', null);
        $this->at('2026-12-14 10:50');
        $this->sign($patient);
        $this->getJson('/api/v1/appointments/'.$ref.'/meeting-link')->assertJsonPath('data.state', 'closed')->assertJsonPath('data.url', null);
    }

    public function test_an_approved_reschedule_keeps_the_link_and_asks_the_doctor_to_confirm_it_again(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk()->assertJsonPath('data.reconfirm_needed', false);

        $this->sign($patient);
        $id = $this->postJson('/api/v1/appointments/'.$ref.'/reschedules', ['target_starts_at' => self::MON_11], ['Idempotency-Key' => 'resched-key-0001'])
            ->assertCreated()->json('data.id');
        $this->sign($this->doctor->user);
        $this->postJson('/api/v1/reschedules/'.$id.'/approve', [], ['Idempotency-Key' => 'resched-key-0002'])->assertOk();

        $this->getJson('/api/v1/appointments/'.$ref.'/meeting-link')->assertJsonPath('data.reconfirm_needed', true)->assertJsonPath('data.url', self::URL);
        $this->getJson('/api/v1/appointments/'.$ref)->assertJsonPath('data.meeting_link.reconfirm_needed', true);
        $this->setLink($ref)->assertOk()->assertJsonPath('data.reconfirm_needed', false);
    }

    public function test_missing_link_alert_goes_to_the_doctor_and_reception_once(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->receptionist();
        $this->at('2026-12-14 09:20'); // 40 minutes before: too early
        Artisan::call('uhc:alert-missing-meeting-links');
        $this->assertSame(0, DB::table('notification_intents')->where('event', 'meeting_link.missing')->count());

        $this->at('2026-12-14 09:31'); // inside the 30-minute alert window
        Artisan::call('uhc:alert-missing-meeting-links');
        $this->assertSame(2, DB::table('notification_intents')->where('event', 'meeting_link.missing')->count());
        $this->assertContains($this->doctor->user_id, DB::table('notification_intents')->pluck('recipient_id')->all());
        Artisan::call('uhc:alert-missing-meeting-links');
        $this->assertSame(2, DB::table('notification_intents')->where('event', 'meeting_link.missing')->count());

        // No placeholder link is ever generated, and once the doctor sets one nothing more is alerted.
        $this->assertDatabaseCount('meeting_links', 0);
        $this->sign($this->doctor->user);
        $this->setLink($ref)->assertOk();
        $this->at('2026-12-14 09:40');
        Artisan::call('uhc:alert-missing-meeting-links');
        $this->assertSame(2, DB::table('notification_intents')->where('event', 'meeting_link.missing')->count());
    }
}
