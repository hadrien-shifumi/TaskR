<?php

namespace App\Knowledge\Vectors;

/**
 * Outcome of a vec0 rebuild, rendered by the console command.
 */
readonly class Vec0RebuildResult
{
    public function __construct(
        public int $dimensions,
        public bool $tableCreated,
        public bool $dimensionsChanged,
        public ?int $previousDimensions,
        public int $backfilled,
        public int $purgedOrphans,
        public int $purgedIncompatibleJson,
        public int $rejected,
    ) {}
}
