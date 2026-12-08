<?php

namespace Tests\Feature;

use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_is_returned_until_overridden(): void
    {
        $this->assertSame(2, Settings::get('booking.cancel_cutoff_hours'));

        Settings::set('booking.cancel_cutoff_hours', 4);

        $this->assertSame(4, Settings::get('booking.cancel_cutoff_hours'));
    }

    public function test_unknown_keys_fail_loudly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Settings::get('booking.typo');
    }

    public function test_public_site_endpoint_uses_settings(): void
    {
        Settings::set('site.contact_phone', '+91 99999 00000');

        $this->getJson('/api/v1/site-info')->assertOk()->assertJsonPath('data.contact_phone', '+91 99999 00000');
    }
}
