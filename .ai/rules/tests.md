---
paths:
  - 'tests/**/*.php'
---

# Tests

## Run PHPStan after every PHP change
After changing PHP in `app/`, `tests/`, `database/`, `routes/`, `bootstrap/` or `config/`, run `composer lint` and bring it back to green before finishing: PHPStan (Larastan) at level 6, with the Octane compatibility checks on.
Fix the reported cause. Never silence an error with `@phpstan-ignore`, an inline `@var`, a cast or an assert, and never widen a type to make it pass.
A loosely typed test payload (Inertia page props, JSON answers) is narrowed with `asArray()` from `tests/Pest.php`.
