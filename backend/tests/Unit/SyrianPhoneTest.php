<?php

namespace Tests\Unit;

use App\Shared\Support\SyrianPhone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SyrianPhoneTest extends TestCase
{
    /** @return array<string, array{0: string, 1: ?string}> */
    public static function numbers(): array
    {
        return [
            'local' => ['0933123456', '+963933123456'],
            'no zero' => ['933123456', '+963933123456'],
            'e164' => ['+963933123456', '+963933123456'],
            '00 prefix' => ['00963933123456', '+963933123456'],
            'spaces and dashes' => ['0933-123 456', '+963933123456'],
            'arabic digits' => ['٠٩٣٣١٢٣٤٥٦', '+963933123456'],
            'landline' => ['0112345678', null],
            'too short' => ['093312345', null],
            'other country' => ['+9613123456', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_normalize(string $input, ?string $expected): void
    {
        $this->assertSame($expected, SyrianPhone::normalize($input));
    }
}
