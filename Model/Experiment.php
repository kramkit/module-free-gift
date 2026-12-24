<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Model;

use Magento\Quote\Model\Quote;

class Experiment
{
    /** A new guest quote has no numeric ID during the first totals collection. */
    public function accepts(Quote $quote, array $record): bool
    {
        if ($record['experiment'] === '') {
            return true;
        }
        if ($quote->getCustomerId()) {
            $subject = 'account-' . $quote->getCustomerId();
        } else {
            if (!$quote->getData('kramkit_gift_seed')) {
                $quote->setData('kramkit_gift_seed', $quote->getId() ? 'cart-' . $quote->getId() : bin2hex(random_bytes(16)));
            }
            $subject = $quote->getData('kramkit_gift_seed');
        }
        return $this->variant($record['experiment'], $subject, $record['allocation']) === $record['variant'];
    }

    public function variant(string $key, string $subject, int $allocation): string
    {
        $bucket = hexdec(substr(hash('sha256', strtolower($key) . '|' . $subject), 0, 8)) % 100;
        return $bucket < $allocation ? 'A' : 'B';
    }
}
