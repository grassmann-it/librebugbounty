<?php

namespace App\EventSubscriber;

use App\Service\ReviewQueueService;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class StudioShellSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly ReviewQueueService $reviews)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController'];
    }

    public function onController(ControllerEvent $event): void
    {
        if ($event->isMainRequest()) {
            $event->getRequest()->attributes->set('studio_review_ready_count', $this->reviewFooterCount(...));
        }
    }

    private function reviewFooterCount(): ?int
    {
        try {
            return $this->reviews->readyCount();
        } catch (TableNotFoundException|InvalidFieldNameException) {
            // Settings and system status must remain available before migration.
            return null;
        }
    }
}
