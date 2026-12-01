# Task reminder delivery operations

## Deployment and historical data

Apply only the additive migration after backing up the database:

    php artisan migrate --path=database/migrations/2026_11_14_000000_create_task_reminder_email_deliveries_table.php

The migration creates an empty email-delivery table. It does not backfill existing
notifications. Old task reminder emails have unknown outcomes and are never
silently resent. No changes are made to existing notifications, read states or
broadcasts. Deploy/restart workers with the new code after the migration.

New in-app notifications and their delivery rows are committed together, under a
short task lock with eligibility rechecked. The existing task-lifetime key
`task_due_3_days:{task_id}` is retained. Rescheduling a task does not create a new
reminder period; changing that policy requires a separate decision.

## Processes

- `sps:send-task-due-reminders`: remains scheduled at 08:00 Malaysia time; prepares
  pending student tasks due exactly three calendar days later and dispatches mail.
- `sps:retry-task-reminder-emails`: every five minutes; dispatches only due pending
  or retry delivery records. It never recreates notifications or enrolls old ones.
- Evening emotion reminders remain at 20:30, in-app only, with existing opt-in and
  user/date deduplication. They do not use the delivery table or email jobs.

Production should use the existing database queue (`QUEUE_CONNECTION=database`)
and a supervised worker, for example:

    php artisan queue:work --tries=1 --timeout=60

Keep the queue connection's `retry_after` greater than the worker timeout (the
existing database default is 90 seconds). The job also sets one try and a
60-second timeout. Multiple queued copies cannot send concurrently because each
must win a conditional database claim. A sync queue is supported for local testing
but sends inline; database queue workers are required for asynchronous delivery.

Run the scheduler locally with `php artisan schedule:work`. Production needs
`php artisan schedule:run` invoked every minute. No real sends are needed to test:
use `MAIL_MAILER=log` locally or the isolated test suite's in-memory array transport.
The log mailer writes personal/task details to logs and is not real email delivery.
SMTP credentials and an approved sender must be configured separately for real mail.

Manual checker/dispatcher commands:

    php artisan sps:send-task-due-reminders
    php artisan sps:retry-task-reminder-emails

## State and retry policy

One delivery row references each new notification. State is not exposed through
student views. A conditional SQL update claims `pending`/`retry`, increments the
attempt count, and stores a random claim token. There is no database transaction
or row lock held during network delivery. Only that token can finalize the result.

- `pending`: ready for the first worker attempt.
- `sending`: owned by one worker.
- `accepted`: a non-null mailer result confirms transport acceptance; never retried.
- `retry`: transport exception; retry after 5 minutes, then 30 minutes.
- `failed`: maximum of three attempts reached; operator review required.
- `uncertain`: unconfirmed result, unexpected send exception or claim older than
  15 minutes; never automatically resent. An original worker may still record a
  confirmed success using its unchanged token, but no new worker may take over.
- `cancelled`: invalid recipient, owner/role mismatch, completed task, changed due
  date, or the original deadline has arrived. The in-app notification stays intact.

Failures store reason codes, not email addresses, private notes or raw transport
exception text. Monitor failed queue jobs and delivery records in `failed` or
`uncertain`; command summaries alone are not an automated alerting system.

## External-delivery limits and recovery

Transport acceptance is not proof of inbox delivery or reading. Exactly-once
external email is not guaranteed by SMTP: a provider may accept a message and then
the connection may fail before the application receives confirmation. Retrying a
transport exception can therefore still duplicate that external message; retries
are bounded and delayed, not claimed to be exactly once.

A worker crash after acceptance but before database confirmation leaves an
uncertain record instead of automatic replay. Unexpected non-transport failures
are likewise held for review. To reconcile, first stop/confirm termination of the
original worker and inspect provider acceptance logs. If accepted, record that
confirmed outcome. Requeue only after explicit confirmation of non-acceptance and
rechecking eligibility, without resetting the attempt limit. There is deliberately
no automatic stale-claim release, historical backfill, or bulk resend command.
Ambiguous acceptance must remain uncertain. Operator-approved recovery requires
careful database administration; no web grant/retry controls are introduced here.

Retries use the current validated owner address and original represented due date.
Email copy includes the preparation date and does not claim that a delayed retry
is still three days before the deadline. Task edits/completion can race immediately
after the eligibility check; preventing that through a long network lock is
intentionally avoided. These checks minimize but cannot eliminate that tiny window.

SQLite tests cover conditional claims and reentrant contention, but cannot prove
real MySQL process-level locking, production provider behavior or timeout handling.
Rehearse those in a separate staging database before deployment. Do not run this
migration's rollback while delivery tracking is needed: it removes delivery state.
