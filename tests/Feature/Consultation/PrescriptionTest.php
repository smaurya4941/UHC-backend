<?php

namespace Tests\Feature\Consultation;

use App\Models\AuditLog;
use App\Models\Prescription;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrescriptionTest extends TestCase
{
    use ConsultsOnline, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepare();
    }

    private function pdf(string $body = 'Demo prescription'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('rx.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% {$body}\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    private function upload(string $ref, ?UploadedFile $file = null, array $extra = [])
    {
        return $this->post('/api/v1/appointments/'.$ref.'/prescriptions', ['file' => $file ?? $this->pdf()] + $extra, ['Accept' => 'application/json']);
    }

    public function test_the_doctor_uploads_during_or_after_the_consultation_only(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->sign($this->doctor->user);
        $this->upload($ref)->assertErrorCode('INVALID_TRANSITION', 409);

        $this->startConsultation($ref);
        $v1 = $this->upload($ref)->assertCreated()->assertJsonPath('data.version', 1)->assertJsonPath('data.mime', 'application/pdf')->json('data');
        $this->assertArrayNotHasKey('storage_key', $v1);
        $this->act($ref, 'complete')->assertOk();
        $this->upload($ref, $this->pdf('second'), ['correction_reason' => 'Dose corrected'])->assertCreated()->assertJsonPath('data.version', 2);

        $this->sign($patient);
        $this->upload($ref)->assertErrorCode('FORBIDDEN', 403);
        $this->sign($this->receptionist());
        $this->upload($ref)->assertErrorCode('FORBIDDEN', 403);
    }

    public function test_a_patient_lists_only_their_own_prescriptions_grouped_by_appointment(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->startConsultation($ref);
        $this->upload($ref, $this->pdf('first'))->assertCreated();
        $this->upload($ref, $this->pdf('second'), ['correction_reason' => 'Dose corrected'])->assertCreated();

        $this->sign($patient);
        $this->getJson('/api/v1/prescriptions')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.appointment.reference', $ref)
            ->assertJsonPath('data.0.versions.0.version', 2)
            ->assertJsonPath('data.0.versions.0.superseded', false)
            ->assertJsonPath('data.0.versions.1.superseded', true)
            ->assertJsonMissingPath('data.0.versions.0.storage_key');

        $this->sign($this->patient());
        $this->getJson('/api/v1/prescriptions')->assertOk()->assertJsonPath('meta.total', 0);
        $this->sign($this->receptionist());
        $this->getJson('/api/v1/prescriptions')->assertErrorCode('FORBIDDEN', 403);
    }

    public function test_only_pdf_jpeg_and_png_up_to_the_size_cap_are_accepted(): void
    {
        $ref = $this->confirmed($this->patient(), $this->doctor);
        $this->startConsultation($ref);

        $this->upload($ref, UploadedFile::fake()->createWithContent('rx.pdf', 'just some text, not a pdf'))->assertErrorCode('INVALID_FILE', 422);
        $this->upload($ref, UploadedFile::fake()->createWithContent('rx.pdf', "MZ\x90\x00\x03\x00\x00\x00 binary"))->assertErrorCode('INVALID_FILE', 422);
        $this->upload($ref, UploadedFile::fake()->createWithContent('rx.pdf', "<?php echo 'x'; ?>"))->assertErrorCode('INVALID_FILE', 422);
        $this->upload($ref, UploadedFile::fake()->createWithContent('rx.pdf', "%PDF-1.4 truncated"))->assertErrorCode('INVALID_FILE', 422);
        $this->upload($ref, UploadedFile::fake()->createWithContent('rx.png', '<html><script>alert(1)</script></html>'))->assertErrorCode('INVALID_FILE', 422);
        $this->upload($ref, UploadedFile::fake()->create('empty.pdf', 0))->assertErrorCode('INVALID_FILE', 422);
        $this->assertDatabaseCount('prescriptions', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('prescriptions'));

        Settings::set('prescription.max_upload_kb', 1);
        $this->upload($ref, UploadedFile::fake()->createWithContent('big.pdf', "%PDF-1.4\n".str_repeat('a', 3000)."\n%%EOF"))->assertErrorCode('INVALID_FILE', 422);
        Settings::set('prescription.max_upload_kb', 5120);

        $this->upload($ref, UploadedFile::fake()->image('rx.png', 200, 200))->assertCreated()->assertJsonPath('data.mime', 'image/png');
        // A real JPEG renamed to .pdf is stored as what it is.
        $this->upload($ref, UploadedFile::fake()->image('scan.pdf', 200, 200)->mimeType('image/jpeg'), ['correction_reason' => 'Better scan'])->assertCreated();
    }

    public function test_versions_are_kept_and_a_correction_needs_a_reason(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->startConsultation($ref);
        $this->upload($ref, $this->pdf('first'))->assertCreated();
        $this->upload($ref, $this->pdf('second'))->assertErrorCode('CORRECTION_REASON_REQUIRED', 422);
        $this->upload($ref, $this->pdf('second'), ['correction_reason' => 'Added a dose'])->assertCreated();

        $this->assertCount(2, Storage::disk('local')->allFiles('prescriptions'));
        $this->assertNotNull(Prescription::where('version', 1)->first()->superseded_at);
        $this->assertNull(Prescription::where('version', 2)->first()->superseded_at);
        $this->getJson('/api/v1/appointments/'.$ref.'/prescriptions')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.version', 2)->assertJsonPath('data.1.superseded', true)->assertJsonPath('data.0.correction_reason', 'Added a dose');
        $this->sign($patient);
        $this->getJson('/api/v1/appointments/'.$ref.'/prescriptions')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_download_is_an_audited_attachment_for_the_patient_and_doctor_alone(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->startConsultation($ref);
        $id = $this->upload($ref, $this->pdf('private-content'))->assertCreated()->json('data.id');

        $this->sign($patient);
        $res = $this->get('/api/v1/prescriptions/'.$id.'/download');
        $res->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('prescription-'.$ref.'-v1.pdf', $res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertSame('application/octet-stream', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('private-content', $res->baseResponse->getFile()->getContent());
        $this->assertTrue(AuditLog::where(['action' => 'prescription.downloaded', 'actor_id' => $patient->id])->exists());
        $this->assertStringNotContainsString('private-content', json_encode(AuditLog::all()->toArray()));

        $this->sign($this->doctor->user);
        $this->get('/api/v1/prescriptions/'.$id.'/download')->assertOk();
        $this->assertSame(2, AuditLog::where('action', 'prescription.downloaded')->count());

        // Reception, admin and other patients: same 404 as a file that does not exist. Lists are 403 / 404.
        foreach ([$this->receptionist(), $this->admin(), $this->patient()] as $outsider) {
            $this->sign($outsider);
            $this->getJson('/api/v1/prescriptions/'.$id.'/download')->assertErrorCode('NOT_FOUND', 404);
        }
        $this->sign($this->receptionist());
        $this->getJson('/api/v1/appointments/'.$ref.'/prescriptions')->assertErrorCode('FORBIDDEN', 403);
        $this->sign($this->patient());
        $this->getJson('/api/v1/appointments/'.$ref.'/prescriptions')->assertErrorCode('NOT_FOUND', 404);
        $this->getJson('/api/v1/prescriptions/987654/download')->assertErrorCode('NOT_FOUND', 404);
        $this->assertSame(2, AuditLog::where('action', 'prescription.downloaded')->count());
    }

    public function test_the_patient_is_told_without_any_content(): void
    {
        $ref = $this->confirmed($patient = $this->patient(), $this->doctor);
        $this->startConsultation($ref);
        $this->upload($ref, $this->pdf('secret-dose'))->assertCreated();
        $this->assertDatabaseHas('notification_intents', ['event' => 'prescription.uploaded', 'recipient_id' => $patient->id]);
        \Illuminate\Support\Facades\Artisan::call('uhc:dispatch-notifications');
        $this->sign($patient);
        $body = $this->getJson('/api/v1/notifications')->assertOk()->getContent();
        $this->assertStringContainsString('Prescription available', $body);
        $this->assertStringNotContainsString('secret-dose', $body);
    }
}
