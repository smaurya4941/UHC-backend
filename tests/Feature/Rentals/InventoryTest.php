<?php

namespace Tests\Feature\Rentals;

use App\Models\Building;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    public function test_only_admins_reach_inventory_and_rentals(): void
    {
        $this->getJson('/api/v1/admin/clinics')->assertUnauthorized();
        foreach ([$this->patient(), $this->receptionist(), User::factory()->doctor()->withMfa()->create()] as $user) {
            $this->sign($user);
            $this->getJson('/api/v1/admin/clinics')->assertForbidden();
            $this->getJson('/api/v1/admin/enquiries')->assertForbidden();
            $this->getJson('/api/v1/admin/allocations')->assertForbidden();
        }
        $this->admin();
        $this->getJson('/api/v1/admin/clinics')->assertOk();
    }

    public function test_hierarchy_room_numbers_and_new_clinics_are_unpublished(): void
    {
        $this->admin();
        $building = $this->postJson('/api/v1/admin/buildings', ['name' => 'Tower A', 'address' => '1 Demo Road, Noida'])->assertCreated()->json('data');
        $floor = $this->postJson('/api/v1/admin/floors', ['building_id' => $building['id'], 'number' => 2, 'label' => 'Second Floor'])->assertCreated()->json('data');
        $this->postJson('/api/v1/admin/floors', ['building_id' => $building['id'], 'number' => 2, 'label' => 'Dup'])->assertFieldErrors('number');

        $body = ['floor_id' => $floor['id'], 'room_number' => '204', 'title' => 'Demo Clinic 204', 'area_sqft' => '180.00', 'description' => 'Fictional room'];
        $created = $this->postJson('/api/v1/admin/clinics', $body)->assertCreated()
            ->assertJsonPath('data.published', false)->assertJsonPath('data.operational_status', 'active')->json('data');
        $this->assertSame('demo-clinic-204-204', $created['slug']);
        $this->postJson('/api/v1/admin/clinics', $body)->assertFieldErrors('room_number');   // same building

        // Same room number in another building is fine.
        $other = $this->postJson('/api/v1/admin/buildings', ['name' => 'Tower B', 'address' => '2 Demo Road, Noida'])->json('data');
        $otherFloor = $this->postJson('/api/v1/admin/floors', ['building_id' => $other['id'], 'number' => 2, 'label' => 'Second Floor'])->json('data');
        $this->postJson('/api/v1/admin/clinics', ['floor_id' => $otherFloor['id']] + $body)->assertCreated();

        $this->postJson('/api/v1/admin/clinics', ['floor_id' => $floor['id'], 'room_number' => '205', 'title' => 'Demo 205', 'area_sqft' => 0])->assertFieldErrors('area_sqft');
    }

    public function test_database_rejects_a_clinic_on_another_buildings_floor(): void
    {
        $a = $this->floor(Building::create(['name' => 'A', 'address' => 'x']));
        $b = Building::create(['name' => 'B', 'address' => 'y']);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('clinics')->insert(['building_id' => $b->id, 'floor_id' => $a->id, 'room_number' => '1', 'slug' => 's', 'title' => 'T', 'area_sqft' => 10, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_generic_update_cannot_change_status_publication_or_price(): void
    {
        $this->admin();
        $c = $this->clinic();
        $this->patchJson("/api/v1/admin/clinics/{$c->id}", ['version' => 1, 'title' => 'Renamed Demo Clinic', 'operational_status' => 'inactive', 'published' => true, 'rent_minor' => 1, 'show_price' => true])->assertOk();
        $c->refresh();
        $this->assertSame('Renamed Demo Clinic', $c->title);
        $this->assertSame('active', $c->operational_status->value);
        $this->assertFalse($c->published);
        $this->assertSame(2500000, $c->rent_minor);
        $this->assertFalse($c->show_price);
    }

    public function test_stale_edit_is_rejected(): void
    {
        $this->admin();
        $c = $this->clinic();
        $this->patchJson("/api/v1/admin/clinics/{$c->id}", ['version' => 1, 'title' => 'First edit'])->assertOk();
        $this->patchJson("/api/v1/admin/clinics/{$c->id}", ['version' => 1, 'title' => 'Second edit'])->assertErrorCode('STALE_RECORD', 409);
    }

    public function test_publication_needs_a_photo_and_images_are_validated_and_reencoded(): void
    {
        Storage::fake('local');
        $this->admin();
        $c = $this->clinic();
        $this->postJson("/api/v1/admin/clinics/{$c->id}/publish")->assertErrorCode('CLINIC_INCOMPLETE', 422);

        // A text file renamed to .jpg is rejected on content, not on name.
        $fake = UploadedFile::fake()->createWithContent('room.jpg', '<?php echo 1; ?>');
        $this->post("/api/v1/admin/clinics/{$c->id}/images", ['image' => $fake, 'alt_text' => 'Demo room'])->assertErrorCode('INVALID_FILE', 422);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $ok = UploadedFile::fake()->image('room.jpg', 800, 600);
        $image = $this->post("/api/v1/admin/clinics/{$c->id}/images", ['image' => $ok, 'alt_text' => 'Demo room'])->assertCreated()->json('data');
        $this->assertStringNotContainsString('room.jpg', json_encode($image));
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->postJson("/api/v1/admin/clinics/{$c->id}/publish")->assertOk()->assertJsonPath('data.published', true);
        // The last photo of a published clinic stays.
        $this->deleteJson("/api/v1/admin/clinic-images/{$image['id']}")->assertErrorCode('LAST_IMAGE', 409);
        $this->postJson("/api/v1/admin/clinics/{$c->id}/unpublish", ['reason' => 'Refresh photos'])->assertOk();
        $this->deleteJson("/api/v1/admin/clinic-images/{$image['id']}")->assertNoContent();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_clinic_with_a_tenancy_cannot_be_deactivated_or_moved(): void
    {
        $this->admin();
        $c = $this->clinic();
        ClinicAllocation::create(['clinic_id' => $c->id, 'tenant_id' => $this->tenant()->id, 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addMonths(5)->toDateString(),
            'rent_minor' => 1, 'deposit_minor' => 0, 'inclusions' => 'x', 'agreement_reference' => 'A-1', 'agreement_confirmed_at' => now(), 'verified_by' => User::factory()->create()->id,
            'actor_id' => User::factory()->create()->id, 'status' => 'active']);
        $this->postJson("/api/v1/admin/clinics/{$c->id}/status", ['target' => 'inactive', 'reason' => 'Closing'])->assertErrorCode('CLINIC_HAS_COMMITMENTS', 409);
        $this->patchJson("/api/v1/admin/clinics/{$c->id}", ['version' => 1, 'room_number' => '999'])->assertErrorCode('CLINIC_HAS_COMMITMENTS', 409);
        $b = Building::first();
        $this->patchJson("/api/v1/admin/buildings/{$b->id}", ['active' => false, 'reason' => 'Closing'])->assertErrorCode('CLINIC_HAS_COMMITMENTS', 409);
        // Emergency maintenance is allowed over a tenancy: flagged, nobody is cancelled.
        $this->postJson("/api/v1/admin/clinics/{$c->id}/status", ['target' => 'maintenance', 'reason' => 'Burst pipe', 'emergency' => true])
            ->assertOk()->assertJsonPath('data.operational_status', 'maintenance')->assertJsonCount(1, 'meta.conflicts');
        $this->assertSame('active', ClinicAllocation::first()->status->value);
    }

    public function test_pricing_changes_are_audited_and_need_a_rent_to_show(): void
    {
        $this->admin();
        $c = $this->clinic();
        $this->putJson("/api/v1/admin/clinics/{$c->id}/pricing", ['rent_minor' => null, 'show_price' => true, 'reason' => 'Go public'])->assertFieldErrors('rent_minor');
        $this->putJson("/api/v1/admin/clinics/{$c->id}/pricing", ['rent_minor' => 3000000, 'deposit_minor' => 6000000, 'show_price' => true, 'reason' => 'New rate'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'clinic.pricing_changed', 'reason' => 'New rate']);
    }

    public function test_facilities_are_master_data_and_inactive_ones_cannot_be_newly_assigned(): void
    {
        $this->admin();
        $c = $this->clinic();
        $wifi = $this->postJson('/api/v1/admin/facilities', ['name' => 'Wi-Fi'])->assertCreated()->json('data');
        $this->postJson('/api/v1/admin/facilities', ['name' => 'Wi-Fi'])->assertFieldErrors('name');
        $old = $this->postJson('/api/v1/admin/facilities', ['name' => 'Fax'])->json('data');
        $this->patchJson("/api/v1/admin/facilities/{$old['id']}", ['active' => false])->assertOk();
        $this->putJson("/api/v1/admin/clinics/{$c->id}/facilities", ['facility_ids' => [$wifi['id'], $old['id']]])->assertFieldErrors('facility_ids');
        $this->putJson("/api/v1/admin/clinics/{$c->id}/facilities", ['facility_ids' => [$wifi['id']]])->assertOk()->assertJsonPath('data.facility_ids.0', $wifi['id']);
        $this->assertSame(1, Clinic::find($c->id)->facilities()->count());
    }
}
