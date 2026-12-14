<?php

namespace App\Services\Rentals;

use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicImage;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Clinic photos (FR-CLN-007, Phase 8.3). The uploaded bytes are never trusted or stored as received:
 * type is read from the file's own content (not its name or declared MIME), the image is DECODED and
 * RE-ENCODED (which drops EXIF/location data and any appended payload), and it is saved under a random key.
 * Only JPEG, PNG and WebP up to 5 MB, 10 per clinic. Malware scanning of uploads is Phase 10.
 */
class ManageClinicImages
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_PER_CLINIC = 10;

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private ManageInventory $inventory) {}

    public function add(User $actor, Clinic $clinic, UploadedFile $file, string $alt, ?int $sortOrder): ClinicImage
    {
        [$bytes, $mime] = $this->sanitize($file);
        $key = 'clinic-images/'.Str::uuid()->toString().'.'.self::TYPES[$mime];
        $disk = Storage::disk('local');

        // The file is written inside the clinic lock, right before the row, and removed if anything fails.
        try {
            return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $disk, $key, $bytes, $mime, $alt, $sortOrder) {
                if ($c->images()->count() >= self::MAX_PER_CLINIC) {
                    throw new ApiException(422, 'IMAGE_LIMIT', 'A clinic can have at most '.self::MAX_PER_CLINIC.' photos.');
                }
                $disk->put($key, $bytes);
                $image = ClinicImage::create([
                    'clinic_id' => $c->id, 'storage_key' => $key, 'mime' => $mime, 'alt_text' => $alt,
                    'sort_order' => $sortOrder ?? ((int) $c->images()->max('sort_order') + 1),
                ]);
                Audit::record('clinic.image_added', $image, null, ['clinic_id' => $c->id], null, $actor->id);

                return $image;
            });
        } catch (Throwable $e) {
            $disk->delete($key);
            throw $e;
        }
    }

    /** @param array{alt_text?: string, sort_order?: int} $in */
    public function update(User $actor, ClinicImage $image, array $in): ClinicImage
    {
        return ClinicLock::run($image->clinic_id, function (Clinic $c) use ($actor, $image, $in) {
            $i = ClinicImage::whereKey($image->id)->lockForUpdate()->firstOrFail();
            $i->fill(array_intersect_key($in, array_flip(['alt_text', 'sort_order'])))->save();
            Audit::record('clinic.image_updated', $i, null, ['clinic_id' => $c->id], null, $actor->id);

            return $i;
        });
    }

    /** The last photo of a published clinic cannot be removed: unpublish first (FR-CLN-016). */
    public function delete(User $actor, ClinicImage $image): void
    {
        $key = ClinicLock::run($image->clinic_id, function (Clinic $c) use ($actor, $image) {
            $i = ClinicImage::whereKey($image->id)->lockForUpdate()->firstOrFail();
            if ($c->published && $c->images()->count() <= 1) {
                throw new ApiException(409, 'LAST_IMAGE', 'A published clinic needs at least one photo. Add another first, or unpublish the clinic.');
            }
            $i->delete();
            Audit::record('clinic.image_removed', $i, ['clinic_id' => $c->id], null, null, $actor->id);

            return $i->storage_key;
        });
        // Removed after commit: a rollback above can never leave a row pointing at a missing file.
        Storage::disk('local')->delete($key);
    }

    /** @return array{0: string, 1: string} re-encoded bytes and their MIME type */
    private function sanitize(UploadedFile $file): array
    {
        $bad = fn (string $m) => new ApiException(422, 'INVALID_FILE', $m, ['image' => [$m]]);
        if (! $file->isValid() || $file->getSize() > self::MAX_BYTES) {
            throw $bad('Choose a JPEG, PNG or WebP photo up to 5 MB.');
        }
        $raw = (string) file_get_contents($file->getRealPath());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);
        if (! isset(self::TYPES[$mime])) {
            throw $bad('Only JPEG, PNG or WebP photos are accepted.');
        }
        $info = @getimagesizefromstring($raw);
        if (! $info || $info[0] < 400 || $info[1] < 300 || $info[0] > 8000 || $info[1] > 8000) {
            throw $bad('The photo must be between 400×300 and 8000×8000 pixels.');
        }
        $img = @imagecreatefromstring($raw);
        if (! $img) {
            throw $bad('That file could not be read as a photo.');
        }
        if ($info[0] > 2000) {
            $img = imagescale($img, 2000) ?: $img;
        }
        ob_start();
        match ($mime) {
            'image/jpeg' => imagejpeg($img, null, 85),
            'image/png' => (function () use ($img) {
                imagesavealpha($img, true);
                imagepng($img, null, 6);
            })(),
            'image/webp' => imagewebp($img, null, 82),
        };
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return [$bytes, $mime];
    }
}
