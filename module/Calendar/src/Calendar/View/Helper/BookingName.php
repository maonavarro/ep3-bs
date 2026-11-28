<?php

namespace Calendar\View\Helper;

use Booking\Entity\Booking;
use Square\Entity\Square;
use Zend\View\Helper\AbstractHelper;

/**
 * Builds the name of the booking user as it is shown to other (non privileged) users.
 *
 * The square option "name_format" controls how much of the name is revealed,
 * which helps to comply with data protection laws (e.g. Colombian Law 1581 of 2012):
 *
 * - full       Full name (default, previous behaviour)
 * - firstname  First name and the initial of the last name, e.g. "Juana P."
 * - initials   Initials only, e.g. "J. P. G."
 * - address    The address the user registered with, e.g. "Torre 2 Apto 301"
 *              (useful for residential complexes); falls back to initials
 */
class BookingName extends AbstractHelper
{

    public static $formats = array('full', 'firstname', 'initials', 'address');

    public function __invoke(Booking $booking, Square $square)
    {
        $user = $booking->needExtra('user');
        $format = $square->getMeta('name_format', 'full');

        switch ($format) {
            case 'firstname':
                return $this->firstNameAndInitial($user);
            case 'initials':
                return $this->initials($user);
            case 'address':
                $address = trim($user->getMeta('street') . ' ' . $user->getMeta('number'));

                if ($address) {
                    return $address;
                }

                return $this->initials($user);
            default:
                return $user->need('alias');
        }
    }

    protected function nameParts($user)
    {
        $firstname = trim((string) $user->getMeta('firstname'));
        $lastname = trim((string) $user->getMeta('lastname'));

        if (! ($firstname || $lastname)) {
            $parts = preg_split('/\s+/u', trim($user->need('alias')));
            $firstname = array_shift($parts);
            $lastname = implode(' ', $parts);
        }

        return array($firstname, $lastname);
    }

    protected function initial($word)
    {
        return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8') . '.';
    }

    protected function firstNameAndInitial($user)
    {
        list($firstname, $lastname) = $this->nameParts($user);

        $firstWord = current(preg_split('/\s+/u', $firstname));
        $lastWord = current(preg_split('/\s+/u', $lastname));

        return trim($firstWord . ' ' . ($lastWord ? $this->initial($lastWord) : ''));
    }

    protected function initials($user)
    {
        list($firstname, $lastname) = $this->nameParts($user);

        $words = preg_split('/\s+/u', trim($firstname . ' ' . $lastname), -1, PREG_SPLIT_NO_EMPTY);

        return implode(' ', array_map(array($this, 'initial'), $words));
    }

}
