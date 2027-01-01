# KramKit Free Gift

> [Guided demo](https://kramkit.com/extensions/free-gift/#demo) · [Screenshots](https://kramkit.com/extensions/free-gift/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/free-gift/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=free-gift)

Create gift campaigns under **Marketing → Promotions → Free Gift Campaigns**. Choose a starting offer, select products, simulate a basket and enable the campaign when ready. Shoppers can accept, decline or change their rewards. Paid add-ons always require an explicit choice.

The package contains a Magento 2 module, its administration workspace, storefront assets, GraphQL schema and tests. It installs with no campaigns. The storefront supports both RequireJS and vanilla JavaScript themes.

Version 2.2.0 lets shoppers choose or decline gifts at checkout. Merchants can design campaign banners and rank choices by cart contents or past purchases. Both features start off. For native gift card products with several fixed amounts, select the denomination by SKU and store view. A licensed Commerce environment is still required to verify issuance.

Version 2.1.0 adds a **Free gift representation** setting to each free campaign. Keep **Zero unit price** or show the regular price with a 100% discount. The discount follows the reward into checkout, orders, invoices and credit memos. Existing campaigns keep the zero-price setting. Upgrade generated classes, static assets and caches before testing. The included native gift card issuance test requires an isolated Adobe Commerce installation. Issuance remains unverified on Commerce.

Version 2.0 adds condition groups, purchase history, controlled A/B assignments, lifetime savings and order limits, a margin check and cart-to-order reports. A bundle can use its catalog defaults. Each separately payable delivery must qualify for its rewards.

Version 2.0.1 preserves the page’s Magento cache context when the gift panel loads or saves a selection. On upgrade, rebuild generated classes for the changed controller dependencies and refresh Magento caches. See the [cache regression check](docs/Verification.md#private-cart-responses).

## Install

Extract the contents of the distribution directly into `app/code/KramKit/FreeGift` in a staging environment. Avoid installing a second copy through Composer. Run the following from the Magento root using the PHP version supported by the store.

```sh
php bin/magento module:enable KramKit_FreeGift
php bin/magento setup:upgrade
php bin/magento cache:clean config compiled_config layout block_html full_page
```

Include the following steps in production-mode deployments, with all store locales added to the static content command.

```sh
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy -f en_US
```

After deployment, refresh the Magento configuration and layout caches. Verify that the static deployment includes the new checkout scripts, the RequireJS configuration and the matching integrity hashes for each active theme and locale. Check the browser console for blocked assets and confirm the item count in the expanded order summary after a change.

Verify Magento Tax, Sales Rule, Bundle, Inventory Management and Quote GraphQL are enabled. Upgrades from 1.0 require the schema upgrade above. Existing campaigns keep their behavior with no spending limit, margin floor, extra conditions or experiment by default. Shoppers may need to reconfirm a paid selection after an upgrade. See [Composer requirements](composer.json) for the package dependency list. The local verification target was Magento Open Source 2.4.9 on PHP 8.4.

## Start with one reward

1. Grant the appropriate roles permission to manage gift campaigns and, separately, configure the extension. Sign out and back in if the menu has not refreshed.
2. Open **Stores → Configuration → Sales → KramKit Free Gift**. Check the store view selector, campaign switch and placements.
3. Create a campaign from **Gift with minimum spend**. Add a storefront title and one reward SKU, then choose a specific test store view.
4. Use **Basket preview** to check baskets below and above the minimum. Test the enabled campaign in an actual cart before rollout.
5. Check eligibility after quantity changes and review the shipping rate with the gift. Verify a completed test order in the campaign library.

## Resources

- [Merchant guide](docs/Merchant.md)
- [Promotional banners](docs/Banners.md)
- [Gift recommendations](docs/Recommendations.md)
- [Campaign budgets, experiments and reporting](docs/Controls.md)
- [Condition fields and operators](docs/Conditions.md)
- [Bundle rewards](docs/Products.md)
- [Native gift cards](docs/GiftCards.md)
- [Performance checks](docs/Performance.md)
- [GraphQL operations](docs/GraphQL.md)
- [Verification and local tests](docs/Verification.md)
- [Implementation plan and campaign data](docs/Plan.md)
- [Release notes](CHANGELOG.md)
- [License](LICENSE)
