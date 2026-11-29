<?php

namespace User\Manager;

use Zend\Db\Adapter\Adapter;

/**
 * Keeps a short log of successful logins (date, device, browser, ip),
 * so that administrators can spot accounts shared between several people.
 *
 * The table is created automatically on first use. The log must never break the login itself,
 * so all public methods swallow database errors.
 */
class LoginLogManager
{

    const TABLE = 'bs_users_logins';

    /** An account seen on this many different devices within the window is flagged */
    const FLAG_DEVICES = 3;

    /** Window (in days) for the flag */
    const FLAG_DAYS = 7;

    /** Log entries older than this (in days) are deleted */
    const KEEP_DAYS = 180;

    protected $db;
    protected $tableChecked = false;

    public function __construct(Adapter $db)
    {
        $this->db = $db;
    }

    /**
     * Records a successful login of the user.
     */
    public function record($uid, $ip, $userAgent)
    {
        try {
            $this->ensureTable();

            $userAgent = substr((string) $userAgent, 0, 255);
            $info = self::describe($userAgent);

            $this->db->query(
                'INSERT INTO ' . self::TABLE . ' (uid, ip, user_agent, device, browser, created) VALUES (?, ?, ?, ?, ?, NOW())',
                array((int) $uid, substr((string) $ip, 0, 64), $userAgent, $info['device'], $info['browser'])
            );

            if (mt_rand(1, 50) == 1) {
                $this->db->query('DELETE FROM ' . self::TABLE . ' WHERE created < DATE_SUB(NOW(), INTERVAL ' . (int) self::KEEP_DAYS . ' DAY)',
                    Adapter::QUERY_MODE_EXECUTE);
            }
        } catch (\Throwable $e) {
            error_log('Login log: ' . $e->getMessage());
        }
    }

    /**
     * Gets the latest logins of a user.
     *
     * @return array
     */
    public function getByUser($uid, $limit = 30)
    {
        try {
            $this->ensureTable();

            return $this->db->query(
                'SELECT ip, device, browser, created FROM ' . self::TABLE . ' WHERE uid = ? ORDER BY created DESC LIMIT ' . (int) $limit,
                array((int) $uid)
            )->toArray();
        } catch (\Throwable $e) {
            return array();
        }
    }

    /**
     * Counts distinct devices and ip addresses of a user within the flag window.
     *
     * @return array [devices, ips, logins]
     */
    public function getSummary($uid)
    {
        try {
            $this->ensureTable();

            $rows = $this->db->query(
                'SELECT COUNT(DISTINCT device) AS devices, COUNT(DISTINCT ip) AS ips, COUNT(*) AS logins FROM ' . self::TABLE .
                ' WHERE uid = ? AND created >= DATE_SUB(NOW(), INTERVAL ' . (int) self::FLAG_DAYS . ' DAY)',
                array((int) $uid)
            )->toArray();

            $row = $rows ? $rows[0] : array();

            return array(
                'devices' => (int) ($row['devices'] ?? 0),
                'ips' => (int) ($row['ips'] ?? 0),
                'logins' => (int) ($row['logins'] ?? 0),
            );
        } catch (\Throwable $e) {
            return array('devices' => 0, 'ips' => 0, 'logins' => 0);
        }
    }

    /**
     * Gets the users that logged in from many different devices within the flag window.
     *
     * @return array
     */
    public function getFlagged()
    {
        try {
            $this->ensureTable();

            return $this->db->query(
                'SELECT l.uid, u.alias, u.email, u.status, COUNT(DISTINCT l.device) AS devices, COUNT(DISTINCT l.ip) AS ips, COUNT(*) AS logins, MAX(l.created) AS last_login ' .
                'FROM ' . self::TABLE . ' l JOIN bs_users u ON u.uid = l.uid ' .
                'WHERE l.created >= DATE_SUB(NOW(), INTERVAL ' . (int) self::FLAG_DAYS . ' DAY) ' .
                'GROUP BY l.uid, u.alias, u.email, u.status HAVING devices >= ' . (int) self::FLAG_DEVICES . ' ORDER BY devices DESC, logins DESC LIMIT 200',
                Adapter::QUERY_MODE_EXECUTE
            )->toArray();
        } catch (\Throwable $e) {
            return array();
        }
    }

    /**
     * Turns a user agent string into a short device and browser label.
     *
     * @return array [device, browser]
     */
    public static function describe($userAgent)
    {
        $ua = (string) $userAgent;

        if (preg_match('/iPhone.*?OS (\d+)/i', $ua, $m)) {
            $device = 'iPhone (iOS ' . $m[1] . ')';
        } elseif (preg_match('/iPad.*?OS (\d+)/i', $ua, $m)) {
            $device = 'iPad (iOS ' . $m[1] . ')';
        } elseif (preg_match('/Android\s*([\d.]*)\s*;\s*([^;)]+?)\s*(?:Build|\))/i', $ua, $m)) {
            $device = 'Android ' . trim($m[2]);
        } elseif (stripos($ua, 'Android') !== false) {
            $device = 'Android';
        } elseif (preg_match('/Windows NT ([\d.]+)/i', $ua, $m)) {
            $device = 'Windows ' . $m[1];
        } elseif (preg_match('/Mac OS X/i', $ua)) {
            $device = 'Mac';
        } elseif (stripos($ua, 'Linux') !== false) {
            $device = 'Linux';
        } else {
            $device = 'Otro';
        }

        if (preg_match('/Edg(?:e|A|iOS)?\//i', $ua)) {
            $browser = 'Edge';
        } elseif (preg_match('/OPR\/|Opera/i', $ua)) {
            $browser = 'Opera';
        } elseif (preg_match('/SamsungBrowser/i', $ua)) {
            $browser = 'Samsung Internet';
        } elseif (preg_match('/Firefox|FxiOS/i', $ua)) {
            $browser = 'Firefox';
        } elseif (preg_match('/Chrome|CriOS/i', $ua)) {
            $browser = 'Chrome';
        } elseif (preg_match('/Safari/i', $ua)) {
            $browser = 'Safari';
        } else {
            $browser = 'Otro';
        }

        return array('device' => substr($device, 0, 64), 'browser' => $browser);
    }

    protected function ensureTable()
    {
        if ($this->tableChecked) {
            return;
        }

        $this->db->query(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' .
            '`lid` int(10) unsigned NOT NULL AUTO_INCREMENT, ' .
            '`uid` int(10) unsigned NOT NULL, ' .
            '`ip` varchar(64) DEFAULT NULL, ' .
            '`user_agent` varchar(255) DEFAULT NULL, ' .
            '`device` varchar(64) DEFAULT NULL, ' .
            '`browser` varchar(32) DEFAULT NULL, ' .
            '`created` datetime NOT NULL, ' .
            'PRIMARY KEY (`lid`), KEY `uid_created` (`uid`, `created`), KEY `created` (`created`)' .
            ') ENGINE=InnoDB DEFAULT CHARSET=utf8',
            Adapter::QUERY_MODE_EXECUTE
        );

        $this->tableChecked = true;
    }

}
