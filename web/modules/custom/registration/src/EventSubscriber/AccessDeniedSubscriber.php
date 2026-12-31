<?php

namespace Drupal\registration\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableRedirectResponse;
use Drupal\Core\EventSubscriber\HttpExceptionSubscriberBase;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

/**
 * Sends visitors to the sign up page instead of an "Access denied" page.
 */
class AccessDeniedSubscriber extends HttpExceptionSubscriberBase
{
    /**
     * {@inheritdoc}
     */
    protected function getHandledFormats(): array
    {
        return ['html'];
    }

    /**
     * Redirects to the sign up page when access is denied.
     */
    public function on403(ExceptionEvent $event): void
    {
        $routeName = RouteMatch::createFromRequest($event->getRequest())->getRouteName();
        if ($routeName === 'entity.registration.register') {
            // Avoid redirecting the sign up page to itself.
            return;
        }

        $url = Url::fromRoute('entity.registration.register')->setAbsolute()->toString(true);
        $response = new CacheableRedirectResponse($url->getGeneratedUrl());
        $response->addCacheableDependency($url);
        // Vary and invalidate the cached redirect as the denied page would be.
        $response->addCacheableDependency($event->getThrowable());
        $response->addCacheableDependency((new CacheableMetadata())->addCacheTags(['4xx-response']));
        $event->setResponse($response);
    }
}
