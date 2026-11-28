<?php

namespace Base\View\Helper;

use Base\I18n\LocaleFormat;
use IntlDateFormatter;
use Zend\I18n\View\Helper\DateFormat as ZendDateFormat;

/**
 * Date format helper that applies locale specific patterns (see LocaleFormat), e.g. 24-hour times for Spanish.
 */
class DateFormat extends ZendDateFormat
{

    public function __invoke(
        $date,
        $dateType = IntlDateFormatter::NONE,
        $timeType = IntlDateFormatter::NONE,
        $locale = null,
        $pattern = null
    ) {
        if ($pattern === null) {
            $pattern = LocaleFormat::getDatePattern($locale ?? $this->getLocale(), $dateType, $timeType);
        }

        return parent::__invoke($date, $dateType, $timeType, $locale, $pattern);
    }

}
