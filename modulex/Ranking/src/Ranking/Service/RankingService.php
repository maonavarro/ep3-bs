<?php

namespace Ranking\Service;

use Base\Manager\OptionManager;
use DateTime;
use RuntimeException;
use Zend\Db\Adapter\Adapter;

/**
 * Data access and rules of the ranking: categories, players, seasons, matches and standings.
 *
 * Standings are always computed from the confirmed matches of a season,
 * so they can never get out of sync with the match history.
 */
class RankingService
{

    const SCHEMA_VERSION = '2';

    /* Match statuses */
    const STATUS_PENDING = 'pending';       // Challenge sent, waiting for the rival
    const STATUS_ACCEPTED = 'accepted';     // Accepted and booked, waiting to be played and reported
    const STATUS_REPORTED = 'reported';     // Result reported by one player, waiting for the other one
    const STATUS_CONFIRMED = 'confirmed';   // Result confirmed (counts for the ranking)
    const STATUS_DISPUTED = 'disputed';     // Result rejected by the other player, the administration decides
    const STATUS_REJECTED = 'rejected';     // Challenge rejected by the rival
    const STATUS_CANCELLED = 'cancelled';   // Challenge cancelled
    const STATUS_EXPIRED = 'expired';       // Challenge not answered before the proposed time
    const STATUS_ANNULLED = 'annulled';     // Annulled by the administration

    public static $openStatuses = array('pending', 'accepted', 'reported', 'disputed');

    public static $defaults = array(
        'ranking.points.win' => '3',
        'ranking.points.loss' => '1',
        'ranking.points.walkover-loss' => '0',
        'ranking.season.promote' => '2',
        'ranking.season.relegate' => '2',
        'ranking.challenge.range' => '1',
        'ranking.challenge.max-open' => '3',
        'ranking.challenge.autoconfirm-days' => '3',
        'ranking.challenge.answer-hours' => '3',
    );

    protected $db;
    protected $optionManager;
    protected $maintained = false;

    public function __construct(Adapter $db, OptionManager $optionManager)
    {
        $this->db = $db;
        $this->optionManager = $optionManager;

        $this->ensureSchema();
    }

    /* ----------------------------------------------------------------------------------------
     * Infrastructure
     * ------------------------------------------------------------------------------------- */

    public function query($sql, array $params = array())
    {
        $result = $this->db->query($sql, $params);

        if ($result instanceof \Zend\Db\ResultSet\ResultSet) {
            return $result->toArray();
        }

        return $result;
    }

    public function queryOne($sql, array $params = array())
    {
        $rows = $this->query($sql, $params);

        return $rows ? current($rows) : null;
    }

    public function execute($sql, array $params = array())
    {
        $statement = $this->db->createStatement($sql, $params);

        return $statement->execute();
    }

    public function insert($table, array $data)
    {
        $columns = array_keys($data);

        $sql = sprintf('INSERT INTO `%s` (`%s`) VALUES (%s)', $table,
            implode('`, `', $columns), implode(', ', array_fill(0, count($columns), '?')));

        $this->execute($sql, array_values($data));

        return (int) $this->db->getDriver()->getLastGeneratedValue();
    }

    public function update($table, array $data, $whereColumn, $whereValue)
    {
        $sets = array();

        foreach (array_keys($data) as $column) {
            $sets[] = sprintf('`%s` = ?', $column);
        }

        $sql = sprintf('UPDATE `%s` SET %s WHERE `%s` = ?', $table, implode(', ', $sets), $whereColumn);

        $params = array_values($data);
        $params[] = $whereValue;

        $this->execute($sql, $params);
    }

    protected function ensureSchema()
    {
        if ($this->optionManager->get('ranking.schema.version') == self::SCHEMA_VERSION) {
            return;
        }

        $schema = file_get_contents(__DIR__ . '/../../../data/schema.sql');
        $schema = preg_replace('/^--.*$/m', '', $schema);

        foreach (explode(';', $schema) as $statement) {
            if (trim($statement)) {
                $this->execute($statement);
            }
        }

        /* Columns added after version 1 (tables created by an older version are upgraded in place) */

        $added = array(
            'bs_rank_players' => array(
                'share_phone' => 'tinyint(1) NOT NULL DEFAULT 0 AFTER `notifications`',
            ),
            'bs_rank_matches' => array(
                'cancelled_by' => 'int(10) unsigned DEFAULT NULL AFTER `note`',
                'cancel_reason' => 'varchar(500) NOT NULL DEFAULT \'\' AFTER `cancelled_by`',
                'cancel_seen' => 'tinyint(1) NOT NULL DEFAULT 0 AFTER `cancel_reason`',
                'replaces_mid' => 'int(10) unsigned DEFAULT NULL AFTER `cancel_seen`',
            ),
        );

        foreach ($added as $table => $columns) {
            $existing = array();

            foreach ($this->query(sprintf('SHOW COLUMNS FROM `%s`', $table)) as $column) {
                $existing[] = $column['Field'];
            }

            foreach ($columns as $column => $definition) {
                if (! in_array($column, $existing)) {
                    $this->execute(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $column, $definition));
                }
            }
        }

