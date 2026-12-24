# Bundle rewards

Add a bundle’s catalog SKU to a campaign. The reward uses the bundle’s saved default selections and their catalog quantities. The cart and order keep the bundle parent and its native component lines, so Magento handles fulfillment through the product’s shipment settings.

- Set a default selection for every required option. For a dropdown or radio option, set one default. Checkbox and multiple-select options can have several defaults. Optional options without defaults are omitted.
- Use simple or virtual components with whole-number default quantities. The complete default configuration must be available in the cart’s store. Required custom options on the bundle prevent it from being offered.
- Fixed-price bundles support free and promotional-price rewards. Dynamic-price bundles support free rewards. A fixed-price bundle’s regular price includes the default selection surcharges.
- For a 100% discount, a fixed-price bundle carries the amount on its parent. A dynamic bundle shows 100% on the parent and allocates monetary discounts to the priced components. Count each amount once when exporting orders.
- Component stock is reserved for ordinary purchases first. Each selected bundle counts against the remaining stock of all its components, including stock shared with other bundle and standalone rewards. If a default component becomes unavailable, the reward can shrink or disappear. The module never substitutes an alternate component.
- A shopper can manage the reward in the gift selection panel or remove it from the cart. Removing the reward removes its component lines, and the same bundle can still be purchased separately.

Test a campaign with the store’s tax settings and carrier. The bundle reward follows Magento’s native tax calculation and shipment settings. For bundles shipped separately, carriers can use the free-shipping flag on each reward component.

## Integration verification

Use the isolated offline checkout store described in [Verification](Verification.md). Supply two simple product fixtures with managed stock, no quantity restrictions, and at least 10 and 5 salable units respectively. Use the same base and quote currency. The script creates fixed-price and dynamic-price bundle fixtures in transactions, verifies actual quote and order totals, and checks that products, carts and orders are gone after rollback.

```sh
KRAMKIT_OFFLINE_CHECKOUT=isolated php Test/Integration/bundle.php
```
