<?php

namespace Base\View\Helper\Layout;

use Zend\View\Helper\AbstractHelper;

/**
 * Turns an address typed in the backend into a working absolute link.
 *
 * Admins often type "www.example.com" instead of "https://www.example.com".
 * Browsers treat such values as relative paths (e.g. /www.example.com),
 * which leads to broken links. This helper adds the missing scheme.
 */
class ExternalUrl extends AbstractHelper
{

    public function __invoke($url = null)
    {
        $url = trim((string) $url);

        if ($url === '') {
            return '';
        }

        /* Already absolute (http:, https:, mailto:, tel:, ...), protocol relative, local or an anchor */
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) || preg_match('#^(/|\#|\?)#', $url)) {
            return $url;
        }

        /* Plain email address */
        if (preg_match('/^[^@\s\/]+@[^@\s\/]+\.[a-z]{2,}$/i', $url)) {
            return 'mailto:' . $url;
        }

        return 'https://' . $url;
    }

}
