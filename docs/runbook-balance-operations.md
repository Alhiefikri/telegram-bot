# Runbook: Balance operations — pauses, alerts, metrics, incidents

Applies to the Store Balance (IDR) and Customer USDT Balance (micro-USDT) subsystems. Every command below runs inside the application container/scheduler host; none of them takes money authority, deletes ledger/claim history or performs an automatic refund.

Roles used below: **Owner** (all operational controls, Admin Dashboard + per-action password where required), **Admin** (Admin Dashboard access; every Owner-only control still requires the per-action password), **Operator** (the human executing CLI commands, recorded as `--actor`). Since 2026-10-09 the Admin Dashboard is Owner/Admin-only: `finance` and `support` accounts receive 403 at `/admin` and cannot use the read-only views there.

## 1. Pause scopes

Pause state is one row per scope in `customer_usdt_funding_pauses` (presence = paused), owned by `CustomerUsdtFundingPolicyManager` and audited (`customer_usdt.funding_pause.created` / `.deleted`). In the Owner Dashboard, open **Pengaturan toko → Saldo & top-up → Top-up saldo USDT → Jeda layanan saat ada masalah**.

| Scope | Blocks | Never blocks |
| --- | --- | --- |
| `funding` | new USDT funding targets (reservation + confirmation) | settlement, late money, refund, reversal, reconciliation, delivery |
| `rail_bsc_usdt`, `rail_binance_pay` | new targets on that rail | other rails, money already observed |
| `spending` | new USDT checkout debits | credits, refunds, reconciliation |
| `delivery` | claiming/dispatching balance receipt messages (`usdt.top_up_receipt`, `usdt.refund_receipt`, `balance.top_up_receipt`) | the money effect and its durable effect row, operator alerts, every other Telegram family |

Delivery pause semantics: receipt effects stay `pending` with `attempts = 0`; nothing is resent and nothing is lost. On resume the same effect (same `effect_key`, no duplicate) is claimed and delivered. A claim refused while the pause is active records the bounded metric `outbound_delivery_outcome=skipped_paused` for both the IDR and USDT receipt pipelines (see §3).

Effective windows: funding/spending/rail pauses take effect inside the next availability check (the reservation transaction serializes on the policy row). The delivery pause is re-read on every claim, so it applies to already-running queue workers on their next claim.

Verify:

```bash
php artisan usdt-balance:metrics --json          # controls.pauses
php artisan tinker --execute="dump(app(App\\Services\\UsdtFunding\\CustomerUsdtFundingPolicyManager::class)->pauses());"
```

Break-glass (database unreachable through the Dashboard; bypasses the audit log, record the incident manually): `INSERT INTO customer_usdt_funding_pauses (scope, reason, paused_by_user_id, paused_at, created_at, updated_at) VALUES ('funding', '<reason>', NULL, now(), now(), now());` and `DELETE FROM customer_usdt_funding_pauses WHERE scope = 'funding';`.

## 2. Durable operational alerts

`ops:balance-alerts` (scheduled every 5 minutes) evaluates durable evidence, keeps one episode row per bounded `alert_key` in `balance_operations_alert_episodes`, and materializes one durable Telegram Outbound Effect (`admin.balance_operations_alert`) per new/changed episode against the configured admin chat. Delivery is retried and recovered by `telegram:recover-outbound`; a failed/unknown alert delivery is visible at **Admin → Telegram outbound effects**.

```bash
php artisan ops:balance-alerts --json          # evaluate now, print counts
php artisan telegram:recover-outbound --chunk=25 --queue=notifications
```

Manual evaluation is idempotent: running it twice does not duplicate an effect for the same episode + fingerprint. When no admin chat id is configured the episode still opens and `delivery_pending` counts it; configure the admin target, then re-run.

