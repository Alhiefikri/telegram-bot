# Telegram outbound effect contract runbook

Issue #274 is the contract boundary for the Telegram outbound-effect
migration. The ledger is authoritative after the final migration; the old
claim columns are not rollback storage.

## Deployment order

1. Apply only the additive/expand migrations and deploy the compatible
   application code. It must materialize, claim,
   finalize, recover, and project migrated Telegram effects through
   `telegram_outbound_effects` only.
2. After the candidate passes internal and public smoke gates, drain or stop
   old workers, then run:

   ```sh
   php artisan telegram:outbound-contract --json
   php artisan telegram:recover-outbound --queue=telegram-outbound
   php artisan telegram:outbound-contract --strict
   ```

   `preflight_ready` must be true before the migration. A report with
   `missing_effects` or `unsafe_effects` is a blocker; resolve it by creating
   the correct ledger effect or recording the evidence as `unknown` or
   `manual_review`.
3. Run the migrations. The final contract migration drops only the old claim
   columns and their recovery indexes, after its preflight guard passes.
4. Restart long-lived queue workers after deployment:

   ```sh
   php artisan queue:restart
   ```

   Then verify application and queue health:

   ```sh
   php artisan ops:health --db --queue-schema --queue-depth
   php artisan telegram:outbound-contract --strict
   ```

The automatic release workflow applies the final contract only when the
operator explicitly dispatches with `apply_telegram_outbound_contract=true`,
after `scripts/backup-db.sh` creates an encrypted backup and verifies its
OpenPGP packet plus gzip readability. The release records the backup path,
SHA-256 checksum, and `contract-backup-verified.txt` marker in the release
artifact before any recovery or destructive migration. The backup encryption
configuration remains on the VPS; no GitHub token or backup secret is sent
through Actions.

The contract phase starts only after the candidate is healthy and public smoke
has passed. If the input remains false, the compatible candidate is released
with the legacy columns intact. If recovery or the strict preflight remains
blocked, the compatible candidate stays running with the legacy columns intact
for investigation; do not roll application code back after the destructive
contract migration starts.

The restart is required because queue workers are long-lived processes and do
not load the newly deployed application code until restarted.

## Point of no return

After `2026_08_18_000001_contract_telegram_outbound_effects` succeeds, the
legacy claim columns and indexes are gone. Do not restore them by resetting an
ambiguous effect to `pending`, and do not use a rollback migration. Preserve
the ledger row and its `unknown`/`manual_review` outcome; resolve it through
the operator review flow or restore the database from an approved backup.

Historical migrations that introduced the old columns remain in the repository
for reproducible fresh-install history. They are not runtime compatibility
artifacts after the contract migration.

## Dedicated receipt queue cutover (#651)

Receipt credential units, their ordered successors and the text fallback use
`telegram-receipts`, not `notifications`. The durable ledger and
`telegram:recover-outbound` remain the correctness owners; the cutover only
moves wakeups and persisted routing metadata.

1. Record the source queue depths before stopping anything:

   ```sh
   php artisan ops:check-queue-depth --queue=notifications --queue=telegram-receipts --include-reserved-and-delayed
   ```

2. Stop the notification worker gracefully and let its current job finish.
   Do not SIGKILL it. In the Compose runtime, stop
   `laravel-notification-worker:*`; the receipt worker is not started yet.
   If the previous release still serves receipts and payments from the old
   topology, stop `laravel-update-worker:*` after its current job finishes so
   a payment backlog cannot keep consuming default updates.
3. Run the dry run and inspect the counts:

   ```sh
   php artisan telegram:receipt-queue-cutover --from=notifications --dry-run --json
   ```

   `effects.matched` counts persisted receipt effects, and `queued.pending` /
   `queued.delayed` count the queued wakeups that would move. `queued.reserved`
   is reported, never stolen; those jobs belong to an in-flight worker.
4. Run the real cutover:

   ```sh
   php artisan telegram:receipt-queue-cutover --from=notifications --json
   ```

   The command rewrites only `receipt.credentials`, `receipt.order_actions` and
   `receipt.txt_download` metadata. Admin notices, email, payment proofs, Sales
   Proof and cleanup remain on `notifications`. Pending wakeups move atomically
   per payload and the destination queue is notified. A worker that crashes
   while holding a reserved job leaves that job recoverable by the source
   worker after `retry_after`; run the cutover again after the retry appears.
