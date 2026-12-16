<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Rentals\BuildsRentals;
use Tests\TestCase;

/** Admin overview, settings and audit viewer. */
class AdminConsoleTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    public function test_overview_returns_counts_for_admin_only(): void
    {
        $this->admin();
        $this->getJson('/api/v1/admin/overview')->assertOk()
            ->assertJsonStructure(['data' => ['consult' => ['today_total', 'today_by_status', 'pending_confirmation', 'doctors_published'], 'rentals' => ['new_enquiries', 'active_holds'], 'people', 'content']]);
    }

    public function test_receptionist_and_patient_are_refused(): void
    {
        $this->sign(User::factory()->receptionist()->withMfa()->create());
        foreach (['overview', 'settings', 'audit-logs'] as $path) {
            $this->getJson("/api/v1/admin/$path")->assertForbidden();
        }
    }

    public function test_settings_list_and_update_with_audit(): void
    {
        $this->admin();
        $this->getJson('/api/v1/admin/settings')->assertOk()->assertJsonPath('data.items.0.key', fn ($k) => is_string($k));

        $this->patchJson('/api/v1/admin/settings', ['values' => ['booking.cancel_cutoff_hours' => 6, 'doctor.durations' => [30, 15, 15, 45]], 'reason' => 'Policy review'])
            ->assertOk()->assertJsonPath('meta.changed', ['booking.cancel_cutoff_hours', 'doctor.durations']);

        $this->assertSame(6, Settings::get('booking.cancel_cutoff_hours'));
        $this->assertSame([15, 30, 45], Settings::get('doctor.durations'));
        $log = AuditLog::where('action', 'setting.updated')->orderBy('id')->first();
        $this->assertSame(['key' => 'booking.cancel_cutoff_hours', 'value' => 2], $log->before_safe);
        $this->assertSame('Policy review', $log->reason);
    }

    public function test_an_unchanged_value_writes_nothing(): void
    {
        $this->admin();
        $this->patchJson('/api/v1/admin/settings', ['values' => ['booking.cancel_cutoff_hours' => 2]])->assertOk()->assertJsonPath('meta.changed', []);
        $this->assertSame(0, Setting::count());
        $this->assertSame(0, AuditLog::where('action', 'setting.updated')->count());
    }

    public function test_invalid_values_change_nothing(): void
    {
        $this->admin();
        $this->patchJson('/api/v1/admin/settings', ['values' => ['booking.cancel_cutoff_hours' => 5, 'booking.max_reschedules' => 99]])
            ->assertFieldErrors('values.booking.max_reschedules');
        $this->assertSame(2, Settings::get('booking.cancel_cutoff_hours'));

        $this->patchJson('/api/v1/admin/settings', ['values' => ['meeting.allowed_hosts' => ['https://evil.com/x']]])->assertFieldErrors('values.meeting.allowed_hosts.0');
        $this->patchJson('/api/v1/admin/settings', ['values' => ['legal.terms_version' => 'x']])->assertUnprocessable();
        $this->patchJson('/api/v1/admin/settings', ['values' => ['no.such_key' => 1]])->assertUnprocessable();
    }

    public function test_hosts_are_lowercased_and_deduplicated(): void
    {
        $this->admin();
        $this->patchJson('/api/v1/admin/settings', ['values' => ['meeting.allowed_hosts' => ['Meet.Google.com', 'meet.google.com', 'zoom.us']]])->assertOk();
        $this->assertSame(['meet.google.com', 'zoom.us'], Settings::get('meeting.allowed_hosts'));
    }

    public function test_audit_viewer_filters_and_pages(): void
    {
        $admin = $this->admin();
        $this->patchJson('/api/v1/admin/settings', ['values' => ['booking.max_reschedules' => 3]])->assertOk();
        $this->postJson('/api/v1/admin/testimonials', ['author_name' => 'Dr. Demo', 'author_role' => 'doctor', 'quote' => 'Booking is simple and clear.'])->assertCreated();

        $all = $this->getJson('/api/v1/admin/audit-logs')->assertOk();
        $this->assertGreaterThanOrEqual(2, $all->json('meta.total'));
        $this->getJson('/api/v1/admin/audit-logs?action=setting.')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.actor.email', $admin->email);
        $this->getJson('/api/v1/admin/audit-logs?action=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/audit-logs?from=2999-01-01')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/audit-logs/facets')->assertOk()->assertJsonFragment(['setting.updated']);
        $this->getJson('/api/v1/admin/audit-logs?to=2020-01-01&from=2021-01-01')->assertFieldErrors('to');
    }
}