| Alert key | Severity | Trigger | First response |
| --- | --- | --- | --- |
| `reconciliation_drift` | critical | latest full reconciliation run has account findings | inspect the run findings, keep the drifted account frozen, follow §4.4 after repair |
| `reconciliation_receipt_collision` | critical | latest full run has receipt findings | §4.3 |
| `treasury_coverage` | critical | liability > 0 with missing/unavailable custody evidence, or unexplained variance | §4.2 |
| `reorg_loss_unresolved` | critical | `usdt_reorg_incidents` rows exist | §4.1 |
| `receipt_registry_conflict` | critical / warning | open `registry_conflict` reservations (critical) or receipts under review (warning) | §4.3 |
| `top_up_work_backlog` | warning > 10 min, critical > 30 min | oldest due preparation work | check BSC RPC reachability, `usdt-funding:recover` |
| `settlement_backlog` | warning > 10 min, critical > 30 min | oldest due settlement work | check RPC/rail readiness, then `usdt-funding:recover` |
| `outbound_backlog` | warning > 5 min, critical > 15 min | oldest non-terminal balance delivery effect | check Telegram delivery + `telegram:recover-outbound`; a `delivery` pause explains it |
| `restore_gate_open` | critical | `balance_restore_gates.state = 'open'` | §3 of the restore runbook |
| `delivery_paused` | warning | `delivery` pause row exists | confirm the pause is intentional |
| `account_frozen` | warning | any `frozen_reason` on a USDT account | §4.4 |

Time windows: evaluation every 5 minutes; thresholds as tabled; episode resolution notice is sent once when the condition clears.

## 3. Bounded metrics

```bash
php artisan usdt-balance:metrics --json                    # 60-minute window
php artisan usdt-balance:metrics --window-minutes=1440 --json
php artisan usdt-balance:metrics --prune-days=30 --json    # bounded retention prune (scheduled daily)
```

`counters` are append-only rows in `balance_operation_events` (`UPDATE` is rejected for every role; `DELETE` is reserved for the retention prune). Cardinality is closed by construction: metric/outcome come from `App\Enums\BalanceOperationMetric`, `bucket` is one of `lt_50ms`, `lt_250ms`, `lt_1s`, `lt_5s`, `gte_5s`, and no customer id, Telegram id, address, transaction hash or secret is ever stored. Recorded coverage: ledger mutation outcome, database lock retry (deadlock/serialization with a duration bucket), receipt claim outcome, funding reservation outcome, balance delivery outcome. `backlog`, `drift`, `coverage`, `conflict` and `controls` are read-only queries against the durable tables (no cache).

Instrumented retry seams: `CustomerUsdtBalanceLedger`, `ExternalMoneyReceiptClaims`, `CustomerUsdtFundingReservationService` and the operator-control services. Retries are recorded after the transaction ends, so a metrics insert can never participate in a money transaction.

## 4. Incident runbooks

### 4.1 Reorg incident (credited funding lost canonical evidence)

1. Confirm the customer account freeze is `usdt_reorg_incident:<id>` and that `usdt-balance:reconcile --json` reports `reorg_incident_count > 0` / alert `reorg_loss_unresolved`.
2. Do **not** delete ledger entries, receipts or resolutions, and do not debit the customer. The freeze is the protection.
3. Re-run the recovery sweep: `php artisan usdt-funding:recover --limit=25 --json` (re-derives canonical evidence, keeps original receipts).
4. Owner decision: request + password-confirm an authorized recovery case (U8 `UsdtReorgIncidentService`), which records `authorized_unresolved`; the loss stays visible as unresolved treasury exposure.
5. Reopening: `usdt-balance:unfreeze` refuses any account whose freeze reason starts with `usdt_reorg_incident:` or `usdt_receiver_reorg:`, that has an incident row, or whose Customer has durable receiver reorg evidence (including retired receivers). Scanner evidence keeps the hold before the monitor creates an incident and when a pre-existing drift freeze hides the reorg marker. The freeze is cleared only after the loss is resolved through the authorized process, never by clearing a string.

### 4.2 Treasury deficit / coverage shortfall

