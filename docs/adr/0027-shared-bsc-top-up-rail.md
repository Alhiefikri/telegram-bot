# 0027 — Shared-address BSC USDT top-up rail

Status: accepted (2026-10-19)

## Context

The H0-v1 USDT funding design used one exclusive BSC address per Customer.
That remains the strongest ownership attribution model, but production has no
approved receiver provisioner and manual registration does not scale to the
store's customer base. The legacy `bsc_usdt` rail therefore cannot be offered
to most Customers.

The checkout rail already uses one shared address with a unique amount. That
pattern is unsafe for top-ups by itself: a transfer carries no Customer
identity, so amount matching can collide or be claimed by the wrong Customer.
The Owner explicitly chose a shared-address top-up flow with a Customer-submitted
transaction hash, provided the system verifies the chain evidence and never
credits the same transfer twice.

## Decision

Add a new `bsc_shared` rail:

- One active shared BSC address is stored in `usdt_shared_top_up_receivers`.
  Dedicated addresses retain a permanent `shared_top_up` claim. As explicitly
  authorized by the Owner on 2026-10-29, an active, verified BSC USDT checkout
  receiver can also serve top-ups by referencing its existing immutable
  `checkout` claim. Customer-exclusive deposit bindings remain isolated.
- New top-ups reserve the exact payable amount with the checkout allocator
  under the shared payment-setting lock. When the selected amount plus fee is
  occupied, the allocator tries 0.001-USDT increments. The increment is
  credited to the Customer; the configured application fee stays separate.
  Recent invoices remain reserved for the existing 24-hour lookback.
- The Customer sends the displayed amount to the shared address. Bounded
  finalized-log discovery searches the invoice window for an exact match.
  A transaction hash or BscScan link remains an optional lookup hint.
  Existing invoices without the discovery snapshot flag still require a hint.
- The settlement verifies one successful USDT BEP20 Transfer to the snapshot
  address, the frozen invoice window, canonical block facts, minimum
  confirmations and finalized-block rules. New auto-settlement invoices credit
  only when finalized-log discovery identifies a single exact transfer, the
  receipt independently verifies it in the invoice window, and no competing
  binding or receipt claim exists. An exact hash alone is not auto-settlement
  authority. Older invoices retain their original settlement terms. Exceptions
  remain in Owner review or unresolved.
- The global external-money receipt registry claims the `(chain, tx hash, log
  index)` identity once. A second target submitting the same transfer is
  routed to manual review, never credited twice.
- Multiple discovered transfers require review. Owner review cannot use a
  TXID bound to another target or a competing receipt claim. Unverifiable
  transfers never credit a balance.

## Consequences

- The rail does not prove that the Customer owns the sending wallet. The
  first Customer to submit a public transaction hash could claim a transfer
  made by someone else. New automatic credits use a reserved, immutable
  invoice and independent chain discovery rather than first hash submission.
- One shared address concentrates custody. The application stores only the
  public address and no key material; the Owner remains responsible for
  custody, monitoring and withdrawals.
- Selecting the checkout address is explicit, not an automatic fallback or
  retargeting rule. Rotating checkout does not rewrite existing top-up
  instructions or history; the Owner must configure the intended shared address.
- The legacy `bsc_usdt` rail and its historical rows remain readable; new
  funding intents use `bsc_shared`.
- The release-readiness report still treats primary BSC activation as NO-GO
  until the H1 custody/legal/provenance/treasury evidence is qualified. This
  decision changes the rail shape, not that gate.
