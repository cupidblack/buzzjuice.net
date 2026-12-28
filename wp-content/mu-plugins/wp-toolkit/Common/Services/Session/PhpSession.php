<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common\Services\Session;

/**
 * Native PHP session implementation backed by $_SESSION.
 */
final class PhpSession implements SessionInterface
{
    /**
     * @return bool
     */
    public function isActive()
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * @return bool
     */
    public function hasCookie()
    {
        return isset($_COOKIE[session_name()]);
    }

    /**
     * @return bool
     */
    public function start()
    {
        if (headers_sent()) {
            return false;
        }

        return session_start();
    }

    /**
     * @return void
     */
    public function close()
    {
        session_write_close();
    }

    /**
     * @param string $key
     *
     * @return string|null
     */
    public function get($key)
    {
        return isset($_SESSION[$key]) ? $_SESSION[$key] : null;
    }

    /**
     * @param string $key
     * @param string $value
     *
     * @return void
     */
    public function set($key, $value)
    {
        $_SESSION[$key] = $value;
    }

    /**
     * @param string $key
     *
     * @return void
     */
    public function remove($key)
    {
        unset($_SESSION[$key]);
    }
}
