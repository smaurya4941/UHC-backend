<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Behave like the Next.js frontend: same-origin JSON requests, so Sanctum treats them as stateful (session) requests.
        $this->withHeaders([
            'Accept' => 'application/json',
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/',
        ]);

        // Assertions for the API error envelope {"error": {"code", "message", "fields", "request_id"}}.
        TestResponse::macro('assertErrorCode', function (string $code, ?int $status = null) {
            /** @var TestResponse $this */
            if ($status !== null) {
                $this->assertStatus($status);
            }

            return $this->assertJsonPath('error.code', $code);
        });

        TestResponse::macro('assertFieldErrors', function (string ...$fields) {
            /** @var TestResponse $this */
            return $this->assertUnprocessable()
                ->assertJsonPath('error.code', 'VALIDATION_FAILED')
                ->assertJsonValidationErrors($fields, 'error.fields');
        });
    }
}
