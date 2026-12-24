<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;

class Preferences
{
    private const FIELD = 'kramkit_gift_choices';

    public function __construct(private readonly Json $json)
    {
    }

    public function read(Quote $quote): array
    {
        $raw = $quote->getData(self::FIELD);
        return $raw ? $this->json->unserialize($raw) : [];
    }

    public function write(Quote $quote, array $choices): void
    {
        $quote->setData(self::FIELD, $choices ? $this->json->serialize($choices) : null);
    }

    public function decline(Quote $quote, int $id): void
    {
        $choices = $this->read($quote);
        $choices[$id] = ['declined' => true];
        $this->write($quote, $choices);
    }

    public function token(Quote $quote, array $record, array $offer, array $inventory = []): string
    {
        $configurations = [];
        foreach ($offer['options'] as $sku => $_) {
            $entry = $inventory[$sku] ?? [];
            $configurations[$sku] = $entry['bundle']['signature'] ?? $entry['card']['signature'] ?? '';
        }
        return hash('sha256', $this->json->serialize([
            (int)$quote->getStoreId(), (string)$quote->getQuoteCurrencyCode(), (float)$quote->getBaseToQuoteRate(),
            $record['id'], $record['revision'], $offer['limit'], $offer['options'], $configurations
        ]));
    }
}
