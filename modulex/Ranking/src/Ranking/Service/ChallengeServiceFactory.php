<?php

namespace Ranking\Service;

use Zend\ServiceManager\FactoryInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class ChallengeServiceFactory implements FactoryInterface
{

    public function createService(ServiceLocatorInterface $sm)
    {
        $validator = new UserSquareValidator(
            $sm->get('Booking\Manager\BookingManager'),
            $sm->get('Booking\Manager\ReservationManager'),
            $sm->get('Event\Manager\EventManager'),
            $sm->get('Square\Manager\SquareManager'),
            $sm->get('User\Manager\UserSessionManager'),
            $sm->get('Base\Manager\OptionManager'));

        $validator->setTranslator($sm->get('Translator'));

        return new ChallengeService(
            $sm->get('Ranking\Service\RankingService'),
            $validator,
            $sm->get('Booking\Service\BookingService'),
            $sm->get('Booking\Manager\BookingManager'),
            $sm->get('Square\Manager\SquareManager'),
            $sm->get('User\Manager\UserManager'),
            $sm->get('User\Service\MailService'),
            $sm->get('Base\Service\MailService'),
            $sm->get('Base\Manager\OptionManager'),
            $sm->get('Base\Manager\ConfigManager'));
    }

}
