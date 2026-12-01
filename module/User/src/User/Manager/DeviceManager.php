<?php

namespace User\Manager;

use Zend\Db\Adapter\Adapter;

/**
 * Remembers the devices (phone, computer) a member logs in from.
 *
 * A device is recognized by a random token kept in a cookie of that browser, so it is
 * not a hardware id: clearing the browser data creates a new device. For now this is
 * "notice mode": devices are only registered and shown to administrators, nobody is blocked.
 *
 * The table is created on first use. Everything here swallows database errors, because
 * recording a device must never prevent a login.
 */
class DeviceManager
{

    const TABLE = 'bs_users_devices';

    /** Name of the cookie that carries the device token */
    const COOKIE = 'ep3_device';

    /** Cookie lifetime in days */
    const COOKIE_DAYS = 400;

    /** An account with more registered devices than this (seen within ACTIVE_DAYS) is shown for review */
    const MAX_DEVICES = 2;

    /** Only devices seen within this many days count */
    const ACTIVE_DAYS = 90;

    /** Devices not seen for this many days are forgotten */
    const KEEP_DAYS = 365;

    protected $db;
    protected $tableChecked = false;

    public function __construct(Adapter $db)
    {
        $this->db = $db;
    }

    /**
     * Registers the device of a successful login.
     *
     * @param int $uid
     * @param string|null $token Token read from the cookie (may be missing or invalid)
     * @param string|null $userAgent
     * @param string|null $ip
     * @return array [token, isNew] token is the one to store in the cookie, or null if nothing could be recorded
     */
    public function register($uid, $token, $userAgent, $ip)
    {
        try {
            $this->ensureTable();

            if (! (is_string($token) && preg_match('/^[0-9a-f]{32}$/', $token))) {
                $token = bin2hex(random_bytes(16));
            }

            $hash = hash('sha256', $token);
            $userAgent = substr((string) $userAgent, 0, 255);
            $info = LoginLogManager::describe($userAgent);
            $ip = substr((string) $ip, 0, 64);

            $existing = $this->db->query(
                'SELECT did FROM ' . self::TABLE . ' WHERE uid = ? AND token = ?',
                array((int) $uid, $hash)
            )->toArray();

            if ($existing) {
                $this->db->query(
                    'UPDATE ' . self::TABLE . ' SET last_seen = NOW(), last_ip = ?, device = ?, browser = ?, logins = logins + 1 WHERE did = ?',
                    array($ip, $info['device'], $info['browser'], (int) $existing[0]['did'])
                );
                $isNew = false;
            } else {
                $this->db->query(
                    'INSERT INTO ' . self::TABLE . ' (uid, token, device, browser, last_ip, logins, first_seen, last_seen) VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())',
                    array((int) $uid, $hash, $info['device'], $info['browser'], $ip)
                );
                $isNew = true;
            }

            if (mt_rand(1, 50) == 1) {
                $this->db->query('DELETE FROM ' . self::TABLE . ' WHERE last_seen < DATE_SUB(NOW(), INTERVAL ' . (int) self::KEEP_DAYS . ' DAY)',
                    Adapter::QUERY_MODE_EXECUTE);
            }

            return array('token' => $token, 'isNew' => $isNew);
        } catch (\Throwable $e) {
            error_log('Device register: ' . $e->getMessage());
            return array('token' => null, 'isNew' => false);
        }
    }

    /**
     * Devices of a user, most recently used first.
     */
    public function getByUser($uid)
    {
        try {
            $this->ensureTable();

            return $this->db->query(
                'SELECT d.device, d.browser, d.last_ip, d.logins, d.first_seen, d.last_seen, ' .
                '(SELECT COUNT(DISTINCT o.uid) FROM ' . self::TABLE . ' o WHERE o.token = d.token) AS accounts ' .
                'FROM ' . self::TABLE . ' d WHERE d.uid = ? ORDER BY d.last_seen DESC LIMIT 50',
                array((int) $uid)
            )->toArray();
        } catch (\Throwable $e) {
            return array();
        }
    }

    /**
     * Users that have more active devices than allowed.
     */
    public function getOverLimit()
    {
        try {
            $this->ensureTable();

            return $this->db->query(
                'SELECT d.uid, u.alias, u.status, COUNT(*) AS devices, MAX(d.last_seen) AS last_seen ' .
                'FROM ' . self::TABLE . ' d JOIN bs_users u ON u.uid = d.uid ' .
                'WHERE d.last_seen >= DATE_SUB(NOW(), INTERVAL ' . (int) self::ACTIVE_DAYS . ' DAY) ' .
                'GROUP BY d.uid, u.alias, u.status HAVING devices > ' . (int) self::MAX_DEVICES . ' ORDER BY devices DESC, last_seen DESC LIMIT 200',
                Adapter::QUERY_MODE_EXECUTE
            )->toArray();
        } catch (\Throwable $e) {
            return array();
        }
    }

    protected function ensureTable()
    {
        if ($this->tableChecked) {
            return;
        }

        $this->db->query(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' .
            '`did` int(10) unsigned NOT NULL AUTO_INCREMENT, ' .
            '`uid` int(10) unsigned NOT NULL, ' .
            '`token` char(64) NOT NULL, ' .
            '`device` varchar(64) DEFAULT NULL, ' .
            '`browser` varchar(32) DEFAULT NULL, ' .
            '`last_ip` varchar(64) DEFAULT NULL, ' .
            '`logins` int(10) unsigned NOT NULL DEFAULT 1, ' .
            '`first_seen` datetime NOT NULL, ' .
            '`last_seen` datetime NOT NULL, ' .
            'PRIMARY KEY (`did`), UNIQUE KEY `uid_token` (`uid`, `token`), KEY `token` (`token`), KEY `last_seen` (`last_seen`)' .
            ') ENGINE=InnoDB DEFAULT CHARSET=utf8',
            Adapter::QUERY_MODE_EXECUTE
        );

        $this->tableChecked = true;
    }

}
