# queues-demo

A minimal Laravel app for a meetup talk on **how queues and background jobs
work**. The live segment dispatches one job and watches the `jobs` table in a
DB client while a worker drains it.

- **Laravel** 13.17 · **PHP** 8.5 · **PostgreSQL**
- `QUEUE_CONNECTION=database` so the audience sees the real database queue
  driver (rows, reservation, row locking).
- `MAIL_MAILER=log` so "sending mail" just writes to
  `storage/logs/laravel.log` — no SMTP, nothing that can hang.

The whole demo is one job: [`app/Jobs/SendWelcomeEmail.php`](app/Jobs/SendWelcomeEmail.php).
Behaviour is driven by three `.env` toggles so you never edit code or switch
branches live (see [Demo toggles](#demo-toggles)).

---

## Setup

```bash
git clone <repo-url> queues-demo
cd queues-demo
composer install
cp .env.example .env
php artisan key:generate

# Point .env at your local Postgres, then create the database:
#   DB_HOST, DB_PORT, DB_USERNAME, DB_PASSWORD
createdb queues_demo          # or create it in your DB client

php artisan migrate --seed    # tables + exactly one user
```

The `jobs`, `job_batches`, and `failed_jobs` tables ship in the default Laravel
migrations, so `migrate` is all you need.

Keep two things open while presenting: a **DB client** on `queues_demo` and a
log tail: `tail -f storage/logs/laravel.log`.

---

## Walkthrough

### 1. The waiting row

Dispatch one job. It does not run — it becomes a row.

```text
$ php artisan tinker
>>> App\Jobs\SendWelcomeEmail::dispatch(App\Models\User::first());

$ select id, attempts, reserved_at from jobs;
 id | attempts | reserved_at
----+----------+-------------
  1 |        0 |
(1 row)
```

`attempts 0`, `reserved_at null` → queued, never touched.

### 2. The payload

The row carries everything the worker needs to run the job later.

```text
$ select payload from jobs;   -- (jsonb_pretty version shown)
{
    "displayName": "App\\Jobs\\SendWelcomeEmail",
    "maxTries": 3,
    "data": {
        "commandName": "App\\Jobs\\SendWelcomeEmail",
        "command": "O:25:...{s:4:\"user\";O:45:\"...ModelIdentifier\":...
                    s:5:\"class\";s:15:\"App\\Models\\User\";
                    s:2:\"id\";i:1; ...}"
    }
}
```

Note the job class and `maxTries: 3`. Because the job uses `SerializesModels`,
the user is stored as a **ModelIdentifier (class + id `1`)**, not the whole
row. The worker re-fetches the User when it runs.

### 3. Run, and vanish

Start a worker for exactly one job.

```text
$ php artisan queue:work --once
2026-06-26 00:24:48 App\Jobs\SendWelcomeEmail ... RUNNING
2026-06-26 00:24:48 App\Jobs\SendWelcomeEmail ... 32ms DONE

$ select count(*) from jobs;
 count
-------
     0          -- the row is gone the instant the job succeeds
```

Side effect proven in the log:

```text
$ tail -n 2 storage/logs/laravel.log
[2026-06-26 00:24:48] local.INFO: SendWelcomeEmail handled for user 1
Subject: Welcome aboard!     # MAIL_MAILER=log wrote the email here too
```

### 4. Failure and retries

Set `DEMO_FAIL=true` in `.env`. Now the job logs, then throws.

```text
# .env  →  DEMO_FAIL=true
$ php artisan tinker
>>> App\Jobs\SendWelcomeEmail::dispatch(App\Models\User::first());

$ php artisan queue:work --once      # run THREE times
... FAIL    # then:  select max(attempts) from jobs;  -> 1
... FAIL    #        select max(attempts) from jobs;  -> 2
... FAIL    # 3rd strike: row leaves jobs, lands in failed_jobs

$ select count(*) from jobs;          -> 0
$ select id, exception from failed_jobs;   -> 1 row (RuntimeException)
```

`public int $tries = 3` is why it took three runs. Put it back on the queue:

```text
$ php artisan queue:retry all   # failed_jobs -> 0, jobs -> 1 again
```

Set `DEMO_FAIL=false` when you're done.

### 5. The double-run (at-least-once)

> Fiddly and timing-sensitive — record this one rather than doing it live.

Set `DEMO_SLEEP=10` and `QUEUE_RETRY_AFTER=5` in `.env`. The job now takes
longer (10s) than `retry_after` (5s), so a second worker assumes it died and
runs it again.

```text
# .env  →  DEMO_SLEEP=10   QUEUE_RETRY_AFTER=5

# terminal A
$ php artisan queue:work
# terminal B
$ php artisan queue:work

# terminal C — dispatch once
$ php artisan tinker
>>> App\Jobs\SendWelcomeEmail::dispatch(App\Models\User::first());
```

```text
$ tail -f storage/logs/laravel.log
[..:..:01] local.INFO: SendWelcomeEmail handled for user 1   # worker A
[..:..:06] local.INFO: SendWelcomeEmail handled for user 1   # worker B, ~5s later
```

Two log lines for one dispatch. The lesson: `retry_after` must be longer than
your slowest job, and jobs should be idempotent — the queue guarantees
*at-least-once*, not *exactly-once*.

Reset the toggles (`DEMO_SLEEP=0`, `QUEUE_RETRY_AFTER=90`) afterwards.

---

## SQL cheat-sheet

Postgres, copy-paste while presenting:

```sql
-- 1. the waiting row
select id, attempts, reserved_at from jobs;

-- 2. the payload (raw, then pretty)
select payload from jobs;
select jsonb_pretty(payload::jsonb) from jobs;

-- 3. drained?
select count(*) from jobs;

-- 4. retries climbing, then the failure
select max(attempts) from jobs;
select id, exception from failed_jobs;

-- handy live reset
delete from jobs;
delete from failed_jobs;
```

---

## Reset between runs

```bash
composer demo:reset    # migrate:fresh --seed  +  queue:flush
```

Drops every table, re-migrates, re-seeds the single user, and clears failed
jobs — one clean slate per run.

---

## Demo toggles

All in `.env`; restart the worker after changing them.

| Var                 | Default | Effect                                                        |
| ------------------- | ------- | ------------------------------------------------------------- |
| `DEMO_FAIL`         | `false` | Job logs, then throws a `RuntimeException` (beat 4).          |
| `DEMO_SLEEP`        | `0`     | Job sleeps N seconds (beat 5).                                |
| `QUEUE_RETRY_AFTER` | `90`    | Seconds before a reserved job is retried. Set `5` for beat 5. |
