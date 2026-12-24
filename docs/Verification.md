# Verification

The local target used Magento Open Source 2.4.9 and PHP 8.4. Test with your installed theme, carriers, tax settings and third-party checkout modules before release.

## Standalone checks

Run from the module directory.

```sh
php Test/Engine.php
php Test/Conditions.php
php Test/GiftCard.php
php Test/Recommendations.php
node Test/Frontend/banner-render.test.js
node Test/Frontend/checkout-sync.test.js
node Test/Frontend/summary-quantity.test.js
node Test/Frontend/offers.test.js
node Test/Adminhtml/conditions.test.js
node Test/Adminhtml/banner.test.js
php Test/Load.php
```

The evaluator tests cover thresholds, caps, context gates, tier priority, available stock, duplicate-SKU groups, same-product awards, prices and preferences. The JavaScript fixtures check safe rendering, locked product previews, shared loading, banner actions, checkout choices and order summary refresh.

## Private cart responses

From the Magento root with the module installed, run the focused integration test using the development dependencies.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/bootstrap.php app/code/KramKit/FreeGift/Test/Integration/CartResponseTest.php
```

The test renders Magento JSON results for two independent quote fixtures, a rejected update and an accepted update. It verifies the page cache plugin leaves those responses alone and continues to process an unrelated response. It uses test doubles for the shopping session and gift writes.

For a browser check, open a public page in a new guest session with Full Page Cache enabled. Allow all local requests, wait for the gift panel and revisit the same URL. On a store view that sets `X-Magento-Vary`, verify the offers request preserves the value and the next document request sends it. Views using the default context may need no vary cookie. Check `X-Magento-Cache-Debug` where available. If another response resets the cookie, inspect the sequence of background requests.

Both `kramkitgift/cart/offers` and `kramkitgift/cart/update` must respond with private, no-store JSON. Keep the form key and shopping session checks enabled. Never cache cart JSON at a reverse proxy or CDN. The response metadata is scoped to these endpoints and leaves public HTML, customer transitions and other Magento responses under their existing cache policies.

## Magento integration checks

Use a disposable Magento installation with a single local database connection, Inventory Management, a guest customer group, flat-rate shipping and two enabled, individually purchasable simple products. Pick whole-currency prices, sufficient stock and no conflicting gift campaigns. Replace the sample paths and SKUs with real fixtures. The cart script creates temporary data in a rolled-back database transaction. Avoid running it against a shared production store.

```sh
export KRAMKIT_MAGENTO_ROOT=/path/to/magento
export KRAMKIT_TEST_DB=disposable
export KRAMKIT_STORE=1
export KRAMKIT_PAID_SKU=NOTEBOOK
export KRAMKIT_GIFT_SKU=POUCH
php Test/Integration/cart.php
php Test/Integration/audience.php
php Test/Integration/advanced.php
php Test/Integration/graphql.php
php Test/Integration/recommendations.php
php Test/Integration/experience.php
php Test/Integration/load.php
php Test/Integration/admin.php index
php Test/Integration/admin.php edit
```

To test variant filtering, set `KRAMKIT_CONFIGURABLE_SKU` to an enabled parent with a salable child. Set `KRAMKIT_SOLD_OUT_SKU` to a child of that parent with no stock. Repeat the checks for each store view.

To exercise stored product attribute values, set `KRAMKIT_TEST_ATTRIBUTE` to an attribute and value present on the paid fixture, such as `finish=17`, then repeat the advanced test. The customer-history test creates synthetic account and purchase records and rolls them back. The GraphQL test runs the schema and query processor in the GraphQL area, using a local guest context and a synthetic customer context. It tests selection and rejects access from the other context. It does not issue access tokens.

## Local acceptance record

- Magento validated the declarative schema and all module XML files. The admin library, editor, banner builder, display controls and gift card status panel rendered. The product finder returned an exact SKU first.
- Two local store views passed cart checks including same-SKU isolation, persistent choices, coupon and price-rule eligibility, shipping controls, invalid quantities, stale prices, order conversion, canceled-order exclusion and stock filtering.
- The original Hyvä Default and Luma guest sessions each showed a reward preview, accepted a keyboard selection and displayed a 0.00 reward next to a 15.00 purchased item. The Luma per-item flat rate stayed at 5.00 with free reward shipping enabled.
- A guest GraphQL cart accepted a selection and returned separate 15.00 and 0.00 rows. A nonexistent masked cart was rejected. The version 2 integration checks also executed guest and customer queries and selections, including ownership checks in both directions.
- Offline checkout with order email suppressed was exercised in rolled-back transactions. One order totaled 20.00 for a 15.00 purchase and 5.00 shipping. Another totaled 37.50 after adding an explicitly selected 17.50 promotional item. Both produced the expected campaign attribution.
- The version 2 checks exercised a scoped product attribute, nested conditions, previous orders, stable guest assignment, unique cart reporting, known and missing costs, and repeated use of a limited campaign.
- Fixed-price and dynamic-price bundle orders retained the paid component and paid bundle alongside the reward. A simulated stock reduction removed the gift tree. Both the catalog fixtures and orders were rolled back.
- Magento prepared and placed two offline delivery orders. Only the qualifying destination received the gift. Attempts to duplicate the gift or assign it without enough paid units were rejected before placement.
- Two checkout workers contended for the final available savings and order slot in separate runs. Each contender was rejected while the first held its reservation. Both a normal return and an exception released the reservation.

The 2.2 guest checkout tests used two options on both Hyvä and Luma. The product in the cart moved from second to first with a recommendation badge. The category banner opened the choices. Selecting the other SKU and saving at checkout persisted across refresh. Declining reduced the item count to one. Undo and reselection returned it to two. Hyvä showed 50.00 less 35.00 for a total of 15.00. Luma showed an estimated 15.00. The Luma header and expanded summary both changed from one item to two and back to one. Both themes updated in place on the shipping step. On the Luma payment step, saving and declining preserved the synthetic address, flat rate, offline payment method and 20.00 total with shipping. After reselection, the saved quote contained two lines, a 35.00 discount and 20.00 due. Luma's item list remained collapsed during this check. The browser test stopped before order submission.

The optional standalone checkout hook and panel were checked with the installed block and frontend plugin registry. Its custom checkout was disabled in the store and was not exercised end to end. Redeploy static files and their integrity records together before checking the checkout scripts.

Browser testing focused on the guest selection path. The current storefront fixture separately verifies bundle contents as plain text. Test signed-in browser sessions, other currencies, alternative tax configurations, assistive technology, separate inventory sources and other carriers on the target store. Native Commerce gift card issuance requires a Commerce installation.

### Full discount acceptance

The Hyvä Default and Luma guest carts each showed a 15.00 purchase and a 35.00 gift with the label **Free gift · 100% off**. Both showed a 50.00 subtotal and a 35.00 discount after refresh. Hyvä showed 15.00 due before shipping. Luma showed 20.00 including 5.00 shipping. Both guest quotes and the test campaign were removed.

The 2.1 tests exercised 15.00 of paid merchandise, a native 20% discount on that item, a 35.00 gift and 5.00 shipping. The quote, order, invoice and credit memo each totaled 17.00. The gift used 35.00 of budget and contributed zero revenue. The checks included reload, repeated recalculation, switching back to zero price, refusal of inconsistent amounts, and margin and order limits. Both fixed and dynamic bundles passed the full-discount order and invoice calculation checks. Only the qualifying shipping destination received the discount.

A temporary 20% product tax rate was also exercised with tax after discounts. Process-local test settings covered both catalog price bases with both discount tax bases. The payable amount remained 17.00. Run separate tests for tax before discounts and other tax, destination, currency or rounding rules used in production.

### Native gift card status

The local Magento Open Source 2.4.9 installation returned exit 77 for both the prerequisite and issuance commands. It lacks Magento_GiftCard and Magento_GiftCardAccount. No native gift card account was issued. Resume on an isolated Adobe Commerce store with both modules enabled, blocked outbound delivery and a disposable code pool. Follow [Native gift card rewards](GiftCards.md) to verify a new account, its balance, the order link and rollback for both representations.

## Optional offline checkout test

Run this only in an isolated test store with **Check / Money order** and per-item Flat Rate enabled, no outbound integrations, no conflicting offers, a single local database and the fixture variables above. The test uses a US sample address and expects tax-exclusive base prices. It submits a free and a half-price reward through Magento quote management with the order email flag disabled. It rolls back each transaction and checks that the test cart and order are gone. Database sequences can advance during these tests.

```sh
KRAMKIT_OFFLINE_CHECKOUT=isolated php Test/Integration/order.php
```

Run the following checks separately in the same isolated environment. The cost fixture temporarily sets both unit costs to 1 in the transaction. Choose a purchase price high enough to meet a 10% margin after both costs. The delivery test requires Magento Multishipping. It invokes Magento’s order preparation and placement services for a two-address quote and suppresses order email. The bundle fixture requires two stock-managed products.

```sh
KRAMKIT_OFFLINE_CHECKOUT=isolated KRAMKIT_COST_FIXTURE=isolated php Test/Integration/order.php
KRAMKIT_OFFLINE_CHECKOUT=isolated php Test/Integration/bundle.php
KRAMKIT_OFFLINE_CHECKOUT=isolated php Test/Integration/deliveries.php
```

### Discount and tax fixtures

Use the same isolation, a flat rate, base currency, a tax-free shipping service and two simple products with prices accurate to two decimals. The test sets each product cost to 1, creates a native 20% cart rule, registers an offline invoice and refunds it. All changes run in a rollback transaction. The optional tax flag creates a temporary product tax class and US rate for the gift. Use a US origin and tax after discounts for that case. Run each command separately.

```sh
export KRAMKIT_OFFLINE_CHECKOUT=isolated
php Test/Integration/discount.php
KRAMKIT_GIFT_TAX=1 php Test/Integration/discount.php
KRAMKIT_FULL_DISCOUNT=1 php Test/Integration/bundle.php
KRAMKIT_FULL_DISCOUNT=1 php Test/Integration/deliveries.php
```

## Concurrent reservations

The concurrency test requires CLI process creation and two independent connections to the same disposable database. It creates short-lived committed campaigns with an unmatched qualifying SKU, tests pending reservations with simulated order placement callbacks, and removes its own holds and campaigns in a cleanup block. It does not submit a payment. Do not run it in a live store.

```sh
KRAMKIT_CONCURRENCY=isolated php Test/Integration/concurrency.php
```
