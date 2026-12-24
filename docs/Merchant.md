# Gift campaigns for merchants

## First campaign in five minutes

Imagine a shop that includes a travel pouch with orders of 75 or more. An order of 150 should still receive only one pouch. Pick **Gift with minimum spend** and keep the **Qualifying cart** trigger. Set Minimum subtotal to 75, Reward units per award to 1 and Maximum reward units per cart to 1. Find the pouch in the product finder and add its SKU.

Give the campaign a private name such as “Summer travel pouch”. Use a separate public title such as “A travel pouch with your order”. Describe qualifying products, the threshold and any shipping charge in the storefront description. Choose a store view and keep the campaign disabled until it is ready.

Use **Basket preview** with a sample paid SKU. Try a price of 74 and then 75 at quantity one. The first basket should show one more base currency unit needed. The second should show one available pouch. Verify the same scenarios in the store after enabling the campaign.

## Where to work

| Location | What you can do |
| --- | --- |
| Marketing → Promotions → Free Gift Campaigns | Search by name, title or SKU. Review schedules, priority, attributed orders, rewards, revenue and savings. |
| New Campaign | Start from a spend threshold, a same-product reward, a choice of gifts or an optional paid add-on. |
| Edit campaign | Change audience, offer, products and timing. Run a basket preview before saving. |
| Duplicate | Create a disabled copy. Change store, dates or language before enabling it. |
| Stores → Configuration → Sales → KramKit Free Gift | Enable campaigns and choose where the store presents rewards. |

A campaign that someone else changed while you were editing cannot be overwritten with an older revision. Reopen it from the library to review the latest settings.

## Choose a trigger

Eligibility uses positive-price, non-reward rows. Qualifying spend uses their base-currency final unit prices times quantity, before cart price rule discounts, shipping and separately calculated tax. Catalog price rules and special prices can reduce the amount that counts. An item reduced to zero by a later cart discount can still qualify.

| Trigger | Example with one reward unit per award |
| --- | --- |
| Qualifying cart | One reward after all gates pass, regardless of further spending. |
| Each qualifying spend step | Spend 120 with a step of 50 to earn twice. Another 30 earns a third award if limits permit. |
| Each qualifying quantity step | Two red items and one blue item meet a step of three. |
| Each quantity step per SKU | With a step of two, three red items and three blue items earn two awards. |
| Buy X, reward the same SKU | Buying four notebooks with a step of two earns two more notebooks. Each SKU has its own entitlement. |
| Each step of distinct SKUs | A step of three requires three different SKUs. Three copies of one SKU count as one. |
| Reward the cheapest qualifying SKU | Three paid units with a step of three earn another unit of the lowest-priced matching SKU. |
| Reward the most expensive qualifying SKU | A qualifying group earns another unit of its highest-priced SKU. Check the spending cap and per-order limits before enabling. |

For the last two triggers the chosen product comes from the full set of matching lines, with a stable SKU tie-break. A reward adds another unit. The original purchased unit keeps its price.

## Target the right basket

The minimum and maximum subtotals and minimum paid quantity apply to the qualifying lines. An empty upper bound or zero removes that limit. The bounds include the amounts entered. Only the spend step accepts a fractional threshold. Quantity and distinct-product steps are whole numbers.

- Enter included and excluded SKUs or category IDs separated by commas or line breaks. Exclusions take precedence. Setting both an inclusion list and a category list requires a match in both.
- For configurable purchases, a parent SKU can match any selected variant. The actual variant SKU controls same-product rewards, distinct counts and per-SKU limits. Category targeting uses the purchased parent product.
- Leave store views and customer groups empty for a global campaign. A customer group of zero represents guests. Use separate campaigns by store view for different text, currencies or product assortments.
- Enter the exact coupon code to require an accepted native coupon. A required cart price rule ID must appear on a qualifying Magento purchase line. Set both fields to require both checks. The native rule remains responsible for its own discounts, validity and usage limits.
- Specify two-letter countries, full delivery method codes or payment method codes to gate an offer on checkout details. A shopper may have to enter an address or choose a method before such an offer appears. Recheck the cart after changing those details.
- Schedule dates and times in UTC. Empty dates leave that side of the schedule open. A countdown uses the end time and the shopper’s browser clock. The server decides eligibility.

## Define the reward

