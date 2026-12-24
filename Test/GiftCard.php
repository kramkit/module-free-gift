<?php

declare(strict_types=1);

namespace Magento\Framework\Module {
    class Manager
    {
        public function __construct(private readonly array $enabled)
        {
        }

        public function isEnabled(string $module): bool
        {
            return in_array($module, $this->enabled, true);
        }
    }
}

namespace Magento\Framework {
    class DataObject
    {
        public function __construct(private readonly array $data)
        {
        }

        public function getData(string $key): mixed
        {
            return $this->data[$key] ?? null;
        }
    }
}

namespace Magento\Catalog\Model {
    use Magento\Framework\DataObject;

    class Product extends DataObject
    {
        public function getTypeId(): string
        {
            return $this->getData('type_id');
        }

        public function getRequiredOptions(): bool
        {
            return (bool)$this->getData('required_options');
        }
    }
}

namespace Magento\Quote\Model\Quote {
    use InvalidArgumentException;
    use Magento\Framework\DataObject;

    class Item
    {
        public function __construct(private readonly ?array $request, private readonly string $type = 'giftcard')
        {
        }

        public function getProductType(): string
        {
            return $this->type;
        }

        public function getBuyRequest(): DataObject
        {
            if ($this->request === null) {
                throw new InvalidArgumentException('Malformed buy request.');
            }

            return new DataObject($this->request);
        }
    }
}

namespace {
    use KramKit\FreeGift\Model\GiftCard;
    use Magento\Catalog\Model\Product;
    use Magento\Framework\Module\Manager;
    use Magento\Quote\Model\Quote\Item;

    require_once __DIR__ . '/../Model/GiftCard.php';

    function checkGiftCard(bool $result, string $message): void
    {
        if (!$result) {
            throw new RuntimeException($message);
        }
    }

    $catalog = [
        'type_id' => 'giftcard',
        'allow_open_amount' => '0',
        'giftcard_amounts' => [['website_id' => '0', 'value' => '25.0000', 'website_value' => 25]]
    ];
    $customer = [
        'customer_id' => 42,
        'website_id' => 2,
        'base_currency' => 'EUR',
        'quote_currency' => 'EUR',
        'email' => 'camille@example.test',
        'customer_name' => 'Camille García'
    ];
    $product = new Product($catalog);
    $giftCard = new GiftCard(new Manager(['Magento_GiftCard', 'Magento_GiftCardAccount']));
    $plan = $giftCard->plan($product, $customer);

    checkGiftCard($plan !== null, 'A signed-in shopper can receive a fixed gift card in base currency.');
    checkGiftCard($plan['price'] === 25.0, 'Use the fixed denomination as the regular price.');
    checkGiftCard($plan['request'] === [
        'giftcard_amount' => 25.0,
        'giftcard_sender_name' => 'Camille García',
        'giftcard_sender_email' => 'camille@example.test',
        'giftcard_recipient_name' => 'Camille García',
        'giftcard_recipient_email' => 'camille@example.test',
        'giftcard_message' => ''
    ], 'Use the shopper identity for both native gift card addresses and preserve Unicode names.');
    checkGiftCard(
        $giftCard->plan($product, $customer)['signature'] === $plan['signature']
        && $giftCard->plan($product, ['customer_id' => 43] + $customer)['signature'] !== $plan['signature']
        && !str_contains($plan['signature'], $customer['email']),
        'Plans use a stable fingerprint tied to the customer without exposing the email.'
    );
    checkGiftCard((new GiftCard(new Manager([])))->plan($product, $customer) === null, 'Open Source yields no plan.');
    checkGiftCard(
        (new GiftCard(new Manager(['Magento_GiftCard'])))->plan($product, $customer) === null,
        'A native gift card without account issuance support yields no plan.'
    );

    foreach ([
        'guest' => ['customer_id' => 0],
        'no website' => ['website_id' => 0],
        'different currency' => ['quote_currency' => 'USD'],
        'missing currency' => ['base_currency' => '', 'quote_currency' => ''],
        'invalid email' => ['email' => 'not-an-email'],
        'missing name' => ['customer_name' => ''],
        'invalid name' => ['customer_name' => "Name\x01Test"]
    ] as $case => $change) {
        checkGiftCard($giftCard->plan($product, $change + $customer) === null, "Reject $case.");
    }

