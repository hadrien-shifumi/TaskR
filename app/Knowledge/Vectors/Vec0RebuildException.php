<?php

namespace App\Knowledge\Vectors;

/**
 * Raised when a vec0 rebuild cannot proceed safely: wrong database driver,
 * missing extension, unreadable table or a dimension mismatch the operator
 * did not explicitly accept. The console command renders the message as-is
 * and exits with FAILURE — these are expected, actionable refusals, not bugs.
 */
class Vec0RebuildException extends \RuntimeException {}
