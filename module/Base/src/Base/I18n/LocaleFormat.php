<?php

namespace Base\I18n;

use IntlDateFormatter;

/**
 * Locale specific formatting rules that ICU defaults do not cover well for this system.
 *
 * Spanish locales (e.g. es-CO) default to 12-hour times ("2:30 p. m.") and slash separated dates ("28/11/2026").
 * Both cannot be parsed back reliably by PHP's DateTime, which the system relies on for form input.
 * Therefore, these locales use 24-hour times and dash separated dates (d-m-Y), which DateTime understands.
 */
class LocaleFormat
{

    /**
     * Currencies that are usually displayed without decimals.
     */
    const CURRENCIES_WITHOUT_DECIMALS = ['CLP', 'COP', 'ISK', 'JPY', 'KRW', 'PYG', 'VND'];

    public static function normalize($locale)
    {
        return strtolower(str_replace('_', '-', (string) $locale));
    }

    public static function isSpanish($locale)
    {
        return str_starts_with(self::normalize($locale), 'es');
    }

    public static function isGerman($locale)
    {
        return str_starts_with(self::normalize($locale), 'de');
    }

    /**
     * Returns a custom ICU pattern for the given locale and format types, or null to use the ICU default.
     */
    public static function getDatePattern($locale, $dateType, $timeType)
    {
        if (! self::isSpanish($locale)) {
            return null;
        }

        $datePatterns = [
            IntlDateFormatter::NONE => '',
            IntlDateFormatter::SHORT => 'dd-MM-yyyy',
            IntlDateFormatter::MEDIUM => 'dd-MM-yyyy',
            IntlDateFormatter::LONG => "d 'de' MMMM 'de' y",
            IntlDateFormatter::FULL => "EEEE, d 'de' MMMM 'de' y",
        ];

        $timePatterns = [
            IntlDateFormatter::NONE => '',
            IntlDateFormatter::SHORT => 'HH:mm',
            IntlDateFormatter::MEDIUM => 'HH:mm:ss',
        ];

        if (! isset($datePatterns[$dateType], $timePatterns[$timeType])) {
            return null;
        }

        $datePattern = $datePatterns[$dateType];
        $timePattern = $timePatterns[$timeType];

        if ($datePattern && $timePattern) {
            $separator = ($dateType == IntlDateFormatter::SHORT || $dateType == IntlDateFormatter::MEDIUM) ? ' ' : ', ';

            return $datePattern . $separator . $timePattern;
        }

        return $datePattern . $timePattern;
    }

    /**
     * Returns the PHP date() format for plain numeric dates (as typed into date fields) for the given locale.
     */
    public static function getNumericDateFormat($locale)
    {
        if (self::isSpanish($locale)) {
            return 'd-m-Y';
        }

        return 'd.m.Y';
    }

    /**
     * Returns the postfix appended to formatted times, e.g. " Uhr" in German.
     */
    public static function getTimePostfix($locale)
    {
        if (self::isGerman($locale)) {
            return ' Uhr';
        }

        return '';
    }

    public static function showCurrencyDecimals($currency)
    {
        return ! in_array(strtoupper((string) $currency), self::CURRENCIES_WITHOUT_DECIMALS);
    }

}
