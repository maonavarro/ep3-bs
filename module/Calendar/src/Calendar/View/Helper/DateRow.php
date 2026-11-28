<?php

namespace Calendar\View\Helper;

use DateTime;
use IntlDateFormatter;
use Zend\View\Helper\AbstractHelper;

class DateRow extends AbstractHelper
{

    public function __invoke(DateTime $date, $colspan, $outerClasses = null)
    {
        $view = $this->getView();

        $dayName = current(preg_split('/,|\s/', $view->dateFormat($date, IntlDateFormatter::FULL)));

        // Some locales (e.g. Spanish) write day names in lower case; capitalize them for the calendar header
        $dayName = function_exists('mb_convert_case') ? mb_convert_case($dayName, MB_CASE_TITLE, 'UTF-8') : ucfirst($dayName);
        $dateFormat = $view->dateFormat($date, IntlDateFormatter::LONG);

        return sprintf('<tr class="calendar-date-row %s"><td colspan="%s"><div class="day-label">%s</div><div class="date-label">%s</div></td></tr>',
            $outerClasses, $colspan, $dayName, $dateFormat);
    }

}