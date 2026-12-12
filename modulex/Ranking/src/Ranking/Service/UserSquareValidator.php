<?php

namespace Ranking\Service;

use Square\Service\SquareValidator;
use User\Entity\User;

/**
 * The regular square validator, but checking the booking rules for a given user
 * instead of the logged in one (e.g. the challenger, when the rival accepts a challenge).
 */
class UserSquareValidator extends SquareValidator
{

    public function forUser(User $user)
    {
        $this->user = $user;

        return $this;
    }

}
