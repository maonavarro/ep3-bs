<?php

namespace Base\Service;

use RuntimeException;
use Zend\Session\Container;

/**
 * Provides signed tokens (HMAC with a secret key) and CSRF tokens.
 */
class SecurityService
{

    const CSRF_FIELD = 'csrf_token';

    protected $secret;
    protected $csrfContainer;

    public function __construct($secret)
    {
        if (! (is_string($secret) && strlen($secret) >= 32)) {
            throw new RuntimeException('Security secret must be at least 32 characters long');
        }

        $this->secret = $secret;
    }

    /**
     * Creates a signed, time limited token for the given purpose and data.
     *
     * @param string $purpose
     * @param string $data
     * @param int|null $issuedAt
     * @return string
     */
    public function sign($purpose, $data, $issuedAt = null)
    {
        if (is_null($issuedAt)) {
            $issuedAt = time();
        }

        $issuedAt = (int) $issuedAt;

        return $issuedAt . '.' . $this->mac($purpose, $data, $issuedAt);
    }

    /**
     * Verifies a token created by sign().
     *
     * @param string $purpose
     * @param string $data
     * @param string $token
     * @param int $maxAge       Maximum token age in seconds
     * @return bool
     */
    public function verify($purpose, $data, $token, $maxAge)
    {
        if (! (is_string($token) && preg_match('/^([0-9]{1,12})\.([a-f0-9]{64})$/', $token, $matches))) {
            return false;
        }

        $issuedAt = (int) $matches[1];
        $age = time() - $issuedAt;

        if ($age < -60 || $age > $maxAge) {
            return false;
        }

        return hash_equals($this->mac($purpose, $data, $issuedAt), $matches[2]);
    }

    protected function mac($purpose, $data, $issuedAt)
    {
        return hash_hmac('sha256', $purpose . '|' . $issuedAt . '|' . $data, $this->secret);
    }

    /**
     * Gets (and lazily creates) the CSRF token of the current session.
     *
     * @return string
     */
    public function getCsrfToken()
    {
        $container = $this->getCsrfContainer();

        if (! (is_string($container->token) && strlen($container->token) == 64)) {
            $container->token = bin2hex(random_bytes(32));
        }

        return $container->token;
    }

    /**
     * @param mixed $token
     * @return bool
     */
    public function isValidCsrfToken($token)
    {
        if (! (is_string($token) && strlen($token) == 64)) {
            return false;
        }

        $container = $this->getCsrfContainer();

        if (! (is_string($container->token) && strlen($container->token) == 64)) {
            return false;
        }

        return hash_equals($container->token, $token);
    }

    protected function getCsrfContainer()
    {
        if (! $this->csrfContainer) {
            $this->csrfContainer = new Container('Csrf');
        }

        return $this->csrfContainer;
    }

}