Search by product name or SKU in a selected store view. Add matches to the reward list and arrange the lines in priority order. The finder checks enabled products and website membership. Basket preview checks live availability. A product can appear in the finder even when the current inventory will keep it out of an offer.

| Delivery | How it allocates rewards |
| --- | --- |
| Add automatically | Free items fill the available units in list order. Later products cover unfilled units when stock or per-SKU limits intervene. |
| Let shoppers choose | Shoppers can mix the available options up to the total and per-SKU limits. |
| Offer every listed SKU | Each listed SKU can receive the award quantity, subject to availability and the shared campaign cap. Free units are added automatically. |

Set a maximum for the entire campaign in one cart. To include one of each of three items, select **Offer every listed SKU**, set units to one and set the cap to at least three. A cap of one would allow only the first available unit. An optional per-SKU cap further limits each option. The editor accepts up to 100 reward references, 500 entries per filter list and 1,000 units per campaign.

### Supported products

Simple and virtual rewards must be available as individual units without mandatory custom options. Downloadable rewards must include their links together. Configurable and grouped product references expand into individually selectable, eligible child SKUs. Each selected child becomes a separate cart and order row. Use choice mode for sizes or colors. If a parent contains many products, consider listing only the intended child SKUs.

The catalog checks active products, website membership, salability, available stock including reservations, maximum sale quantity and quantities already in the cart. Products that require a minimum purchase above one or quantity increments above one do not appear. Gift allocation does not rely on backorders. Selecting a gift does not reserve stock before checkout.

Bundle rewards use the catalog’s default selections. Fixed-price bundles can be free or discounted. Dynamic-price bundles can be free. Separately purchased download links and required custom options are unsupported. The optional native gift card integration requires Adobe Commerce, one eligible fixed denomination selected automatically or by store configuration, the base currency and a signed-in shopper. Validate issuance in staging before enabling those rewards.

### Price and shipping

| Price type | Example with a regular final price of 40 |
| --- | --- |
| Free | Pay 0 for the item. Choose a zero unit price or a line of 40 with a discount of 40. |
| Fixed price | A value of 12 sets the reward to 12. |
| Percentage discount | A value of 25 sets the reward to 30. |
| Fixed amount off | A value of 15 sets the reward to 25. |

For the three promotional price types, a floor raises a lower calculated price to the configured minimum. The charge is capped at the regular single-unit final price. A 75% discount on 40 with a floor of 15 therefore charges 15. Shoppers must confirm promotional-price items even when delivery is set to automatic. A changed offer can require renewed confirmation.

#### Show the value of a free gift

Choose **Free** under **Reward price**. In **Free gift representation**, select **Regular price with a 100% discount** and save. Use **Basket preview** to see the regular unit amount and the 100% discount. This setting applies to automatic and shopper-selected gifts. Selecting **Zero unit price** restores the original behavior. A shopper with an open cart sees the new terms when Magento next recalculates totals.

For a paid item of 15, a gift of 35 and a 20% cart rule, a tax-free basket with 5 shipping looks like this.

| Amount | Zero unit price | Regular price with a 100% discount |
| --- | ---: | ---: |
| Merchandise subtotal | 15 | 50 |
| Discount on paid item | −3 | −3 |
| Gift discount | 0 | −35 |
| Shipping | 5 | 5 |
| Amount due | **17** | **17** |

The selection panel shows **100% off** beside the original price. Magento can combine the two discounts in one totals row. The line label identifies the gift. The invoice and credit memo use the discounted amount, so the gift adds nothing to the refund.

The store converts base amounts to the cart currency. A gift cannot earn more gifts or receive extra cart discounts. Its regular value can still affect Magento rules and shipping thresholds based on the gross subtotal, weight or quantity. Test those thresholds with and without the gift.

For tax after discounts, the module offsets the full catalog row, including tax compensation where applicable. When the store applies tax before discounts, Magento’s discount tax basis determines whether the discount also covers that tax. Check the actual total for each destination. Use the zero-price setting if the regular subtotal or tax treatment is unsuitable.

New campaigns request free shipping on reward rows by default. Per-item carriers that honor Magento’s free-shipping flag can omit those units. An order-level fee or carrier minimum can still apply. Clear the switch to rate reward units normally and disclose any extra cost to shoppers. Test both shipping quotes and final order totals using the intended carrier.

## Build tiers and control overlaps

