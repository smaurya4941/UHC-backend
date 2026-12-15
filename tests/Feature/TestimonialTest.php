<?php

namespace Tests\Feature;

use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Rentals\BuildsRentals;
use Tests\TestCase;

class TestimonialTest extends TestCase
{
    use BuildsRentals, RefreshDatabase;

    private function make(array $over = []): Testimonial
    {
        return Testimonial::create($over + ['author_name' => 'Demo Person', 'author_role' => 'patient', 'quote' => 'A fictional but long enough quote.', 'is_published' => true]);
    }

    public function test_public_list_has_only_published_in_order_and_hides_internal_fields(): void
    {
        $this->make(['author_name' => 'Second', 'sort_order' => 2]);
        $this->make(['author_name' => 'Hidden', 'is_published' => false]);
        $this->make(['author_name' => 'First', 'author_role' => 'doctor', 'sort_order' => 1]);

        $res = $this->getJson('/api/v1/testimonials')->assertOk();
        $res->assertJsonCount(2, 'data')->assertJsonPath('data.0.author_name', 'First')->assertJsonPath('data.0.author_role', 'doctor');
        $this->assertArrayNotHasKey('is_published', $res->json('data.0'));
    }

    public function test_admin_can_create_update_and_delete(): void
    {
        $this->admin();
        $id = $this->postJson('/api/v1/admin/testimonials', ['author_name' => 'Dr. Demo', 'author_role' => 'doctor', 'quote' => 'Booking is simple and clear.'])
            ->assertCreated()->assertJsonPath('data.is_published', false)->json('data.id');

        $this->patchJson("/api/v1/admin/testimonials/{$id}", ['is_published' => true])->assertOk()->assertJsonPath('data.is_published', true);
        $this->getJson('/api/v1/testimonials')->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('audit_logs', ['action' => 'testimonial.updated', 'entity_id' => $id]);

        $this->deleteJson("/api/v1/admin/testimonials/{$id}")->assertNoContent();
        $this->getJson('/api/v1/testimonials')->assertJsonCount(0, 'data');
    }

    public function test_validation_and_permission(): void
    {
        $this->admin();
        $this->postJson('/api/v1/admin/testimonials', ['author_name' => 'X', 'author_role' => 'visitor', 'quote' => 'short'])
            ->assertFieldErrors('author_name', 'author_role', 'quote');
    }

    public function test_non_admin_is_refused(): void
    {
        $this->sign(User::factory()->create());
        $this->getJson('/api/v1/admin/testimonials')->assertForbidden();
    }
}
