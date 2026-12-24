# KramKit Free Gift implementation plan

1. Build one deterministic campaign evaluator for the cart, the promotion preview and tests. Exclude reward lines from eligibility. Compute limits, priority, progress, prices and the next milestone on the server.
2. Add a merchant workspace with quick starts, validation, scheduling, targeting, duplication, preview and results based on placed orders.
3. Reconcile entitlements with separate, stock-checked quote lines. Preserve opt-outs and paid quantities. Require explicit selection for paid offers. Recheck at order placement and retain attribution.
4. Present available rewards, choice controls, progress and deadlines in accessible, store-scoped storefront components. Keep private state out of shared page caches.
5. Check the rules, install on a local Magento store, exercise cart changes and order conversion, review the interfaces, then build and inspect the distribution and merchant guide.
6. Evaluate store-scoped attributes and website purchase history only when requested. Match condition groups before allocating stock. Bind configurable terms and prices to paid consent.
7. Test a stable campaign split, unique eligible cart records, noncanceled order attribution and cost completeness. Serialize short reservations before payment and verify concurrent limit enforcement.
8. Check both bundle price types and separate delivery orders through Magento. Use a Commerce staging environment for native gift card fulfillment.
9. Preserve existing free campaigns and offer an opt-in full line discount. Verify payable amounts across tax settings, bundle components, delivery addresses, invoices and refunds. Account for savings once.

10. Refresh checkout after a gift change, preview optional banners, rank display options separately from allocation, validate fixed card amounts and measure the cart workflow.

## Campaign data

Campaigns use associative arrays with nested condition groups. The repository adds integer id, integer revision and UTC updated_at. Fields and defaults follow.

- name, title, description (plain text), enabled (0 or 1, default 0), priority (integer, lower first, default 10), stop (0 or 1), pool (optional exclusive group, first eligible wins), starts_at and ends_at (UTC Y-m-d H:i:s or empty), store_ids and group_ids (integer arrays, empty means all).
- trigger (cart, spend, quantity, per_sku, same, distinct, cheapest, most_expensive), threshold (positive numeric step, default 1), min_amount, max_amount, min_qty (nonnegative, 0 disables), include_skus, exclude_skus (string arrays), category_ids and exclude_category_ids (integer arrays), coupon (optional exact cart coupon), rule_id (0 or positive, optionally require a qualifying Magento cart price rule), countries (ISO two-letter strings), shipping_methods and payment_methods (string arrays).
- mode (auto, choose or all), gift_skus (ordered string array), units (integer per award, default 1), cap (max total units per campaign, default 5), per_sku_cap (0 disables), price_type (free, fixed, percent or amount), free_representation (zero by default or discount for free campaigns), value and floor (base currency except percent), free_shipping (0 or 1), label (short cart label), teaser (0 or 1, default 1), countdown (0 or 1, default 0).
- recommendation (off, cart or history) and banner (optional placement flags, image flag, palette, layout, eyebrow, headline, body and cta). Both features default to off.
- cart awards once. spend, quantity and distinct repeat per threshold of qualifying base subtotal, units or unique SKUs. per_sku repeats per SKU group. same repeats per SKU group using that same SKU as gift. cheapest and most_expensive award the cheapest or most expensive matching SKU per quantity threshold. auto assigns in SKU order, choose allows any combination, all gives units of each. Non-free prices always require opt-in. Amounts use the base currency. An empty inventory hides unavailable offers.
- conditions (optional nested All/Any groups), experiment (optional key, up to 48 letters, digits, hyphens or underscores), variant (A or B), allocation (integer percentage of traffic for A, 1–99, default 50).
- budget (lifetime base savings), order_cap (lifetime noncanceled reward orders), min_margin (estimated gross margin percentage). Zero disables each limit. The repository derives budget_currency from the selected stores.
