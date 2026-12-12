<?php

namespace Ranking\Controller;

use DateTime;
use Ranking\Service\ChallengeService;
use Ranking\Service\RankingService;
use RuntimeException;
use Zend\Mvc\Controller\AbstractActionController;

class RankingController extends AbstractActionController
{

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

    protected function sessionUser()
    {
        return @$this->getServiceLocator()->get('User\Manager\UserSessionManager')->getSessionUser();
    }

    protected function toLogin($route, array $params = array())
    {
        $this->redirectBack()->setOrigin($route, $params);

        return $this->redirect()->toRoute('user/login');
    }

    /**
     * Ranking tables of the active (or a past) season, per category.
     */
    public function indexAction()
    {
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking');
        }

        $ranking = $this->ranking();

        $season = $ranking->getActiveSeason();
        $seid = $this->params()->fromQuery('temporada');

        if ($seid && is_numeric($seid) && ($pastSeason = $ranking->getSeason($seid))) {
            $season = $pastSeason;
        }

        $me = $ranking->getPlayer($user->need('uid'));
        $challengeService = $this->challenges();

        $standings = $ranking->getStandings($season['seid']);
        $challengeable = array();

        if ($season['status'] == 'active' && $ranking->isActivePlayer($me)) {
            foreach ($standings as $list) {
                foreach ($list as $row) {
                    if ($row['uid'] != $me['uid'] && ! $challengeService->getChallengeBlocker($user, $row['uid'])) {
                        $challengeable[$row['uid']] = true;
                    }
                }
            }
        }

        $movements = array();

        if ($season['status'] == 'closed') {
            foreach ($ranking->getSeasonResults($season['seid']) as $result) {
                $movements[$result['uid']] = $result['movement'];
            }
        } else {
            foreach ($ranking->getSeasonMovements($season['seid']) as $uid => $movement) {
                $movements[$uid] = $movement['movement'];
            }
        }

