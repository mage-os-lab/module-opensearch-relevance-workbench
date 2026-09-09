<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Workbench;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\View\Result\PageFactory;
use MageOS\OpenSearchRelevanceWorkbench\Model\Admin\StoreContext;
use Throwable;

class Index extends Action
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::view';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly StoreContext $storeContext
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $requestedStoreId = $this->getRequest()->getParam('store_id');

        if ($requestedStoreId !== null) {
            try {
                if (is_array($requestedStoreId) || !ctype_digit((string)$requestedStoreId)) {
                    throw new \InvalidArgumentException('Store context must be a non-negative integer');
                }

                $this->storeContext->select((int)$requestedStoreId);
            } catch (Throwable) {
                $this->messageManager->addErrorMessage(
                    __('The selected store view is unavailable. The previous catalog focus was preserved.')
                );
            }
        }

        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->prepend((string)__('OpenSearch Relevance Workbench'));

        return $page;
    }
}
