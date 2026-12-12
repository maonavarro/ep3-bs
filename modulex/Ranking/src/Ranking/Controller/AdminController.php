<?php

namespace Ranking\Controller;

use Ranking\Service\ChallengeService;
use Ranking\Service\RankingService;
use RuntimeException;
use Zend\Mvc\Controller\AbstractActionController;

/**
 * Ranking administration: categories, settings, players, matches and seasons.
 * Available for administrators and assistants with user administration rights.
 */
class AdminController extends AbstractActionController
{

    const PRIVILEGE = 'admin.user';

    /**
     * @return RankingService
     */
    protected function ranking()
    {
        return @$this->getServiceLocator()->get('Ranking\Service\RankingService');
    }

    /**
     * @return ChallengeService
     */
    protected function challenges()
    {
        return @$this->getServiceLocator()->get('Ranking\Service\ChallengeService');
    }

    protected function back($route, array $params = array())
    {
        return $this->redirect()->toRoute($route, $params);
    }

    /**
     * Categories and point settings.
     */
    public function indexAction()
    {
        $this->authorize(self::PRIVILEGE);

        $ranking = $this->ranking();

        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();

            try {
                if (isset($post['save-settings'])) {
                    foreach (array_keys(RankingService::$defaults) as $key) {
                        $field = str_replace('.', '_', $key);

                        if (isset($post[$field]) && is_numeric($post[$field])) {
                            $ranking->setSetting($key, $post[$field]);
                        }
                    }

                    $this->flashMessenger()->addSuccessMessage('Ajustes del ranking guardados.');
                } else if (isset($post['save-categories'])) {
                    foreach ((array) ($post['categories'] ?? array()) as $cid => $category) {
                        if (! is_array($category)) {
                            continue;
                        }

                        $ranking->saveCategory((int) $cid, $category['name'] ?? '', $category['position'] ?? 1,
                            $category['description'] ?? '', empty($category['enabled']) ? 'disabled' : 'enabled');
                    }

                    if (trim($post['new_name'] ?? '') !== '') {
                        $ranking->saveCategory(null, $post['new_name'], $post['new_position'] ?? 99, $post['new_description'] ?? '');
                    }

                    $this->flashMessenger()->addSuccessMessage('Categorías guardadas.');
                }
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());
            }