    foreach ([
        'another product type' => ['type_id' => 'simple'],
        'required custom options' => ['required_options' => true],
        'open amount' => ['allow_open_amount' => '1'],
        'unknown open amount setting' => ['allow_open_amount' => null],
        'no amounts' => ['giftcard_amounts' => []],
        'other website amount' => ['giftcard_amounts' => [['website_id' => 3, 'value' => 30]]],
        'conflicting website values' => ['giftcard_amounts' => [
            ['website_id' => 0, 'value' => 25], ['website_id' => 2, 'value' => 35]
        ]],
        'another fixed amount' => ['giftcard_amounts' => [
            ['website_id' => 0, 'value' => 25], ['website_id' => 0, 'value' => 30]
        ]],
        'money requiring conversion' => ['giftcard_amounts' => [
            ['website_id' => 2, 'value' => 25, 'website_value' => 35]
        ]],
        'zero amount' => ['giftcard_amounts' => [['website_id' => 2, 'value' => 0]]],
        'unscoped amount' => ['giftcard_amounts' => [['value' => 25]]],
        'invalid amount' => ['giftcard_amounts' => [['website_id' => 0, 'value' => '1e3080']]]
    ] as $case => $change) {
        checkGiftCard($giftCard->plan(new Product($change + $catalog), $customer) === null, "Reject $case.");
    }

    $websiteProduct = new Product(['giftcard_amounts' => [
        ['website_id' => 2, 'value' => '40.0000'],
        ['website_id' => 3, 'value' => '50.0000']
    ]] + $catalog);
    $websitePlan = $giftCard->plan($websiteProduct, $customer);
    checkGiftCard($websitePlan !== null && $websitePlan['price'] === 40.0, 'Resolve the current website amount.');
    checkGiftCard($websitePlan['signature'] !== $plan['signature'], 'Amount changes invalidate the old plan.');

    $multiple = new Product(['giftcard_amounts' => [
        ['website_id' => 0, 'value' => '25.0000'],
        ['website_id' => 2, 'value' => '40.0000'],
        ['website_id' => 3, 'value' => '50.0000']
    ]] + $catalog);
    checkGiftCard($giftCard->plan($multiple, $customer) === null, 'Multiple amounts require a selection.');
    checkGiftCard($giftCard->plan($multiple, $customer, 40.0)['price'] === 40.0, 'Select an allowed website denomination.');
    checkGiftCard($giftCard->plan($multiple, $customer, 25.0)['price'] === 25.0, 'Select an allowed global denomination.');
    foreach ([0.0, -1.0, 25.00001, INF, NAN, 50.0, 30.0] as $selection) {
        checkGiftCard($giftCard->plan($multiple, $customer, $selection) === null, 'Reject invalid or unavailable selections.');
    }
    $inconsistent = new Product(['giftcard_amounts' => [
        ['website_id' => 0, 'value' => 25],
        ['website_id' => 2, 'value' => 40, 'website_value' => 41]
    ]] + $catalog);
    checkGiftCard($giftCard->plan($inconsistent, $customer, 25.0) === null, 'Reject inconsistent website values even on an unselected row.');
    checkGiftCard($giftCard->plan(new Product(['allow_open_amount' => '1'] + $catalog), $customer, 25.0) === null,
        'A selection does not enable open amounts.');

    $request = ['giftcard_amount' => '25.0000', 'qty' => 2] + $plan['request'];
    checkGiftCard($giftCard->matches(new Item($request), $plan), 'Retain the persisted matching native buy request.');
    foreach ([
        ['giftcard_amount' => '25.0001'],
        ['giftcard_recipient_email' => 'someone-else@example.test'],
        ['giftcard_sender_name' => 'Different name'],
        ['custom_giftcard_amount' => '25.0000'],
        ['custom_giftcard_amount' => 0],
        ['giftcard_message' => 'Unexpected gift message']
    ] as $change) {
        checkGiftCard(!$giftCard->matches(new Item($change + $request), $plan), 'Reject an altered native option.');
    }
    checkGiftCard(!$giftCard->matches(new Item([], 'simple'), $plan), 'Reject a different quote item type.');
    checkGiftCard(!$giftCard->matches(new Item(null), $plan), 'Reject a malformed serialized buy request.');
    checkGiftCard(!$giftCard->matches(new Item($request), []), 'Reject an absent plan.');
    echo "Gift card eligibility and native buy request fixtures passed.\n";
}
