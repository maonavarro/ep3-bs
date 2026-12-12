<?php

namespace Ranking\Service;

use Base\Manager\ConfigManager;
use Base\Manager\OptionManager;
use Base\Service\MailService as BaseMailService;
use Booking\Manager\BookingManager;
use Booking\Service\BookingService;
use DateTime;
use Exception;
use RuntimeException;
use Square\Manager\SquareManager;
use User\Entity\User;
use User\Manager\UserManager;
use User\Service\MailService as UserMailService;

/**
 * Challenges between players: propose (with court and time), accept (creates the booking),
 * reject, cancel, report result, confirm or dispute (double confirmation) and administration decisions.
 */
class ChallengeService
{

    protected $ranking;
    protected $squareValidator;
    protected $bookingService;
    protected $bookingManager;
    protected $squareManager;
    protected $userManager;
    protected $userMailService;
    protected $baseMailService;
    protected $optionManager;
    protected $configManager;

    public function __construct(
        RankingService $ranking,
        UserSquareValidator $squareValidator,
        BookingService $bookingService,
        BookingManager $bookingManager,
        SquareManager $squareManager,
        UserManager $userManager,
        UserMailService $userMailService,
        BaseMailService $baseMailService,
        OptionManager $optionManager,
        ConfigManager $configManager)
    {
        $this->ranking = $ranking;
        $this->squareValidator = $squareValidator;
        $this->bookingService = $bookingService;
        $this->bookingManager = $bookingManager;
        $this->squareManager = $squareManager;
        $this->userManager = $userManager;
        $this->userMailService = $userMailService;
        $this->baseMailService = $baseMailService;
        $this->optionManager = $optionManager;
        $this->configManager = $configManager;
    }

    /* ----------------------------------------------------------------------------------------
     * Rules
     * ------------------------------------------------------------------------------------- */

    /**
     * Why this user cannot challenge that player, or null if allowed.
     */
    public function getChallengeBlocker(User $user, $rivalUid, $replacesMid = null)
    {
        $me = $this->ranking->getPlayer($user->need('uid'));
        $rival = $this->ranking->getPlayer($rivalUid);

        if (! $this->ranking->isActivePlayer($me)) {
            return 'Primero únase al ranking desde su perfil de jugador.';
        }

        if (! $this->ranking->isActivePlayer($rival)) {
            return 'Este jugador no está activo en el ranking.';
        }

        if ($me['uid'] == $rival['uid']) {
            return 'No puede retarse a sí mismo.';
        }

        $range = $this->ranking->getSettingInt('ranking.challenge.range');
        $distance = $this->ranking->getCategoryDistance($me['cid'], $rival['cid']);

        if ($distance === null || $distance > $range) {
            return $range == 0
                ? 'Solo puede retar a jugadores de su misma categoría.'
                : sprintf('Solo puede retar a jugadores de su categoría o hasta %s categoría(s) de distancia.', $range);
        }

        /* When rescheduling, the challenge being replaced does not count: it is cancelled when the new one is sent */
        $replaced = $replacesMid ? $this->ranking->getOpenMatchBetween($me['uid'], $rival['uid']) : null;
        $replacing = $replaced && $replaced['mid'] == $replacesMid ? 1 : 0;

        if ($this->ranking->getOpenMatchBetween($me['uid'], $rival['uid']) && ! $replacing) {
            return 'Ya tiene un reto abierto con este jugador.';
        }

        $maxOpen = $this->ranking->getSettingInt('ranking.challenge.max-open');

        if ($maxOpen > 0 && $this->ranking->countOpenMatchesOfPlayer($me['uid']) - $replacing >= $maxOpen) {
            return sprintf('Ya tiene %s retos abiertos. Termine alguno antes de crear otro.', $maxOpen);
        }

        if ($maxOpen > 0 && $this->ranking->countOpenMatchesOfPlayer($rival['uid']) - $replacing >= $maxOpen) {
            return 'Este jugador ya tiene muchos retos abiertos. Inténtelo más adelante.';
        }

        return null;
    }

