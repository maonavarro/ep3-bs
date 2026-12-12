<?php

namespace Calendar\View\Helper\Cell\Render;

use Booking\Service\BookingTypeService;
use Square\Entity\Square;
use Zend\View\Helper\AbstractHelper;

class OccupiedForVisitors extends AbstractHelper
{

    protected $bookingTypeService;

    public function __construct(BookingTypeService $bookingTypeService)
    {
        $this->bookingTypeService = $bookingTypeService;
    }

    public function __invoke(array $reservations, array $cellLinkParams, Square $square, $user = null)
    {
        $view = $this->getView();

        $reservationsCount = count($reservations);

        if ($reservationsCount > 1) {
            return $view->calendarCellLink($this->view->t('Occupied'), $view->url('square', [], $cellLinkParams), 'cc-single');
        } else {
            $reservation = current($reservations);
            $booking = $reservation->needExtra('booking');

            if ($booking->getMeta('ranking-match') && $booking->getMeta('custom-name')) {
                /* Ranking challenges show their public label ("Reto: Ranking #3 categoría A vs. ..."), never names */
                $cellLabel = $booking->getMeta('custom-name');
            } else if ($square->getMeta('public_names', 'false') == 'true') {
                $cellLabel = $booking->getMeta('custom-name') ?: $view->calendarBookingName($booking, $square);
            } else if ($square->getMeta('private_names', 'false') == 'true' && $user) {
                $cellLabel = $booking->getMeta('custom-name') ?: $view->calendarBookingName($booking, $square);
            } else {
                $cellLabel = null;
            }

            $cellGroup = ' cc-group-' . $booking->need('bid');

            $bookingTypeColor = $this->bookingTypeService->getTypeColor($booking->getMeta('type'));
            $cellStyle = $bookingTypeColor ? 'background-color: ' . $bookingTypeColor . ';' : null;

            switch ($booking->need('status')) {
                case 'single':
                    if (! $cellLabel) {
                        $cellLabel = $this->view->t('Occupied');
                    }

                    return $view->calendarCellLink($view->escapeHtml($cellLabel), $view->url('square', [], $cellLinkParams), 'cc-single' . $cellGroup, null, $cellStyle);
                case 'subscription':
                    if (! $cellLabel) {
                        $cellLabel = $this->view->t('Subscription');
                    }

                    return $view->calendarCellLink($view->escapeHtml($cellLabel), $view->url('square', [], $cellLinkParams), 'cc-multiple' . $cellGroup, null, $cellStyle);
            }
        }
    }

}
