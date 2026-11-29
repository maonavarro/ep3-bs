<?php

namespace Backend\Service;

use DateTime;
use Zend\Db\Adapter\Adapter;

/**
 * Aggregated numbers for the statistics dashboard.
 *
 * Everything is computed with summarizing SQL queries (no row-by-row loading),
 * so the page stays fast even with many thousands of reservations.
 * "Active" bookings are those that are not cancelled.
 */
class DashboardService
{

    protected $db;
    protected $from;
    protected $to;

    /**
     * @param Adapter $db
     * @param string $from Y-m-d
     * @param string $to Y-m-d
     */
    public function __construct(Adapter $db, $from, $to)
    {
        $this->db = $db;
        $this->from = $from;
        $this->to = $to;
    }

    public function getFrom() { return $this->from; }
    public function getTo() { return $this->to; }

    protected function rows($sql, array $params = array())
    {
        $result = $this->db->query($sql)->execute($params);
        $rows = array();
        foreach ($result as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    protected function period()
    {
        return array($this->from, $this->to);
    }

    /** Number of days in the selected period (inclusive) */
    public function getDays()
    {
        $a = new DateTime($this->from);
        $b = new DateTime($this->to);
        return max(1, $a->diff($b)->days + 1);
    }

    /** Bookable slots per day, summed over all enabled squares, and slot length */
    protected function getDailySlots()
    {
        $rows = $this->rows("SELECT time_start, time_end, time_block FROM bs_squares WHERE status <> 'disabled'");
        $slots = 0;
        foreach ($rows as $row) {
            $block = max(60, (int) $row['time_block']);
            $slots += max(0, (strtotime('1970-01-01 ' . $row['time_end']) - strtotime('1970-01-01 ' . $row['time_start'])) / $block);
        }
        return (int) $slots;
    }

    /** Headline numbers */
    public function getSummary()
    {
        $r = $this->rows("SELECT
                COUNT(DISTINCT CASE WHEN b.status <> 'cancelled' THEN b.bid END) AS active,
                COUNT(DISTINCT CASE WHEN b.status = 'cancelled' THEN b.bid END) AS cancelled,
                COUNT(DISTINCT CASE WHEN b.status = 'subscription' THEN b.bid END) AS subs,
                COUNT(DISTINCT CASE WHEN b.status <> 'cancelled' THEN b.uid END) AS players,
                COALESCE(SUM(CASE WHEN b.status <> 'cancelled' THEN TIME_TO_SEC(TIMEDIFF(r.time_end, r.time_start)) END), 0) AS secs
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE r.date BETWEEN ? AND ?", $this->period());
        $r = $r[0];

        $slots = $this->getDailySlots() * $this->getDays();
        $hours = $r['secs'] / 3600;
        $total = $r['active'] + $r['cancelled'];

        $u = $this->rows("SELECT
                SUM(status IN ('enabled','assist','admin')) AS active_members,
                SUM(status IN ('enabled','assist','admin') AND created BETWEEN ? AND ?) AS new_members,
                SUM(status IN ('enabled','assist','admin') AND last_activity IS NULL) AS never_active
            FROM bs_users", array($this->from . ' 00:00:00', $this->to . ' 23:59:59'));
        $u = $u[0];

        return array(
            'bookings' => (int) $r['active'],
            'cancelled' => (int) $r['cancelled'],
            'cancel_rate' => $total ? round(100 * $r['cancelled'] / $total, 1) : 0,
            'subscriptions' => (int) $r['subs'],
            'players' => (int) $r['players'],
            'hours' => round($hours, 1),
            'occupancy' => $slots ? round(100 * $hours / ($slots * $this->blockHours()), 1) : 0,
            'active_members' => (int) $u['active_members'],
            'new_members' => (int) $u['new_members'],
            'never_active' => (int) $u['never_active'],
        );
    }

    protected function blockHours()
    {
        $rows = $this->rows("SELECT MIN(time_block) AS b FROM bs_squares WHERE status <> 'disabled'");
        $b = (int) $rows[0]['b'];
        return ($b > 0 ? $b : 3600) / 3600;
    }

    /**
     * Heatmap: for each hour of day and weekday (1=Mon..7=Sun) the average
     * number of active reservations per such day in the period.
     */
    public function getHeatmap()
    {
        $rows = $this->rows("SELECT HOUR(r.time_start) AS h, WEEKDAY(r.date) + 1 AS d, COUNT(*) AS n
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE b.status <> 'cancelled' AND r.date BETWEEN ? AND ?
            GROUP BY h, d", $this->period());

        // Number of each weekday inside the period
        $dayCount = array_fill(1, 7, 0);
        $a = new DateTime($this->from);
        $b = new DateTime($this->to);
        for ($i = clone $a; $i <= $b; $i->modify('+1 day')) {
            $dayCount[(int) $i->format('N')]++;
        }

        $courts = max(1, count($this->rows("SELECT sid FROM bs_squares WHERE status <> 'disabled'")));

        $grid = array();
        $hours = array();
        foreach ($rows as $row) {
            $h = (int) $row['h'];
            $d = (int) $row['d'];
            $hours[$h] = true;
            // Percent of the bookable slots of that hour that were booked
            $grid[$h][$d] = $dayCount[$d] ? min(100, round(100 * $row['n'] / ($dayCount[$d] * $courts), 0)) : 0;
        }
        ksort($hours);
        return array('grid' => $grid, 'hours' => array_keys($hours));
    }

    /** Active and cancelled bookings per month */
    public function getMonthly()
    {
        return $this->rows("SELECT DATE_FORMAT(r.date, '%Y-%m') AS month,
                COUNT(DISTINCT CASE WHEN b.status <> 'cancelled' THEN b.bid END) AS bookings,
                COUNT(DISTINCT CASE WHEN b.status = 'cancelled' THEN b.bid END) AS cancelled
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE r.date BETWEEN ? AND ?
            GROUP BY month ORDER BY month", $this->period());
    }

    /** Active and cancelled per weekday */
    public function getWeekdays()
    {
        return $this->rows("SELECT WEEKDAY(r.date) + 1 AS day,
                COUNT(DISTINCT CASE WHEN b.status <> 'cancelled' THEN b.bid END) AS bookings,
                COUNT(DISTINCT CASE WHEN b.status = 'cancelled' THEN b.bid END) AS cancelled
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE r.date BETWEEN ? AND ?
            GROUP BY day ORDER BY day", $this->period());
    }

    /** Cancellations by hour of day */
    public function getCancellationsByHour()
    {
        return $this->rows("SELECT HOUR(r.time_start) AS hour,
                COUNT(DISTINCT CASE WHEN b.status <> 'cancelled' THEN b.bid END) AS bookings,
                COUNT(DISTINCT CASE WHEN b.status = 'cancelled' THEN b.bid END) AS cancelled
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE r.date BETWEEN ? AND ?
            GROUP BY hour ORDER BY hour", $this->period());
    }

    /** Members with the most active bookings, plus their share */
    public function getTopUsers($limit = 15)
    {
        $total = $this->rows("SELECT COUNT(DISTINCT b.bid) AS n
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE b.status <> 'cancelled' AND r.date BETWEEN ? AND ?", $this->period());
        $total = max(1, (int) $total[0]['n']);

        $rows = $this->rows("SELECT u.uid, u.alias, COUNT(DISTINCT b.bid) AS bookings,
                COUNT(DISTINCT r.date) AS days
            FROM bs_reservations r
            JOIN bs_bookings b ON b.bid = r.bid
            JOIN bs_users u ON u.uid = b.uid
            WHERE b.status <> 'cancelled' AND r.date BETWEEN ? AND ?
            GROUP BY u.uid, u.alias ORDER BY bookings DESC, u.alias ASC LIMIT " . (int) $limit, $this->period());

        foreach ($rows as &$row) {
            $row['share'] = round(100 * $row['bookings'] / $total, 1);
        }
        return $rows;
    }

    /** Share of bookings held by the top 10 members */
    public function getConcentration()
    {
        $top = $this->getTopUsers(10);
        $sum = 0;
        foreach ($top as $row) {
            $sum += $row['share'];
        }
        return round($sum, 1);
    }

    /** New members per month and members by status */
    public function getNewMembers()
    {
        return $this->rows("SELECT DATE_FORMAT(created, '%Y-%m') AS month, COUNT(*) AS members
            FROM bs_users
            WHERE status NOT IN ('placeholder','deleted') AND created BETWEEN ? AND ?
            GROUP BY month ORDER BY month", array($this->from . ' 00:00:00', $this->to . ' 23:59:59'));
    }

    public function getMembersByStatus()
    {
        return $this->rows("SELECT status, COUNT(*) AS members FROM bs_users GROUP BY status ORDER BY members DESC");
    }

    /** Hours of the day with the lowest use (bookings per day of the period) */
    public function getFreeHours()
    {
        $rows = $this->rows("SELECT HOUR(r.time_start) AS hour, COUNT(*) AS n
            FROM bs_reservations r JOIN bs_bookings b ON b.bid = r.bid
            WHERE b.status <> 'cancelled' AND r.date BETWEEN ? AND ?
            GROUP BY hour", $this->period());
        $byHour = array();
        foreach ($rows as $row) {
            $byHour[(int) $row['hour']] = (int) $row['n'];
        }

        $sq = $this->rows("SELECT MIN(time_start) AS s, MAX(time_end) AS e FROM bs_squares WHERE status <> 'disabled'");
        $start = (int) substr($sq[0]['s'], 0, 2);
        $end = (int) substr($sq[0]['e'], 0, 2);
        $days = $this->getDays();
        $courts = max(1, count($this->rows("SELECT sid FROM bs_squares WHERE status <> 'disabled'")));

        $out = array();
        for ($h = $start; $h < $end; $h++) {
            $n = isset($byHour[$h]) ? $byHour[$h] : 0;
            $out[] = array(
                'hour' => $h,
                'bookings' => $n,
                'occupancy' => round(100 * $n / ($days * $courts), 1),
                'free' => round($days * $courts - $n),
            );
        }
        usort($out, function ($a, $b) { return $a['occupancy'] <=> $b['occupancy']; });
        return $out;
    }

    /** Detail rows of the period (names only, no e-mail or phone) */
    public function getBookingDetail()
    {
        return $this->rows("SELECT r.date AS date, TIME_FORMAT(r.time_start, '%H:%i') AS start,
                TIME_FORMAT(r.time_end, '%H:%i') AS end, s.name AS court, b.status AS status,
                u.alias AS member, b.created AS created
            FROM bs_reservations r
            JOIN bs_bookings b ON b.bid = r.bid
            JOIN bs_squares s ON s.sid = b.sid
            LEFT JOIN bs_users u ON u.uid = b.uid
            WHERE r.date BETWEEN ? AND ?
            ORDER BY r.date, r.time_start", $this->period());
    }

}
