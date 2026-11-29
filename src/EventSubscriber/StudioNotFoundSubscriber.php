<?php

namespace App\EventSubscriber;

use App\Service\StudioErrorPage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

final class StudioNotFoundSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly StudioErrorPage $errors)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onException', -1]];
    }

    public function onException(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$error instanceof NotFoundHttpException
            || !$error->getPrevious() instanceof ResourceNotFoundException
            || $request->getPreferredFormat() !== 'html'
            || preg_match('~^/(?:api|internal|artifacts|css|fonts|js|docs/images)(?:/|$)~', $request->getPathInfo())) {
            return;
        }

        $event->setResponse($this->errors->render($request, 404, 'Für diese Adresse gibt es keine Seite.'));
    }
}
