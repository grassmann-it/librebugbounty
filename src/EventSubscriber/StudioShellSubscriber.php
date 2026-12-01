<?php

namespace App\EventSubscriber;

use App\Service\DisclosureStageOverview;
use App\Service\IntakeActivityService;
use App\Service\ReviewQueueService;
use App\Service\SettingsService;
use App\Service\WorkInbox;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class StudioShellSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ReviewQueueService $reviews,
        private readonly DisclosureStageOverview $disclosure,
        private readonly CacheInterface $cache,
        private readonly IntakeActivityService $intake,
        private readonly WorkInbox $inbox,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController'];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if ($event->isMainRequest() && !preg_match('~^/(?:api/|artifacts/|review/[^/]+/interactive/)~', $request->getPathInfo())) {
            $request->attributes->set('studio_theme', $this->settings->uiTheme());
            $request->attributes->set('studio_review_ready_count', fn (): int => $this->reviews->readyCount($this->cache));
            $request->attributes->set('studio_review_overdue_count', $this->reviewOverdueCount(...));
            $request->attributes->set('studio_intake_footer_activity', fn (): array => $this->intakeFooterActivity($request));
            $request->attributes->set('studio_inbox_counts', $this->inbox->counts(...));
            $request->attributes->set('studio_report_ready_count', function () use ($request): int {
                static $count = null;
                return $count ??= str_starts_with($request->getPathInfo(), '/review')
                    ? $this->cache->get('studio.report_ready_count', function (ItemInterface $item): int {
                        $item->expiresAfter(5);
                        return $this->disclosure->readyCount();
                    }, 0.0)
                    : $this->disclosure->readyCount();
            });
        }
    }

    private function intakeFooterActivity(Request $request): array
    {
        try {
            return $this->intake->footerActivity($this->intake->browserId($request));
        } catch (DriverException) {
            return ['count' => 0, 'duration' => null];
        }
    }

    private function reviewOverdueCount(): int
    {
        return $this->cache->get('studio.review_overdue_count', function (ItemInterface $item): int {
            $item->expiresAfter(10);
            return $this->reviews->overdueCount();
        }, 0.0);
    }
}
