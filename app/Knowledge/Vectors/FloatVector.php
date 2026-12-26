<?php

namespace App\Knowledge\Vectors;

use InvalidArgumentException;

/**
 * float32 blob serialization for the vec0 virtual table ('g*' = little-endian
 * float32, the format sqlite-vec expects for float[] columns).
 */
class FloatVector
{
    /**
     * @param  array<int, float>  $vector
     */
    public static function pack(array $vector): string
    {
        VectorValidator::validate($vector);

        return pack('g*', ...array_map('floatval', $vector));
    }

    /**
     * @return array<int, float>
     */
    public static function unpack(string $blob): array
    {
        if ($blob === '' || strlen($blob) % 4 !== 0) {
            throw new InvalidArgumentException('Invalid float32 blob length.');
        }

        $result = unpack('g*', $blob);

        if ($result === false) {
            throw new InvalidArgumentException('Invalid float32 blob.');
        }

        return array_values($result);
    }
}
