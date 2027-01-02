---
paths:
  - 'app/**/*.php'
  - 'bootstrap/**/*.php'
  - 'config/**/*.php'
  - 'database/**/*.php'
  - 'routes/**/*.php'
  - 'tests/**/*.php'
---

# TDD

## Red/green loop for every behavior change
Every behavior change (feature, bug fix) follows the red/green loop detailed in `.opencode/skills/tdd/SKILL.md`, no exception:

1. **Describe the expected behavior precisely before coding**: restate the spec as a numbered list of test cases, one per acceptance criterion, including edge cases and rejections.
2. **Write the tests first, then run them: they must fail (red).** A test that passes the moment it is written proves nothing — strengthen it until it is red. Never write implementation before the red step.
3. **Implement** the minimum code that makes the tests pass.
4. **Re-run the tests and loop**: while any test is red, fix the implementation and re-run. When a test fails, fix the code; edit the test only when the test itself is wrong, and say so explicitly.

Never claim a behavior is done without an observed green run.

## Guardrails
- **Tests derive from the spec before implementation, never after the fact.** Write every test from the spec's acceptance criteria (or the bug report) before any implementation code exists — never from reading the code, and never after the implementation to confirm what it already does. A test written to confirm existing code proves nothing, even green. If no spec exists yet, write it first: a numbered list of acceptance criteria is enough.
- **TDD does not exempt from diff review on risky changes.** A green run never replaces reviewing the diff. On risky changes (migrations, auth and permissions, data deletion, concurrency, infrastructure and config), review the full diff before claiming done, on top of the green run.

## During the loop: unit and feature tests only
Each iteration runs only the Unit and Feature suites, on the narrowest set covering the change (`php artisan test --compact <path>`, or `composer test` for the full Unit+Feature suites). The Browser (E2E) suite is never part of the loop: it is too slow and would make each iteration take too long.

## End of session: E2E final gate
Once Unit and Feature are green, run the E2E suite once, at the end of the session only: `composer test:e2e`. If it is red, go back to the loop — fix the cause, re-run Unit and Feature until green, then re-run `composer test:e2e` — and repeat until the E2E gate is green.