            return $this->back('ranking/admin');
        }

        $settings = array();

        foreach (array_keys(RankingService::$defaults) as $key) {
            $settings[$key] = $ranking->getSettingInt($key);
        }

        $playersPerCategory = array();

        foreach ($ranking->getPlayers() as $player) {
            $playersPerCategory[$player['cid']] = ($playersPerCategory[$player['cid']] ?? 0) + 1;
        }

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'categories' => $ranking->getCategories(false),
            'settings' => $settings,
            'playersPerCategory' => $playersPerCategory,
            'disputed' => count($ranking->getMatches('disputed')),
            'season' => $ranking->getActiveSeason(),
        );
    }

    /**
     * Players: assign categories, activate or deactivate, add users to the ranking.
     */
    public function playersAction()
    {
        $this->authorize(self::PRIVILEGE);

        $ranking = $this->ranking();

        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();

            try {
                foreach ((array) ($post['players'] ?? array()) as $uid => $player) {
                    if (! is_array($player)) {
                        continue;
                    }

                    $ranking->savePlayer((int) $uid, array(
                        'cid' => $player['cid'] ?? null,
                        'status' => empty($player['active']) ? 'inactive' : 'active',
                    ));
                }

                $add = trim((string) ($post['add'] ?? ''));

                if ($add !== '') {
                    $userManager = @$this->getServiceLocator()->get('User\Manager\UserManager');

                    $users = $userManager->getBy(is_numeric($add) ? array('uid' => (int) $add) : array('email' => $add));

                    if (! $users) {
                        throw new RuntimeException('No encontramos un usuario con ese correo o número.');
                    }

                    $newUser = current($users);

                    $ranking->savePlayer($newUser->need('uid'), array(
                        'status' => 'active',
                        'cid' => $post['add_cid'] ?? $ranking->getEntryCategoryId(),
                    ));

                    $this->flashMessenger()->addSuccessMessage(sprintf('%s quedó inscrito en el ranking.', $newUser->need('alias')));
                } else {
                    $this->flashMessenger()->addSuccessMessage('Jugadores guardados.');
                }
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());
            }

            return $this->back('ranking/admin/players');
        }

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'players' => $ranking->getPlayers(false),
            'categories' => $ranking->getCategories(false),
        );
    }

    /**
     * All matches, with disputed ones first.
     */
    public function matchesAction()
    {
        $this->authorize(self::PRIVILEGE);

        $ranking = $this->ranking();
        $status = $this->params()->fromQuery('estado');

        if ($status && ! in_array($status, array('pending', 'accepted', 'reported', 'confirmed', 'disputed', 'rejected', 'cancelled', 'expired', 'annulled'))) {
            $status = null;
        }

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'matches' => $ranking->getMatches($status, 300),
            'disputed' => $status ? array() : $ranking->getMatches('disputed'),
            'status' => $status,
        );
    }

    /**
     * One match: decide the result or annul it.
     */
    public function matchAction()
    {
        $this->authorize(self::PRIVILEGE);

        $mid = (int) $this->params()->fromRoute('mid');
        $ranking = $this->ranking();
        $match = $ranking->getMatch($mid);

        if (! $match) {
            throw new RuntimeException('Este partido no existe.');
        }

        if ($this->getRequest()->isPost()) {
            try {
                if ($this->params()->fromPost('do') == 'annul') {
                    $this->challenges()->adminAnnul($mid, $this->params()->fromPost('note'));
                    $this->flashMessenger()->addSuccessMessage('Partido anulado. No cuenta para el ranking.');
                } else {
                    $this->challenges()->adminDecide($mid, (int) $this->params()->fromPost('winner'),
                        $this->params()->fromPost('score'), $this->params()->fromPost('note'));
                    $this->flashMessenger()->addSuccessMessage('Resultado guardado y confirmado.');
                }
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());
            }

            return $this->back('ranking/admin/match', array('mid' => $mid));
        }

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'match' => $match,
            'slot' => $this->challenges()->describeSlot($match, false),
        );
    }

    /**
     * Register a match played outside of a challenge.
     */
    public function matchNewAction()
    {
        $this->authorize(self::PRIVILEGE);

        $ranking = $this->ranking();

        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();

            try {
                $a = (int) ($post['player_a'] ?? 0);
                $b = (int) ($post['player_b'] ?? 0);
                $winner = ($post['winner'] ?? '') == 'b' ? $b : $a;

                $this->challenges()->adminRecord($a, $b, $winner, $post['score'] ?? '', $post['date'] ?? '');

                $this->flashMessenger()->addSuccessMessage('Partido registrado. Ya cuenta para el ranking.');

                return $this->back('ranking/admin/matches');
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());

                return $this->back('ranking/admin/match-new');
            }
        }

        $players = array_filter($ranking->getPlayers(), array($ranking, 'isActivePlayer'));

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'players' => $players,
            'categories' => $ranking->getCategories(false),
        );
    }

    /**
     * Season: preview promotions and relegations, close it and start the next one.
     */
    public function seasonAction()
    {
        $this->authorize(self::PRIVILEGE);

        $ranking = $this->ranking();
        $season = $ranking->getActiveSeason();

        if ($this->getRequest()->isPost()) {
            try {
                if ($this->params()->fromPost('confirm') != 'on') {
                    throw new RuntimeException('Marque la casilla de confirmación para cerrar la temporada.');
                }

                $ranking->closeSeason($this->params()->fromPost('name'));

                $this->flashMessenger()->addSuccessMessage(sprintf('La %s quedó cerrada, se aplicaron los ascensos y descensos y empezó la nueva temporada.', $season['name']));
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());
            }

            return $this->back('ranking/admin/season');
        }

        return array(
            'user' => $this->authorize(self::PRIVILEGE),
            'season' => $season,
            'seasons' => $ranking->getSeasons(),
            'movements' => $ranking->getSeasonMovements($season['seid']),
            'categories' => $ranking->getCategories(false),
            'promote' => $ranking->getSettingInt('ranking.season.promote'),
            'relegate' => $ranking->getSettingInt('ranking.season.relegate'),
        );
    }

}
