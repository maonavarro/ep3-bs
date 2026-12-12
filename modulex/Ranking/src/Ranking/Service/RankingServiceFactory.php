<?php

namespace Ranking\Service;

use Zend\ServiceManager\FactoryInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class RankingServiceFactory implements FactoryInterface
{

    public function createService(ServiceLocatorInterface $sm)
    {
        return new RankingService(
            $sm->get('Zend\Db\Adapter\Adapter'),
            $sm->get('Base\Manager\OptionManager'));
    }

}
