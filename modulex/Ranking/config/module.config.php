<?php

$frontendRoute = function ($route, $action, array $constraints = array()) {
    return array(
        'type' => $constraints ? 'Segment' : 'Literal',
        'options' => array(
            'route' => $route,
            'defaults' => array(
                'controller' => 'Ranking\Controller\Ranking',
                'action' => $action,
            ),
            'constraints' => $constraints,
        ),
    );
};

$adminRoute = function ($route, $action, array $constraints = array()) {
    return array(
        'type' => $constraints ? 'Segment' : 'Literal',
        'options' => array(
            'route' => $route,
            'defaults' => array(
                'controller' => 'Ranking\Controller\Admin',
                'action' => $action,
            ),
            'constraints' => $constraints,
        ),
    );
};

return array(
    'router' => array(
        'routes' => array(
            'ranking' => array(
                'type' => 'Literal',
                'options' => array(
                    'route' => '/ranking',
                    'defaults' => array(
                        'controller' => 'Ranking\Controller\Ranking',
                        'action' => 'index',
                    ),
                ),
                'may_terminate' => true,
                'child_routes' => array(
                    'profile' => $frontendRoute('/perfil', 'profile'),
                    'player' => $frontendRoute('/jugador/:uid', 'player', array('uid' => '[0-9]+')),
                    'challenges' => $frontendRoute('/retos', 'challenges'),
                    'challenge-new' => $frontendRoute('/retar/:uid', 'challengeNew', array('uid' => '[0-9]+')),
                    'challenge' => $frontendRoute('/reto/:mid', 'challenge', array('mid' => '[0-9]+')),
                    'rules' => $frontendRoute('/reglas', 'rules'),
                    'slots' => $frontendRoute('/disponibilidad', 'slots'),
                    'admin' => array(
                        'type' => 'Literal',
                        'options' => array(
                            'route' => '/admin',
                            'defaults' => array(
                                'controller' => 'Ranking\Controller\Admin',
                                'action' => 'index',
                            ),
                        ),
                        'may_terminate' => true,
                        'child_routes' => array(
                            'players' => $adminRoute('/jugadores', 'players'),
                            'matches' => $adminRoute('/partidos', 'matches'),
                            'match' => $adminRoute('/partido/:mid', 'match', array('mid' => '[0-9]+')),
                            'match-new' => $adminRoute('/registrar-partido', 'matchNew'),
                            'season' => $adminRoute('/temporada', 'season'),
                        ),
                    ),
                ),
            ),
        ),
    ),

    'controllers' => array(
        'invokables' => array(
            'Ranking\Controller\Ranking' => 'Ranking\Controller\RankingController',
            'Ranking\Controller\Admin' => 'Ranking\Controller\AdminController',
        ),
    ),

    'service_manager' => array(
        'factories' => array(
            'Ranking\Service\RankingService' => 'Ranking\Service\RankingServiceFactory',
            'Ranking\Service\ChallengeService' => 'Ranking\Service\ChallengeServiceFactory',
        ),
    ),

    'view_helpers' => array(
        'factories' => array(
            'RankingNotice' => 'Ranking\View\Helper\RankingNoticeFactory',
        ),
    ),

    'view_manager' => array(
        'template_path_stack' => array(
            __DIR__ . '/../view',
        ),
    ),
);
