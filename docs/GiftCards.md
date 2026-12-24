# Native gift card rewards

Add the SKU of an Adobe Commerce Gift Card product to the campaign. Configure positive fixed amounts that apply to the target website, turn off Open Amount, and keep the product free of required custom options. If the product has more than one eligible fixed amount, choose one under Stores → Configuration → Sales → KramKit Free Gift → Adobe Commerce gift cards → Fixed denominations. Enter one `SKU=25.00` pair per line for the relevant store view. The selected amount must be an eligible fixed denomination for that website. Shoppers cannot choose an amount for the reward. Without a configured selection, the product must have exactly one eligible fixed amount. Create a pool of native gift card codes before activating the offer. [Adobe Commerce gift card product setup](https://experienceleague.adobe.com/en/docs/commerce-admin/catalog/products/types/product-gift-card-create)

The configuration panel reports whether both native modules are enabled. Select a store view and reload after saving to check up to the first 12 entries for catalog assignment, product status and denomination. The check cannot confirm stock, available codes, issuance or delivery. Use the isolated test below before launch.

A signed-in shopper can receive the reward when the cart uses its website’s base currency. The module uses the shopper’s account name and email address for both sender and recipient. The campaign price controls what the shopper pays for the reward. The product’s fixed amount supplies its denomination.

Adobe Commerce handles account creation, code generation, delivery, and redemption. Virtual gift cards use the shopper’s email address. Physical and combined cards follow the order’s checkout shipping address and normal fulfillment workflow. The store’s gift card configuration controls whether Adobe Commerce generates an account at order placement or invoicing. [Adobe Commerce purchase and redemption workflow](https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/point-of-purchase/gift-cards/product-gift-card-workflow), [Adobe Commerce gift card settings](https://experienceleague.adobe.com/en/docs/commerce-admin/config/sales/gift-cards)

Gift card rewards require the native Adobe Commerce Gift Card and Gift Card Account modules. Offline fixtures verify eligibility, denomination selection, and the sender and recipient request fields. Native Adobe Commerce cart, order, invoice, and delivery behavior has not been verified.

## Rollback-only Commerce integration test

From the module directory, use the dry prerequisite check. It reads the local module configuration and native package manifests without bootstrapping Magento or connecting to the database. Exit code 77 means the required Commerce modules are absent or disabled, including on Magento Open Source.

```sh
KRAMKIT_MAGENTO_ROOT=/path/to/local/commerce php Test/Integration/commerce.php --check
```

For the issuance test, install the Free Gift version under test in a throwaway Adobe Commerce installation with a disposable local database and a single connection for Magento, checkout, sales, and gift card accounts. Block network egress and mail delivery at the environment level. Keep cron and queue consumers stopped and disable external integrations, database query logging, all Magento email communications, and the order and invoice notifications. Enable native Check / Money order. The test uses a virtual cart and creates an offline invoice with customer notifications disabled. [Adobe Commerce email configuration](https://experienceleague.adobe.com/en/docs/commerce-admin/systems/communications/email-communications), [Adobe Commerce invoices](https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/invoices)

Prepare an active store view using its base currency, an existing test customer with an address in the `.invalid` email domain and a valid default billing address, an in-stock paid virtual product, and an in-stock, tax-free native virtual gift card with one fixed amount. For a second fixture, configure several fixed amounts and save the expected one under Fixed denominations for the test store. Generate an available native code pool in advance. Use fixture products and store data exclusively. The test assigns the existing customer to a non-guest quote to exercise the checkout and issuance path. [Adobe Commerce gift card accounts and code pool](https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/point-of-purchase/gift-cards/product-gift-card-accounts)

```sh
KRAMKIT_MAGENTO_ROOT=/path/to/local/commerce \
KRAMKIT_TEST_DB=disposable KRAMKIT_OFFLINE_CHECKOUT=isolated KRAMKIT_NO_DELIVERY=blocked \
KRAMKIT_STORE=1 KRAMKIT_CUSTOMER_ID=42 \
KRAMKIT_PAID_SKU=test-virtual-product KRAMKIT_GIFT_SKU=test-virtual-card \
KRAMKIT_CARD_AMOUNT=25.00 php Test/Integration/commerce.php --run
```

Run the same command a second time with `KRAMKIT_FULL_DISCOUNT=1` to check the regular price and the 100% discount against the same card denomination. Use a clean fixture for each run. Both runs must verify the account balance independently of the amount charged.

The test creates a free gift campaign, places a native order, and invoices the reward. A pass requires the persisted reward line to link to a newly issued native account in the expected website and denomination. The test checks issuance evidence after order placement and again after invoicing. A code already linked at order placement must remain the same after invoicing. The test keeps gift card codes out of its output and verifies rollback of the tracked records and code-pool status. The isolation environment is still required because checkout extensions and background work can use facilities outside the test transaction.

If the installed Commerce build defers account issuance until after commit or to background processing, the rollback test exits nonzero and the issuance result is inconclusive. An invoice by itself does not establish that a redeemable account was created. This test remains unrun on a licensed Adobe Commerce installation.