        return array(
            'user' => $user,
            'me' => $me,
            'season' => $season,
            'seasons' => $ranking->getSeasons(),
            'categories' => $ranking->getCategories(),
            'standings' => $standings,
            'challengeable' => $challengeable,
            'movements' => $movements,
            'pendingActions' => $me ? $ranking->countActionsForPlayer($me['uid']) : 0,
            'pointsWin' => $ranking->getSettingInt('ranking.points.win'),
            'pointsLoss' => $ranking->getSettingInt('ranking.points.loss'),
            'promote' => $ranking->getSettingInt('ranking.season.promote'),
            'relegate' => $ranking->getSettingInt('ranking.season.relegate'),
        );
    }

    /**
     * Own player profile: join or leave the ranking, playing data and notifications.
     */
    public function profileAction()
    {
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking/profile');
        }

        $ranking = $this->ranking();
        $me = $ranking->getPlayer($user->need('uid'));

        if ($this->getRequest()->isPost()) {
            $post = $this->params()->fromPost();

            if (isset($post['leave'])) {
                $ranking->savePlayer($user->need('uid'), array('status' => 'inactive'));

                $this->flashMessenger()->addSuccessMessage('Ya no aparece en el ranking. Sus partidos anteriores se conservan.');

                return $this->redirect()->toRoute('ranking/profile');
            }

            $hand = $post['hand'] ?? '';

            if (! in_array($hand, array('', 'diestro', 'zurdo'))) {
                $hand = '';
            }

            $data = array();

            /* The player chooses the starting category only when joining; afterwards only the administration moves players */
            if (! ($me && $me['cid'])) {
                $categories = $ranking->getCategories();
                $cid = (int) ($post['cid'] ?? 0);

                if (! isset($categories[$cid])) {
                    $this->flashMessenger()->addErrorMessage('Elija la categoría con la que quiere empezar.');

                    return $this->redirect()->toRoute('ranking/profile');
                }

                $data['cid'] = $cid;
            }

            $ranking->savePlayer($user->need('uid'), $data + array(
                'status' => 'active',
                'hand' => $hand,
                'level_note' => $post['level_note'] ?? '',
                'availability' => $post['availability'] ?? '',
                'about' => $post['about'] ?? '',
                'notifications' => empty($post['notifications']) ? 0 : 1,
                'share_phone' => empty($post['share_phone']) ? 0 : 1,
            ));

            $this->flashMessenger()->addSuccessMessage($me && $me['status'] == 'active'
                ? 'Su perfil de jugador quedó guardado.'
                : '¡Bienvenido al ranking! Ya puede retar a otros jugadores.');

            return $this->redirect()->toRoute('ranking/profile');
        }

        return array(
            'user' => $user,
            'me' => $me,
            'categories' => $ranking->getCategories(false),
            'enabledCategories' => $ranking->getCategories(),
            'entryCategory' => $ranking->getCategory($ranking->getEntryCategoryId()),
            'phone' => (string) $user->getMeta('phone'),
        );
    }

    /**
     * Public (for logged in users) profile of a player with stats and recent matches.
     */
    public function playerAction()
    {
        $uid = (int) $this->params()->fromRoute('uid');
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking/player', array('uid' => $uid));
        }

        $ranking = $this->ranking();
        $player = $ranking->getPlayer($uid);

        if (! ($player && ($player['status'] == 'active' || $uid == $user->need('uid') || $user->can('admin.user')))) {
            throw new RuntimeException('Este jugador no está en el ranking.');
        }

        $matches = array_filter($ranking->getMatchesOfPlayer($uid, 30), function ($match) {
            return in_array($match['status'], array('confirmed', 'accepted', 'reported', 'disputed'));
        });

        return array(
            'user' => $user,
            'player' => $player,
            'category' => $player['cid'] ? $ranking->getCategory($player['cid']) : null,
            'standing' => $ranking->getStandingOf($uid),
            'matches' => $matches,
            'blocker' => $uid == $user->need('uid') ? null : $this->challenges()->getChallengeBlocker($user, $uid),
            'isMe' => $uid == $user->need('uid'),
        );
    }

    /**
     * My challenges: what needs my action, upcoming matches and history.
     */
    public function challengesAction()
    {
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking/challenges');
        }

        $ranking = $this->ranking();
        $uid = $user->need('uid');

        $groups = array('todo' => array(), 'waiting' => array(), 'history' => array());

        foreach ($ranking->getMatchesOfPlayer($uid) as $match) {
            if ($ranking->getNextActionFor($match, $uid)) {
                $groups['todo'][] = $match;
            } else if (in_array($match['status'], RankingService::$openStatuses)) {
                $groups['waiting'][] = $match;
            } else {
                $groups['history'][] = $match;
            }
        }

        return array(
            'user' => $user,
            'me' => $ranking->getPlayer($uid),
            'groups' => $groups,
            'ranking' => $ranking,
        );
    }

    /**
     * Challenge a player: choose court, date and a free time.
     */
    public function challengeNewAction()
    {
        $rivalUid = (int) $this->params()->fromRoute('uid');
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking/challenge-new', array('uid' => $rivalUid));
        }

        $ranking = $this->ranking();
        $challengeService = $this->challenges();

        /* Rescheduling: a new proposal that replaces an open challenge with the same player */
        $replacesMid = (int) ($this->params()->fromPost('reprogramar') ?: $this->params()->fromQuery('reprogramar'));
        $replaced = null;

        if ($replacesMid) {
            $replaced = $ranking->getMatch($replacesMid);
            $uid = $user->need('uid');

            if (! $replaced || ! in_array($rivalUid, array($replaced['challenger_uid'], $replaced['rival_uid']))
                || ! in_array($uid, array($replaced['challenger_uid'], $replaced['rival_uid']))) {
                throw new RuntimeException('Este reto no es suyo.');
            }

            $cancelBlocker = $challengeService->getCancelBlocker($user, $replaced);

            if ($cancelBlocker) {
                $this->flashMessenger()->addErrorMessage($cancelBlocker);

                return $this->redirect()->toRoute('ranking/challenge', array('mid' => $replacesMid));
            }
        }

        $blocker = $challengeService->getChallengeBlocker($user, $rivalUid, $replacesMid ?: null);

        if ($blocker) {
            $this->flashMessenger()->addErrorMessage($blocker);

            return $replacesMid
                ? $this->redirect()->toRoute('ranking/challenge', array('mid' => $replacesMid))
                : $this->redirect()->toRoute('ranking');
        }

        $rival = $ranking->getPlayer($rivalUid);
        $squares = $this->getBookableSquares();

        if (! $squares) {
            throw new RuntimeException('No hay canchas disponibles para reservar.');
        }

        $values = array(
            'sid' => key($squares),
            'date' => (new DateTime('+1 day'))->format('Y-m-d'),
            'time' => '',
            'duration' => '',
            'message' => '',
        );

        if ($replaced) {
            $values['reason'] = '';

            if (isset($squares[$replaced['sid']])) {
                $values['sid'] = $replaced['sid'];
            }

            if ($replaced['date'] && $replaced['date'] >= (new DateTime())->format('Y-m-d')) {
                $values['date'] = $replaced['date'];
            }
        }

        if ($this->getRequest()->isPost()) {
            $values = array_merge($values, array_intersect_key($this->params()->fromPost(), $values));

            try {
                $durations = $this->getDurations($squares[$values['sid']] ?? current($squares));
                $duration = isset($durations[$values['duration']]) ? (int) $values['duration'] : (int) key($durations);

                if (! preg_match('/^\d{2}:\d{2}$/', $values['time'])) {
                    throw new RuntimeException('Elija la hora del partido.');
                }

                $start = new DateTime($values['date'] . ' ' . $values['time']);
                $end = (clone $start)->modify('+' . $duration . ' seconds');

                if ($end->format('Y-m-d') != $start->format('Y-m-d') && $end->format('H:i') != '00:00') {
                    throw new RuntimeException('El partido debe terminar el mismo día.');
                }

                $timeEnd = $end->format('H:i') == '00:00' ? '24:00' : $end->format('H:i');

                if ($replaced) {
                    $mid = $challengeService->reschedule($user, $replacesMid, $values['sid'], $values['date'],
                        $start->format('H:i'), $timeEnd, $values['reason']);

                    $this->flashMessenger()->addSuccessMessage(sprintf('Nuevo horario enviado a %s. El horario anterior quedó cancelado; le avisaremos cuando responda.', $rival['alias']));
                } else {
                    $mid = $challengeService->create($user, $rivalUid, $values['sid'], $values['date'],
                        $start->format('H:i'), $timeEnd, $values['message']);

                    $this->flashMessenger()->addSuccessMessage(sprintf('Reto enviado a %s y cancha apartada a su nombre. Le avisaremos por correo cuando responda.', $rival['alias']));
                }

                return $this->redirect()->toRoute('ranking/challenge', array('mid' => $mid));
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());

                return $this->redirect()->toRoute('ranking/challenge-new', array('uid' => $rivalUid),
                    array('query' => $values + ($replaced ? array('reprogramar' => $replacesMid) : array())));
            }
        }

        $query = $this->params()->fromQuery();

        foreach (array_keys($values) as $key) {
            if (isset($query[$key]) && is_string($query[$key])) {
                $values[$key] = $query[$key];
            }
        }

        if (! isset($squares[$values['sid']])) {
            $values['sid'] = key($squares);
        }

        $squareInfo = array();

        foreach ($squares as $sid => $square) {
            $squareInfo[$sid] = array(
                'name' => $square->need('name'),
                'durations' => $this->getDurations($square),
            );
        }

        return array(
            'user' => $user,
            'rival' => $rival,
            'squares' => $squareInfo,
            'values' => $values,
            'minDate' => (new DateTime())->format('Y-m-d'),
            'replaced' => $replaced,
            'replacedSlot' => $replaced ? $challengeService->describeSlot($replaced, false) : null,
        );
    }

    /**
     * JSON: free start times of a court on a date for the logged in user (used by the challenge form).
     */
    public function slotsAction()
    {
        $user = $this->sessionUser();

        if (! $user) {
            return $this->jsonViewModel(array('error' => 'Su sesión terminó. Vuelva a ingresar.'));
        }

        $sid = $this->params()->fromQuery('sid');
        $date = $this->params()->fromQuery('date');
        $duration = (int) $this->params()->fromQuery('duration', 3600);

        $squares = $this->getBookableSquares();

        if (! (isset($squares[$sid]) && is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))) {
            return $this->jsonViewModel(array('slots' => array()));
        }

        $square = $squares[$sid];

        if (! isset($this->getDurations($square)[$duration])) {
            $duration = (int) key($this->getDurations($square));
        }

        $squareValidator = @$this->getServiceLocator()->get('Square\Service\SquareValidator');

        $slots = array();
        $now = new DateTime();

        $dayStart = new DateTime($date . ' ' . $square->need('time_start'));
        $dayEnd = new DateTime($date . ' ' . ($square->need('time_end') == '00:00:00' ? '23:59:59' : $square->need('time_end')));
        $step = max(900, (int) $square->need('time_block'));

        for ($start = clone $dayStart; $start < $dayEnd; $start->modify('+' . $step . ' seconds')) {
            $end = (clone $start)->modify('+' . $duration . ' seconds');

            if ($start <= $now || $end > (clone $dayEnd)->modify('+1 second')) {
                continue;
            }

            $timeEnd = $end->format('H:i') == '00:00' ? '24:00' : $end->format('H:i');

            try {
                $byproducts = $squareValidator->isBookable($date, $date, $start->format('H:i'), $timeEnd, $sid);

                if ($byproducts['bookable']) {
                    $slots[] = array('time' => $start->format('H:i'), 'end' => $timeEnd);
                }
            } catch (RuntimeException $e) {
                /* Out of range, past, etc. */
            }
        }

        return $this->jsonViewModel(array('slots' => $slots));
    }

    /**
     * One challenge with all its actions (accept, reject, cancel, report, confirm, dispute).
     */
    public function challengeAction()
    {
        $mid = (int) $this->params()->fromRoute('mid');
        $user = $this->sessionUser();

        if (! $user) {
            return $this->toLogin('ranking/challenge', array('mid' => $mid));
        }

        $ranking = $this->ranking();
        $challengeService = $this->challenges();

        $match = $ranking->getMatch($mid);
        $uid = $user->need('uid');

        if (! $match) {
            throw new RuntimeException('Este reto no existe.');
        }

        $isPlayer = in_array($uid, array($match['challenger_uid'], $match['rival_uid']));

        if (! ($isPlayer || $user->can('admin.user'))) {
            throw new RuntimeException('Este reto no es suyo.');
        }

        if ($this->getRequest()->isPost()) {
            $action = $this->params()->fromPost('do');

            try {
                switch ($action) {
                    case 'accept':
                        $challengeService->accept($user, $mid);
                        $this->flashMessenger()->addSuccessMessage('¡Reto aceptado! La cancha quedó reservada. Aparece en el calendario y en "Mis reservas" de quien retó.');
                        break;
                    case 'reject':
                        $challengeService->reject($user, $mid, $this->params()->fromPost('note'));
                        $this->flashMessenger()->addSuccessMessage('Reto rechazado. Le avisamos al retador.');
                        break;
                    case 'cancel':
                        $challengeService->cancel($user, $mid, $this->params()->fromPost('reason'));
                        $this->flashMessenger()->addSuccessMessage('Reto cancelado. Le avisamos a su rival' . ($match['bid'] ? ' y la cancha quedó libre.' : '.'));
                        break;
                    case 'seen':
                        $challengeService->markSeen($user, $mid);

                        $back = (string) $this->params()->fromPost('back');

                        if ($back && $back[0] == '/' && substr($back, 0, 2) != '//') {
                            return $this->redirect()->toUrl($back);
                        }

                        return $this->redirect()->toRoute('ranking/challenges');
                    case 'report':
                        $challengeService->report($user, $mid, (int) $this->params()->fromPost('winner'), $this->params()->fromPost('score'));
                        $this->flashMessenger()->addSuccessMessage('Resultado registrado. Ahora su rival debe confirmarlo.');
                        break;
                    case 'confirm':
                        $challengeService->confirm($user, $mid);
                        $this->flashMessenger()->addSuccessMessage('Resultado confirmado. Ya cuenta para el ranking.');
                        break;
                    case 'dispute':
                        $challengeService->dispute($user, $mid, $this->params()->fromPost('note'));
                        $this->flashMessenger()->addSuccessMessage('Enviamos el resultado a revisión de la administración.');
                        break;
                    default:
                        throw new RuntimeException('Acción no válida.');
                }
            } catch (RuntimeException $e) {
                $this->flashMessenger()->addErrorMessage($e->getMessage());
            }

            return $this->redirect()->toRoute('ranking/challenge', array('mid' => $mid));
        }

        if ($isPlayer && $match['status'] == 'cancelled') {
            $challengeService->markSeen($user, $mid);
        }

        return array(
            'user' => $user,
            'match' => $match,
            'isPlayer' => $isPlayer,
            'nextAction' => $ranking->getNextActionFor($match, $uid),
            'started' => $ranking->hasStarted($match),
            'slot' => $challengeService->describeSlot($match, false),
            'autoconfirmDays' => $ranking->getSettingInt('ranking.challenge.autoconfirm-days'),
            'answerHours' => $ranking->getSettingInt('ranking.challenge.answer-hours'),
            'canCancel' => $isPlayer && ! $challengeService->getCancelBlocker($user, $match),
            'sharedPhone' => $isPlayer ? $challengeService->getSharedPhone($match, $uid) : null,
            'meSharing' => $isPlayer && ($me = $ranking->getPlayer($uid)) && $me['share_phone'],
            'replacedMatch' => $match['replaces_mid'] ? $ranking->getMatch($match['replaces_mid']) : null,
            'replacedBy' => $match['status'] == 'cancelled'
                ? $ranking->queryOne('SELECT mid FROM bs_rank_matches WHERE replaces_mid = ?', array($mid)) : null,
        );
    }

    /**
     * How the ranking works.
     */
    public function rulesAction()
    {
        $ranking = $this->ranking();

        $settings = array();

        foreach (array_keys(RankingService::$defaults) as $key) {
            $settings[$key] = $ranking->getSettingInt($key);
        }

        return array(
            'user' => $this->sessionUser(),
            'settings' => $settings,
            'categories' => $ranking->getCategories(),
        );
    }

    /* ---------------------------------------------------------------------------------------- */

    protected function getBookableSquares()
    {
        $squareManager = @$this->getServiceLocator()->get('Square\Manager\SquareManager');

        $squares = array();

        foreach ($squareManager->getAll() as $sid => $square) {
            if ($square->need('status') == 'enabled') {
                $squares[$square->need('sid')] = $square;
            }
        }

        return $squares;
    }

    /**
     * Possible match durations of a court (seconds => label), following its booking blocks.
     */
    protected function getDurations($square)
    {
        $block = max(900, (int) $square->need('time_block_bookable'));
        $max = (int) $square->get('time_block_bookable_max') ?: 10800;
        $min = max($block, (int) $square->get('time_block'));

        $durations = array();

        for ($seconds = $min; $seconds <= $max && count($durations) < 8; $seconds += $block) {
            $hours = floor($seconds / 3600);
            $minutes = ($seconds % 3600) / 60;

            $label = $hours ? $hours . ' h' : '';
            $label .= $minutes ? ($label ? ' ' : '') . $minutes . ' min' : '';

            $durations[$seconds] = $label;
        }

        if (! $durations) {
            $durations[$min] = round($min / 60) . ' min';
        }

        return $durations;
    }

}
