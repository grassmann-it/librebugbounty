<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{StudioView, UiTranslator, WorkflowCosts};
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class WorkflowCostsController
{
    #[Route(WorkflowCosts::PATH, name: 'workflow_costs', methods: ['GET'])]
    public function page(Request $request, WorkflowCosts $costs, UiTranslator $i18n, Connection $db): Response
    {
        $report = $costs->report();
        if ($report === null) {
            $request->attributes->remove('studio_review_ready_count');
            $request->attributes->remove('studio_review_overdue_count');
            $request->attributes->remove('studio_report_ready_count');
            $request->attributes->remove('studio_inbox_counts');
        } elseif (!$db->fetchOne("SELECT 1 FROM pragma_table_info('finding') WHERE name='status'")) {
            // The review counters need finding.status even when the report can render without it.
            $request->attributes->remove('studio_review_ready_count');
            $request->attributes->remove('studio_review_overdue_count');
        }
        $locale = $i18n->locale();
        $t = $i18n->trans(...);
        $formatNumber = $i18n->formatNumber(...);
        $formatUsd = $i18n->formatUsd(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $languageReturnPath = $request->getRequestUri();

        return StudioView::response('workflow-costs', get_defined_vars());
    }
}
