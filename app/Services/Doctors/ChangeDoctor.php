<?php

namespace App\Services\Doctors;

use App\Exceptions\ApiException;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Policies\DoctorProfilePolicy;
use App\Services\Appointments\ScheduleCommitments;
use App\Support\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ChangeDoctor
{
    public function __construct(private DoctorProfilePolicy $policy, private ScheduleCommitments $commitments) {}

    public function run(User $actor, DoctorProfile $doctor, string $action, array $input): DoctorProfile
    {
        $stored = null;
        try {
            return DB::transaction(function () use ($actor, $doctor, $action, $input, &$stored) {
                $d = DoctorProfile::lockForUpdate()->findOrFail($doctor->id);
                $block = $this->policy->block($actor, $d, $action);
                if ($block) {
                    throw new ApiException(in_array($block, ['FORBIDDEN', 'SELF_REVIEW']) ? 403 : 409, $block, 'This action is unavailable.');
                }
                if ((int) $input['version'] !== (int) $d->version) {
                    throw new ApiException(409, 'STALE_VERSION', 'Reload the profile before saving.');
                }
                $before = ['verification' => $d->verification_status, 'published' => (bool) $d->published_at];
                switch ($action) {
                    case 'edit':
                        $d->fill(array_intersect_key($input, array_flip(['legal_name', 'qualifications', 'council', 'registration_number', 'biography', 'experience_years'])));
                        if ($d->registration_number) {
                            $d->registration_number = Str::upper(trim($d->registration_number));
                        }
                        if (config('uhc.doctor_verification') && $d->verification_status->value === 'verified' && $d->isDirty(['legal_name', 'qualifications', 'council', 'registration_number'])) {
                            $d->verification_status = 'pending_review';
                        }
                        if (isset($input['languages'])) {
                            $d->languages()->sync($input['languages']);
                        }
                        if (isset($input['services'])) {
                            $d->services()->update(['enabled' => false]);
                            foreach ($input['services'] as $service) {
                                $d->services()->updateOrCreate(['mode' => $service['mode']], $service);
                            }
                        }
                        break;
                    case 'upload':
                        if (! config('uhc.doctor_verification') && $input['kind'] !== 'photo') {
                            throw new ApiException(422, 'INVALID_FILE', 'Only a profile photo can be uploaded.');
                        }
                        $file = $input['file'];
                        $mime = $file->getMimeType();
                        $magic = file_get_contents($file->getRealPath(), false, null, 0, 8);
                        $valid = match ($mime) {
                            'application/pdf' => str_starts_with($magic, '%PDF-') && $input['kind'] !== 'photo',
                            'image/jpeg' => str_starts_with($magic, "\xff\xd8\xff"),
                            'image/png' => $magic === "\x89PNG\r\n\x1a\n",
                            default => false,
                        };
                        if (! $valid) {
                            throw new ApiException(422, 'INVALID_FILE', 'Select a valid PDF, JPEG or PNG.');
                        }
                        $key = 'doctors/'.Str::uuid();
                        if ($input['kind'] === 'photo') {
                            $dimensions = getimagesize($file->getRealPath());
                            if (! $dimensions || $dimensions[0] * $dimensions[1] > 10000000) {
                                throw new ApiException(422, 'INVALID_FILE', 'Choose a smaller photo.');
                            }
                            $image = imagecreatefromstring(file_get_contents($file->getRealPath()));
                            if (! $image) {
                                throw new ApiException(422, 'INVALID_FILE', 'Choose a readable photo.');
                            }
                            ob_start();
                            imagejpeg($image, null, 88);
                            $bytes = ob_get_clean();
                            if (! $bytes || ! Storage::disk('local')->put($key, $bytes)) {
                                throw new \RuntimeException('Photo storage failed');
                            }
                            $stored = $key;
                            $old = $d->photo_key;
                            $d->photo_key = $key;
                            $d->photo_approved = ! config('uhc.doctor_verification');
                            if ($old) {
                                DB::afterCommit(fn () => Storage::disk('local')->delete($old));
                            }
                        } else {
                            if (! $file->storeAs('doctors', basename($key), 'local')) {
                                throw new \RuntimeException('Document storage failed');
                            }
                            $stored = $key;
                            $d->documents()->create(['kind' => $input['kind'], 'storage_key' => $key, 'sha256' => hash_file('sha256', $file->getRealPath()), 'mime' => $mime, 'size_bytes' => $file->getSize(), 'uploaded_by' => $actor->id]);
                            if (config('uhc.doctor_verification') && $d->verification_status->value === 'verified') {
                                $d->verification_status = 'pending_review';
                            }
                        }
                        break;
                    case 'submit':
                        if (! $d->registration_number || ! $d->council || ! $d->qualifications || $d->documents()->distinct()->count('kind') < 2) {
                            throw new ApiException(422, 'CREDENTIALS_INCOMPLETE', 'Add registration and qualification details and both supporting documents.');
                        }
                        $d->verification_status = 'pending_review';
                        $d->review_reason = null;
                        break;
                    case 'approve_photo': $d->photo_approved = true;
                        break;
                    case 'verify': $d->verification_status = 'verified';
                        $d->review_reason = null;
                        break;
                    case 'reject': case 'revoke': $d->verification_status = $action === 'reject' ? 'rejected' : 'revoked';
                        $d->review_reason = $input['reason'];
                        break;
                    case 'publish': $d->published_at = now();
                        break;
                    case 'unpublish': $d->published_at = null;
                        break;
                    case 'specializations': $d->specializations()->sync($input['specializations']);
                        break;
                    case 'location': $d->consultation_room_id = $input['consultation_room_id'];
                        break;
                    case 'schedule': $this->schedule($d, $input);
                        // Never silently strand a booking (FR-SCH-009): reject and list what would break.
                        if ($conflicts = $this->commitments->conflicts($d)) {
                            throw new ApiException(409, 'SCHEDULE_CONFLICT', 'This change would remove time already booked. Resolve these appointments first.', details: ['conflicts' => $conflicts]);
                        }
                        break;
                }
                if ($d->published_at && $this->policy->publicationBlock($d)) {
                    $d->published_at = null;
                }
                $d->version++;
                $d->save();
                Audit::record('doctor.'.$action, $d, $before, ['verification' => $d->verification_status, 'published' => (bool) $d->published_at, 'version' => $d->version], $input['reason'] ?? null);

                return $d->fresh();
            });
        } catch (\Throwable $e) {
            if ($stored) {
                Storage::disk('local')->delete($stored);
            }
            if ($e instanceof UniqueConstraintViolationException) {
                throw new ApiException(409, 'DUPLICATE_CREDENTIAL', 'Registration already in use.');
            }
            throw $e;
        }
    }

    private function schedule(DoctorProfile $d, array $input): void
    {
        $intervals = collect($input['intervals'])->sortBy('starts_at');
        $previous = null;
        foreach ($intervals as $interval) {
            if ($interval['ends_at'] <= $interval['starts_at'] || $interval['starts_at'] < $previous || ! ($interval['allows_online'] || $interval['allows_in_clinic'])) {
                throw new ApiException(422, 'INVALID_INTERVAL', 'Intervals require a mode and must be ordered, within one day and non-overlapping.');
            }
            $previous = $interval['ends_at'];
        }
        if (isset($input['date'])) {
            $exception = $d->exceptions()->firstOrCreate(['local_date' => $input['date']]);
            DB::table('exception_intervals')->where('exception_id', $exception->id)->delete();
            if ($input['remove_exception'] ?? false) {
                $exception->delete();

                return;
            }
            $exception->update(['reason' => $input['reason'] ?? null]);
            foreach ($intervals as $interval) {
                DB::table('exception_intervals')->insert(['exception_id' => $exception->id, ...$interval]);
            }
        } else {
            $d->weekly()->where('weekday', $input['weekday'])->delete();
            foreach ($intervals as $interval) {
                $d->weekly()->create(['weekday' => $input['weekday'], ...$interval]);
            }
        }
    }
}