5. Start the new topology and restart long-lived workers:

   ```sh
   php artisan queue:restart
   php artisan ops:health --db --queue-schema --queue-depth --supervisor
   ```

   The supervised queues are `default`, `payments`, `telegram-receipts`,
   `notifications`, `telegram-outbound`, `telegram-broadcast`, `telegram-stock`,
   `binance-verification` and `suppliers`.

If a wakeup is lost, the receipt effect rows are still pending in PostgreSQL.
`telegram:recover-outbound` redispatches them through the type-based dispatcher,
which always routes receipt families to `telegram-receipts`. Recovery does not
pin sent receipts or interpret historical pin columns. Do not recreate receipt
content or resend an ambiguous unit by hand.

Rollback uses the same command in reverse while the receipt worker is stopped:

```sh
php artisan telegram:receipt-queue-cutover --from=telegram-receipts --to=notifications --dry-run
php artisan telegram:receipt-queue-cutover --from=telegram-receipts --to=notifications
```

Rollback moves wakeups and metadata only. It does not change a receipt's
delivery state, claim token, sequence or ambiguity record. Deploy the previous
application image before a rollback: the current dispatcher routes receipt
families by type and would keep sending them to `telegram-receipts` even after
the metadata is moved back.

## Automatic credential pin retirement (#668)

This is a production cutover **plan**, not a record of execution or deployment
authorization. #668 removes automatic receipt pins, the serialized
`App\Jobs\PinTelegramCredentialReceipt` class, its service, dedicated
`telegram-pins` worker and health requirement. There is no compatibility job
stub. Do not start the new code while retired payloads can still be consumed.

1. Before changing code, record ready, delayed, reserved and failed counts on
   every relevant queue connection, Redis database/prefix and database queue
   store. Inventory the retired class across all queues, not only
   `telegram-pins`; old/custom routing can leave payloads elsewhere. Record
   sanitized job IDs/UUIDs, source queue/connection and counts, never credential
   payloads. Preserve the receipt ledger and unrelated queue work.
2. Quiesce ingress and stop every old producer that can reach receipt delivery
   or pin dispatch, including old application instances, receipt workers,
   scheduler/manual recovery entry points and the dedicated `outbound-recovery`
   service. Wait for any already-running recovery child and application request
   to finish. Gracefully stop old workers that can produce or consume pin jobs,
   including `laravel-receipt-worker:*` and `laravel-pin-worker:*` in every
   replica, and any worker configured to consume their queues. Use the process
   manager's explicit stop with autorestart held off, not `queue:restart` alone.
   Keep the old code available until these processes and their in-flight jobs
   have exited; verify no old producer, recovery child or pin transport call
   remains. Do not SIGKILL an in-flight delivery to meet a rollout deadline.
   Supervisor `stopwaitsecs` must exceed the longest running job.
3. With that stop barrier held, inspect each candidate payload as JSON.
   Match the exact `data.commandName` value
   `App\Jobs\PinTelegramCredentialReceipt` and confirm the serialized command's
   class identity agrees; display names, queue names or substring matches alone
   are not deletion authority. Do not execute/unserialize a payload to inspect
   it. An undecodable or conflicting payload blocks its removal until reviewed.
   Freeze the reviewed set of exact payload bytes and database IDs/UUIDs.
4. Selectively remove only that reviewed retired class:
   - For Redis, remove matching exact payload members from each ready list
     (`queues:<queue>`), delayed sorted set (`queues:<queue>:delayed`) and
     reserved sorted set (`queues:<queue>:reserved`), using the actual runtime
     prefix and Redis database. Use exact-member list/sorted-set removals;
     preserve unrelated members and ready-list ordering. Reserved entries may
     be removed only after their owning processes are confirmed exited, never
     while an old worker or in-flight job can still acknowledge/release them.
   - For a database queue store, delete only reviewed `jobs` primary keys whose
     current payload still matches, including delayed and abandoned reserved
     rows after the same ownership barrier. Leave other jobs unchanged.
   - Inspect PostgreSQL `failed_jobs` across all queues/connections as well.
     Forget only the reviewed retired-class UUIDs (one `queue:forget <uuid>`
     per approved entry for the configured provider), or delete exact reviewed
     IDs with the same payload guard. Never retry the retired class.
   Re-inspect ready, delayed, reserved and failed storage under the same barrier
   and reconcile removed counts against the reviewed inventory. Unrelated job
   IDs/counts must remain accounted for. Any remaining retired payload or old
   process blocks activation.
