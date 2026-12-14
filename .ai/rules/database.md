---
paths:
  - 'database/**/*.php'
---

# Database

## Run PHPStan after every PHP change
After changing PHP in `app/`, `tests/`, `database/`, `routes/`, `bootstrap/` or `config/`, run `composer lint` and bring it back to green before finishing: PHPStan (Larastan) at level 6, with the Octane compatibility checks on.
Fix the reported cause. Never silence an error with `@phpstan-ignore`, an inline `@var`, a cast or an assert, and never widen a type to make it pass.

## Model hooks under WithoutModelEvents
Under `WithoutModelEvents` (as in seeders) or raw SQL writes, Eloquent `creating`/`saving` hooks do not run: any column derived by a model hook (e.g. a generated identifier or slug) must be set explicitly. Factories used for demonstration data must not leave a random Faker default masking a value meant to derive from the entity's name.
