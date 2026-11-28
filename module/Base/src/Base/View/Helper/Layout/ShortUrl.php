<?php

namespace Base\View\Helper\Layout;

use Zend\Uri\UriFactory;
use Zend\View\Helper\AbstractHelper;

class ShortUrl extends AbstractHelper
{

    public function __invoke($url = null)
    {
        if ($url) {
            $url = UriFactory::factory($this->getView()->externalUrl($url));

            $host = $url->getHost();

            if ($host) {
                return $host;
            }

            return $url->toString();
        } else {
            return $url;
        }
    }

}
