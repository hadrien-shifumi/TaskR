---
paths:
  - '**/*'
---

# TaskR issue tracking

## When this rule applies
When the request explicitly concerns an existing TaskR issue (by URL, ULID, or an unambiguous reference), keep that issue informed at the start and end of the work session. Do not create comments or change issue statuses for unrelated work.

## Start of session: announce the planned work
Before starting the work, add one comment on the issue explaining:

- what will be done;
- the expected outcome for the user;
- the scope, including any important limitation or assumption.

Write in plain, functional language for a non-technical reader: focus on the need and the expected result, not on files, code, commands, or implementation details.

## End of session: report the outcome
Before ending the session, add one comment on the issue summarizing:

- what was actually done and the result for the user;
- the difficulties encountered and the solutions found;
- what remains to be done, if anything.

Keep the same non-technical, functional style. Be factual: never claim that something is finished or fixed unless it has been verified. If there were no difficulties, say so briefly.

## Completion and status
After posting the end-of-session comment, move the issue to a status in the `done` category only when the ticket is fully complete: its acceptance criteria are met and the required checks are green.

If there is any doubt about completion, the remaining scope, or the status to use, do not guess: ask the developer for confirmation before changing the status. If the work is not finished, leave the status unchanged and explain the remaining work in the end-of-session comment.
