<?php

namespace Base\View\Helper;

use Zend\ServiceManager\FactoryInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class CsrfTokenFactory implements FactoryInterface
{

    public function createService(ServiceLocatorInterface $sm)
    {
        return new CsrfToken($sm->getServiceLocator()->get('Base\Service\SecurityService'));
    }

}