1. Alert `treasury_coverage` or `TREASURY verdict=deficit` from `usdt-balance:reconcile`.
2. Pause new exposure: `rail_bsc_usdt` (and `funding`) from the Dashboard.
3. Verify custody input: the treasury asset provider tag `usdt-treasury-asset-providers` must contain the approved adapter. An empty tag means *no custody evidence*, never zero assets.
4. Record audited bookkeeping for real movements: `php artisan usdt-balance:record-treasury-movement --direction=in|out --amount=<decimal USDT> --reference=<tx hash> --reason=<category> --actor=<operator>`.
5. Re-run `php artisan usdt-balance:reconcile --json`; the ledger is never repaired or auto-corrected. Escalate to the H1 custody decision owner.

### 4.3 Receipt collision (one external transfer claimed twice)

1. Detection: alert `receipt_registry_conflict`, `external_money_receipts.status = 'review'`, a `external_money_receipt_parent_claims` row under review, or a reservation with reason `registry_conflict`.
2. Pause `funding`. Never re-claim the same money to a second target and never convert a held receipt into a credit.
3. Inspect the reservation/receipt rows (`external_money_receipt_reservations`, `external_money_receipts`, `external_money_receipt_parent_claims`); the evidence is sanitized and append-only.
4. Resolve after review: `php artisan balance:resolve-money-receipt-reservation <id> --note="<review note>" --actor=<operator>`.
5. Confirm with a fresh full reconciliation run before resuming funding.

### 4.4 Frozen USDT account (drift or incident)

```bash
php artisan usdt-balance:unfreeze --customer=<id> --reason="drift repaired" --actor=<operator> --dry-run --json
php artisan usdt-balance:unfreeze --customer=<id> --reason="drift repaired" --actor=<operator> --json
```

The command locks the account row and re-inspects it: a remaining drift (`status=drift_remains`) or any receiver reorg marker/evidence or incident (`status=reorg_hold`) keeps the freeze. Only recognized `reconciliation_drift:<issue>` reasons are eligible; every other reason stays held (`status=unsupported_freeze`). Dry-run applies the same checks. A successful unfreeze clears only `frozen_reason` and writes audit action `usdt_balance.account_unfrozen`; projection balances, entries and receipts are never written.

### 4.5 Mistaken manual USDT credit

In **Kelola saldo**, find the Customer by Telegram ID and select **Reversal penuh** next to the original manual credit. Enter the reason, check the original credit and exact amount in the preview, then confirm with the Owner password. A reversal posts one debit linked to that credit. It does not delete history, cancel a funding invoice or return money to Binance or a blockchain address.

If the Customer has already spent enough that the full amount is unavailable, no partial debit is posted. Review the purchases and balance before any further action. When using the global **Belanja USDT** pause to contain a mistaken credit, leave the pause in place until the linked reversal and resulting balance are verified.

For delegated work, open **Kelola saldo → Usulan saldo dari agen**. Issue a short-lived token and pass it through the agent's secret store, not chat or a URL. A token submits proposals only; it does not grant a dashboard session, customer lookup, or permission to post. Revoke it when the agent no longer needs access. The Owner opens each proposal and confirms the exact transaction with the Owner password.

Agents submit `POST /api/agent/v1/balance-proposals` with `Authorization: Bearer <token>` and a UUID `Idempotency-Key`. Send `operation`, `telegram_id`, `currency` and `reason` as strings. For `credit`, also send an exact decimal string `amount` (integer for IDR). For `reversal`, send `source_id`, the **Referensi kredit asal** UUID from the Owner's adjustment history, not the numeric ledger entry. An identical retry returns the original proposal ID; reuse of the key for a different payload returns a conflict. A proposal ID confirms receipt of a proposal, not a balance change.

### 4.6 Customer balance corrections and Owner passkeys

