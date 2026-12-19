# KlikQRIS Sandbox Validation Runbook

This runbook validates KlikQRIS sandbox checkout behavior only. Passing this sandbox runbook does not authorize production enablement, production credentials, production traffic, or a production deployment.

## 1. Confirm worktree and branch

Run from the feature worktree for the sandbox integration:

```bash
git status --short --branch
```

Expected operator checks:

- Worktree path is the intended sandbox validation worktree.
- Branch is the intended non-production feature branch.
- No production deploy workflow is being triggered by this runbook.

## 2. Required environment variable names

Confirm the non-production `.env` contains only the small runtime and
credential set below. Do not print, paste, screenshot, or commit the values.

- `APP_ENV`
- `APP_URL`
- `APP_KEY`
- `TELEGRAM_BOT_TOKEN`
- `KLIKQRIS_SANDBOX_API_KEY`
- `KLIKQRIS_SANDBOX_MERCHANT_ID`

The sandbox endpoint, callback path, 15-minute QRIS expiry, transport budgets,
and enablement rule are pinned in application configuration. Sandbox enablement
is derived from `APP_ENV=local` or `testing`; no KlikQRIS feature switch or URL
variable belongs in `.env`.

## 3. Confirm the Telegram bot is the testing bot

Before refreshing Docker or creating a checkout, confirm the configured Telegram bot username is the LhieStore Testing Bot without printing the token.

Safe confirmation pattern:

1. Read only the token label from `.env`, not the value.
2. Use an operator-approved local secret lookup or Telegram bot metadata check that does not echo `TELEGRAM_BOT_TOKEN`.
3. Record only the observed bot username and timestamp in the evidence table.

Required result: the bot username is the testing bot. If the bot is not the testing bot, stop.

## 4. Confirm non-production environment

Before any local Docker refresh, confirm:

- `APP_ENV` is not `production`.
- The configured bot is the LhieStore Testing Bot.
- KlikQRIS variables are sandbox labels, not production labels.
- This runbook is not being used as production authorization.

If any check is uncertain, stop.

## 5. Temporary tunnel callback URL pattern

Use a temporary non-production HTTPS tunnel URL for sandbox callbacks. The
initial local validation uses ngrok forwarding to the Docker web port `8000`.
Cloudflare Tunnel remains an acceptable alternative.

Expected callback URL pattern:

```text
https://<temporary-non-production-tunnel-host>/api/webhook/klikqris/sandbox
```

Do not paste tunnel credentials or private dashboard material into evidence.

## 6. KlikQRIS dashboard settings

Use the Pulse sandbox merchant and key. The app sends `callback_url` with
`POST https://klikqris.com/api/pulse/sandbox/create`, derived from the public
HTTPS `APP_URL`. Pulse does not use the PG dashboard's global callback URL.
Use a fresh sandbox checkout; existing PG invoices are not converted to Pulse.

## 7. Refresh local Docker only after gates pass

Do not execute these commands until `.env` has been verified as non-production and points to the LhieStore Testing Bot.

```bash
docker compose -p telegram-bot-prod up -d --build --remove-orphans
docker compose -p telegram-bot-prod ps
```

Then run these exact health checks:

```bash
docker compose -p telegram-bot-prod exec -T app php artisan ops:health --db --queue-schema --queue-depth --supervisor
docker compose -p telegram-bot-prod exec -T scheduler php artisan ops:health --scheduler-heartbeat=180
```

If any command shows production environment, production bot, or unexpected stack/project names, stop.

## 8. Create checkout in Telegram

Using only the LhieStore Testing Bot:

1. Start a new disposable cart.
2. Choose KlikQRIS sandbox checkout.
3. Confirm a QRIS checkout is created.
4. Capture the payment UUID or merchant reference for local validation.

Run local validation with labels-only output:

```bash
docker compose -p telegram-bot-prod exec -T app php artisan klikqris:validate-sandbox '<payment-uuid-or-merchant-ref>' --create
```

Expected output includes payment UUID, merchant reference hash, normalized status, total display, and expiry. It must not include API keys, merchant IDs, signatures, QR URL query secrets, raw QR base64, or full provider payloads.

## 9. Simulate payment in KlikQRIS dashboard

Open the sandbox simulator for this Pulse transaction and enable the webhook
option. Do not paste transaction signatures into terminal output, issue
comments, commits, reports, or chat.

Verify that the simulator reports HTTP 200 and that the local payment is paid
before forcing any manual reconciliation. A 200 alone does not prove settlement.
For a separate reconciliation check, run:

```bash
docker compose -p telegram-bot-prod exec -T app php artisan klikqris:validate-sandbox '<payment-uuid-or-merchant-ref>' --reconcile
```

