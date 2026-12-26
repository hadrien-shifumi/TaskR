<?php

namespace App\Knowledge\Vectors;

use InvalidArgumentException;

/**
 * float32 blob serialization for the vec0 virtual table ('f*' = little-endian
 * float32, the format sqlite-vec expects for float[] columns).
 */
class FloatVector
{
    /**
     * @param  array<int, float>  $vector
     */
    public static function pack(array $vector): string
    {
        if ($vector === []) {
            throw new InvalidArgumentException('Cannot pack an empty vector.');
        }

        return pack('f*', ...array_map('floatval', $vector));
    }

    /**
     * @return array<int, float>
     */
    public static function unpack(string $blob): array
    {
        $result = unpack('f*', $blob);

        if ($result === false) {
            throw new InvalidArgumentException('Invalid float32 blob.');
        }

        return array_values($result);
    }
}
