<?php

namespace App\Http\Controllers\Api\Public;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rentals\PublicEnquiryRequest;
use App\Http\Resources\RentalPresenter;
use App\Models\Clinic;
use App\Models\ClinicImage;
use App\Models\Facility;
use App\Services\Rentals\ClinicAvailability;
use App\Services\Rentals\SubmitEnquiry;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\Settings;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public Rent a Clinic API: the directory, clinic details, photos and the guest enquiry.
 * Only published, active clinics in an active building exist here. Everything is read through
 * RentalPresenter::clinicPublic, so no price that is hidden, deposit, note or tenant can leak.
 * Availability is derived on every request (never cached): a booked clinic must not look free.
 */
class PublicClinicController extends Controller
{
    private const MAX_RESULTS = 500;

    public function __construct(private ClinicAvailability $availability) {}

    /** GET /clinics?q=&floor=&facility[]=&specialty=&availability=&sort=&page= */
    public function index(Request $r): JsonResponse
    {
        $r->validate([
            'q' => 'nullable|string|max:100', 'floor' => 'nullable|integer', 'facility' => 'nullable|array|max:10', 'facility.*' => 'integer',
            'specialty' => 'nullable|string|max:140', 'availability' => 'nullable|in:available,reserved,occupied,maintenance',
            'sort' => 'nullable|in:available,rent_low,rent_high,largest,room', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,50',
        ]);
        $clinics = Clinic::public()->with(['floor', 'building', 'facilities', 'specializations', 'images'])
            ->when($r->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('title', 'like', '%'.$t.'%')->orWhere('room_number', 'like', '%'.$t.'%')))
            ->when($r->query('floor') !== null, fn ($q) => $q->whereHas('floor', fn ($f) => $f->where('number', (int) $r->query('floor'))))
            ->when($r->query('specialty'), fn ($q, $s) => $q->whereHas('specializations', fn ($x) => $x->where('slug', $s)))
            ->orderBy('id')->limit(self::MAX_RESULTS)->get();
        foreach ((array) $r->query('facility', []) as $facility) {
            $clinics = $clinics->filter(fn (Clinic $c) => $c->facilities->where('active', true)->contains('id', (int) $facility));
        }
        $display = $this->availability->displayFor($clinics);
        if ($status = $r->query('availability')) {
            $clinics = $clinics->filter(fn (Clinic $c) => $display[$c->id]['status'] === $status);
        }
        $rank = ['available' => 0, 'reserved' => 1, 'occupied' => 2, 'maintenance' => 3];
        $clinics = match ($r->query('sort', 'available')) {
            'rent_low' => $clinics->sortBy(fn ($c) => [$c->show_price && $c->rent_minor !== null ? 0 : 1, $c->rent_minor, $c->id]),
            'rent_high' => $clinics->sortBy(fn ($c) => [$c->show_price && $c->rent_minor !== null ? 0 : 1, -($c->rent_minor ?? 0), $c->id]),
            'largest' => $clinics->sortBy(fn ($c) => [-(float) $c->area_sqft, $c->id]),
            'room' => $clinics->sortBy(fn ($c) => [$c->floor->number, $c->room_number, $c->id]),
            default => $clinics->sortBy(fn ($c) => [$rank[$display[$c->id]['status']] ?? 9, $c->floor->number, $c->room_number, $c->id]),
        };
        $perPage = $r->integer('per_page', 12);
        $page = max(1, $r->integer('page', 1));

        return response()->json([
            'data' => $clinics->slice(($page - 1) * $perPage, $perPage)->map(fn (Clinic $c) => RentalPresenter::clinicPublic($c, $display[$c->id]))->values(),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $clinics->count()],
        ])->header('Cache-Control', 'no-store');
    }

    /** GET /clinics/{slug}?from=&to= : optionally checks a rental period (advisory; the real check is transactional). */
    public function show(Request $r, string $slug): JsonResponse
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d|required_with:to', 'to' => 'nullable|date_format:Y-m-d|required_with:from|after:from']);
        $clinic = Clinic::public()->with(['floor', 'building', 'facilities', 'specializations', 'images'])->where('slug', $slug)->firstOrFail();
        $free = $r->query('from') ? $this->availability->periodIsFree($clinic, $r->query('from'), $r->query('to')) : null;

        return response()->json(['data' => RentalPresenter::clinicPublic($clinic, $this->availability->displayFor(collect([$clinic]))[$clinic->id], $free)])
            ->header('Cache-Control', 'no-store');
    }

    /** GET /clinics/{slug}/images/{image}: streamed from private storage, only while the clinic is public. */
    public function image(string $slug, int $image): StreamedResponse
    {
        $clinic = Clinic::public()->where('slug', $slug)->firstOrFail(['id']);
        $img = ClinicImage::where('clinic_id', $clinic->id)->whereKey($image)->firstOrFail();

        return $this->stream($img);
    }

    public function stream(ClinicImage $img, string $cache = 'public, max-age=300'): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($img->storage_key), 404);

        return $disk->response($img->storage_key, null, ['Content-Type' => $img->mime, 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff']);
    }

    /** GET /facilities: active amenities, for the filter list. */
    public function facilities(): JsonResponse
    {
        return response()->json(['data' => Facility::where('active', true)->orderBy('name')->get()->map(fn ($f) => ['id' => (string) $f->id, 'name' => $f->name, 'icon' => $f->icon])]);
    }

    /**
     * POST /rental-enquiries (guest). Needs an Idempotency-Key; a retry returns the same reference with 200.
     * Limits (FR-ENQ-014): a per-minute burst limit on every request (route middleware), and
     * `rental.enquiry_rate_per_hour` per IP counting only enquiries actually accepted, so a typo is never punished.
     */
    public function enquire(PublicEnquiryRequest $r, SubmitEnquiry $service): JsonResponse
    {
        $key = 'rental-enquiry-hour:'.$r->ip();
        $max = (int) Settings::get('rental.enquiry_rate_per_hour');
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ApiException(429, 'TOO_MANY_REQUESTS', 'Too many enquiries from this connection. Please try again later or call us.');
        }
        // Honeypot filled: pretend success, store nothing (the bot learns nothing), but count it.
        if (filled($r->input('website'))) {
            RateLimiter::hit($key, 3600);

            return response()->json(['data' => ['reference' => 'ENQ-'.now()->format('Y').'-000000', 'status' => 'new', 'message' => 'Your enquiry has been received.']], 201);
        }
        [$enquiry, $replayed] = $service->handle($r->validated(), $r->header(Idempotency::HEADER));
        if (! $replayed) {
            RateLimiter::hit($key, 3600);
        }

        return response()->json(['data' => [
            'reference' => $enquiry->reference, 'status' => $enquiry->status->value, 'message' => 'Your enquiry has been received. Our team will contact you.',
        ]], $replayed ? 200 : 201);
    }
}
