<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\DoctorMutationRequest;
use App\Http\Resources\AdminDoctorResource;
use App\Http\Resources\AdminDoctorSummaryResource;
use App\Http\Resources\OwnDoctorResource;
use App\Http\Resources\PublicDoctorResource;
use App\Models\DoctorProfile;
use App\Policies\DoctorProfilePolicy;
use App\Services\Doctors\ChangeDoctor;
use App\Services\Doctors\GenerateSlots;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DoctorController
{
    public function index(Request $r, GenerateSlots $slots)
    {
        $admin = $r->routeIs('admin.doctors');
        $q = DoctorProfile::with(['languages', 'specializations', 'room', 'services', 'user']);

        if (! $admin) {
            $q->visible();
        }
        $r->validate(['q' => 'nullable|string|max:120', 'specialization' => 'nullable|string|max:140', 'language' => 'nullable|string|max:140', 'account_status' => 'nullable|in:active,suspended,inactive', 'verification_status' => 'nullable|in:draft,pending_review,verified,rejected,revoked', 'published' => 'sometimes|boolean', 'per_page' => 'integer|min:1|max:100', 'mode' => 'in:online,in_clinic', 'page' => 'integer|min:1', 'date' => 'nullable|date_format:Y-m-d|required_with:time', 'time' => 'nullable|in:morning,afternoon,evening']);
        if ($term = $r->query('q')) {
            $q->where(fn ($q) => $q->where('legal_name', 'like', '%'.$term.'%')->orWhereHas('specializations', fn ($s) => $s->where('name', 'like', '%'.$term.'%')));
        }
        foreach (['specialization' => 'specializations', 'language' => 'languages'] as $key => $rel) {
            if ($value = $r->query($key)) {
                $q->whereHas($rel, fn ($s) => $s->where('slug', $value));
            }
        }
        if ($mode = $r->query('mode')) {
            $q->whereHas('services', fn ($s) => $s->where(['enabled' => true, 'mode' => $mode]));
        }
        if ($admin) {
            if ($v = $r->query('verification_status')) {
                $q->where('verification_status', $v);
            }
            if ($v = $r->query('account_status')) {
                $q->whereHas('user', fn ($u) => $u->where('status', $v));
            }
            if ($r->has('published')) {
                $r->boolean('published') ? $q->whereNotNull('published_at') : $q->whereNull('published_at');
            }
        }
        // Public ?date=&time=: only doctors with a free slot then. Slots are computed, not stored, so the
        // candidates (already narrowed by the filters above and by working hours) are checked one by one.
        $free = [];
        if (! $admin && ($date = $r->query('date'))) {
            $weekday = CarbonImmutable::parse($date, config('uhc.business_timezone'))->isoWeekday();
            $q->where(fn ($q) => $q->whereHas('weekly', fn ($w) => $w->where('weekday', $weekday))
                ->orWhereHas('exceptions', fn ($e) => $e->where('local_date', $date)));
            foreach ((clone $q)->get() as $d) {
                if ($slot = $slots->firstOn($d, $date, $mode, $r->query('time'))) {
                    $free[$d->id] = $slot;
                }
            }
            $q->whereKey(array_keys($free));
        }
        $p = $q->orderBy('display_order')->orderBy('legal_name')->orderBy('id')->paginate($r->integer('per_page', 12));

        foreach ($p->items() as $d) {
            if (isset($free[$d->id])) {
                $d->setAttribute('matched_slot', $free[$d->id]);
            }
        }

        return response()->json(['data' => ($admin ? AdminDoctorSummaryResource::class : PublicDoctorResource::class)::collection($p->items()), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total()]])->header('Cache-Control', 'no-store');
    }

    public function show(string $slug)
    {
        return new PublicDoctorResource(DoctorProfile::visible()->where('slug', $slug)->firstOrFail());
    }

    public function photo(string $slug)
    {
        $d = DoctorProfile::visible()->where('slug', $slug)->firstOrFail();

        return Storage::disk('local')->response($d->photo_key, null, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function slots(Request $r, string $slug, GenerateSlots $service)
    {
        $data = $r->validate(['date' => 'required|date_format:Y-m-d', 'mode' => 'required|in:online,in_clinic']);

        return DB::transaction(function () use ($slug, $data, $service) {
            $d = DoctorProfile::visible()->where('slug', $slug)->firstOrFail();

            return response()->json(['data' => $service->forDate($d, $data['date'], $data['mode'])])->header('Cache-Control', 'no-store');
        });
    }

    /** GET /doctors/{slug}/availability?mode=: free-slot count per date for the date strip. */
    public function availability(Request $r, string $slug, GenerateSlots $service)
    {
        $data = $r->validate(['mode' => 'required|in:online,in_clinic']);
        $d = DoctorProfile::visible()->where('slug', $slug)->firstOrFail();

        return response()->json(['data' => $service->summary($d, $data['mode'])])->header('Cache-Control', 'no-store');
    }

    /**
     * GET /doctors/next-slots?slugs=a,b,c: earliest free slot per doctor (either mode), null when none.
     * One request for a whole card grid; unknown or hidden slugs are skipped.
     */
    public function nextSlots(Request $r, GenerateSlots $service)
    {
        $r->validate(['slugs' => 'required|string|max:1200']);
        $slugs = array_slice(array_values(array_unique(array_filter(array_map('trim', explode(',', $r->query('slugs')))))), 0, 12);

        $out = [];
        foreach (DoctorProfile::visible()->with(['room', 'services', 'weekly', 'exceptions'])->whereIn('slug', $slugs)->get() as $d) {
            $out[$d->slug] = $service->next($d);
        }

        return response()->json(['data' => $out])->header('Cache-Control', 'no-store');
    }

    public function own(Request $r)
    {
        return new OwnDoctorResource(DoctorProfile::where('user_id', $r->user()->id)->firstOrFail());
    }

    public function admin(DoctorProfile $doctor)
    {
        return new AdminDoctorResource($doctor);
    }

    public function change(DoctorMutationRequest $r, ChangeDoctor $service)
    {
        $admin = $r->route('doctor') !== null;
        $d = $admin ? DoctorProfile::where('slug', $r->route('doctor'))->firstOrFail() : DoctorProfile::where('user_id', $r->user()->id)->firstOrFail();
        $result = $service->run($r->user(), $d, $r->route('action'), $r->validated());

        return $admin ? new AdminDoctorResource($result) : new OwnDoctorResource($result);
    }

    public function download(Request $r, DoctorProfile $doctor, string $file, DoctorProfilePolicy $policy)
    {
        abort_if($policy->block($r->user(), $doctor, 'download'), 403);
        if ($file === 'photo') {
            abort_unless($doctor->photo_key, 404);
            $key = $doctor->photo_key;
            $name = 'photo.jpg';
        } else {
            $doc = $doctor->documents()->findOrFail($file);
            abort_unless(in_array($doc->scan_status->value, ['pending', 'clean']), 403);
            $key = $doc->storage_key;
            $name = $doc->kind.'.'.(['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'][$doc->mime]);
        }
        Audit::record('doctor.document_download', $doctor, after: ['document_id' => $file]);

        return Storage::disk('local')->download($key, $name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