5. Only then install/start the new code and topology, without a pin consumer.
   Resume ingress and the new recovery owner. Check
   `ops:health --db --queue-schema --queue-depth --supervisor` and the normal
   receipt/recovery flow under the release's approved verification procedure.
   Recovery must retain receipt ordering, pending redispatch, claim fencing,
   admin wakeup and unknown/manual-review behavior, without pin dispatch.

Never use `queue:clear`, `queue:flush`, a queue-wide delete, `FLUSHDB` or
`FLUSHALL` for this retirement. A named queue can contain unrelated jobs.
Do not modify `telegram_outbound_effects`, receipt state/claims/sequence,
message identity or ambiguity records to clean up jobs. Do not drop or reset
historical Order pin pointer/claim columns or their migrations, and do not
call `unpinChatMessage` or otherwise change existing Telegram pins. Authorized
List Order and Order detail access remain available without pinning.

[Laravel 13's queue lifecycle](https://github.com/laravel/docs/blob/13.x/queues.md)
confirms that `queue:restart` exits after the current job and Supervisor can
restart the worker; it is not a stop barrier. Its `queue:clear` operation
removes all jobs on the named queue and is unsuitable for this selective
retirement. Rolling back to pin-producing code would re-enable the retired
feature and requires a separate approved decision; the #651 routing rollback
above is not a pin-retirement rollback procedure.

## Runtime recovery contract

The dedicated `outbound-recovery` Compose service owns this sweep; the
scheduler does not launch it with `runInBackground`. It starts one child every
60 seconds with `--chunk=25 --queue=notifications --max-items=25
--max-seconds=40`. `max-items` bounds each recovery facet, and each facet uses
a rotating keyset cursor for fairness; the cursor is only a cache hint, so a
Redis restart cannot lose work. PostgreSQL statements have a 10-second session
timeout. Each stage is isolated: a failed stage is logged and the remaining
stages still run. At 50 seconds the supervisor sends SIGTERM and escalates to
SIGKILL after at most 2 seconds, keeping the child lifetime below the 60-second
cadence. Telegram API requests retain their explicit 10-second request and
3-second connect timeouts.

For an isolated one-shot run, use the bounded command:

```sh
php artisan telegram:recover-outbound --chunk=25 --queue=notifications --max-items=25 --max-seconds=40
```

The command requires `pcntl` for its hard 40-second alarm. Prefer the
supervised container for production operation so process-age/RSS observation,
the external deadline, heartbeat, and runtime alerts remain active.

The worker writes `storage/framework/telegram-outbound-recovery-heartbeat`
after a complete healthy pass or successful bounded progress. The
`ops:health --outbound-recovery-heartbeat=180` check measures liveness, not
complete stage coverage or delivery success. Each supervised child logs its
PID, age, and sampled/peak RSS; the supervisor sends SIGTERM at 50 seconds and
escalates to SIGKILL within 2 seconds. Do not run a second worker against the
same storage concurrently.

Unknown lease projection repair reads at most 25 candidates from
`telegram_outbound_effects_expired_projection_idx`. Its literal closed
predicate excludes terminal history and unrelated unknown effects, including
under generic PostgreSQL plans. Due-time and source-projection checks happen
after this bounded read. Missing, already-synchronized, and future-dated
sources advance fairly without being mutated; they remain discoverable after
cursor loss or later projection drift.

Recovery rechecks and locks the live ledger and source rows before repair.
Stock recipient repairs and one aggregate refresh per changed movement commit
atomically; repeated synchronized pages do not rewrite recipients or recount
their movements. The facet cursor is acknowledged only after successful
processing and any enclosing transaction commit. None of this changes an
unknown delivery into a retryable one.

The command first asks `TelegramOutboundEffectRecovery` to fence expired
`sending` leases as `unknown`. It then asks `ReceiptDeliveryPipeline` to
reconcile deterministic receipt groups whose children are already `sent` but
whose `orders.telegram_receipt_sent_at` marker is still null. That repair uses
the same completion rule as normal delivery and conditionally writes the
marker. The command's existing cleanup scan then applies normal eligibility
and queues the unique cleanup job; it never dispatches the receipt again.

It also asks `CheckoutInstructionDeliveryPipeline` to reconcile sent
checkout-instruction effects whose Order notification marker is still null.
The conditional repair copies the ledger chat, message identifier, and sent
timestamp before the cleanup scan; it never claims or redispatches the sent
effect. `unknown` and `manual_review` effects remain review-only.

It also asks `AdminOrderNotificationDeliveryPipeline` to reconcile sent
pending, paid, and expired Order-notification effects whose Order projection is
stale. The conditional repair restores the ledger timestamp and, for pending
notifications, the safe chat/message metadata without clearing an existing
cleanup marker. If explicit versions coexist, only the latest sent version
repairs the projection. It never claims or redispatches the already-sent effect.

It also asks `ManualPaymentProofDeliveryPipeline` to reconcile sent
manual payment-proof effects whose `payments.payment_proof_forwarded_at`
marker is still null. This projection repair is conditional and does not
claim or dispatch the sent proof effect.

It also asks `SalesProofDeliveryPipeline` to reconcile sent Sales Proof effects
whose matching `sales_proof_posts` projection is stale. The conditional repair
copies the ledger's message identifier, attempts, and sent timestamp without
claiming or dispatching the already-sent effect. `unknown` and `manual_review`
effects are not selected for this repair.

It also asks `AdminBroadcastDeliveryPipeline` to reconcile sent Admin
Broadcast recipient effects whose recipient snapshot or broadcast aggregate is
stale. The conditional repair restores `sent_at` and recalculates counts and
status without claiming or redispatching the sent effect; `unknown` and other
recipient outcomes remain independent.

It also asks `StockNotificationDeliveryPipeline` to synchronize stock
recipient projections for lease-recovered effects. The repair copies the
ledger attempt count and safe error text, refreshes the Inventory Movement
aggregate in one transaction, keeps `stock_notification_sent_at` null while
an unknown recipient remains unresolved, and never redispatches that effect.

After projection repair, recovery selects only due `pending` and
policy-retryable `failed` ledger rows and dispatches them through
`TelegramOutboundEffectDispatcher`. It also discovers committed source rows
whose deterministic effect is missing and redispatches recoverable Admin
Broadcast handoffs. A successful run reports both the dispatch count and any
leases moved to `unknown`.

An `unknown` row is an Ambiguous Telegram Delivery. Recovery must never reset
it to `pending` or silently send it again. `manual_review` is likewise not
dispatchable. A definite `failed` row is retried only when the family policy
allows it and its next-attempt time is due.

### Runtime supervision and alerts

The scheduler wrapper runs `php artisan ops:schedule-run`, not the unbounded
Laravel `schedule:run`. A file lock in `storage/framework/scheduler-cycle.lock`
rejects a second concurrent cycle sharing this storage. Command events registered
without `runInBackground()` receive priority slots in the same two-child pool;
Order/top-up expiry uses this priority. Priority means launch first, not finish
before every other task: Order expiry can perform BSC verification and Telegram
I/O. Mail/update recovery, maintenance and provider commands use ordinary slots.
A single slow expiry or maintenance task must not serially block all polling.
Two occupied slots still impose queue wait; the bound is not a zero-latency SLA.
The parent runs Laravel completion callbacks and
releases each overlap mutex without starting a separate `schedule:finish`.
Provider count/deadline limits, schedule frequencies and money authority remain
unchanged. More than two due commands wait for a slot without holding
their overlap mutex. A long full cycle can exceed one minute; inspect durations
and the existing 180-second liveness threshold under actual provider load.

`storage/framework/scheduler-heartbeat` measures loop liveness, not payment
success. The supervisor supplies `--cycle-id`; after draining the entire pool,
the runner writes that token to `storage/framework/scheduler-cycle-completed`.
Normally exited commands may return zero or the standard failure code one.
The wrapper accepts completion evidence only for its current token and only
without a new cgroup `memory.events` OOM-kill. A managed task failure still
returns a non-zero cycle exit and opens or retains the critical runtime episode;
advancing liveness does not resolve that alert. Only an entirely successful
cycle with no new OOM resolves it.

Preparation/completion callback failures, abnormal child exits, interrupted
cycles and failure to write completion evidence cannot refresh liveness after
a non-zero exit. Stale or foreign cycle tokens cannot substitute for completion.
OOM is checked before heartbeat or recovery, so a surviving parent cannot
resolve and immediately reopen the same incident. This separates completed
work attempts from successful business outcomes: provider HTTP 404 must remain
a failed lookup, not proof that a payment is unpaid. The earlier success-only
heartbeat incorrectly made these lookup failures block both rollout and rollback.

A local smoke used the actual bounded runner, one command exiting one, another
completing successfully, and the actual runtime-alert command with disposable
SQLite. Both tasks completed in a one-second cycle; the heartbeat advanced while
`scheduler_runtime_failure` remained `open` with `resolved_at = NULL`. This proves
liveness/alert separation, not live-provider availability or Telegram delivery.
SIGTERM/INT/QUIT stop every active child before releasing any overlap mutex and
the cycle lock. Only locks belonging to confirmed-stopped children are released,
without success/failure completion callbacks. This permits immediate recovery
instead of waiting for long legacy mutex TTLs after a controlled shutdown.
`RunBoundedSchedule::handleSignal()` returns false to Symfony so its immediate
exit cannot bypass cleanup. Process tests cover all three signals for priority
and ordinary tasks, including children ignoring SIGTERM; locks remain held while
children are alive and become available only after they stop. `SIGKILL` cannot
run cleanup: overlap mutexes then expire and the interrupted-cycle marker remains.

Earlier pool validation used the actual Laravel scheduler and 12 synthetic
commands, each retaining 64 MiB for four seconds, with network disabled,
384 MiB RAM, no swap and 0.35 CPU. The unbounded control exited 137 with
`OOMKilled=true` and no completed task. The bounded command completed all 12,
ran foreground recovery first, observed at most two tasks concurrently, exited
zero in 59.20 seconds and peaked at 305.45 MiB with zero cgroup OOM events.
This is a resource/lifecycle smoke, not production throughput or live-provider
qualification. Before the priority-slot refinement, a latency smoke loaded actual `routes/console.php` with
disposable SQLite and replaced only selected task payloads: two expiry commands,
a three-second slow provider, a fast provider, five-second mail recovery and the
next recovery task. Both cases used 384 MiB, no swap, 0.35 CPU and no network.
The control retained the earlier serial-mail flag; the pooled-mail case used
that iteration's registration. All six tasks completed in both cases, at most two were
active, and neither cgroup recorded OOM.

| Single-run observation | Serial-mail control | Pooled mail |
| --- | ---: | ---: |
| First provider start after cycle start, seconds | 17.50 | 10.08 |
| Full cycle, seconds | 20.92 | 17.92 |
| Peak cgroup memory, MiB | 233.72 | 271.07 |

In that earlier pooled-mail case, both expiries finished before polling and the
next recovery started while slow mail was still running. The priority-slot
refinement removes that expiry completion barrier as well.

Latest priority-pool smoke: two expiry tasks were registered after four ordinary
tasks, with a ten-second slow expiry, a three-second provider and five-second
mail task. At 384 MiB, no swap and 0.35 CPU, all six completed with at most two
active children, exit zero, zero OOM events, 214.93 MiB peak memory and a
20.42-second full cycle. The first provider began at 7.68 seconds while expiry
continued until 15.52 seconds; the next recovery began at 17.70 seconds while
mail continued until 20.40 seconds. PHP bootstrap and throttling are included.
These are single fixture runs, not production latency distributions or an SLA.

Completed targeted regression batches covered 720 unique cases; after the final
priority/shutdown refinement, 37 scheduler cases and 149 integration cases were
rechecked. The initial combined invocation exceeded its 300-second command
deadline, so verification was split into completed batches. No full-suite,
PostgreSQL race, live-provider or production-rollout claim is implied.

Regression coverage: `BoundedSchedulerTest`, `BoundedSchedulerSafetyTest`,
`BoundedSchedulerProcessTest`, `SchedulerIsolationTest`, `SchedulerLoopTest`,
`SchedulerOomRecoveryTest` and `BalanceOperationsAlertTest`. OOM recovery tests
cover alert-persistence retries, stable counters and counter reset after container
recreation. Isolation tests retain actual schedule policy
with fixture child payloads; transaction suites separately verify real payment,
expiry, stock, top-up and delivery behavior.

Buyer expiry notifications retain an explicit per-Order terminal failure:
`telegram_expired_order_notification_failed_at` and
`telegram_expired_order_notification_failure_code=recipient_unavailable`.
Only Telegram HTTP 403 with the known blocked-user/deactivated-user descriptions
sets this state. It never fills `telegram_expired_order_notified_at`, changes
money/stock/order status, or blocks notifications for a future Order. The expiry
sweep excludes these failed deliveries instead of retrying an unreachable
recipient every minute. Other 403 descriptions and temporary failures remain
errors with retryable claims. The two nullable columns are an additive migration;
there is no destructive outbound-contract operation.

`ExpiredNotificationFailureTest` covers blocked/deactivated recipients, delivery
recovery after a temporary failure, unknown 403 refusal and isolation between
recipients; it is also in the PostgreSQL release lane. A disposable SQLite runtime
smoke ran two real expiry commands with HTTP-boundary fixtures: both exited zero,
made two total send attempts, retained an explicit unsent terminal failure for
the blocked recipient and recorded successful delivery only for the other one.

KlikQRIS reconciliation failure logs include `diagnostic_code` and `http_status`.
`KlikQrisStatusResponseException::diagnosticCode()` exposes only HTTP status or
allowlisted validation reasons, never arbitrary exception text, provider payload,
credential or QR URL. Invalid responses still fail closed: these diagnostics do
not authorize expiry, payment confirmation or fulfillment.

The recovery child distinguishes complete healthy stage coverage (exit 0),
successful bounded progress with coverage still incomplete (exit 2), and no
admitted progress (exit 3). Stage failures return 1; deadline expiry returns
124. Coverage accumulates across clean bounded invocations, but failures,
interruption, stale coverage, or a changed stage set invalidate it. A partial
invocation is not evidence that all stages recovered.

The container opens `telegram_recovery_runtime_failure` after two unresolved
failures. Partial progress refreshes liveness without resetting that failure
count or closing the episode. Two complete healthy coverage passes establish
stability before resolution; a failure or interruption resets that evidence.
Runtime resolution messages say the episode closed rather than prefixing the
old failure summary with “Kondisi pulih”. Inspect
`storage/framework/telegram-outbound-recovery-failures` for unresolved failures.
The worker's `--once` command returns success for child exits 0/2; direct
callers of `telegram:recover-outbound` must handle exit 2 as progress, not as a
fully healthy pass. The deferred contract-migration script accepts progress
but still requires its strict ledger-safety check before migrating.

Backlog monitoring uses `telegram_outbound_effects_balance_backlog_idx` for
the six balance-notification families in pending/failed states. It merges at
most one oldest candidate per family and retains an exact count, including
non-retryable failed effects. Age still affects severity and current evidence,
but an age-only change does not create another alert. Runtime episode closures
and other alert messages remain immutable delivery snapshots.

Both new PostgreSQL indexes are partial and built concurrently by the
2026-12-03 migrations. Apply them through the normal release migration path;
do not run recovery, clear cursors, or resend unknown effects to install them.

The production release gate verifies the recovery container's image and waits
for its liveness heartbeat before accepting a candidate. Rollback to a
release without this service retains the older health contract. A Redis-to-
database rollback stops the recovery producer alongside app and scheduler
before checking that the Redis queue is empty.

Local Docker validation for issue #570 used an isolated PostgreSQL/Redis stack
with 2,000 pending effects and the actual scheduler/recovery entrypoints at
384 MiB and 0.35 CPU each. Four recovery sweeps finished successfully in
3.646–4.924 seconds and enqueued 100 notifications (25 per sweep). Over a
185-second observation window, sampled memory peaked at 55.87 MiB for recovery
and 307.5 MiB for scheduler; both containers reported `OOMKilled=false` and
`RestartCount=0`. The scheduler fixture lacked Pakasir credentials and logged
Pakasir reconciliation failures, so this is not evidence of a fully configured
production scheduler. A separate runtime smoke verified one durable alert
effect across repeated OOM/non-zero signals, SIGKILL escalation for a child
ignoring SIGTERM, and failed health checks for both stale heartbeats.

Both liveness checks can be exercised together:

```sh
php artisan ops:health --scheduler-heartbeat=180 --outbound-recovery-heartbeat=180
```

After a production rollout, preserve before/after evidence from the actual
containers. Check that scheduler and recovery logs contain no recurring
`Killed`, non-zero scheduler exits, or over-deadline child terminations, and
that inspect reports no scheduler OOM kill:

```sh
docker compose logs --since=1h scheduler outbound-recovery
docker inspect $(docker compose ps -q scheduler outbound-recovery) \
  --format '{{.Name}} OOMKilled={{.State.OOMKilled}} Memory={{.HostConfig.Memory}} RestartCount={{.RestartCount}}'
```

### Ready-effect query pressure (#662)

`RecoverTelegramOutboundEffects::dispatch_ready_effects` previously unioned
unlimited family queries before applying its global ID cursor and page limit.
The family index excluded terminal history, but PostgreSQL still read the
entire ready backlog and sorted it to return one small page.
`TelegramOutboundRecoveryPage::loadUnion()` now applies the same ID cursor,
ordering and limit inside each disjoint family, then merges with the original
global ordering and limit. For F families and page size L, the merge receives
at most F × L candidates. The first L rows of the global order cannot require
more than L rows from any one family.

This bounds merge input, not every possible physical index visit: future-due
rows, exhausted attempts and blocked receipt predecessors can still require
filtering within a family. Keep the existing dispatch-family partial index
and retry predicate aligned. No index migration, retention, polling change,
extra concurrency or checkout admission restriction accompanies this fix.

Local PostgreSQL 16 fixture, 28 October 2026, 10:30:53–10:31:22 WIB:
720,000 thirty-day-old terminal stock effects (`sold_out_stale`) plus 40,000
ready effects each for Sakurupiah checkout instructions, credential receipts
and paid Admin notifications. These are synthetic owners/ages, not a breakdown
of production backlog. The database container had a one-CPU/896-MiB cap.
Both paths used the actual protocol predicates and the same 25-row page.

| Single-run measurement | Original outer-limit query | Family-limited query |
| --- | ---: | ---: |
| Ready rows read by relation scans | 120,000 | 27 |
| Relation-scan shared buffer hits + reads | 4,150 | 36 |
| PostgreSQL EXPLAIN ANALYZE execution, ms | 159.522 | 0.224 |
| Page query wall time, ms | 168.44 | 8.55 |
| PHP peak allocated memory, MiB | 14 | 14 |

The original query used bitmap heap scans; the fix used ordered
`telegram_outbound_effects_dispatch_family_idx` scans. Terminal-history rows
were not read by either ready-page plan. With a second connection holding
100 paid-notification effect row locks and a 200-ms lock timeout, the original
and fixed plans took 158.546 and 0.293 ms respectively; neither page acquired
row locks. These are single local runs with a warmed fixture, not production
percentiles or a PostgreSQL peak-memory measurement.

Actual `telegram:recover-outbound --max-items=25 --max-seconds=40` bootstrap
smoke on that large fixture, with the same held locks, exited zero:
`completed cleanly: dispatched=25`. Wall time was 324.62 ms, with 37 SQL calls
and 159.69 ms summed SQL time; its full dispatch-family union took 49.44 ms.
A subsequent actual manual-QRIS `OrderCheckoutService::checkout()` took
115.04 ms, created one pending-payment Order and Payment for Rp18,000, and
reserved one Product unit. PHP peak allocation for the combined smoke was
16 MiB under a 128-MiB PHP limit. Queue handoffs were captured and stray HTTP
was prohibited; no real provider payment or Telegram delivery was attempted.

`TelegramOutboundRecoveryPageTest` covers global order, advancing past each
family's first page, wraparound, lost volatile cursor, due/terminal/attempt
eligibility, receipt predecessor blocking and an actual PostgreSQL plan over
30,000 ready effects. Existing claim/fencing, receipt, lifecycle and recovery
worker tests cover delivery authority separately. Cursor loss can rediscover
an effect but cannot authorize a second claim. Unknown/manual-review states
remain unchanged; the patch never removes or resets durable obligations.
Provider reconciliation and supplier financial work keep their existing
queues, scheduler slots and resource limits.

At 10:36:49 WIB, an actual PHP 8.4/Redis bootstrap smoke on the same fixture
ran in a 384-MiB/0.35-CPU container, with a separate disposable Redis instance
capped at 128 MiB/96 MiB managed data. Recovery queued 17 outbound and eight
receipt jobs. After clearing only that disposable Redis instance to simulate
loss of jobs, unique locks and the cursor, another sweep restored the same
25-job page and cursor from PostgreSQL. Both sweeps exited zero (826.03 and
167.95 ms); PHP peak allocation was 16 MiB. This proves lost-wakeup recovery,
not execution or live delivery of those queued fixture jobs.

Observed regression batches: 148 outbound cases (147 passed, one
PostgreSQL-only skip in SQLite), 144 checkout/Sakurupiah/supplier/USDT cases
passed, all four paging cases passed on PostgreSQL, and three existing
PostgreSQL claim/fencing races passed. Targeted Pint and LSP diagnostics passed.

#### Production attribution and bounded follow-up

Nonprivileged SSH sampling on VM-0-7-ubuntu at 10:26:36 WIB showed 841 MiB
swap used, interval I/O wait 42–52%, PostgreSQL 103.88% CPU/465.8 MiB and
outbound recovery 7.34% CPU/74.58 MiB. Root filesystem usage was 86% with
5.4 GiB available. At 10:27:30, inspected app/database/scheduler/recovery
containers reported no current OOM kill and zero restarts. Host checkout
identity was `1a46d9e7`; that is not proof of the running image revision.

The owning query is background ready-effect discovery. Its avoidable reads
can compete for shared database CPU/I/O; these samples do not establish a
checkout lock wait or explain `InvalidCheckout`. The reported failures began
after the OOM deployment; the local query fix does not prove that deployment
caused them or close #660/#661/#663.

The audit had no host `psql` and no published database port. It did not execute
inside production containers, read secrets, use sudo, inspect kernel history,
or obtain fresh query deltas/backlog ownership/age/checkout-wait samples.
Those production attribution checks remain open. Through an approved
read-only database connection:

1. Record server timestamp and `pg_stat_statements_info.stats_reset`; capture
   calls, total execution time, rows and block reads for selected recovery
   query IDs twice over a stated interval. Compare deltas, never cumulative
   mean/total values as current rates. Do not reset statistics.
2. In read-only transactions with a two-second statement timeout and 200-ms
   lock timeout, sample at most 1,000 rows per ledger state using its state
   index. Classify only that sample's effect type and creation-age range.
   State its sampling bias; do not extrapolate it as the backlog breakdown.
3. Inspect a non-executing EXPLAIN for the exact family/cursor/due predicate.
   Use ANALYZE only for a separately bounded read probe, not an unbounded
   category aggregate. Stop on timeout and change the probe before retrying.
4. Correlate recovery wall times with timestamped active checkout latency and
   lock-wait samples, provider-reconciliation progress, receipt handoffs and
   supplier financial progress. Preserve existing money/delivery authority.

Do not delete failed/unknown/payment history, reset caches/stats, run
`VACUUM FULL`, build production indexes, migrate, deploy or inspect CI/CD
without the corresponding explicit approval. Retention needs a separate
design and authorization.

### Admin Broadcast handoff

Admin Broadcast uses the documented deferred-materialization exception in
[ADR-0007](adr/0007-telegram-outbound-effects.md). A committed broadcast with
`recipients_materialized_at` still null is owed audience and recipient-effect
materialization, even if `queue_dispatched_at` is already set. Recovery
redispatches it through the same locked `telegram-broadcast` queue boundary as
the original request. The worker materializes recipient and locale snapshots
in idempotent chunks and sets the materialization marker only after the pass
completes.

### Manual Delivery Review

Use the admin Telegram Outbound Effect review screen for `unknown` and
`manual_review` rows. The operator may:

1. mark the existing effect `sent` after verifying it in Telegram and entering
   a positive integer message identifier; this sends no Telegram request and
   records audit evidence; or
2. acknowledge duplicate risk and create an explicit resend version; the
   original ambiguous row remains unchanged and the new effect is dispatched
   through the normal family adapter.

Do not copy claim tokens, credentials, QR media, raw Telegram payloads, or
customer delivery content into an incident note or command output.

## Release evidence

The race, deletion-boundary, preflight, and suite results for this contract are
recorded in
[`docs/telegram-outbound-effect-issue-299-evidence.md`](telegram-outbound-effect-issue-299-evidence.md).
The architecture ownership and scope boundary are recorded in
[`docs/telegram-outbound-effect-architecture.md`](telegram-outbound-effect-architecture.md).
