<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Cart;

use KramKit\FreeGift\Controller\Result\CartJsonFactory;
use KramKit\FreeGift\Model\Storefront;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;

class Offers implements HttpGetActionInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly Storefront $storefront,
        private readonly CartJsonFactory $result
    ) {
    }

    public function execute(): Json
    {
        return $this->result->create()
            ->setData(['offers' => $this->storefront->offers($this->session->getQuote())]);
    }
}
