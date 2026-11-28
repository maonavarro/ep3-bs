<?php

namespace Base\View\Helper;

use Base\Service\SecurityService;
use Zend\View\Helper\AbstractHelper;

/**
 * Returns the CSRF token of the current session, e.g. for links confirming destructive actions:
 *
 * $this->url('...', [], ['query' => ['confirmed' => 'true', 'csrf_token' => $this->csrfToken()]])
 */
class CsrfToken extends AbstractHelper
{

    protected $securityService;

    public function __construct(SecurityService $securityService)
    {
        $this->securityService = $securityService;
    }

    public function __invoke()
    {
        return $this->securityService->getCsrfToken();
    }

}
