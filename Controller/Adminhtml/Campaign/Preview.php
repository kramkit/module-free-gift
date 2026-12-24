<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use KramKit\FreeGift\Model\Preview as CampaignPreview;
use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Throwable;

class Preview extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = Index::ADMIN_RESOURCE;

    public function __construct(
        Action\Context $context,
        private readonly CampaignPreview $preview,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        try {
            $data = $this->preview->simulate(
                (array)$this->getRequest()->getPostValue('campaign', []),
                (array)$this->getRequest()->getPostValue('sample', [])
            );

            return $result->setData(['simulation' => $data]);
        } catch (LocalizedException $error) {
            return $result->setHttpResponseCode(422)->setData(['message' => $error->getMessage()]);
        } catch (Throwable $error) {
            $this->logger->error('Could not preview the gift campaign.', ['exception' => $error]);
            return $result->setHttpResponseCode(500)->setData([
                'message' => (string)__('Could not preview the gift campaign.')
            ]);
        }
    }
}
