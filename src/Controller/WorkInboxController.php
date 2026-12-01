<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{StudioView, UiTranslator, WorkInbox};
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class WorkInboxController
{
    #[Route(WorkInbox::PATH, name: 'work_inbox', methods: ['GET'])]
    public function index(Request $request, WorkInbox $inbox, UiTranslator $i18n): Response
    {
        ['group' => $group, 'source' => $source, 'page' => $page] = WorkInbox::filters($request->query->all());
        $view = $inbox->page($group, $source, $page);
        if ($source === '') {
            $request->attributes->set('studio_inbox_counts', static fn (): array => $view['counts']);
        }
        $returnToInbox = WorkInbox::url($group, $source, $view['page']);
        $locale = $i18n->locale();
        $t = $i18n->trans(...);
        $formatDate = $i18n->formatDate(...);
        $formatTime = $i18n->formatDateTime(...);
        $formatNumber = $i18n->formatNumber(...);
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return StudioView::response('work-inbox', [
            'request' => $request, 'view' => $view, 'group' => $group, 'source' => $source,
            'returnToInbox' => $returnToInbox, 'languageReturnPath' => $returnToInbox,
            'locale' => $locale, 't' => $t, 'formatDate' => $formatDate, 'formatTime' => $formatTime,
            'formatNumber' => $formatNumber, 'escape' => $escape,
        ]);
    }
}
