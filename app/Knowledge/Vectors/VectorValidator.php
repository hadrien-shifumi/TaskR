<?php

namespace App\Knowledge\Vectors;

use InvalidArgumentException;

class VectorValidator
{
    /** @param  array<int, float>  $vector */
    public static function validate(array $vector, ?int $expectedDimensions = null): void
    {
        if ($vector === []) {
            throw new InvalidArgumentException('Cannot use an empty vector.');
        }

        if ($expectedDimensions !== null && count($vector) !== $expectedDimensions) {
            throw new InvalidArgumentException(
                "Vector dimension mismatch: expected {$expectedDimensions}, got ".count($vector).'.'
            );
        }

        foreach ($vector as $coordinate) {
            if (! is_finite($coordinate)) {
                throw new InvalidArgumentException('Vector coordinates must be finite; NaN and INF are not allowed.');
            }
        }
    }
}
