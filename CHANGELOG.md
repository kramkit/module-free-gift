# Release notes

## 2.2.0

- Added direct selection, decline and undo at checkout, with order summary refresh for standard and Hyvä checkouts. A shipping requirement change reloads checkout.
- Added a banner editor with four palettes, two layouts, a phone preview and four campaign placements.
- Added optional cart and purchase history ranking. Exposed banner settings and recommendation hints in GraphQL.
- Added fixed gift card denomination selection and store catalog checks. Expanded the rollback issuance test for a licensed Adobe Commerce store. Native issuance remains unverified.
- Added coverage for checkout, personalization, banners and quote processing time. Redeploy generated classes, static assets and their integrity hashes, then clear the Magento caches.

## 2.1.0

- Added a per-campaign choice between zero unit price and a 100% line discount for free gifts. Existing campaigns retain zero pricing.
- Added a shopper label, an accessible admin selector and the GraphQL option field `full_discount`.
- Accounted for the discount in order validation, invoicing, refunds, savings, margin and revenue. Covered fixed and dynamic bundles and separate shipping destinations.
- Cleared stale tax calculations and quote options when an open cart changes reward terms or loses eligibility.
- Added a rollback-only Adobe Commerce test for native gift card account issuance. Native issuance still requires verification on a licensed test store.

## 2.0.1

- Preserved Magento’s page cache context on the private gift offers and selection responses. The two endpoints keep their private, no-store policy on success and validation errors.
- Added regression tests for separate quotes, successful and rejected selections, and the normal vary-cookie handling of unrelated responses.
- Regenerate dependency injection classes during the upgrade. This patch needs no new database schema or storefront asset.

## 2.0.0

- Added visual All/Any groups with product attributes, cart contents, account age, previous orders, spend and prior purchases. Extended the preview with sample history and attributes.
- Added stable A/B assignments, unique eligible cart counts, selection and order conversion, recorded reward costs and estimated order margins.
- Added lifetime reward savings and order limits, short checkout reservations and a minimum margin check. Existing campaigns start with these controls disabled.
- Added fixed and dynamic bundles using catalog defaults, shared component limits, multi-address order checks and an optional native Commerce gift card adapter.
- Expanded the tests with concurrent workers, multi-address orders, transactional fixtures and repeatable benchmarks.

## 1.0.0

- Added campaign management with four starting offers, product lookup, scheduling, audience filters, a basket preview and order metrics.
- Added eight reward triggers, priority and exclusive groups, stock-aware distribution, price floors and per-item shipping controls.
- Added keyboard-accessible shopping controls, cart progress, countdowns, explicit paid-item confirmation, decline and restore actions.
- Added Magento price-rule and coupon gates, quote-to-order attribution, submission checks and GraphQL operations for guest and customer carts.
