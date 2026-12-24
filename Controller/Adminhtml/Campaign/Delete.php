<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

class Delete extends WriteAction
{
    public function execute(): Redirect
    {
        try {
            $this->campaigns->delete(
                (int)$this->getRequest()->getPostValue('id'),
                (int)$this->getRequest()->getPostValue('revision')
            );
            $this->messageManager->addSuccessMessage(__('The gift campaign was deleted.'));
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not delete the gift campaign.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Could not delete the gift campaign.'));
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
