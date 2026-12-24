<?php
declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Cart;

use KramKit\FreeGift\Controller\Result\CartJsonFactory;
use KramKit\FreeGift\Model\Storefront;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Update implements HttpPostActionInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly Storefront $storefront,
        private readonly RequestInterface $request,
        private readonly Validator $formKey,
        private readonly CartJsonFactory $result,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Json
    {
        $result = $this->result->create();
        try {
            if (!$this->formKey->validate($this->request)) {
                throw new LocalizedException(__('Refresh the page before changing your gifts.'));
            }
            $raw = $this->request->getParam('items', '{}');
            $items = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true, 4) : null;
            if (!is_array($items) || count($items) > 1000) {
                throw new LocalizedException(__('Check your gift selection.'));
            }
            $quote = $this->session->getQuote();
            $wasVirtual = (bool)$quote->isVirtual();
            $offers = $this->storefront->update(
                $quote,
                (int)$this->request->getParam('id'),
                (string)$this->request->getParam('token'),
                (string)$this->request->getParam('action'),
                $items
            );
            $giftLines = [];
            foreach ($quote->getAllVisibleItems() as $item) {
                if ($item->getData('kramkit_gift_id')) {
                    $giftLines[] = ['id' => (int)$item->getId(), 'sku' => (string)$item->getProduct()->getData('sku')];
                }
            }
            return $result->setData([
                'success' => true, 'message' => (string)__('Your gift choices were saved.'), 'offers' => $offers,
                'shipping_changed' => $wasVirtual !== (bool)$quote->isVirtual(), 'gift_lines' => $giftLines
            ]);
        } catch (LocalizedException $error) {
            return $result->setData(['success' => false, 'message' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Could not update gift choices.', ['exception' => $error]);
            return $result->setData(['success' => false, 'message' => (string)__('Could not update gift choices. Please try again.')]);
        }
    }
}