        if (! $this->queryOne('SELECT cid FROM bs_rank_categories LIMIT 1')) {
            $this->insert('bs_rank_categories', array('name' => 'Primera (A)', 'position' => 1, 'description' => 'Nivel avanzado'));
            $this->insert('bs_rank_categories', array('name' => 'Segunda (B)', 'position' => 2, 'description' => 'Nivel intermedio'));
            $this->insert('bs_rank_categories', array('name' => 'Tercera (C)', 'position' => 3, 'description' => 'Nivel inicial'));
        }

        $this->optionManager->set('ranking.schema.version', self::SCHEMA_VERSION);
    }

    public function now()
    {
        return date('Y-m-d H:i:s');
    }

    /* ----------------------------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------------------------- */

    public function getSetting($key)
    {
        $value = $this->optionManager->get($key);

        if ($value === null || $value === '') {
            $value = self::$defaults[$key] ?? null;
        }

        return $value;
    }

    public function getSettingInt($key)
    {
        return (int) $this->getSetting($key);
    }

    public function setSetting($key, $value)
    {
        if (! array_key_exists($key, self::$defaults)) {
            throw new RuntimeException('Unknown ranking setting');
        }

        $this->optionManager->set($key, (string) max(0, (int) $value));
    }

    /* ----------------------------------------------------------------------------------------
     * Categories
     * ------------------------------------------------------------------------------------- */

    public function getCategories($onlyEnabled = true)
    {
        $sql = 'SELECT * FROM bs_rank_categories' . ($onlyEnabled ? ' WHERE status = \'enabled\'' : '') . ' ORDER BY position ASC, cid ASC';

        $categories = array();

        foreach ($this->query($sql) as $row) {
            $categories[$row['cid']] = $row;
        }

        return $categories;
    }

    public function getCategory($cid)
    {
        return $this->queryOne('SELECT * FROM bs_rank_categories WHERE cid = ?', array($cid));
    }

    public function saveCategory($cid, $name, $position, $description, $status = 'enabled')
    {
        $name = trim((string) $name);

        if ($name === '') {
            throw new RuntimeException('La categoría necesita un nombre');
        }

        $data = array(
            'name' => mb_substr($name, 0, 64),
            'position' => max(1, (int) $position),
            'description' => mb_substr(trim((string) $description), 0, 255),
            'status' => $status == 'disabled' ? 'disabled' : 'enabled',
        );

        if ($cid) {
            $this->update('bs_rank_categories', $data, 'cid', $cid);
            return (int) $cid;
        }

        return $this->insert('bs_rank_categories', $data);
    }

    /**
     * Distance between two categories counted in enabled category steps (0 = same category).
     */
    public function getCategoryDistance($cidA, $cidB)
    {
        $order = array_keys($this->getCategories());

        $a = array_search($cidA, $order);
        $b = array_search($cidB, $order);

        if ($a === false || $b === false) {
            return null;
        }

        return abs($a - $b);
    }

    /* ----------------------------------------------------------------------------------------
     * Players
     * ------------------------------------------------------------------------------------- */

    public function getPlayer($uid)
    {
        return $this->queryOne('SELECT p.*, u.alias, u.email, u.status AS user_status
            FROM bs_rank_players p JOIN bs_users u ON u.uid = p.uid WHERE p.uid = ?', array($uid));
    }

    public function getPlayers($onlyActive = true)
    {
        $sql = 'SELECT p.*, u.alias, u.email, u.status AS user_status
            FROM bs_rank_players p JOIN bs_users u ON u.uid = p.uid'
            . ($onlyActive ? ' WHERE p.status = \'active\' AND u.status NOT IN (\'deleted\', \'blocked\')' : '')
            . ' ORDER BY u.alias ASC';

        $players = array();

        foreach ($this->query($sql) as $row) {
            $players[$row['uid']] = $row;
        }

        return $players;
    }

    public function isActivePlayer($player)
    {
        return $player && $player['status'] == 'active' && $player['cid']
            && ! in_array($player['user_status'], array('deleted', 'blocked'));
    }

    /**
     * Creates or updates the ranking profile of a user.
     */
    public function savePlayer($uid, array $data)
    {
        $allowed = array('cid', 'status', 'hand', 'level_note', 'availability', 'about', 'notifications', 'share_phone');
        $data = array_intersect_key($data, array_flip($allowed));

        foreach (array('hand' => 16, 'level_note' => 64, 'availability' => 255, 'about' => 500) as $key => $length) {
            if (isset($data[$key])) {
                $data[$key] = mb_substr(trim(strip_tags((string) $data[$key])), 0, $length);
            }
        }

        if (array_key_exists('cid', $data)) {
            $data['cid'] = $data['cid'] ? (int) $data['cid'] : null;
        }

        $data['updated'] = $this->now();

        if ($this->queryOne('SELECT uid FROM bs_rank_players WHERE uid = ?', array($uid))) {
            $this->update('bs_rank_players', $data, 'uid', $uid);
        } else {
            if (! array_key_exists('cid', $data)) {
                $data['cid'] = $this->getEntryCategoryId();
            }

            $data['uid'] = $uid;
            $data['created'] = $data['updated'];

            $this->insert('bs_rank_players', $data);
        }
    }

    /**
     * New players start in the lowest enabled category; the administration can move them.
     */
    public function getEntryCategoryId()
    {
        $categories = $this->getCategories();

        if (! $categories) {
            return null;
        }

        $last = end($categories);

        return (int) $last['cid'];
    }

    /* ----------------------------------------------------------------------------------------
     * Seasons
     * ------------------------------------------------------------------------------------- */

    public function getActiveSeason()
    {
        $season = $this->queryOne('SELECT * FROM bs_rank_seasons WHERE status = \'active\' ORDER BY seid DESC LIMIT 1');

        if (! $season) {
            $seid = $this->insert('bs_rank_seasons', array(
                'name' => 'Temporada ' . date('Y'),
                'date_start' => date('Y-m-d'),
                'status' => 'active',
            ));

            $season = $this->getSeason($seid);
        }

        return $season;
    }

    public function getSeason($seid)
    {
        return $this->queryOne('SELECT * FROM bs_rank_seasons WHERE seid = ?', array($seid));
    }

    public function getSeasons()
    {
        return $this->query('SELECT * FROM bs_rank_seasons ORDER BY seid DESC');
    }

    public function getSeasonResults($seid)
    {
        return $this->query('SELECT r.*, u.alias FROM bs_rank_season_results r JOIN bs_users u ON u.uid = r.uid
            WHERE r.seid = ? ORDER BY r.position ASC', array($seid));
    }

    /**
     * Computes which players move up and down when the season closes.
     *
     * Per category, the best N players (with at least one match) move up one category
     * and the last N players move down one category. Nobody moves twice.
     *
     * @return array uid => array(cid, new_cid, movement, position, points, played, won)
     */
    public function getSeasonMovements($seid)
    {
        $categories = array_values($this->getCategories());
        $standings = $this->getStandings($seid);

        $promote = $this->getSettingInt('ranking.season.promote');
        $relegate = $this->getSettingInt('ranking.season.relegate');

        $movements = array();
        $position = 0;

        foreach ($categories as $index => $category) {
            $rows = $standings[$category['cid']] ?? array();
            $count = count($rows);

            $up = array();
            $down = array();

            /* In small categories at most half of the players move in each direction */
            $maxMoves = (int) floor($count / 2);
            $categoryPromote = min($promote, $maxMoves);
            $categoryRelegate = min($relegate, $maxMoves);

            if ($index > 0 && $categoryPromote > 0) {
                foreach ($rows as $row) {
                    if (count($up) >= $categoryPromote) {
                        break;
                    }

                    if ($row['played'] > 0) {
                        $up[$row['uid']] = true;
                    }
                }
            }

            if ($index < count($categories) - 1 && $categoryRelegate > 0) {
                foreach (array_reverse($rows) as $row) {
                    if (count($down) >= $categoryRelegate || count($up) + count($down) >= $count) {
                        break;
                    }

                    if (! isset($up[$row['uid']])) {
                        $down[$row['uid']] = true;
                    }
                }
            }

            foreach ($rows as $row) {
                $position++;

                $movement = 'stay';
                $newCid = $category['cid'];

                if (isset($up[$row['uid']])) {
                    $movement = 'up';
                    $newCid = $categories[$index - 1]['cid'];
                } else if (isset($down[$row['uid']])) {
                    $movement = 'down';
                    $newCid = $categories[$index + 1]['cid'];
                }

                $movements[$row['uid']] = array(
                    'uid' => $row['uid'],
                    'alias' => $row['alias'],
                    'cid' => $category['cid'],
                    'new_cid' => $newCid,
                    'movement' => $movement,
                    'position' => $position,
                    'rank' => $row['rank'],
                    'points' => $row['points'],
                    'played' => $row['played'],
                    'won' => $row['won'],
                );
            }
        }

        return $movements;
    }

    /**
     * Short public label of a player in the ranking, e.g. "Ranking #3 categoría B" (position in the active season and category).
     * Only uses what the ranking table already shows.
     */
    public function getPublicRankLabel($uid, $compact = false)
    {
        $player = $this->getPlayer($uid);

        if (! ($player && $player['cid'])) {
            return $compact ? '' : 'Ranking';
        }

        $category = $this->getCategory($player['cid']);
        $name = $category ? $category['name'] : '';
        $short = preg_match('/\(([^)]+)\)\s*$/', $name, $m) ? $m[1] : $name;

        $rank = null;
        $season = $this->getActiveSeason();

        if ($season) {
            $standings = $this->getStandings($season['seid']);

            foreach ($standings[$player['cid']] ?? array() as $row) {
                if ($row['uid'] == $uid) {
                    $rank = $row['rank'];
                    break;
                }
            }
        }

        if ($compact) {
            /* Fits a calendar cell: "#3A" */
            return ($rank ? '#' . $rank : '') . mb_substr($short, 0, 3);
        }

        return trim('Ranking' . ($rank ? ' #' . $rank : '') . ($short !== '' ? ' categoría ' . $short : ''));
    }

    /**
     * Closes the active season, saves the final table, applies promotions and relegations
     * and starts a new season.
     */
    public function closeSeason($newSeasonName)
    {
        $newSeasonName = trim((string) $newSeasonName);

        if ($newSeasonName === '') {
            throw new RuntimeException('Escriba el nombre de la nueva temporada');
        }

        $season = $this->getActiveSeason();
        $movements = $this->getSeasonMovements($season['seid']);

        $connection = $this->db->getDriver()->getConnection();
        $connection->beginTransaction();

        try {
            foreach ($movements as $movement) {
                $this->insert('bs_rank_season_results', array(
                    'seid' => $season['seid'],
                    'uid' => $movement['uid'],
                    'cid' => $movement['cid'],
                    'position' => $movement['position'],
                    'points' => $movement['points'],
                    'played' => $movement['played'],
                    'won' => $movement['won'],
                    'movement' => $movement['movement'],
                    'new_cid' => $movement['new_cid'],
                ));

                if ($movement['movement'] != 'stay') {
                    $this->update('bs_rank_players', array('cid' => $movement['new_cid'], 'updated' => $this->now()), 'uid', $movement['uid']);
                }
            }

            $this->update('bs_rank_seasons', array('status' => 'closed', 'date_end' => date('Y-m-d')), 'seid', $season['seid']);

            $seid = $this->insert('bs_rank_seasons', array(
                'name' => mb_substr($newSeasonName, 0, 64),
                'date_start' => date('Y-m-d'),
                'status' => 'active',
            ));

            /* Open matches of the old season move into the new one */
            $this->execute('UPDATE bs_rank_matches SET seid = ? WHERE seid = ? AND status IN (\'pending\', \'accepted\', \'reported\', \'disputed\')',
                array($seid, $season['seid']));

            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollback();
            throw $e;
        }

        return $seid;
    }

    /* ----------------------------------------------------------------------------------------
     * Matches
     * ------------------------------------------------------------------------------------- */

    protected $matchSelect = 'SELECT m.*, c.alias AS challenger_alias, r.alias AS rival_alias, s.name AS square_name
        FROM bs_rank_matches m
        JOIN bs_users c ON c.uid = m.challenger_uid
        JOIN bs_users r ON r.uid = m.rival_uid
        LEFT JOIN bs_squares s ON s.sid = m.sid';

    public function getMatch($mid)
    {
        $this->maintain();

        return $this->queryOne($this->matchSelect . ' WHERE m.mid = ?', array($mid));
    }

    public function getMatchesOfPlayer($uid, $limit = 100)
    {
        $this->maintain();

        return $this->query($this->matchSelect . ' WHERE m.challenger_uid = ? OR m.rival_uid = ?
            ORDER BY m.date IS NULL, m.date DESC, m.time_start DESC, m.mid DESC LIMIT ' . (int) $limit, array($uid, $uid));
    }

    public function getMatches(?string $status = null, $limit = 200)
    {
        $this->maintain();

        if ($status) {
            return $this->query($this->matchSelect . ' WHERE m.status = ? ORDER BY m.mid DESC LIMIT ' . (int) $limit, array($status));
        }

        return $this->query($this->matchSelect . ' ORDER BY m.mid DESC LIMIT ' . (int) $limit);
    }

    /**
     * Challenges cancelled by the rival that this player has not acknowledged yet (for the in-app notice).
     */
    public function getUnseenCancellationsFor($uid)
    {
        $this->maintain();

        return $this->query($this->matchSelect . ' WHERE m.status = \'cancelled\' AND m.cancel_seen = 0
            AND m.cancelled_by IS NOT NULL AND m.cancelled_by <> ? AND (m.challenger_uid = ? OR m.rival_uid = ?)
            ORDER BY m.updated DESC LIMIT 10', array($uid, $uid, $uid));
    }

    public function markCancellationSeen($mid, $uid)
    {
        $this->execute('UPDATE bs_rank_matches SET cancel_seen = 1
            WHERE mid = ? AND status = \'cancelled\' AND cancelled_by <> ? AND (challenger_uid = ? OR rival_uid = ?)',
            array($mid, $uid, $uid, $uid));
    }

    public static function isOpenStatus($status)
    {
        return in_array($status, array(self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_REPORTED, self::STATUS_DISPUTED));
    }

    public function countOpenMatchesOfPlayer($uid)
    {
        $row = $this->queryOne('SELECT COUNT(*) AS n FROM bs_rank_matches
            WHERE (challenger_uid = ? OR rival_uid = ?) AND status IN (\'pending\', \'accepted\', \'reported\', \'disputed\')',
            array($uid, $uid));

        return (int) $row['n'];
    }

    public function getOpenMatchBetween($uidA, $uidB)
    {
        return $this->queryOne('SELECT * FROM bs_rank_matches
            WHERE ((challenger_uid = ? AND rival_uid = ?) OR (challenger_uid = ? AND rival_uid = ?))
            AND status IN (\'pending\', \'accepted\', \'reported\', \'disputed\') LIMIT 1',
            array($uidA, $uidB, $uidB, $uidA));
    }

    /**
     * Matches waiting for an action of this player (answer a challenge, report or confirm a result).
     */
    public function countActionsForPlayer($uid)
    {
        $count = 0;

        foreach ($this->getMatchesOfPlayer($uid, 50) as $match) {
            if ($this->getNextActionFor($match, $uid)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * What the given player has to do next with this match, or null.
     */
    public function getNextActionFor(array $match, $uid)
    {
        switch ($match['status']) {
            case self::STATUS_PENDING:
                return $match['rival_uid'] == $uid ? 'answer' : null;
            case self::STATUS_ACCEPTED:
                return $this->hasStarted($match) ? 'report' : null;
            case self::STATUS_REPORTED:
                return $match['reported_by'] != $uid ? 'confirm' : null;
        }

        return null;
    }

    public function getMatchStart(array $match)
    {
        if (! ($match['date'] && $match['time_start'])) {
            return null;
        }

        return new DateTime($match['date'] . ' ' . $match['time_start']);
    }

    public function hasStarted(array $match)
    {
        $start = $this->getMatchStart($match);

        return $start ? $start <= new DateTime() : true;
    }

    /**
     * Parses a score like "6-4 3-6 10-8" (games of the winner first) or "W.O." (walkover).
     *
     * @return array(sets_winner, sets_loser, games_winner, games_loser, walkover, normalized score)
     */
    public function parseScore($score)
    {
        $score = trim((string) $score);

        if (preg_match('/^w\.?\s*o\.?$/i', $score)) {
            return array(
                'sets_winner' => 0, 'sets_loser' => 0, 'games_winner' => 0, 'games_loser' => 0,
                'walkover' => 1, 'score' => 'W.O.',
            );
        }

        if (! preg_match_all('/(\d{1,2})\s*[-–\/:]\s*(\d{1,2})(?:\s*\(\s*\d{1,2}\s*\))?/u', $score, $matches, PREG_SET_ORDER)) {
            throw new RuntimeException('Escriba el marcador por sets, por ejemplo 6-4 3-6 10-8, empezando por los games del ganador. Si el rival no se presentó, escriba W.O.');
        }

        $result = array('sets_winner' => 0, 'sets_loser' => 0, 'games_winner' => 0, 'games_loser' => 0, 'walkover' => 0);
        $sets = array();

        foreach ($matches as $set) {
            $a = (int) $set[1];
            $b = (int) $set[2];

            if ($a == $b) {
                throw new RuntimeException(sprintf('El set %s-%s no tiene ganador. Revise el marcador.', $a, $b));
            }

            if ($a > $b) {
                $result['sets_winner']++;
            } else {
                $result['sets_loser']++;
            }

            $result['games_winner'] += $a;
            $result['games_loser'] += $b;

            $sets[] = $a . '-' . $b;
        }

        if (count($sets) > 5) {
            throw new RuntimeException('El marcador tiene demasiados sets.');
        }

        if ($result['sets_winner'] <= $result['sets_loser']) {
            throw new RuntimeException('Según el marcador, el ganador no ganó más sets. Escriba primero los games del ganador en cada set, por ejemplo 6-4 3-6 10-8.');
        }

        $result['score'] = implode(' ', $sets);

        return $result;
    }

    /**
     * Lazy maintenance, run at most once per request:
     * - unanswered challenges expire when the proposed time has passed
     * - accepted challenges whose booking was cancelled in the calendar are cancelled too
     * - reported results confirm automatically after N days without answer
     */
    public function maintain()
    {
        if ($this->maintained) {
            return;
        }

        $this->maintained = true;

        /* Challenges whose booking was cancelled in the calendar are cancelled too */
        $this->execute('UPDATE bs_rank_matches m JOIN bs_bookings b ON b.bid = m.bid
            SET m.status = \'cancelled\', m.updated = ?, m.note = \'La reserva fue cancelada en el calendario\'
            WHERE m.status IN (\'pending\', \'accepted\') AND b.status = \'cancelled\'',
            array($this->now()));

        /* Unanswered challenges expire N hours before the match (or at its start if sent later than that) */
        $hours = $this->getSettingInt('ranking.challenge.answer-hours');
        $deadline = (new DateTime())->modify('+' . $hours . ' hours')->format('Y-m-d H:i:s');

        $this->execute('UPDATE bs_rank_matches SET status = \'expired\', updated = ?,
            note = \'Vencido: el rival no respondió a tiempo. La cancha quedó libre.\'
            WHERE status = \'pending\' AND date IS NOT NULL AND (TIMESTAMP(date, time_start) < ?
                OR (TIMESTAMP(date, time_start) < ? AND created < TIMESTAMP(date, time_start) - INTERVAL ? HOUR))',
            array($this->now(), $this->now(), $deadline, $hours));

        /* The court held for an expired challenge is freed */
        $this->execute('UPDATE bs_bookings b JOIN bs_rank_matches m ON m.bid = b.bid
            SET b.status = \'cancelled\'
            WHERE m.status = \'expired\' AND b.status <> \'cancelled\'');

        $days = $this->getSettingInt('ranking.challenge.autoconfirm-days');

        if ($days > 0) {
            $limit = (new DateTime())->modify('-' . $days . ' days')->format('Y-m-d H:i:s');

            $this->execute('UPDATE bs_rank_matches SET status = \'confirmed\', confirmed_at = ?, updated = ?,
                note = \'Confirmado automáticamente: el rival no respondió a tiempo\'
                WHERE status = \'reported\' AND reported_at < ?',
                array($this->now(), $this->now(), $limit));
        }
    }

    /* ----------------------------------------------------------------------------------------
     * Standings
     * ------------------------------------------------------------------------------------- */

    /**
     * Ranking table per category for a season.
     *
     * @return array cid => list of rows (uid, alias, rank, points, played, won, lost, sets, games, form)
     */
    public function getStandings($seid)
    {
        $this->maintain();

        $season = $this->getSeason($seid);
        $closed = $season && $season['status'] == 'closed';

        $winPoints = $this->getSettingInt('ranking.points.win');
        $lossPoints = $this->getSettingInt('ranking.points.loss');
        $walkoverLossPoints = $this->getSettingInt('ranking.points.walkover-loss');

        /* Who is in which category: current categories, or the final ones of a closed season */

        $rows = array();

        if ($closed) {
            foreach ($this->getSeasonResults($seid) as $result) {
                $rows[$result['uid']] = $this->emptyStandingRow($result['uid'], $result['alias'], $result['cid']);
            }
        } else {
            foreach ($this->getPlayers() as $player) {
                if ($player['cid']) {
                    $rows[$player['uid']] = $this->emptyStandingRow($player['uid'], $player['alias'], $player['cid']);
                }
            }
        }

        $matches = $this->query('SELECT * FROM bs_rank_matches WHERE seid = ? AND status = \'confirmed\' AND winner_uid IS NOT NULL
            ORDER BY date ASC, time_start ASC, mid ASC', array($seid));

        foreach ($matches as $match) {
            $winner = $match['winner_uid'];
            $loser = $winner == $match['challenger_uid'] ? $match['rival_uid'] : $match['challenger_uid'];

            if (isset($rows[$winner])) {
                $row = &$rows[$winner];
                $row['points'] += $winPoints;
                $row['played']++;
                $row['won']++;
                $row['sets_won'] += $match['sets_winner'];
                $row['sets_lost'] += $match['sets_loser'];
                $row['games_won'] += $match['games_winner'];
                $row['games_lost'] += $match['games_loser'];
                $row['form'][] = 'G';
                unset($row);
            }

            if (isset($rows[$loser])) {
                $row = &$rows[$loser];
                $row['points'] += $match['walkover'] ? $walkoverLossPoints : $lossPoints;
                $row['played']++;
                $row['lost']++;
                $row['sets_won'] += $match['sets_loser'];
                $row['sets_lost'] += $match['sets_winner'];
                $row['games_won'] += $match['games_loser'];
                $row['games_lost'] += $match['games_winner'];
                $row['form'][] = 'P';
                unset($row);
            }
        }

        $standings = array();

        foreach ($rows as $row) {
            $row['form'] = array_slice($row['form'], -5);
            $standings[$row['cid']][] = $row;
        }

        foreach ($standings as $cid => &$list) {
            usort($list, function ($a, $b) {
                return array($b['points'], $b['won'], $b['sets_won'] - $b['sets_lost'], $b['games_won'] - $b['games_lost'], $a['played'])
                    <=> array($a['points'], $a['won'], $a['sets_won'] - $a['sets_lost'], $a['games_won'] - $a['games_lost'], $b['played'])
                    ?: strcasecmp($a['alias'], $b['alias']);
            });

            $rank = 0;
            foreach ($list as &$row) {
                $row['rank'] = ++$rank;
            }
            unset($row);
        }
        unset($list);

        return $standings;
    }

    protected function emptyStandingRow($uid, $alias, $cid)
    {
        return array(
            'uid' => $uid, 'alias' => $alias, 'cid' => $cid, 'rank' => 0,
            'points' => 0, 'played' => 0, 'won' => 0, 'lost' => 0,
            'sets_won' => 0, 'sets_lost' => 0, 'games_won' => 0, 'games_lost' => 0,
            'form' => array(),
        );
    }

    /**
     * The standing row of one player in the active season, or null.
     */
    public function getStandingOf($uid)
    {
        $season = $this->getActiveSeason();

        foreach ($this->getStandings($season['seid']) as $list) {
            foreach ($list as $row) {
                if ($row['uid'] == $uid) {
                    return $row;
                }
            }
        }

        return null;
    }

    /* ----------------------------------------------------------------------------------------
     * Labels
     * ------------------------------------------------------------------------------------- */

    public static function getStatusLabel($status)
    {
        $labels = array(
            'pending' => 'Esperando respuesta',
            'accepted' => 'Aceptado y reservado',
            'reported' => 'Resultado por confirmar',
            'confirmed' => 'Confirmado',
            'disputed' => 'En revisión',
            'rejected' => 'Rechazado',
            'cancelled' => 'Cancelado',
            'expired' => 'Vencido',
            'annulled' => 'Anulado',
        );

        return $labels[$status] ?? $status;
    }

}
