# Cart gift offers over GraphQL

Send the following operations to Magento’s `/graphql` endpoint. Set the `Store` header to the cart’s store view, such as `default`, and use the same headers as the rest of the checkout. The offer query is cart-specific and bypasses Magento’s shared GraphQL response cache.

## Guest checkout

Obtain the masked cart ID with Magento’s `createGuestCart` mutation, or use the ID already held by the storefront. Send both Free Gift operations without an `Authorization` header. Keep the masked ID private with the guest’s cart session.

```graphql
mutation CreateGiftGuestCart {
  createGuestCart {
    cart { id }
  }
}
```

After adding paid products through Magento’s cart operations, pass the masked `id` to the offer query.

```graphql
query GuestGiftOffers($cartId: String!) {
  kramkitGiftOffers(cart_id: $cartId) {
    id
    token
    title
    description
    eligible
    limit
    declined
    mode
    ends_at
    progress
    remaining
    metric
    selected { sku quantity }
    banner { enabled category product cart checkout palette layout image eyebrow headline body cta }
    options { sku name details image url price original free full_discount max recommended recommendation_reason }
  }
}
```

A disabled banner returns null. Check the placement flag before rendering it. Treat all copy as plain text and use the first option's image if requested. Keep the returned option order. Use the recommended flag for a badge and read the selected quantities separately. Always submit the shopper's own choice with the current token.

## Signed-in checkout

Send `Authorization: Bearer <customer-token>` on the cart query and the choice mutation. Obtain the masked ID from `customerCart { id }`, then pass it to the same Free Gift operations. Following sign-in and a guest-cart merge, fetch offers again with the customer cart ID.

```graphql
query GiftCustomerCart {
  customerCart {
    id
  }
}
```

```graphql
query CustomerGiftOffers($cartId: String!) {
  kramkitGiftOffers(cart_id: $cartId) {
    id
    token
    title
    eligible
    limit
    selected { sku quantity }
    options { sku name price free full_discount max }
  }
}
```

## Update a gift choice

Pass the `id` and `token` from the offer shown to the shopper. `SAVE` sets the selected quantities. `DECLINE` opts out of the offer. `RESET` clears the preference and restores the campaign’s default selection behavior. Omit `items` for `DECLINE` or `RESET`. A paid gift requires the shopper to choose it explicitly.

```graphql
mutation SaveGiftChoice($input: KramKitGiftChoiceInput!) {
  kramkitUpdateGiftChoice(input: $input) {
    id
    token
    eligible
    limit
    declined
    selected { sku quantity }
    options { sku name price free full_discount max }
  }
}
```

```json
{
  "input": {
    "cart_id": "masked-id-from-the-cart",
    "campaign_id": "12",
    "token": "token-from-the-offer-query",
    "action": "SAVE",
    "items": [{ "sku": "SAMPLE", "quantity": 1 }]
  }
}
```

The mutation returns the refreshed offers. Refresh Magento’s cart to display updated items and totals. If the choice is rejected because the offer or cart changed, query the current offers and give the shopper a chance to confirm new prices and quantities. Handle errors for missing, inactive or unauthorized carts through the standard Magento GraphQL error response.

When `free` and `full_discount` are true, show the original formatted price with a 100% discount label. The offer price remains zero. For a free offer with `full_discount` false, show the zero unit price. Use Magento cart totals for the payable amount. Subtracting the gift again would count the discount twice.

`price`, `original` and `remaining` are formatted for shopper display. `progress` ranges from zero to one and `metric` identifies `amount`, `quantity` or `distinct`. `ends_at` contains an ISO 8601 UTC timestamp when a countdown is available, or an empty string. A locked teaser has `eligible: false`, `limit: 0` and preview options whose `max` is zero.
