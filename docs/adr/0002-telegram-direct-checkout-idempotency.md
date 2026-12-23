# Telegram direct checkout idempotency

## Status

Accepted — 2026-07-21

## Decision

Direct purchase callbacks in the Store Bot reuse the existing `orders.checkout_key` mechanism and now derive that key from the customer, chat, prompt message ID, and normalized checkout intent.

Store Bot checkout starts from one Product Detail selection. The buyer chooses the quantity before paying. The checkout key includes the Product and the selection revision, and new payment selectors retain the originating detail's key so the first completed checkout from that revision wins.

The Telegram callback router acquires a short cache lock for the checkout intent. Checkout uses an isolated, single-line `telegram_direct` Cart created in the Order transaction. It never reads or edits the Customer's active Cart. Old Cart checkout callbacks require the buyer to reopen Product Detail; QRIS retry and manual fallback bind to the original Product revision, quantity, and quote.

Product Detail separates the stable `quantityToken` for `−`/`+` from the rotating `interactionToken` used by payment and other revision-bound controls. Distinct quantity-tap updates accumulate within one browsing session; duplicate delivery of an update remains deduplicated by the ingress/replay guard. Every quantity transition rotates the payment revision, so an earlier payment button cannot buy the revised quantity. Entering custom input, returning from it, reopening the Product, or clearing/expiring the selection invalidates earlier quantity controls. Existing checkout-key and per-chat serialization rules remain unchanged.

## Consequences

- Repeated delivery of one quantity-tap update is idempotent; distinct taps accumulate. Repeated checkout callbacks still reuse the same checkout attempt.
- A new checkout prompt still creates a fresh intent, so users can order again after a previous transaction.
- Old buttons from a previous prompt no longer create a new order after the user has moved on, which is deliberate.
- The Web Storefront flow is unchanged.
- The Customer API cannot use a Telegram prompt identity, so `POST /api/v1/orders` derives its namespaced `orders.checkout_key` from a durable claim instead; see [ADR-0025](0025-api-order-idempotency-claims.md). Both channels share the same canonical `OrderCheckoutService` and compete safely for money and stock, but their keys never collide (the bot key is a 64-character HMAC hex, the API key starts with `api-`).
