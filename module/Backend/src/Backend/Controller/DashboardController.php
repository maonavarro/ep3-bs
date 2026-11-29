<?php

namespace Backend\Controller;

use Backend\Service\DashboardService;
use DateTime;
use Zend\Mvc\Controller\AbstractActionController;

class DashboardController extends AbstractActionController
{

    /** CSV downloads: key => title, columns (query field => header) */
    protected function getExports(DashboardService $s)
    {
        $days = array(1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday');

        $summary = $s->getSummary();
        $summaryRows = array();
        $labels = array(
            'bookings' => 'Bookings', 'cancelled' => 'Cancelled bookings', 'cancel_rate' => 'Cancellation rate (%)',
            'subscriptions' => 'Subscription bookings', 'players' => 'Different members who booked', 'hours' => 'Hours booked',
            'occupancy' => 'Occupancy (%)', 'active_members' => 'Active members', 'new_members' => 'New members in period',
            'never_active' => 'Active accounts that never logged in',
        );
        foreach ($labels as $key => $label) {
            $summaryRows[] = array($this->t($label), $summary[$key]);
        }

        $heat = $s->getHeatmap();
        $heatRows = array();
        foreach ($heat['hours'] as $h) {
            $row = array(sprintf('%02d:00', $h));
            for ($d = 1; $d <= 7; $d++) {
                $row[] = isset($heat['grid'][$h][$d]) ? $heat['grid'][$h][$d] : 0;
            }
            $heatRows[] = $row;
        }
        $heatHead = array($this->t('Hour'));
        foreach ($days as $name) {
            $heatHead[] = $this->t($name);
        }

        $rows = function (array $data, array $fields) {
            $out = array();
            foreach ($data as $r) {
                $line = array();
                foreach ($fields as $f) {
                    $line[] = $r[$f];
                }
                $out[] = $line;
            }
            return $out;
        };

        $weekdayRows = array();
        foreach ($s->getWeekdays() as $r) {
            $weekdayRows[] = array($this->t($days[(int) $r['day']]), $r['bookings'], $r['cancelled']);
        }

        $hourRows = array();
        foreach ($s->getCancellationsByHour() as $r) {
            $total = $r['bookings'] + $r['cancelled'];
            $hourRows[] = array(sprintf('%02d:00', $r['hour']), $r['bookings'], $r['cancelled'], $total ? round(100 * $r['cancelled'] / $total, 1) : 0);
        }

        $freeRows = array();
        foreach ($s->getFreeHours() as $r) {
            $freeRows[] = array(sprintf('%02d:00', $r['hour']), $r['bookings'], $r['occupancy'], $r['free']);
        }

        $statusRows = array();
        foreach ($s->getMembersByStatus() as $r) {
            $statusRows[] = array(isset(\User\Entity\User::$statusOptions[$r['status']]) ? $this->t(\User\Entity\User::$statusOptions[$r['status']]) : $r['status'], $r['members']);
        }

        return array(
            'summary' => array(array($this->t('Indicator'), $this->t('Value')), $summaryRows),
            'heatmap' => array($heatHead, $heatRows),
            'monthly' => array(array($this->t('Month'), $this->t('Bookings'), $this->t('Cancelled bookings')), $rows($s->getMonthly(), array('month', 'bookings', 'cancelled'))),
            'weekdays' => array(array($this->t('Weekday'), $this->t('Bookings'), $this->t('Cancelled bookings')), $weekdayRows),
            'cancellations' => array(array($this->t('Hour'), $this->t('Bookings'), $this->t('Cancelled bookings'), $this->t('Cancellation rate (%)')), $hourRows),
            'top-users' => array(array($this->t('Name'), $this->t('Bookings'), $this->t('Days played'), $this->t('Share of bookings (%)')), $rows($s->getTopUsers(50), array('alias', 'bookings', 'days', 'share'))),
            'new-members' => array(array($this->t('Month'), $this->t('New members')), $rows($s->getNewMembers(), array('month', 'members'))),
            'members-by-status' => array(array($this->t('Status'), $this->t('Members')), $statusRows),
            'free-hours' => array(array($this->t('Hour'), $this->t('Bookings'), $this->t('Occupancy (%)'), $this->t('Free slots')), $freeRows),
        );
    }

    protected function csv(array $head, array $rows)
    {
        $esc = function ($v) {
            $v = (string) $v;
            // Spanish Excel expects the decimal comma
            if (preg_match('/^-?\d+\.\d+$/', $v)) {
                $v = str_replace('.', ',', $v);
            }
            // Neutralize spreadsheet formulas coming from user-entered text
            if ($v !== '' && strpos('=+-@', $v[0]) !== false && ! is_numeric($v)) {
                $v = "'" . $v;
            }
            return '"' . str_replace('"', '""', $v) . '"';
        };
        $out = '';
        foreach (array_merge(array($head), $rows) as $line) {
            $out .= implode(';', array_map($esc, $line)) . "\r\n";
        }
        return $out;
    }

    protected function download($filename, $content)
    {
        $response = $this->getResponse();
        $response->setContent("\xEF\xBB\xBF" . $content);
        $response->getHeaders()
            ->addHeaderLine('Content-Type', 'text/csv; charset=utf-8')
            ->addHeaderLine('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->addHeaderLine('Cache-Control', 'no-store');
        return $response;
    }

    protected function requireAdmin()
    {
        $user = $this->authorize();

        if ($user->need('status') != 'admin') {
            throw new \RuntimeException('You have no permission for this');
        }
    }

    public function indexAction()
    {
        // The dashboard is for the administrator profile only
        $this->requireAdmin();

        $db = @$this->getServiceLocator()->get('Zend\Db\Adapter\Adapter');

        $range = $this->params()->fromQuery('range', '90');
        $to = new DateTime('today');
        $from = new DateTime('today');

        if ($range == 'custom') {
            $f = DateTime::createFromFormat('Y-m-d', (string) $this->params()->fromQuery('from'));
            $t = DateTime::createFromFormat('Y-m-d', (string) $this->params()->fromQuery('to'));
            if ($f && $t && $f <= $t) {
                $from = $f;
                $to = $t;
            } else {
                $range = '90';
            }
        }
        if ($range != 'custom') {
            if ($range === 'year') {
                $from = new DateTime(date('Y') . '-01-01');
            } elseif ($range === 'all') {
                $from = new DateTime('2000-01-01');
            } else {
                $range = in_array($range, array('30', '90', '180', '365')) ? $range : '90';
                $from->modify('-' . $range . ' days');
            }
        }

        $service = new DashboardService($db, $from->format('Y-m-d'), $to->format('Y-m-d'));
        $export = $this->params()->fromQuery('export');
        $suffix = $from->format('Ymd') . '-' . $to->format('Ymd');

        if ($export) {
            $exports = $this->getExports($service);

            if ($export == 'bookings') {
                $detail = $service->getBookingDetail();
                $rows = array();
                foreach ($detail as $r) {
                    $rows[] = array($r['date'], $r['start'], $r['end'], $r['court'], $r['status'], $r['member'], $r['created']);
                }
                return $this->download('reservas-detalle-' . $suffix . '.csv',
                    $this->csv(array($this->t('Date'), $this->t('Start'), $this->t('End'), $this->t('Court'), $this->t('Status'), $this->t('Name'), $this->t('Created')), $rows));
            }

            if ($export == 'all') {
                $names = array(
                    'summary' => 'Summary', 'heatmap' => 'Occupancy map (average bookings per day)', 'monthly' => 'Bookings per month',
                    'weekdays' => 'Bookings per weekday', 'cancellations' => 'Cancellations by hour', 'top-users' => 'Members with most bookings',
                    'new-members' => 'New members per month', 'members-by-status' => 'Members by status', 'free-hours' => 'Least used hours',
                );
                $content = $this->csv(array($this->t('Report'), $from->format('Y-m-d'), $to->format('Y-m-d')), array());
                foreach ($exports as $key => $set) {
                    $content .= "\r\n" . $this->csv(array($this->t($names[$key])), array()) . $this->csv($set[0], $set[1]);
                }
                return $this->download('informe-' . $suffix . '.csv', $content);
            }

            if (isset($exports[$export])) {
                return $this->download($export . '-' . $suffix . '.csv', $this->csv($exports[$export][0], $exports[$export][1]));
            }

            return $this->redirect()->toRoute('backend/dashboard');
        }

        $loginLog = @$this->getServiceLocator()->get('User\Manager\LoginLogManager');

        return array(
            'range' => $range,
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'summary' => $service->getSummary(),
            'heatmap' => $service->getHeatmap(),
            'monthly' => $service->getMonthly(),
            'weekdays' => $service->getWeekdays(),
            'cancellations' => $service->getCancellationsByHour(),
            'topUsers' => $service->getTopUsers(10),
            'concentration' => $service->getConcentration(),
            'newMembers' => $service->getNewMembers(),
            'membersByStatus' => $service->getMembersByStatus(),
            'freeHours' => $service->getFreeHours(),
            'flagged' => count($loginLog->getFlagged()),
            'canSeeNames' => true,
        );
    }

}
