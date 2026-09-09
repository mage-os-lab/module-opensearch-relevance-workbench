<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Controller\Adminhtml\Merchant;

class Update extends \Magento\Backend\App\Action implements \Magento\Framework\App\Action\HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_OpenSearchRelevanceWorkbench::merchant_review';

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Merchant\ReviewService $reviews,
        private readonly \Magento\Backend\Model\Auth\Session $auth,
        private readonly \Magento\Store\Api\StoreRepositoryInterface $stores,
        private readonly \Magento\Framework\Data\Form\FormKey\Validator $formKeyValidator
    ) {
        parent::__construct($context);
    }

    public function execute(): \Magento\Framework\Controller\Result\Redirect
    {
        $params = [];
        try {
            if (!$this->formKeyValidator->validate($this->getRequest())) {
                throw new \RuntimeException('Your session expired. Reload the page before continuing.');
            }
            $input = $this->getRequest()->getParams();
            $storeId = $this->positiveInteger($input['store_id'] ?? null);
            $this->stores->getActiveStoreById($storeId);
            $params['store_id'] = $storeId;
            $actor = (int)($this->auth->getUser()?->getId() ?? 0);
            $action = is_string($input['action'] ?? null) ? $input['action'] : '';
            if ($action === 'start') {
                $review = $this->reviews->start($storeId, $actor, $this->positiveInteger($input['days'] ?? null));
            } else {
                $id = $input['review_id'] ?? '';
                if (!is_string($id) || !preg_match('/\A[0-9a-f-]{36}\z/D', $id)) {
                    throw new \InvalidArgumentException('The review could not be found.');
                }
                $params['review_id'] = $id;
                $review = $this->reviews->act(
                    $id, $actor, $this->positiveInteger($input['revision'] ?? null), $action, $input,
                    $this->_authorization->isAllowed('MageOS_OpenSearchRelevanceWorkbench::apply_live_configuration'),
                    $storeId
                );
            }
            $params['store_id'] = (int)$review['store_id'];
            $params['review_id'] = (string)$review['id'];
            if ($action === 'save') {
                $this->messageManager->addSuccessMessage(__('Your ratings are saved. You can return to this review later.'));
            } elseif ($action === 'apply') {
                $this->messageManager->addSuccessMessage(__('The reviewed settings are now live for this store view.'));
            } elseif ($action === 'restore') {
                $this->messageManager->addSuccessMessage(__('The previous search settings have been restored for this store view.'));
            }
        } catch (\Throwable $exception) {
            $this->messageManager->addErrorMessage(__($exception->getMessage()));
        }
        return $this->resultRedirectFactory->create()->setPath('osrw/merchant/index', $params);
    }

    private function positiveInteger(mixed $value): int
    {
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value < 1) {
            throw new \InvalidArgumentException('Choose a valid store and review.');
        }
        return (int)$value;
    }
}