Expected result: authoritative status processing validates the exact `provider=klikqris` payment row and marks the order paid according to application lifecycle rules.

## 10. Required scenarios

Validate and record evidence for each scenario:

1. Initial sandbox checkout creates a payable QR.
2. QR is displayed and readable.
3. Display nominal equals the provider `total_amount`.
4. Dashboard simulation triggers a webhook.
5. Authoritative status marks the order paid once.
6. Telegram receipt is sent once.
7. Duplicate webhook is idempotent.
8. No-webhook reconciliation applies authoritative status.
9. Expired QR becomes unpayable and a fresh transaction is created.
10. Create/status transport outage does not create a duplicate transaction.
11. Fake callback and nominal mismatch cannot mark a payment paid.
12. Storefront/admin observability is correct and secret-safe.

## 11. Evidence table

| Scenario | Timestamp | Payment UUID | Merchant ref hash | Result | Notes |
| --- | --- | --- | --- | --- | --- |
| 1. Initial checkout creates QRIS | 2026-08-08T02:17:42Z | redacted | redacted | PASS | Testing Bot checkout created a payable KlikQRIS sandbox payment. |
| 2. QR is readable | 2026-08-08T02:17:42Z | redacted | redacted | PASS | PNG reference decoded successfully; QR bytes and payload were not retained. |
| 3. Exact provider total display | 2026-08-08T02:17:42Z | redacted | redacted | PASS | Display preserved the exact provider total representation. |
| 4. Paid webhook | 2026-08-08T03:35:04Z | redacted | redacted | PASS | Sandbox simulator callback was received and acknowledged. |
| 5. Authoritative paid lifecycle | 2026-08-08T03:35:07Z | redacted | redacted | PASS | Authoritative `SUCCESS` resulted in one paid order/payment and one sale movement. |
| 6. Exactly-once receipt | 2026-08-08T02:30:00Z | redacted | redacted | PASS | One receipt marker was recorded. |
| 7. Duplicate webhook | 2026-08-08T02:31:29Z | redacted | redacted | PASS | Duplicate delivery remained idempotent with no second sale or receipt. |
| 8. No-webhook reconciliation | 2026-08-08T03:38:08Z | redacted | redacted | PASS | Reconciliation used authoritative status after callback delivery was unavailable. |
| 9. Expiry and fresh transaction | 2026-08-08T03:50:47Z | redacted | redacted | PASS | Expired payment became unpayable; the next checkout used a distinct transaction. |
| 10. Create/status outage recovery | 2026-08-08T12:13:42Z | redacted | redacted | PASS | Recovery reused status, created no duplicate provider transaction, and produced no fulfillment effects. |
| 11. Fake callback/amount mismatch | 2026-08-08T03:51:08Z | redacted | redacted | PASS | Invalid callback signals left the target payment and order pending. |
| 12. Storefront/admin observability | 2026-08-08T12:41:41Z | redacted | redacted | PASS | Provider total display was exact and secret-sensitive fields were omitted. |

The final 12/12 qualification evidence from issue #197 and its follow-up is preserved in [the sanitized sandbox results](klikqris-sandbox-results-2026-08-08.md). The result records labels, timestamps, bounded hashes, and outcomes only; it does not contain credentials, signatures, QR base64, or raw provider payloads.

## 12. Production authorization

This runbook is for sandbox validation only. Passing every step does not authorize production credentials, production bot usage, production mode, production rollout, production deployment, or production payment enablement.

### Pulse Live cutover

Apply the payment and top-up migration before configuring `KLIKQRIS_PULSE_LIVE_API_KEY` and `KLIKQRIS_PULSE_LIVE_MERCHANT_ID` together in the backend. Keep `KLIKQRIS_PRODUCTION_API_KEY` and `KLIKQRIS_PRODUCTION_MERCHANT_ID` for existing PG transactions and PG reporting. If KlikQRIS is already the selected provider, restarting with the complete Pulse pair switches new QRIS invoices and top-ups to Pulse. Deploy with the pair unset if the cutover is scheduled separately.

Pulse sends paid notifications to `/api/webhook/klikqris`. Checkout, manual status checks, and reconciliation share a rolling limit of 25 outbound Pulse requests per minute in the production Redis cache. Keep that cache shared across workers and instances that use the same public egress IP. Other applications sharing that IP must fit within the provider's combined 30-request limit.

After authorizing the cutover, verify a small controlled top-up and an order paid by scanning the QR directly in Telegram: match the provider total, confirm exactly one credit or sale, and confirm receipt and delivery of the test product credentials. If new Pulse transactions must be paused, select another ready provider in the Admin Dashboard and keep both credential pairs available so existing invoices can finish reconciliation.
