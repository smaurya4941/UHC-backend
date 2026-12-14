<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Consultation\ExtendMeetingLinkRequest;
use App\Http\Requests\Consultation\SetMeetingLinkRequest;
use App\Services\Appointments\AppointmentLookup;
use App\Services\Consultation\ManageMeetingLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Meeting link of an online appointment (Phase 8). The URL appears only in these responses and is never cached.
 */
class MeetingLinkController
{
    public function __construct(private AppointmentLookup $lookup, private ManageMeetingLink $links) {}

    public function show(Request $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);

        return $this->respond($this->links->view($r->user(), $a));
    }

    public function update(SetMeetingLinkRequest $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $this->links->set($r->user(), $a, $r->validated('url'));

        return $this->respond($this->links->view($r->user(), $this->lookup->forUser($r->user(), $reference)));
    }

    public function extend(ExtendMeetingLinkRequest $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $this->links->extend($r->user(), $a, (int) $r->validated('minutes'));

        return $this->respond($this->links->view($r->user(), $this->lookup->forUser($r->user(), $reference)));
    }

    private function respond(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}
