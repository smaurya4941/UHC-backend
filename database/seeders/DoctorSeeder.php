<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\Language;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DoctorSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Demo data is local only.');
        }
        $specs = [];
        foreach (['General Medicine', 'Dermatology', 'Cardiology', 'Orthopaedics', 'Ophthalmology', 'ENT', 'Neurology', 'Paediatrics'] as $name) {
            $specs[] = Specialization::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name]);
        }
        $languages = [];
        foreach (['English', 'Hindi'] as $name) {
            $languages[] = Language::firstOrCreate(['slug' => Str::slug($name)], ['name' => $name])->id;
        }
        $room = ConsultationRoom::firstOrCreate(['slug' => 'demo-c204'], ['name' => 'Demo Room C-204, UHC, Floor 2']);
        foreach (['Asha Vale', 'Mira Cedar', 'Aman Lake', 'Ira Fern', 'Kiran Grove', 'Tara Reed', 'Neel Ash', 'Riya Elm', 'Dev Finch', 'Sara Pine'] as $i => $name) {
            DB::transaction(function () use ($name, $i, $specs, $languages, $room) {
                $slug = Str::slug($name);
                if (DoctorProfile::where('slug', $slug)->exists()) {
                    return;
                }
                $u = User::factory()->withRole(Role::Doctor)->create(['name' => $name, 'email' => $slug.'@uhc.example.com']);
                $state = ['verified', 'verified', 'verified', 'verified', 'verified', 'draft', 'rejected', 'revoked', 'pending_review', 'verified'][$i];
                $key = 'demo/doctors/'.$slug.'.jpg';
                $im = imagecreatetruecolor(240, 240);
                imagefill($im, 0, 0, imagecolorallocate($im, 11, 46, 89));
                imagestring($im, 5, 106, 112, $name[0], imagecolorallocate($im, 255, 255, 255));
                ob_start();
                imagejpeg($im);
                Storage::disk('local')->put($key, ob_get_clean());
                $d = DoctorProfile::create(['user_id' => $u->id, 'slug' => $slug, 'legal_name' => $name, 'qualifications' => 'Fictional demonstration qualification', 'biography' => 'Demo profile for consultations in '.$specs[$i % 8]->name.'.', 'experience_years' => 4 + $i, 'council' => 'Demo council', 'registration_number' => 'FICTION-'.$i, 'photo_key' => $key, 'photo_approved' => true, 'verification_status' => $state, 'published_at' => $i < 5 ? now() : null, 'consultation_room_id' => $room->id]);
                $d->specializations()->attach($specs[$i % 8]->id);
                $d->languages()->sync($languages);
                foreach (['online', 'in_clinic'] as $mode) {
                    $d->services()->create(['mode' => $mode, 'fee_minor' => $i === 0 ? 0 : 50000, 'duration_minutes' => 20]);
                }
                foreach (range(1, 5) as $day) {
                    $d->weekly()->create(['weekday' => $day, 'starts_at' => '10:00', 'ends_at' => '13:00', 'allows_online' => true, 'allows_in_clinic' => true]);
                }
                if ($state !== 'draft') {
                    foreach (['registration', 'qualification'] as $kind) {
                        $bytes = Storage::disk('local')->get($key);
                        $docKey = 'demo/evidence/'.$slug.'-'.$kind.'.jpg';
                        Storage::disk('local')->put($docKey, $bytes);
                        $d->documents()->create(['kind' => $kind, 'storage_key' => $docKey, 'mime' => 'image/jpeg', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'uploaded_by' => $u->id]);
                    }
                }
            });
        }
    }
}
