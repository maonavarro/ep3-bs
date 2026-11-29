<?php

namespace Backend\Controller;

use Zend\Mvc\Controller\AbstractActionController;

class IndexController extends AbstractActionController
{

    public function indexAction()
    {
        $sessionUser = $this->authorize('admin.see-menu');

        return $this->ajaxViewModel(array(
            'sessionUser' => $sessionUser,
        ));
    }

}