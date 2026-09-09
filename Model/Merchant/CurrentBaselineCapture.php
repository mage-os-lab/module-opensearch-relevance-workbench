<?php

declare(strict_types=1);

namespace MageOS\OpenSearchRelevanceWorkbench\Model\Merchant;

use MageOS\OpenSearchRelevanceWorkbench\Model\Activation\LiveActivation;
use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\BaselineCaptureResult;
use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\BaselineTemplate;
use MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\StockBaselineCapture;
use MageOS\OpenSearchRelevanceWorkbench\Model\QuerySnapshot\ApprovedQuerySnapshot;

class CurrentBaselineCapture
{
    public function __construct(
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Baseline\StockBaselineCaptureService $captureService,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\FieldBoostCompiler $compiler,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\Configuration\BoundedTemplateSearch $search,
        private readonly \MageOS\OpenSearchRelevanceWorkbench\Model\CanonicalJson $json
    ) {
    }

    public function capture(ApprovedQuerySnapshot $snapshot, ?LiveActivation $current): StockBaselineCapture
    {
        $capture = $this->captureService->capture($snapshot);
        $boosts = $current?->getTransformation()['boosts'] ?? [];
        if ($boosts === []) {
            return $capture;
        }
        $original = $capture->getCaptureResult()->getTemplate();
        $compiled = $this->compiler->compile($original, $capture->getFieldCapabilities(), $boosts);
        $template = new BaselineTemplate(
            $compiled->getTemplate(), $original->getQueryTextPaths(), $compiled->getConfigurationHash()
        );
        $evidence = [];
        foreach (array_slice($snapshot->getEntries(), 0, ReviewPolicy::QUERY_COUNT) as $entry) {
            $result = $this->search->execute($template, $entry->getQueryText(), $capture->getIndexEvidence()->getPhysicalIndex(), 12);
            $evidence[] = ['query_text_hash' => $entry->getQueryHash(), 'mapped_request_hash' => $result['request_hash']];
        }
        $remote = $capture->getRemoteConfiguration();
        $remote['query'] = $this->json->encode($compiled->getTemplate()['body']);
        return new StockBaselineCapture(
            new BaselineCaptureResult($template, $evidence), $capture->getIndexEvidence(),
            $capture->getFieldCapabilities(), $remote,
            $this->json->hash(['kind' => 'CURRENT_BASELINE', 'stock_hash' => $capture->getConfigurationHash(),
                'activation' => $current->getActivationUuid(), 'template_hash' => $template->getTemplateHash()])
        );
    }
}