    /**
     * Checks the proposed court and time with the regular booking rules of the challenger.
     *
     * @return array(square, dateStart, dateEnd)
     */
    protected function checkSlot(User $challenger, $sid, $date, $timeStart, $timeEnd)
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            throw new RuntimeException('Elija una fecha válida.');
        }

        if (! preg_match('/^\d{2}:\d{2}$/', (string) $timeStart) || ! preg_match('/^\d{2}:\d{2}$/', (string) $timeEnd)) {
            throw new RuntimeException('Elija una hora válida.');
        }

        if (! (is_numeric($sid) && $sid > 0)) {
            throw new RuntimeException('Elija una cancha.');
        }

        $start = new DateTime($date . ' ' . $timeStart);

        if ($start <= new DateTime()) {
            throw new RuntimeException('El partido debe ser en una fecha y hora futuras.');
        }

        try {
            $byproducts = $this->squareValidator->forUser($challenger)->isBookable($date, $date, $timeStart, $timeEnd, $sid);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Ese horario no se puede reservar: ' . $e->getMessage());
        }

        if (! $byproducts['bookable']) {
            $reason = $byproducts['notBookableReason'] ?? null;

            throw new RuntimeException($reason
                ? 'Ese horario no se puede reservar. ' . $reason
                : 'Ese horario ya está ocupado o no se puede reservar. Elija otro.');
        }

        return $byproducts;
    }

    /* ----------------------------------------------------------------------------------------
     * Challenge flow
     * ------------------------------------------------------------------------------------- */

    public function create(User $challenger, $rivalUid, $sid, $date, $timeStart, $timeEnd, $message, $replacesMid = null)
    {
        $blocker = $this->getChallengeBlocker($challenger, $rivalUid, $replacesMid);

        if ($blocker) {
            throw new RuntimeException($blocker);
        }

        $byproducts = $this->checkSlot($challenger, $sid, $date, $timeStart, $timeEnd);

        $me = $this->ranking->getPlayer($challenger->need('uid'));
        $rival = $this->ranking->getPlayer($rivalUid);
        $season = $this->ranking->getActiveSeason();

        $mid = $this->ranking->insert('bs_rank_matches', array(
            'seid' => $season['seid'],
            'cid' => $rival['cid'],
            'type' => 'challenge',
            'status' => RankingService::STATUS_PENDING,
            'challenger_uid' => $me['uid'],
            'rival_uid' => $rival['uid'],
            'sid' => (int) $sid,
            'date' => $date,
            'time_start' => $timeStart . ':00',
            'time_end' => $timeEnd . ':00',
            'message' => mb_substr(trim(strip_tags((string) $message)), 0, 500),
            'replaces_mid' => $replacesMid ? (int) $replacesMid : null,
            'created' => $this->ranking->now(),
            'updated' => $this->ranking->now(),
        ));

        /* The court is held from now, with the regular booking system and in the name of the challenger */
        try {
            $booking = $this->book($challenger, $mid, $byproducts, $rival['uid'], true);
        } catch (Exception $e) {
            $this->ranking->execute('DELETE FROM bs_rank_matches WHERE mid = ?', array($mid));

            throw new RuntimeException('No se pudo apartar la cancha: ' . $e->getMessage());
        }

        $this->ranking->update('bs_rank_matches', array('bid' => $booking->need('bid')), 'mid', $mid);

        $match = $this->ranking->getMatch($mid);

        if ($replacesMid) {
            /* reschedule() announces it, once the old challenge is cancelled */
            return $mid;
        }

        $this->notify($rival['uid'], 'Nuevo reto de ' . $match['challenger_alias'],
            sprintf("%s le ha retado a un partido del ranking. La cancha ya quedó apartada.\r\n\r\n%s%s\r\n\r\nPara aceptarlo o rechazarlo entre a:\r\n%s",
                $match['challenger_alias'], $this->describeSlot($match),
                $match['message'] ? "\r\nMensaje: " . $match['message'] : '',
                $this->link($mid)));

        return $mid;
    }

    public function accept(User $user, $mid)
    {
        $match = $this->needMatch($mid);

        if ($match['status'] != RankingService::STATUS_PENDING || $match['rival_uid'] != $user->need('uid')) {
            throw new RuntimeException('Este reto ya no se puede aceptar.');
        }

        $challenger = $this->userManager->get($match['challenger_uid']);
        $booking = null;

        if ($match['bid']) {
            try {
                $booking = $this->bookingManager->get($match['bid']);
            } catch (RuntimeException $e) {
                $booking = null;
            }

            if ($booking && $booking->need('status') == 'cancelled') {
                $booking = null;
            }
        }

        if ($booking) {
            /* The court was held when the challenge was sent: now it is a confirmed match */
            $booking->setMeta('notes', sprintf('%s (%s vs. %s)', $this->bookingLabel($match['challenger_uid'], $match['rival_uid'], true),
                $match['challenger_alias'], $match['rival_alias']));
            $booking->setMeta('custom-name', $this->bookingLabel($match['challenger_uid'], $match['rival_uid']));
            $this->bookingManager->save($booking);
        } else {
            /* Older challenges (or a held court that was freed): book now */
            $timeStart = substr($match['time_start'], 0, 5);
            $timeEnd = substr($match['time_end'], 0, 5);

            $byproducts = $this->checkSlot($challenger, $match['sid'], $match['date'], $timeStart, $timeEnd);
            $booking = $this->book($challenger, $mid, $byproducts, $match['rival_uid'], false);
        }

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_ACCEPTED,
            'bid' => $booking->need('bid'),
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $this->notify($match['challenger_uid'], $match['rival_alias'] . ' aceptó su reto',
            sprintf("%s aceptó su reto y la cancha quedó reservada a su nombre.\r\n\r\n%s\r\n\r\nDespués del partido, registre el resultado en:\r\n%s",
                $match['rival_alias'], $this->describeSlot($match), $this->link($mid)));

        return $booking;
    }

    public function reject(User $user, $mid, $note = '')
    {
        $match = $this->needMatch($mid);

        if ($match['status'] != RankingService::STATUS_PENDING || $match['rival_uid'] != $user->need('uid')) {
            throw new RuntimeException('Este reto ya no se puede rechazar.');
        }

        $note = mb_substr(trim(strip_tags((string) $note)), 0, 500);

        $this->cancelBooking($match);

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_REJECTED,
            'note' => $note,
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $this->notify($match['challenger_uid'], $match['rival_alias'] . ' no aceptó su reto',
            sprintf("%s no aceptó el reto propuesto para %s.%s\r\nLa cancha que estaba apartada quedó libre.\r\n\r\nPuede proponer otro horario desde el ranking:\r\n%s",
                $match['rival_alias'], $this->describeSlot($match, false),
                $note ? "\r\nMotivo: " . $note : '', $this->link()));
    }

    /**
     * Whether this user may cancel (or reschedule) the challenge now, or why not.
     *
     * @return string|null
     */
    public function getCancelBlocker(User $user, array $match)
    {
        $uid = $user->need('uid');

        if (! in_array($uid, array($match['challenger_uid'], $match['rival_uid']))) {
            return 'Este reto no es suyo.';
        }

        if ($match['status'] == RankingService::STATUS_PENDING) {
            return null;
        }

        if ($match['status'] == RankingService::STATUS_ACCEPTED) {
            return $this->ranking->hasStarted($match)
                ? 'El partido ya empezó. Registre el resultado o, si no se jugó, avise a la administración.'
                : null;
        }

        return 'Este reto ya no se puede cancelar ni reprogramar.';
    }

    /**
     * Cancels a challenge that has not been played: frees the court and tells the rival (mail and in-app notice).
     * Cancelling never takes points from anybody.
     */
    public function cancel(User $user, $mid, $reason = '', $replacedBy = null)
    {
        $match = $this->needMatch($mid);
        $uid = $user->need('uid');

        $blocker = $this->getCancelBlocker($user, $match);

        if ($blocker) {
            throw new RuntimeException($blocker);
        }

        $reason = mb_substr(trim(strip_tags((string) $reason)), 0, 400);

        if (! $replacedBy && mb_strlen($reason) < 3) {
            throw new RuntimeException('Cuéntele a su rival por qué cancela el reto.');
        }

        $hadBooking = (bool) $match['bid'];

        $this->cancelBooking($match);

        $note = ($replacedBy ? 'Reprogramado por ' : 'Cancelado por ') . $user->need('alias') . ($reason ? ': ' . $reason : '');

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_CANCELLED,
            'note' => mb_substr($note, 0, 500),
            'cancelled_by' => $uid,
            'cancel_reason' => $reason,
            /* A reschedule is announced by the new challenge itself */
            'cancel_seen' => $replacedBy ? 1 : 0,
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        if ($replacedBy) {
            return;
        }

        $otherUid = $uid == $match['challenger_uid'] ? $match['rival_uid'] : $match['challenger_uid'];

        $this->notify($otherUid, $user->need('alias') . ' canceló el reto',
            sprintf("%s canceló el reto del %s.\r\nMotivo: %s%s\r\n\r\nNo se pierden puntos. Si quieren jugar otro día, pueden proponer un nuevo reto desde el ranking:\r\n%s",
                $user->need('alias'), $this->describeSlot($match, false), $reason,
                $hadBooking ? "\r\nLa reserva de la cancha se canceló y la cancha quedó libre." : '',
                $this->link()));
    }

    /**
     * Proposes a new court and time for a challenge that has not been played. The new proposal is a new challenge
     * the other player has to accept; the old one is cancelled and its court freed.
     */
    public function reschedule(User $user, $mid, $sid, $date, $timeStart, $timeEnd, $reason)
    {
        $match = $this->needMatch($mid);
        $uid = $user->need('uid');

        $blocker = $this->getCancelBlocker($user, $match);

        if ($blocker) {
            throw new RuntimeException($blocker);
        }

        $otherUid = $uid == $match['challenger_uid'] ? $match['rival_uid'] : $match['challenger_uid'];
        $reason = mb_substr(trim(strip_tags((string) $reason)), 0, 400);

        if ($match['date'] == $date && substr($match['time_start'], 0, 5) == $timeStart && $match['sid'] == $sid) {
            throw new RuntimeException('Elija una fecha, hora o cancha distinta a la actual.');
        }

        $newMid = $this->create($user, $otherUid, $sid, $date, $timeStart, $timeEnd,
            $reason ? 'Propuesta de nuevo horario. Motivo: ' . $reason : 'Propuesta de nuevo horario.', $mid);

        $this->cancel($user, $mid, $reason, $newMid);

        $new = $this->ranking->getMatch($newMid);

        $this->notify($otherUid, $user->need('alias') . ' propone un nuevo horario',
            sprintf("%s quiere cambiar la fecha de su reto del %s.%s\r\n\r\nNueva propuesta:\r\n%s\r\n\r\nEl horario anterior quedó cancelado%s. Para aceptar o rechazar la nueva propuesta entre a:\r\n%s",
                $user->need('alias'), $this->describeSlot($match, false),
                $reason ? "\r\nMotivo: " . $reason : '',
                $this->describeSlot($new),
                $match['bid'] ? ' y su cancha se liberó' : '',
                $this->link($newMid)));

        return $newMid;
    }

    public function markSeen(User $user, $mid)
    {
        $this->ranking->markCancellationSeen($mid, $user->need('uid'));
    }

    /**
     * The phone of the other player of a challenge, only if that player chose to share it and the challenge is open.
     *
     * @return array(phone, whatsapp link)|null
     */
    public function getSharedPhone(array $match, $forUid)
    {
        if (! RankingService::isOpenStatus($match['status'])) {
            return null;
        }

        if (! in_array($forUid, array($match['challenger_uid'], $match['rival_uid']))) {
            return null;
        }

        $otherUid = $forUid == $match['challenger_uid'] ? $match['rival_uid'] : $match['challenger_uid'];
        $other = $this->ranking->getPlayer($otherUid);

        if (! ($other && $other['share_phone'])) {
            return null;
        }

        try {
            $phone = trim((string) $this->userManager->get($otherUid)->getMeta('phone'));
        } catch (RuntimeException $e) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if (strlen($digits) < 7) {
            return null;
        }

        /* Colombian mobile numbers are usually written without the country code */
        if (strlen($digits) == 10 && $digits[0] == '3') {
            $digits = '57' . $digits;
        }

        $text = sprintf('Hola, le escribo por nuestro reto del ranking (%s).', $this->describeSlot($match, false));

        return array(
            'phone' => $phone,
            'whatsapp' => 'https://wa.me/' . $digits . '?text=' . rawurlencode($text),
        );
    }

    public function report(User $user, $mid, $winnerUid, $score)
    {
        $match = $this->needMatch($mid);
        $uid = $user->need('uid');

        if (! in_array($uid, array($match['challenger_uid'], $match['rival_uid']))) {
            throw new RuntimeException('Este reto no es suyo.');
        }

        if ($match['status'] != RankingService::STATUS_ACCEPTED) {
            throw new RuntimeException('El resultado de este reto ya no se puede registrar.');
        }

        if (! $this->hasActiveBooking($match)) {
            throw new RuntimeException('Solo se puede registrar el resultado de un reto aceptado con la cancha reservada.');
        }

        if (! $this->ranking->hasStarted($match)) {
            throw new RuntimeException('Podrá registrar el resultado cuando empiece el partido.');
        }

        if (! in_array($winnerUid, array($match['challenger_uid'], $match['rival_uid']))) {
            throw new RuntimeException('Elija quién ganó el partido.');
        }

        $parsed = $this->ranking->parseScore($score);

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_REPORTED,
            'winner_uid' => (int) $winnerUid,
            'score' => $parsed['score'],
            'sets_winner' => $parsed['sets_winner'],
            'sets_loser' => $parsed['sets_loser'],
            'games_winner' => $parsed['games_winner'],
            'games_loser' => $parsed['games_loser'],
            'walkover' => $parsed['walkover'],
            'reported_by' => $uid,
            'reported_at' => $this->ranking->now(),
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $match = $this->ranking->getMatch($mid);
        $otherUid = $uid == $match['challenger_uid'] ? $match['rival_uid'] : $match['challenger_uid'];
        $days = $this->ranking->getSettingInt('ranking.challenge.autoconfirm-days');

        $this->notify($otherUid, 'Confirme el resultado de su partido',
            sprintf("%s registró este resultado:\r\n\r\nGanador: %s\r\nMarcador: %s\r\n\r\nConfírmelo o recházelo aquí:\r\n%s%s",
                $user->need('alias'), $this->winnerAlias($match), $match['score'], $this->link($mid),
                $days > 0 ? sprintf("\r\n\r\nSi no responde en %s día(s), el resultado se confirma automáticamente.", $days) : ''));
    }

    public function confirm(User $user, $mid)
    {
        $match = $this->needMatch($mid);
        $uid = $user->need('uid');

        if ($match['status'] != RankingService::STATUS_REPORTED
            || ! in_array($uid, array($match['challenger_uid'], $match['rival_uid']))
            || $match['reported_by'] == $uid) {
            throw new RuntimeException('Este resultado no lo puede confirmar usted.');
        }

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_CONFIRMED,
            'confirmed_at' => $this->ranking->now(),
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $this->notify($match['reported_by'], 'Resultado confirmado',
            sprintf("%s confirmó el resultado (%s, ganó %s). Ya cuenta para el ranking:\r\n%s",
                $user->need('alias'), $match['score'], $this->winnerAlias($match), $this->link()));
    }

    public function dispute(User $user, $mid, $note)
    {
        $match = $this->needMatch($mid);
        $uid = $user->need('uid');

        if ($match['status'] != RankingService::STATUS_REPORTED
            || ! in_array($uid, array($match['challenger_uid'], $match['rival_uid']))
            || $match['reported_by'] == $uid) {
            throw new RuntimeException('Este resultado no lo puede rechazar usted.');
        }

        $note = mb_substr(trim(strip_tags((string) $note)), 0, 500);

        if (mb_strlen($note) < 5) {
            throw new RuntimeException('Cuéntenos qué está mal en el resultado, para que la administración lo revise.');
        }

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_DISPUTED,
            'note' => $note,
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $this->notify($match['reported_by'], 'Resultado en revisión',
            sprintf("%s no está de acuerdo con el resultado registrado (%s).\r\nMotivo: %s\r\n\r\nLa administración lo revisará y decidirá.",
                $user->need('alias'), $match['score'], $note));

        $this->notifyAdministration(sprintf('Resultado en disputa: %s vs. %s', $match['challenger_alias'], $match['rival_alias']),
            sprintf("%s rechazó el resultado registrado por el rival.\r\n\r\nMarcador registrado: %s (ganador: %s)\r\nMotivo: %s\r\n\r\nRevíselo en:\r\n%s",
                $user->need('alias'), $match['score'], $this->winnerAlias($match), $note,
                $this->link($mid, 'ranking/admin/match')));
    }

    /* ----------------------------------------------------------------------------------------
     * Administration
     * ------------------------------------------------------------------------------------- */

    /**
     * The administration sets the final result of a match (e.g. after a dispute).
     */
    public function adminDecide($mid, $winnerUid, $score, $note = '')
    {
        $match = $this->needMatch($mid);

        /* Only matches that went through an accepted challenge with a booked court, once played (or manual adjustments) */
        $played = in_array($match['status'], array(RankingService::STATUS_REPORTED, RankingService::STATUS_DISPUTED, RankingService::STATUS_CONFIRMED))
            || ($match['status'] == RankingService::STATUS_ACCEPTED && $this->ranking->hasStarted($match));

        if (! $played || ($match['type'] != 'admin' && ! $match['bid'])) {
            throw new RuntimeException('Solo se puede definir el resultado de un reto aceptado, con cancha reservada y cuyo partido ya empezó.');
        }

        if (! in_array($winnerUid, array($match['challenger_uid'], $match['rival_uid']))) {
            throw new RuntimeException('Elija el ganador.');
        }

        $parsed = $this->ranking->parseScore($score);

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_CONFIRMED,
            'winner_uid' => (int) $winnerUid,
            'score' => $parsed['score'],
            'sets_winner' => $parsed['sets_winner'],
            'sets_loser' => $parsed['sets_loser'],
            'games_winner' => $parsed['games_winner'],
            'games_loser' => $parsed['games_loser'],
            'walkover' => $parsed['walkover'],
            'confirmed_at' => $this->ranking->now(),
            'note' => mb_substr(trim(strip_tags((string) $note)), 0, 500) ?: 'Resultado definido por la administración',
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);

        $match = $this->ranking->getMatch($mid);

        foreach (array($match['challenger_uid'], $match['rival_uid']) as $uid) {
            $this->notify($uid, 'Resultado definido por la administración',
                sprintf("La administración definió el resultado del partido %s vs. %s:\r\n\r\nGanador: %s\r\nMarcador: %s\r\n\r\n%s",
                    $match['challenger_alias'], $match['rival_alias'], $this->winnerAlias($match), $match['score'], $this->link()));
        }
    }

    public function adminAnnul($mid, $note = '')
    {
        $match = $this->needMatch($mid);

        if (in_array($match['status'], array(RankingService::STATUS_PENDING, RankingService::STATUS_ACCEPTED)) && ! $this->ranking->hasStarted($match)) {
            $this->cancelBooking($match);
        }

        $this->ranking->update('bs_rank_matches', array(
            'status' => RankingService::STATUS_ANNULLED,
            'note' => mb_substr(trim(strip_tags((string) $note)), 0, 500) ?: 'Anulado por la administración',
            'updated' => $this->ranking->now(),
        ), 'mid', $mid);
    }

    /**
     * Registers a match that was played outside of a challenge (counts immediately).
     */
    public function adminRecord($uidA, $uidB, $winnerUid, $score, $date, $reason = '')
    {
        $reason = mb_substr(trim(strip_tags((string) $reason)), 0, 400);

        if (mb_strlen($reason) < 5) {
            throw new RuntimeException('Escriba el motivo del ajuste manual (por ejemplo, el torneo o la jornada en que se jugó).');
        }

        $a = $this->ranking->getPlayer($uidA);
        $b = $this->ranking->getPlayer($uidB);

        if (! ($this->ranking->isActivePlayer($a) && $this->ranking->isActivePlayer($b))) {
            throw new RuntimeException('Ambos jugadores deben estar activos en el ranking.');
        }

        if ($a['uid'] == $b['uid']) {
            throw new RuntimeException('Elija dos jugadores distintos.');
        }

        if (! in_array($winnerUid, array($a['uid'], $b['uid']))) {
            throw new RuntimeException('Elija el ganador.');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $date = date('Y-m-d');
        }

        $parsed = $this->ranking->parseScore($score);
        $season = $this->ranking->getActiveSeason();

        return $this->ranking->insert('bs_rank_matches', array(
            'seid' => $season['seid'],
            'cid' => $b['cid'],
            'type' => 'admin',
            'status' => RankingService::STATUS_CONFIRMED,
            'challenger_uid' => $a['uid'],
            'rival_uid' => $b['uid'],
            'date' => $date,
            'winner_uid' => (int) $winnerUid,
            'score' => $parsed['score'],
            'sets_winner' => $parsed['sets_winner'],
            'sets_loser' => $parsed['sets_loser'],
            'games_winner' => $parsed['games_winner'],
            'games_loser' => $parsed['games_loser'],
            'walkover' => $parsed['walkover'],
            'confirmed_at' => $this->ranking->now(),
            'note' => 'Ajuste manual de la administración: ' . $reason,
            'created' => $this->ranking->now(),
            'updated' => $this->ranking->now(),
        ));
    }

    /* ----------------------------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------------------------- */

    protected function needMatch($mid)
    {
        $match = $this->ranking->getMatch($mid);

        if (! $match) {
            throw new RuntimeException('Este reto no existe.');
        }

        return $match;
    }

    /**
     * Whether the court of this match is booked (a result can only be registered for a booked challenge).
     */
    public function hasActiveBooking(array $match)
    {
        if (! $match['bid']) {
            return false;
        }

        try {
            return $this->bookingManager->get($match['bid'])->need('status') != 'cancelled';
        } catch (RuntimeException $e) {
            return false;
        }
    }

    protected function book(User $challenger, $mid, array $byproducts, $rivalUid, $pending)
    {
        $rival = $this->userManager->get($rivalUid);

        return $this->bookingService->createSingle($challenger, $byproducts['square'], 1,
            $byproducts['dateStart'], $byproducts['dateEnd'], array(), array(
                'player-names' => serialize(array(array('name' => 'pn-1', 'value' => $rival->need('alias')))),
                'notes' => sprintf('%s (%s vs. %s)%s', $this->bookingLabel($challenger->need('uid'), $rivalUid, true),
                    $challenger->need('alias'), $rival->need('alias'), $pending ? ', esperando respuesta del rival' : ''),
                'ranking-match' => $mid,
                'custom-name' => $this->bookingLabel($challenger->need('uid'), $rivalUid),
            ));
    }

    /**
     * What the calendar shows on the court. The cell is narrow, so the short form is used there: "Reto #3A vs #5B"
     * (position in the ranking and category); the long form ("Reto: Ranking #3 categoría A vs. Ranking #5 categoría B")
     * goes in the booking notes.
     */
    public function bookingLabel($challengerUid, $rivalUid, $long = false)
    {
        if ($long) {
            return sprintf('Reto: %s vs. %s',
                $this->ranking->getPublicRankLabel($challengerUid), $this->ranking->getPublicRankLabel($rivalUid));
        }

        return mb_substr(trim(sprintf('Reto %s vs %s',
            $this->ranking->getPublicRankLabel($challengerUid, true), $this->ranking->getPublicRankLabel($rivalUid, true))), 0, 64);
    }

    protected function cancelBooking(array $match)
    {
        if (! $match['bid']) {
            return;
        }

        try {
            $booking = $this->bookingManager->get($match['bid']);

            if ($booking->need('status') != 'cancelled') {
                $this->bookingService->cancelSingle($booking);
            }
        } catch (RuntimeException $e) {
            /* Booking already gone */
        }
    }

    protected function winnerAlias(array $match)
    {
        return $match['winner_uid'] == $match['challenger_uid'] ? $match['challenger_alias'] : $match['rival_alias'];
    }

    public function describeSlot(array $match, $long = true)
    {
        if (! $match['date']) {
            return '';
        }

        $formatter = new \IntlDateFormatter($this->configManager->get('i18n.locale', 'es-CO'),
            \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, null, null, "EEEE d 'de' MMMM");

        $day = $formatter->format(new DateTime($match['date']));
        $time = substr($match['time_start'], 0, 5) . ' a ' . substr($match['time_end'], 0, 5);

        if (! $long) {
            return $day . ', ' . $time;
        }

        return sprintf("Fecha: %s\r\nHora: %s\r\n%s: %s", $day, $time,
            $this->optionManager->get('subject.square.type', 'Cancha'), $match['square_name']);
    }

    protected function link($mid = null, $route = null)
    {
        $base = rtrim((string) $this->optionManager->get('service.website'), '/');

        if ($route == 'ranking/admin/match') {
            return $base . '/ranking/admin/partido/' . $mid;
        }

        return $mid ? $base . '/ranking/reto/' . $mid : $base . '/ranking';
    }

    protected function notify($uid, $subject, $text)
    {
        try {
            $player = $this->ranking->getPlayer($uid);

            if ($player && ! $player['notifications']) {
                return;
            }

            $user = $this->userManager->get($uid);

            if (! $user->get('email')) {
                return;
            }

            $this->userMailService->send($user, $subject, $text);
        } catch (Exception $e) {
            /* A failing mail must never break the challenge flow */
            error_log('Ranking notification failed: ' . $e->getMessage());
        }
    }

    protected function notifyAdministration($subject, $text)
    {
        try {
            $address = $this->optionManager->get('client.contact.email');

            if (! $address) {
                return;
            }

            $fromName = $this->optionManager->get('client.name.short') . ' ' . $this->optionManager->get('service.name.full');

            $this->baseMailService->sendPlain($this->configManager->need('mail.address'), $fromName,
                $address, $fromName, $address, $this->optionManager->get('client.name.full'), $subject, $text);
        } catch (Exception $e) {
            error_log('Ranking notification failed: ' . $e->getMessage());
        }
    }

}
