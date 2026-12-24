<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model\Resolver;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\Quote;
use Magento\QuoteGraphQl\Model\Cart\GetCartForUser;

final class CartAccess
{
    public function __construct(
        private readonly MaskedQuoteIdToQuoteIdInterface $maskedIdToQuoteId,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly GetCartForUser $getCartForUser,
    ) {
    }

    public function get(ContextInterface $context, string $maskedCartId): Quote
    {
        if (trim($maskedCartId) === '') {
            throw new GraphQlInputException(__('Enter a cart ID.'));
        }

        $attributes = $context->getExtensionAttributes();
        $customerId = (int) $context->getUserId();
        if ($customerId !== 0 && !$attributes->getIsCustomer()) {
            throw new GraphQlAuthorizationException(__('Sign in as a customer for this store.'));
        }

        $storeId = (int) $attributes->getStore()?->getId();
        if ($storeId <= 0) {
            throw new GraphQlInputException(__('Select a storefront store view.'));
        }

        try {
            $cart = $this->cartRepository->get($this->maskedIdToQuoteId->execute($maskedCartId));
        } catch (NoSuchEntityException $exception) {
            throw new GraphQlNoSuchEntityException(__('Could not find the requested cart.'), $exception);
        }

        // Check ownership before Magento can persist a store or currency change on cart lookup.
        if ((int) $cart->getCustomerId() !== $customerId) {
            throw new GraphQlAuthorizationException(__('The current shopper cannot access this cart.'));
        }

        return $this->getCartForUser->execute($maskedCartId, $customerId ?: null, $storeId);
    }
}
