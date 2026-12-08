<?php

namespace Tests\Unit;

use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_normalize(mixed $input, mixed $expected): void
    {
        $this->assertSame($expected, Phone::normalize($input));
    }

    public static function cases(): array
    {
        return [
            ['9876543210', '+919876543210'],
            ['98765 43210', '+919876543210'],
            ['09876543210', '+919876543210'],
            ['+91-98765-43210', '+919876543210'],
            ['919876543210', '+919876543210'],
            ['12345', '12345'],
            ['', null],
            [null, null],
        ];
    }
}
