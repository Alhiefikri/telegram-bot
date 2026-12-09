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
- New top-ups keep the selected amount without a uniqueness suffix. Any
  configured application fee remains separate. Checkout amount allocation
  retains its existing rules and avoids known shared top-up amounts.
- The Customer sends the exact amount to the shared address and submits the
  transaction hash or a BscScan transaction link. The hash/link is only a
  lookup hint.
- The settlement verifies one successful USDT BEP20 Transfer to the snapshot
  address, the frozen invoice window, canonical block facts, minimum
  confirmations and finalized-block rules. New invoices require the exact
  payable amount inside the invoice window. Even an exact transfer awaits an
  Owner's independent attribution and password confirmation. Previously issued
  invoices keep their original amount and settlement terms.
- The global external-money receipt registry claims the `(chain, tx hash, log
  index)` identity once. A second target submitting the same transfer is
  routed to manual review, never credited twice.
- Owner review can resolve a finalized transfer held for an ambiguous amount,
  but not a TXID submitted against another target or a competing receipt claim.
  Unverifiable transfers never credit a balance.

## Consequences

- The rail does not prove that the Customer owns the sending wallet. The
  first Customer to submit a public transaction hash could claim a transfer
  made by someone else. For new invoices, neither a matching amount nor a
  public hash authorizes an automatic credit.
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
