<?php

namespace Tests\Feature\Rentals;

use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicReservation;
use App\Models\Facility;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicClinicsTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    public function test_guests_see_only_published_active_clinics(): void
    {
        $visible = $this->publishedClinic();
        $this->clinic();                                                          // unpublished
        $inactive = $this->publishedClinic(['operational_status' => 'inactive']);

        $this->getJson('/api/v1/clinics')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', $visible->slug);
        $this->getJson("/api/v1/clinics/{$visible->slug}")->assertOk()->assertJsonPath('data.availability.status', 'available');
        $this->getJson("/api/v1/clinics/{$inactive->slug}")->assertNotFound();
        $this->getJson('/api/v1/clinics/no-such-clinic')->assertNotFound();
    }

    public function test_unpublishing_or_deactivating_a_building_removes_it_immediately(): void
    {
        $c = $this->publishedClinic();
        $this->getJson("/api/v1/clinics/{$c->slug}")->assertOk();
        $c->building->update(['active' => false]);
        $this->getJson("/api/v1/clinics/{$c->slug}")->assertNotFound();
        $this->getJson('/api/v1/clinics')->assertJsonPath('meta.total', 0);
    }

    public function test_public_responses_never_carry_private_commercial_data(): void
    {
        $c = $this->publishedClinic(['show_price' => false]);
        $res = $this->getJson("/api/v1/clinics/{$c->slug}")->assertOk()->assertJsonPath('data.rent_minor', null)->assertJsonPath('data.show_price', false);
        foreach (['2500000', '5000000', 'deposit', 'internal_notes', 'SECRET', 'storage_key', 'clinic-images/', 'tenant'] as $needle) {
            $res->assertDontSee($needle, false);
        }
        $this->getJson('/api/v1/clinics')->assertDontSee('SECRET', false)->assertDontSee('2500000', false);

        $c->update(['show_price' => true]);
        $this->getJson("/api/v1/clinics/{$c->slug}")->assertJsonPath('data.rent_minor', 2500000)->assertDontSee('deposit', false);
    }

    public function test_availability_is_derived_from_commitments_and_filterable(): void
    {
        $free = $this->publishedClinic();
        $occupied = $this->publishedClinic();
        $reserved = $this->publishedClinic();
        $maintenance = $this->publishedClinic();
        $actor = User::factory()->admin()->withMfa()->create();
        $today = now('Asia/Kolkata')->toDateString();
        ClinicAllocation::create(['clinic_id' => $occupied->id, 'tenant_id' => $this->tenant()->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(2)->toDateString(),
            'rent_minor' => 1, 'deposit_minor' => 0, 'inclusions' => 'x', 'agreement_reference' => 'A', 'agreement_confirmed_at' => now(), 'verified_by' => $actor->id, 'actor_id' => $actor->id, 'status' => 'active']);
        ClinicReservation::create(['clinic_id' => $reserved->id, 'enquiry_id' => $this->enquiry()->id, 'starts_on' => $today, 'ends_on' => now()->addMonths(3)->toDateString(),
            'expires_at' => now()->addHours(10), 'status' => 'active', 'actor_id' => $actor->id]);
        ClinicBlock::create(['clinic_id' => $maintenance->id, 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addDays(3)->toDateString(), 'reason' => 'AC servicing', 'created_by' => $actor->id]);

        $status = fn ($c) => $this->getJson("/api/v1/clinics/{$c->slug}")->json('data.availability.status');
        $this->assertSame(['available', 'occupied', 'reserved', 'maintenance'], [$status($free), $status($occupied), $status($reserved), $status($maintenance)]);
        $this->getJson("/api/v1/clinics/{$occupied->slug}")->assertJsonPath('data.availability.available_from', now()->addMonths(2)->toDateString());

        $this->getJson('/api/v1/clinics?availability=available')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', $free->slug);
        $this->getJson('/api/v1/clinics')->assertJsonPath('data.0.slug', $free->slug);   // available first

        // An expired hold stops showing as reserved without any scheduler run.
        $this->travel(11)->hours();
        $this->assertSame('available', $status($reserved));
    }

    public function test_facility_filter_ignores_inactive_facilities(): void
    {
        $a = $this->publishedClinic();
        $b = $this->publishedClinic();
        $wifi = Facility::create(['name' => 'Wi-Fi', 'active' => true]);
        $fax = Facility::create(['name' => 'Fax', 'active' => false]);
        $a->facilities()->attach([$wifi->id, $fax->id]);
        $this->getJson('/api/v1/clinics?facility[]='.$wifi->id)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', $a->slug);
        $names = collect($this->getJson("/api/v1/clinics/{$a->slug}")->json('data.facilities'))->pluck('name')->all();
        $this->assertSame(['Wi-Fi'], $names);
        $this->assertCount(1, $this->getJson('/api/v1/facilities')->json('data'));
        $this->assertNotNull($b);
    }

    public function test_images_stream_only_for_public_clinics(): void
    {
        $c = $this->publishedClinic();
        $image = $c->images()->first();
        $this->get("/api/v1/clinics/{$c->slug}/images/{$image->id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $c->update(['published' => false]);
        $this->get("/api/v1/clinics/{$c->slug}/images/{$image->id}")->assertNotFound();
    }
}
