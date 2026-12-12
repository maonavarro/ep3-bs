<?php

namespace Ranking;

use Zend\ModuleManager\Feature\AutoloaderProviderInterface;
use Zend\ModuleManager\Feature\ConfigProviderInterface;

/**
 * Ranking module: player profiles, categories, seasons, ranking tables
 * and challenges between players (with booking and double confirmation).
 *
 * Self-contained: it only adds new routes, pages and its own bs_rank_* tables,
 * which are created automatically on first use.
 */
class Module implements AutoloaderProviderInterface, ConfigProviderInterface
{

    public function getAutoloaderConfig()
    {
        return array(
            'Zend\Loader\StandardAutoloader' => array(
                'namespaces' => array(
                    __NAMESPACE__ => __DIR__ . '/src/' . __NAMESPACE__,
                ),
            ),
        );
    }

    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

}
