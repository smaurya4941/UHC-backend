<?php

namespace Database\Seeders;

use App\Enums\EnquiryStatus;
use App\Models\Building;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicImage;
use App\Models\ClinicReservation;
use App\Models\ConsultationRoom;
use App\Models\EnquiryNote;
use App\Models\Facility;
use App\Models\Floor;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Models\Specialization;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * FICTIONAL rental demo data: one building, 4 floors, 20 clinics, facilities, tenants, enquiries, holds,
 * tenancies and maintenance. All dates are relative to today, so the demo never goes stale. Safe to re-run.
 * Clinic photos reuse the stock photos shipped with the frontend when they are present next to this repository.
 */
class RentalSeeder extends Seeder
{
    private const FACILITIES = ['Air conditioning' => 'snowflake', 'Private cabin' => 'door', 'Lab access' => 'flask', 'Wi-Fi' => 'wifi', 'Shared reception' => 'desk',
        'Power backup' => 'zap', 'Wash basin' => 'droplet', 'Lift access' => 'lift'];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Demo seeders must never run in production.');
        }
        if (Clinic::exists()) {
            return;
        }
        $admin = User::where('email', 'admin@uhc.example.com')->first() ?? User::factory()->admin()->create(['email' => 'admin@uhc.example.com']);
        $today = CarbonImmutable::now(config('uhc.business_timezone'))->startOfDay();

        $building = Building::create(['name' => 'UHC Tower', 'address' => 'Sector 18, Noida, Uttar Pradesh 201301 (fictional demo address)', 'active' => true]);
        $facilities = collect(self::FACILITIES)->map(fn ($icon, $name) => Facility::create(['name' => $name, 'icon' => $icon, 'active' => true]));
        $specs = Specialization::orderBy('id')->limit(8)->get();
        $rooms = ConsultationRoom::orderBy('id')->get();
        $photos = glob(base_path('../frontend/public/clinics/rooms/*.webp')) ?: [];

        $clinics = [];
        foreach ([1 => 'Ground floor', 2 => 'Second floor', 3 => 'Third floor', 4 => 'Fourth floor'] as $n => $label) {
            $floor = Floor::create(['building_id' => $building->id, 'number' => $n - 1, 'label' => $label]);
            for ($i = 1; $i <= 5; $i++) {
                $room = ($n * 100) + $i;
                $clinic = Clinic::create([
                    'building_id' => $building->id, 'floor_id' => $floor->id, 'room_number' => (string) $room, 'slug' => 'uhc-tower-clinic-'.$room,
                    'title' => 'Clinic '.$room, 'area_sqft' => 140 + (($room * 7) % 14) * 10,
                    'description' => 'A fictional furnished consultation room on the '.Str::lower($label).' of UHC Tower, ready for a monthly rental. Demo data only.',
                    'furnishing' => $i % 2 ? 'Furnished' : 'Semi-furnished', 'operational_status' => 'active', 'published' => true,
                    'rent_minor' => (35 + (($room * 3) % 30)) * 100000, 'deposit_minor' => (70 + (($room * 3) % 60)) * 100000,
                    'show_price' => $i % 3 !== 0, 'internal_notes' => 'Demo negotiation note (fictional).',
                    // The first rooms are the same physical rooms the demo doctors consult in, so rentals and appointments share one checker.
                    'consultation_room_id' => $rooms[count($clinics)]->id ?? null,
                ]);
                $clinic->facilities()->sync($facilities->shuffle()->take(4 + $i % 3)->pluck('id'));
                if ($specs->isNotEmpty()) {
                    $clinic->specializations()->sync($specs->shuffle()->take(2)->pluck('id'));
                }
                if ($photos) {
                    $source = $photos[count($clinics) % count($photos)];
                    $key = 'clinic-images/'.Str::uuid().'.webp';
                    Storage::disk('local')->put($key, (string) file_get_contents($source));
                    ClinicImage::create(['clinic_id' => $clinic->id, 'storage_key' => $key, 'mime' => 'image/webp', 'alt_text' => 'Consultation room '.$room.' at UHC Tower', 'sort_order' => 1]);
                } else {
                    $clinic->update(['published' => false]);   // no photo, so it cannot be published (FR-CLN-016)
                }
                $clinics[] = $clinic;
            }
        }
        $c = fn (int $room) => collect($clinics)->firstWhere('room_number', (string) $room);

        $tenants = [];
        foreach (range(1, 8) as $i) {
            $tenants[$i] = Tenant::create(['name' => 'Demo Tenant '.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'phone' => '+91981000'.str_pad((string) (100 + $i), 4, '0', STR_PAD_LEFT),
                'email' => "tenant{$i}@example.com", 'verified_at' => $i <= 7 ? now() : null, 'verified_by' => $i <= 7 ? $admin->id : null, 'verification_reference' => $i <= 7 ? 'OFFLINE-DEMO-'.$i : null]);
        }

        $enquiry = fn (string $name, EnquiryStatus $status, ?Clinic $clinic = null, int $daysAgo = 2) => RentalEnquiry::create([
            'reference' => 'ENQ-'.now()->format('Y').'-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT), 'clinic_id' => $clinic?->id, 'name' => $name,
            'phone' => '+91981000'.random_int(2000, 9999), 'email' => Str::slug($name).'@example.com', 'specialty' => ['General Medicine', 'Dermatology', 'Dental', 'Orthopaedics'][random_int(0, 3)],
            'requirements' => $clinic ? null : 'Furnished clinic with AC and a waiting area', 'budget_minor' => random_int(30, 70) * 100000, 'move_in' => $today->addDays(30)->toDateString(),
            'consent_at' => now()->subDays($daysAgo), 'consent_version' => 'v1', 'status' => $status, 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
        ]);
        $note = fn (RentalEnquiry $e, string $text) => EnquiryNote::create(['enquiry_id' => $e->id, 'actor_id' => $admin->id, 'note' => $text]);

        // Tenancies: two running, one starting next month, one ended, one terminated early.
        $allocate = fn (Clinic $clinic, Tenant $tenant, CarbonImmutable $from, CarbonImmutable $to, string $status, ?string $effectiveEnd = null, ?RentalEnquiry $e = null) => ClinicAllocation::create([
            'clinic_id' => $clinic->id, 'tenant_id' => $tenant->id, 'enquiry_id' => $e?->id, 'starts_on' => $from->toDateString(), 'ends_on' => $to->toDateString(),
            'rent_minor' => $clinic->rent_minor, 'deposit_minor' => $clinic->deposit_minor, 'inclusions' => 'Air conditioning, private cabin, shared reception',
            'agreement_reference' => 'UHC-DEMO-AGR-'.str_pad((string) (ClinicAllocation::count() + 1), 3, '0', STR_PAD_LEFT), 'agreement_confirmed_at' => $from->subDays(3), 'verified_by' => $admin->id,
            'actor_id' => $admin->id, 'status' => $status, 'effective_end' => $effectiveEnd]);
        // Clinics 101–205 are the demo doctors' consultation rooms (linked above). Anything that blocks a room
        // (running tenancy, live hold, maintenance block) goes on clinics 301+ so the doctors keep their in-clinic slots.
        $e1 = $enquiry('Dr Demo Applicant One', EnquiryStatus::Accepted, $c(301), 40);
        $allocate($c(301), $tenants[1], $today->subMonths(2), $today->addMonths(4), 'active', null, $e1);
        $allocate($c(303), $tenants[2], $today->subMonth(), $today->addMonths(5), 'active');
        $allocate($c(302), $tenants[3], $today->addDays(20), $today->addDays(20)->addMonths(6), 'scheduled');
        $allocate($c(104), $tenants[4], $today->subMonths(8), $today->subMonths(2), 'ended');
        $allocate($c(402), $tenants[5], $today->subMonths(4), $today->addMonths(2), 'terminated', $today->subDays(10)->toDateString());

        // Holds: three live, two expired.
        $hold = fn (Clinic $clinic, RentalEnquiry $e, CarbonImmutable $expires, string $status) => ClinicReservation::create([
            'clinic_id' => $clinic->id, 'enquiry_id' => $e->id, 'starts_on' => $today->addDays(25)->toDateString(), 'ends_on' => $today->addDays(25)->addMonths(3)->toDateString(),
            'expires_at' => $expires, 'status' => $status, 'actor_id' => $admin->id]);
        foreach ([[403, 'Dr Demo Applicant Two'], [305, 'Dr Demo Applicant Three'], [404, 'Dr Demo Applicant Four']] as [$room, $name]) {
            $hold($c($room), $enquiry($name, EnquiryStatus::Accepted, $c($room), 1), CarbonImmutable::now()->addHours(30), 'active');
        }
        foreach ([[103, 'Dr Demo Applicant Five'], [205, 'Dr Demo Applicant Six']] as [$room, $name]) {
            $hold($c($room), $enquiry($name, EnquiryStatus::UnderDiscussion, $c($room), 6), CarbonImmutable::now()->subDays(3), 'expired');
        }

        // Maintenance: one clinic closed now, two planned blocks.
        $c(405)->update(['operational_status' => 'maintenance']);
        ClinicBlock::create(['clinic_id' => $c(401)->id, 'starts_on' => $today->addDays(14)->toDateString(), 'ends_on' => $today->addDays(16)->toDateString(), 'reason' => 'AC servicing', 'created_by' => $admin->id]);
        ClinicBlock::create(['clinic_id' => $c(304)->id, 'starts_on' => $today->addDays(40)->toDateString(), 'ends_on' => $today->addDays(50)->toDateString(), 'reason' => 'Interior renovation', 'created_by' => $admin->id]);
        $c(105)->update(['published' => false]);                  // one clinic kept unpublished

        // The rest of the pipeline: leads at every stage, with notes, follow-ups and visits.
        foreach ([['Dr Demo Applicant Seven', EnquiryStatus::New, 0], ['Dr Demo Applicant Eight', EnquiryStatus::New, 1], ['Dr Demo Applicant Nine', EnquiryStatus::Contacted, 3],
            ['Dr Demo Applicant Ten', EnquiryStatus::VisitScheduled, 5], ['Dr Demo Applicant Eleven', EnquiryStatus::UnderDiscussion, 8], ['Dr Demo Applicant Twelve', EnquiryStatus::Rejected, 12]] as [$name, $status, $days]) {
            $e = $enquiry($name, $status, $days % 2 ? $c(204) : null, $days);
            if ($status !== EnquiryStatus::New) {
                $note($e, 'Called the applicant and discussed requirements (fictional).');
                $e->update(['next_follow_up_at' => $days > 4 ? now()->subDay() : now()->addDays(2), 'assigned_to' => $admin->id]);
            }
            if ($status === EnquiryStatus::VisitScheduled) {
                RentalVisit::create(['enquiry_id' => $e->id, 'clinic_id' => $c(204)->id, 'scheduled_at' => now()->addDays(2)->setTime(11, 0), 'status' => 'scheduled', 'assigned_to' => $admin->id]);
            }
        }
        RentalVisit::create(['enquiry_id' => $e1->id, 'clinic_id' => $c(301)->id, 'scheduled_at' => now()->subDays(30), 'status' => 'completed', 'assigned_to' => $admin->id]);
    }
}
