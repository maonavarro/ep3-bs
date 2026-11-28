<?php

namespace Base\Listener;

use Base\Service\SecurityService;
use RuntimeException;
use Zend\Http\Request as HttpRequest;
use Zend\Http\Response as HttpResponse;
use Zend\Mvc\MvcEvent;
use Zend\ServiceManager\ServiceLocatorInterface;

/**
 * Application wide CSRF protection.
 *
 * - Every POST request must carry the session's CSRF token (form field "csrf_token"
 *   or "X-CSRF-Token" header).
 * - Every GET request confirming a destructive action (?confirmed=true) must carry it
 *   as query parameter "csrf_token" as well.
 * - The token is automatically injected into every <form method="post"> of HTML responses,
 *   so existing and custom (modulex) forms are covered without template changes.
 */
class CsrfListener
{

    protected $serviceManager;
    protected $securityService;

    public function __construct(ServiceLocatorInterface $serviceManager)
    {
        $this->serviceManager = $serviceManager;
    }

    protected function getSecurityService()
    {
        if (! $this->securityService) {
            $this->securityService = $this->serviceManager->get('Base\Service\SecurityService');
        }

        return $this->securityService;
    }

    /**
     * Controller dispatch listener (runs before the action).
     */
    public function onDispatch(MvcEvent $e)
    {
        $request = $e->getRequest();

        if (! $request instanceof HttpRequest) {
            return;
        }

        if ($request->isPost()) {
            $token = $request->getPost(SecurityService::CSRF_FIELD);

            if (! $token) {
                $header = $request->getHeader('X-CSRF-Token');

                if ($header) {
                    $token = $header->getFieldValue();
                }
            }
        } else if ($request->getQuery('confirmed') == 'true') {
            $token = $request->getQuery(SecurityService::CSRF_FIELD);
        } else {
            return;
        }

        if (! $this->getSecurityService()->isValidCsrfToken($token)) {
            throw new RuntimeException('Your session has expired or the request was invalid. Please go back, reload the page and try again.');
        }
    }

    /**
     * Injects the CSRF token into all POST forms of HTML responses.
     */
    public function onFinish(MvcEvent $e)
    {
        $response = $e->getResponse();

        if (! $response instanceof HttpResponse) {
            return;
        }

        $contentType = $response->getHeaders()->get('Content-Type');

        if ($contentType && ! str_contains(strtolower($contentType->getFieldValue()), 'html')) {
            return;
        }

        $content = $response->getContent();

        if (! (is_string($content) && stripos($content, '<form') !== false)) {
            return;
        }

        $securityService = $this->getSecurityService();

        $content = preg_replace_callback('/<form\b[^>]*>/i', function ($matches) use ($securityService) {
            $tag = $matches[0];

            if (! preg_match('/\bmethod\s*=\s*["\']?post\b/i', $tag)) {
                return $tag;
            }

            return $tag . sprintf('<input type="hidden" name="%s" value="%s">',
                SecurityService::CSRF_FIELD, $securityService->getCsrfToken());
        }, $content);

        if (is_string($content)) {
            $response->setContent($content);
        }
    }

}
