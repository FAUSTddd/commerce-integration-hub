<?php

declare(strict_types=1);
namespace App\Admin\EventListener;
use App\Admin\Security\SetupRequestMatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
final readonly class AdminSetupSubscriber implements EventSubscriberInterface
{
    public function __construct(private SetupRequestMatcher $matcher) {}
    public static function getSubscribedEvents(): array { return [KernelEvents::REQUEST => ['onRequest', 9]]; }
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && $this->matcher->matches($event->getRequest())) {
            $event->setResponse(new Response('<!doctype html><html lang="ru"><meta charset="utf-8"><title>Admin setup</title><p>Административный доступ не настроен. Задайте ADMIN_USER и ADMIN_PASSWORD_HASH</p></html>', 503, ['Cache-Control' => 'no-cache, no-store, must-revalidate', 'Content-Type' => 'text/html; charset=UTF-8']));
        }
    }
}
