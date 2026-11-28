<?php

namespace Base\Service;

use Zend\ServiceManager\FactoryInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class SecurityServiceFactory implements FactoryInterface
{

    const OPTION_KEY = 'service.security.secret';

    public function createService(ServiceLocatorInterface $sm)
    {
        /* Make sure the session manager (and thus the session config) is prepared */

        if ($sm->has('Zend\Session\SessionManager')) {
            $sm->get('Zend\Session\SessionManager');
        }

        return new SecurityService($this->getSecret($sm));
    }

    /**
     * Uses the secret from config/autoload/local.php ('security' => ['secret' => '...']) if provided,
     * otherwise generates a random one once and stores it in the options table.
     */
    protected function getSecret(ServiceLocatorInterface $sm)
    {
        $config = $sm->get('Config');

        if (isset($config['security']['secret'])
            && is_string($config['security']['secret'])
            && strlen($config['security']['secret']) >= 32) {

            return $config['security']['secret'];
        }

        $optionManager = $sm->get('Base\Manager\OptionManager');
        $secret = $optionManager->get(self::OPTION_KEY);

        if (! (is_string($secret) && strlen($secret) >= 32)) {
            $secret = bin2hex(random_bytes(32));
            $optionManager->set(self::OPTION_KEY, $secret);
        }

        return $secret;
    }

}
