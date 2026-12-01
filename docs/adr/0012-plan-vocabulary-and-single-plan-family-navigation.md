# Plan vocabulary and single-Plan family navigation

## Status

Accepted - 2026-09-26; discovery marker updated 2026-09-30; Back navigation revised 2026-10-08

## Decision

Customer-facing Product Family discovery names one **Product option** a
**Plan**:

- The Store Bot catalog labels a multi-option family with its Plan total and a
  compact forward affordance (`🎬 Netflix ▸ 3 Plan »` / `▸ 3 Plans »` for English).
  The number is the family's total Plan count, not the available count; button
  colour already carries availability.
- A family whose options are all sold out keeps its existing sold-out label.
- A family with exactly one public Product option uses that Product's name and
  icon for discovery, keeps its stock label (`📦 Spotify · Stok 5` / `Habis`),
  and submits `product:<id>` carrying the origin token of the list it was
  rendered from, so pressing it opens that Product Detail and never renders a
  one-item Plan list screen. The Web Storefront family-card list also displays
  the Product name.
- The default public sort follows Admin family `sort_order` ascending before
  pagination, with name and ID as stable tie-breakers. Sales and availability
  do not override the family order. Families precede standalone Products,
  whose availability ordering is unchanged; explicit sort modes are unchanged.
- The Plan list screen and the Web Storefront family page use the same
  vocabulary (`Pilih Plan`, `Choose a plan for`, `N Plan`).
- In the Telegram Plan list, an optional per-Product button label (up to 20
  characters) replaces the button number, not the Plan name in the message.
  The labeled button uses the effective Product icon with a Unicode fallback.
  Short buttons can share a row; wider labels get their own row. Clearing the
  field restores the original numbered button. Product IDs and availability
  styles stay unchanged.

Domain language is unchanged: `CONTEXT.md` keeps **Product Family** and
**Product option** as the entities, and `Plan` is only the customer-facing name
for a Product option. `Product ID` remains the identity submitted to cart,
checkout, order, inventory, waitlist, and delivery.

## Consequences

- The one-Plan shortcut is decided at the discovery entry
  (`TelegramCatalogIntents::entryKeyboard()`), so catalogue, category, and
  search listings share it without rendering a Plan list. The entry carries
  that list's origin token into the Product Detail selection (`originToken`),
  and `detail:back` restores the same list instead of the category list.
- Pressing a one-Plan family behaves like a standalone Product entry: Back from
  Product Detail returns to the list the entry was pressed in, including a
  sold-out detail, whose back button reuses `family:list:1:o<token>`. An entry
  without an origin token — deep link, price-change notification, or broadcast
  call to action — keeps the product's category list, which is also restored
  when the origin token is no longer current. Multi-Plan families keep the
  origin-preserving family flow, and their Plan list back button carries the
  same token.
- Committed Product Family changes invalidate the cached catalog projection,
  including Admin ordering edits. Order and OrderItem changes still invalidate
  the projection so paid sold-unit displays refresh.
- `/start family_<id>` still opens the Plan list, including for a one-Plan
  family, because the link explicitly targets the family.
- `catalog.family.button_plans` replaces
  `catalog.family.button_options_available`; every locale must carry the new
  key because `telegram:translation-audit` validates the union of catalog keys
  and placeholder parity against English.