Give related campaigns the same **Exclusive group**. The first eligible campaign in that group wins. Lower priority numbers run first, followed by campaign ID. A declined eligible offer still occupies its group. The optional stop switch blocks all subsequent campaigns once the current one qualifies. A locked teaser does not block other offers.

For a three-tier campaign use one group such as `weekend` and give the highest tier first priority.

| Priority | Minimum subtotal | Selection |
| --- | --- | --- |
| 10 | 150 | Pick a premium item or one of the smaller rewards. |
| 20 | 100 | Pick one of two accessories. |
| 30 | 50 | Receive a sample automatically. |

At 120 the second campaign wins. At 150 the first takes over. To allow cumulative rewards instead, leave the group empty and the stop switch off. When several campaigns offer the same SKU, an earlier selection reduces the available stock for later campaigns.

## Delivery to several addresses

Confirm gifts in the cart before splitting shipments. Assign each gift with the qualifying paid products. For example, for a gift earned by buying two mugs, send both mugs and the reward to one destination. Sending one mug to each address does not earn an independent reward for either shipment.

The total gift allocation must match the cart. Each destination is checked again for its own quantities, subtotal and delivery restrictions. A virtual reward assigned to billing needs qualifying items there. Free shipping applies to the reward row when the carrier honors Magento’s per-item flag. Each separately placed order counts toward the order limit. A payment failure on one shipment can leave other orders placed under Magento’s normal multi-address flow. Check the successful orders before retrying.

## Shopper experience

The gift shortcut opens a dialog. Product pages display cart-based previews. Category pages can show campaign banners. Each store view can control these three placements, the cart and checkout independently.

Shoppers can choose a gift and press **Save choices** in the cart or directly at checkout. **No thanks** removes the reward and **Undo decline** reopens the offer. Check the refreshed item count, shipping and payable total before placing the order. If a change switches between a virtual and a shippable cart, or the checkout cannot refresh in place, the page reloads. Keep the cart selector available for custom checkout themes.

A locked preview can show the product photos, prices, remaining amount or quantity, progress and deadline. To hide locked offers, turn off progress in the campaign. Product previews reflect the current basket. State specific SKU or category restrictions in the description so shoppers know what to buy.

For a single reward the shopper presses **Choose** and **Save choices**. For several units the shopper can use the quantity controls and remaining count. **No thanks** declines the campaign, and **Undo decline** restores the default behavior. Removing a reward with the cart’s standard remove control also declines its campaign. Use the selection panel to keep only some units.

Magento rechecks rewards on cart recalculation. Decreasing a qualifying quantity, removing a coupon, changing the store or passing an end date can remove a reward. At submission the module checks reward quantities, product identity and price again. If checkout requests a review, return to the cart, update it and confirm the current selection.

## Read results

The library counts orders that contain a reward line. One order can count toward several campaigns. Reward units are ordered quantities, and reward revenue is the sum of reward rows after discounts in base currency. Savings use the recorded catalog final unit price times quantity, less that revenue. A fully free reward contributes no reward revenue.

The report excludes orders whose order state is canceled. It does not deduct subsequent partial refunds or measure incremental sales. Monetary values are hidden when a campaign spans more than one base currency. Deleting a campaign leaves past order data in place. Disable it if you want to keep its individual reporting row.

## Preview and launch checklist

The preview evaluates one paid SKU with your sample store, group, price, quantity and categories. Under **Condition preview values**, enter optional history, country and attribute values. For example, enter `finish=17` for option ID 17 of the finish attribute. Use one attribute per line. A blank history field means unknown. Enter zero to simulate a customer with no previous orders.

The preview uses actual reward inventory and assumes time, coupon, native rule, shipping and payment gates are satisfied. If no country is supplied, the first allowed country is used when available. It can show locked offers. Verify multiple paid SKUs, competing campaigns, experiment assignment, lifetime limits, margin and signed-in gift cards in a real test cart.

1. Test below, at and above each threshold. Confirm the cap, mixed choices and the exclusive group winner.
2. Confirm eligible and ineligible store views, customer groups, coupons and delivery destinations in real test carts.
3. Check an unavailable SKU, a small stock balance and a paid product also offered as a reward.
4. Confirm the choice, dismiss it, restore it, reduce the purchase quantity and reload the cart.
5. Compare rates, taxes and totals before and after the reward. Complete a staging order using an offline payment method and inspect its campaign results.
6. Disable the campaign if any totals differ from the intended offer. Recalculate affected carts with the module installed before removing the extension.
