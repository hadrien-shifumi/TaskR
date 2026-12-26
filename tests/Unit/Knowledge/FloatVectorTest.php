<?php

namespace Tests\Unit\Knowledge;

use App\Knowledge\Vectors\FloatVector;
use InvalidArgumentException;
use Tests\TestCase;

class FloatVectorTest extends TestCase
{
    public function test_pack_unpack_round_trip(): void
    {
        $vector = [1.5, -2.25, 0.0, 3.14159];

        $unpacked = FloatVector::unpack(FloatVector::pack($vector));

        $this->assertCount(count($vector), $unpacked);
        foreach ($vector as $index => $value) {
            $this->assertEqualsWithDelta($value, $unpacked[$index], 0.00001);
        }
    }

    public function test_pack_produces_four_bytes_per_coordinate(): void
    {
        $packed = FloatVector::pack([1.0, 2.0, 3.0]);

        $this->assertSame(12, strlen($packed));
    }

    public function test_pack_rejects_an_empty_vector(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('empty vector');

        FloatVector::pack([]);
    }

    public function test_unpack_rejects_an_invalid_blob(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::unpack('not-a-float32-blob');
    }

    public function test_unpack_rejects_an_empty_blob(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FloatVector::unpack('');
    }

    public function test_pack_uses_little_endian_float32(): void
    {
        $this->assertSame('0000803f', bin2hex(FloatVector::pack([1.0])));
    }

    public function test_pack_accepts_integer_valued_coordinates(): void
    {
        $unpacked = FloatVector::unpack(FloatVector::pack([1, 2, 3]));

        $this->assertSame([1.0, 2.0, 3.0], $unpacked);
    }
}
