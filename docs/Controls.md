# Audiences, limits and experiments

## Build a customer segment

Use **Condition groups** to combine All and Any logic. The basket must pass the campaign’s usual product filters, schedule and trigger as well as these groups. With All at the top level, the following two groups describe a returning customer buying an eligible item.

| Group | Relationship | Rules |
| --- | --- | --- |
| Customer | All | At least one previous order and at least 30 days since the most recent order |
| Current basket | Any | A paid line has a selected SKU or a selected product attribute value |

Cart subtotal, quantity and distinct SKU conditions consider the paid cart before cart discounts. The trigger separately applies the campaign’s SKU and category filters. A configurable purchase exposes the parent and selected variant SKUs. Current categories are taken from the visible paid product. Use uppercase country codes and the stored attribute values, including numeric option IDs for dropdowns. Eligible attributes are visible merchant-defined text, yes/no, dropdown and multi-select fields. A removed or unsupported attribute prevents the campaign from matching.

Purchase and account history require a signed-in shopper. A guest has unknown history, so a rule for zero previous orders applies only to signed-in shoppers with no qualifying orders. History is scoped to the current website and excludes canceled orders. Spend sums grand totals less refunded amounts for orders in the store’s current base currency. Order counts include other currencies. Product history skips reward rows and children of rewards. Historical categories reflect current catalog assignments. Days use complete 24-hour intervals in UTC.

## Control spend and profitability

Under **Limits and experiments**, set any combination of the following controls. Zero turns off the corresponding check.

| Control | What it measures | Example |
| --- | --- | --- |
| Lifetime savings budget | Sum of catalog base prices less reward revenue after discounts across reward orders and pending reservations | A 500 budget funds up to 25 rewards saving 20 each. |
| Lifetime reward order limit | Noncanceled orders containing the campaign’s rewards, plus pending orders | A limit of 50 allows 50 orders even if a customer takes several gifts in each. |
| Minimum estimated cart margin | Merchandise revenue after discounts less the cost of all paid and reward units, divided by merchandise revenue | With 100 net merchandise revenue and total cost of 72, the margin is 28%. |

A free gift with a regular value of 35 uses 35 of the savings budget and earns zero reward revenue in either representation. A dynamic bundle consumes its value once even when several components carry discounts. Paid-line discounts still reduce the order’s estimated profit.

A savings budget requires one base currency across selected stores. A campaign that previously accrued spend in a different currency cannot issue rewards against an incompatible budget. Use a new campaign when changing currencies. Existing noncanceled orders count if limits are introduced later. Cancellation frees capacity. Partial refunds do not restore these limits.

The cart estimates margin from available product costs and line discounts. Magento checks the final order again before payment. Shipping, separately calculated tax, payment fees and returns are outside this calculation. A missing cost or a bundle with unallocated component costs makes the estimate unavailable. A margin floor excludes these baskets. Verify the store’s cost data before switching on the floor.

A cart view does not reserve a reward. During checkout the module locks campaign records in ID order, verifies revisions and limits, records the reservation and releases the locks before payment. Concurrent submissions can therefore receive a request to review the cart. Native order placement releases the reservation after success or failure. A stopped process can leave an outstanding reservation. The report counts it conservatively.

For recovery, inspect the prefixed table `kramkit_gift_hold` by campaign, store and order increment ID. Reconcile the corresponding order, payment state, queue and any running checkout first. A database operator may remove only a confirmed orphan or a fully recorded order’s lingering reservation using the complete three-column key. Never expire live reservations based only on age. For asynchronous payment extensions, confirm the order is persisted before their placement call returns.

## Compare two variations

1. Save a disabled campaign. Enter a unique experiment key such as `summer-pouch`, choose A and set A’s traffic share to 50.
2. Duplicate it and assign the same key, variant B and the same A share. Duplicating clears the original assignment. Keep the audience, stores, timing and availability comparable. Change one feature such as the reward product.
3. Enable both campaigns. A single active arm leaves the other share unassigned. A 30% share for A assigns the remaining 70% to B.
4. Inspect the A/B results and the campaign performance report. Create a fresh pair for a new experiment. Once eligible carts have been recorded the assignment is fixed.

The assignment uses a stable account ID or a guest cart seed. A new guest cart or signing in can change the variant. Percentages describe the assignment rule. Small samples and different eligibility criteria can produce uneven counts. Compare both the number of eligible carts and conversions, and allow time for checkout before interpreting the difference.

## Read the reporting columns

- **Eligible carts** counts distinct active saved carts for which the storefront or GraphQL returned an eligible offer. Locked previews and repeated requests for the same campaign and cart add no further records.
- **Carts with a selection** counts carts that had at least one selected reward when offers were returned. Automatic rewards count, even if later removed.
- **Converted carts** counts those eligible cart IDs that reached a noncanceled order with a reward from that campaign. Conversion divides this count by eligible carts. A split checkout can create several orders for a single cart.
- **Reward cost** uses recorded base costs times ordered reward quantities. **Attributed margin** is the gross profit amount on the associated merchandise, counted once per order within the campaign. One order can be attributed to several campaigns. Avoid summing these amounts across campaigns.
- Monetary figures require consistent base currencies. Cost-based measures require complete costs. Cart-to-order joins and full-order profit require the sales and campaign tables to share a database connection. Retain the report for the duration of a test by disabling finished campaigns. Deleting a campaign removes its eligible cart records.

The reporting table stores campaign and cart IDs, a selection flag and the first offer time. Apply the store’s normal access, retention and deletion practices to these records. Reports describe observed carts and placed orders. They cannot establish incremental sales or a statistically significant lift on their own.
