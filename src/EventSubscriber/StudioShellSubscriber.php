<?php

namespace App\EventSubscriber;

use App\Service\IntakeActivityService;
use App\Service\ReviewQueueService;
use App\Service\SettingsService;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class StudioShellSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ReviewQueueService $reviews,
        private readonly SettingsService $settings,
        private readonly IntakeActivityService $intake,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController'];
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || preg_match('~^/(?:api/|artifacts/|review/[^/]+/interactive/)~', $request->getPathInfo())) {
            return;
        }

        try {
            $request->attributes->set('studio_theme', $this->settings->uiTheme());
        } catch (DriverException) {
            // The shell is also used while the database is being upgraded.
        }
        $request->attributes->set('studio_review_ready_count', $this->reviewFooterCount(...));
        $request->attributes->set('studio_intake_session_count', fn (): int => $this->intakeFooterCount($request));
    }

    private function intakeFooterCount(Request $request): int
    {
        try {
            return $this->intake->activeSessionCount($this->intake->browserId($request));
        } catch (DriverException) {
            return 0;
        }
    }

    private function reviewFooterCount(): ?int
    {
        try {
            return $this->reviews->readyCount();
        } catch (DriverException) {
            // Settings and system status must remain available before migration.
            return null;
        }
    }
}
