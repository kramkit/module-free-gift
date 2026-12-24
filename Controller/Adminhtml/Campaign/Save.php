<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use KramKit\FreeGift\Model\CampaignRepository;
use Magento\Backend\App\Action;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;
use Throwable;

class Save extends WriteAction
{
    public function __construct(
        Action\Context $context,
        CampaignRepository $campaigns,
        LoggerInterface $logger,
        private readonly DataPersistorInterface $formData
    ) {
        parent::__construct($context, $campaigns, $logger);
    }

    public function execute(): Redirect
    {
        $campaign = (array)$this->getRequest()->getPostValue('campaign', []);
        $id = (int)($campaign['id'] ?? 0);

        try {
            $id = $this->campaigns->save($campaign);
            $this->formData->clear(Edit::FORM_DATA_KEY);
            $this->messageManager->addSuccessMessage(__('The gift campaign was saved.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/index');
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not save the gift campaign.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Could not save the gift campaign.'));
        }

        $this->formData->set(Edit::FORM_DATA_KEY, $campaign);
        return $this->resultRedirectFactory->create()->setPath('*/*/edit', $id ? ['id' => $id] : []);
    }
}
