<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Controller\Adminhtml\Campaign;

use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Throwable;

class Duplicate extends WriteAction
{
    public function execute(): Redirect
    {
        try {
            $campaign = $this->campaigns->get((int)$this->getRequest()->getPostValue('id'));
            if (!$campaign) {
                throw new LocalizedException(__('This campaign is no longer available.'));
            }

            unset($campaign['id'], $campaign['revision'], $campaign['updated_at']);
            unset($campaign['experiment'], $campaign['variant'], $campaign['allocation']);
            $campaign['enabled'] = 0;
            $campaign['name'] = (string)__('Copy of %1', mb_substr($campaign['name'], 0, 100));
            $id = $this->campaigns->save($campaign);
            $this->messageManager->addSuccessMessage(__('A disabled copy was created.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/edit', ['id' => $id]);
        } catch (LocalizedException $error) {
            $this->messageManager->addErrorMessage($error->getMessage());
        } catch (Throwable $error) {
            $this->logger->error('Could not duplicate the gift campaign.', ['exception' => $error]);
            $this->messageManager->addErrorMessage(__('Could not duplicate the gift campaign.'));
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
