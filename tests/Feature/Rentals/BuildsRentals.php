<?php

namespace Tests\Feature\Rentals;

use App\Enums\EnquiryStatus;
use App\Models\Building;
use App\Models\Clinic;
use App\Models\ClinicImage;
use App\Models\Floor;
use App\Models\RentalEnquiry;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Appointments\BooksAppointments;

/** Fixtures for the Phase 9 rental tests (fictional data only). */
trait BuildsRentals
{
    use BooksAppointments;

    protected function admin(): User
    {
        return $this->sign(User::factory()->admin()->withMfa()->create());
    }

    protected function floor(?Building $building = null, int $number = 2): Floor
    {
        $building ??= Building::firstOrCreate(['name' => 'UHC Demo Tower'], ['address' => '1 Demo Road, Noida', 'active' => true]);

        return Floor::firstOrCreate(['building_id' => $building->id, 'number' => $number], ['label' => 'Floor '.$number]);
    }

    protected function clinic(array $over = []): Clinic
    {
        $floor = $this->floor();
        static $n = 100;
        $n++;

        return Clinic::create(array_merge([
            'building_id' => $floor->building_id, 'floor_id' => $floor->id, 'room_number' => (string) $n, 'slug' => 'demo-clinic-'.$n,
            'title' => 'Demo Clinic '.$n, 'area_sqft' => 180, 'description' => 'A fictional furnished clinic.', 'furnishing' => 'Furnished',
            'operational_status' => 'active', 'published' => false, 'rent_minor' => 2500000, 'deposit_minor' => 5000000, 'show_price' => false,
            'internal_notes' => 'SECRET negotiation note',
        ], $over));
    }

    protected function publishedClinic(array $over = []): Clinic
    {
        Storage::fake('local');
        $c = $this->clinic(['published' => true] + $over);
        Storage::disk('local')->put($key = 'clinic-images/'.Str::uuid().'.jpg', 'x');
        ClinicImage::create(['clinic_id' => $c->id, 'storage_key' => $key, 'mime' => 'image/jpeg', 'alt_text' => 'Demo room', 'sort_order' => 1]);

        return $c;
    }

    protected function enquiry(EnquiryStatus $status = EnquiryStatus::Accepted, array $over = []): RentalEnquiry
    {
        return RentalEnquiry::create(array_merge([
            'reference' => 'ENQ-2026-'.random_int(100000, 999999), 'name' => 'Demo Applicant', 'phone' => '+919810000001', 'specialty' => 'General Medicine',
            'consent_at' => now(), 'consent_version' => 'v1', 'status' => $status,
        ], $over));
    }

    protected function tenant(bool $verified = true, array $over = []): Tenant
    {
        return Tenant::create(array_merge(['name' => 'Demo Tenant', 'phone' => '+919810000002'], $verified ? [
            'verified_at' => now(), 'verified_by' => User::factory()->admin()->withMfa()->create()->id, 'verification_reference' => 'OFFLINE-CHECK-1',
        ] : [], $over));
    }

    protected function idemPost(string $uri, array $data = [], ?string $key = null): TestResponse
    {
        return $this->postJson($uri, $data, ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    /** @return array<string, mixed> */
    protected function allocationPayload(Clinic $c, Tenant $t, array $over = []): array
    {
        return array_merge([
            'clinic_id' => $c->id, 'tenant_id' => $t->id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-04-01',
            'rent_minor' => 2500000, 'deposit_minor' => 5000000, 'inclusions' => 'AC, private cabin', 'agreement_reference' => 'UHC-DEMO-AGR-001',
            'agreement_confirmed' => true,
        ], $over);
    }

    protected function guestPayload(array $over = []): array
    {
        return array_merge(['name' => 'Dr Demo Applicant', 'phone' => '9810000003', 'specialty' => 'General Medicine', 'requirements' => 'Furnished clinic with AC',
            'consent' => true, 'consent_version' => 'v1'], $over);
    }
}
