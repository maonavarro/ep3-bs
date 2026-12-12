<?php

namespace Ranking\View\Helper;

use Zend\ServiceManager\FactoryInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class RankingNoticeFactory implements FactoryInterface
{

    public function createService(ServiceLocatorInterface $sm)
    {
        return new RankingNotice($sm->getServiceLocator());
    }

}