Use **Kelola saldo** to enter a target balance for one currency. Before confirming, check the Customer, currency, existing balance, target, debit or credit, and reason. The correction records the difference in the ledger; it does not replace the existing balance history. If another transaction changes the balance after preview, review a new preview instead of confirming a stale one. Reverse a specific mistaken credit from its history when possible; a general correction does not mark that original credit as reversed.

Confirming a target-balance correction requires a registered Owner passkey. The Owner password still works for reversing a specific credit or adding credit; it cannot authorize a target-balance correction. A passkey approves that preview only; it does not replace the admin login or grant agents approval permissions. Open **Kelola saldo → Kelola passkey Owner** on the canonical HTTPS store domain:

1. On a computer with the Bitwarden extension unlocked, name the first passkey **Bitwarden** and select Bitwarden when the browser asks where to save it.
2. Open the same dashboard domain in Chrome on the phone. Name the second passkey **Google Password Manager** and select Google Password Manager in the credential picker. If prompted by Bitwarden, choose the browser or device option instead.
3. Verify each passkey separately. Either one can approve a correction; both are not required. If a device is missing, revoke its passkey from the dashboard. The Owner password lets you register a replacement, but does not bypass the correction requirement.

Provider names are labels. The browser controls where each private key is stored; register two credentials instead of importing or syncing the same credential into both providers.

## 5. Scheduled cadence (owner: this ticket)

| Command | Cadence |
| --- | --- |
| `usdt-balance:reconcile --limit=500 --json` | every 5 minutes, mutex 10 min |
| `usdt-balance:aggregate-accounting --limit=2000 --json` | every 5 minutes, mutex 10 min |
| `ops:balance-alerts --json` | every 5 minutes, mutex 10 min |
| `usdt-balance:metrics --prune-days=30 --json` | daily |
| `usdt-funding:recover --limit=25 --json` | every minute (unchanged, U6/U7) |
| `telegram:recover-outbound --chunk=25 --queue=notifications` | every minute (unchanged) |

A full-scope reconciliation sweep beyond the scheduled window is an explicit operator action:

```bash
php artisan usdt-balance:reconcile --limit=1000 --json
# continue with the printed cursors: --cursor= --receipt-cursor= --credit-cursor=
```

## 6. Shared-address BSC top-up (`bsc_shared`)

New Customer USDT top-ups use one shared BSC address, not one address per
Customer. The address is public and permanently claimed in the receiver
registry; the application never stores a private key.

Configure or rotate (Owner only; run inside the application container):

```bash
php artisan usdt-topup:shared-receiver \
  --address=0x<public-bsc-address> \
  --label="Top-up BSC" \
  --actor=owner@example.com

php artisan usdt-topup:shared-receiver --deactivate --actor=owner@example.com
```

Rules:

- Use a dedicated BSC address. The checkout receiver address and every
  Customer-exclusive deposit address are rejected by the permanent claim
  registry.
- Rotation deactivates the current row and registers a new address. History
  is retained; a rotated address is never reused.
- The invoice amount is exact and may carry a bounded micro-USDT suffix when
  another open invoice already holds the requested amount. The displayed total
  is the amount to send and the full amount is credited.
- The Customer must submit the transaction hash or a BscScan transaction link.
  The hash/link is a lookup hint only; settlement requires one successful USDT
  BEP20 Transfer to the snapshot address, the exact amount, the invoice window,
  canonical block facts and finalized confirmations.
- A second target submitting an already-claimed transfer is routed to manual
  review. Never credit the same `(chain, tx hash, log index)` twice.
- The `rail_bsc_usdt` pause covers both BSC rails (`bsc_usdt` history and
  `bsc_shared` new funding).

## 7. Limits

- SQLite/synchronous tests prove behavior, not PostgreSQL locking; only the disposable PostgreSQL lane does.
- The scheduled reconciliation covers one bounded window per facet; it is not a full-history scan on every tick.
- Delivery pause defers messages only; it never suppresses settlement, refund or alerting, and it never drops an effect.
- Alerts carry counts, run ids and scope names only — never customer identity, addresses, hashes or secrets.
