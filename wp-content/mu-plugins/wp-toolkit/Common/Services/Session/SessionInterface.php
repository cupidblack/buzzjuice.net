<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common\Services\Session;

interface SessionInterface
{
    /**
     * @return bool
     */
    public function isActive();

    /**
     * Whether a session cookie is present on the current request.
     *
     * @return bool
     */
    public function hasCookie();

    /**
     * Opens the session. Returns false when it cannot be started (e.g. headers
     * already sent), so callers can bail without side effects.
     *
     * @return bool
     */
    public function start();

    /**
     * @return void
     */
    public function close();

    /**
     * @param string $key
     *
     * @return string|null
     */
    public function get($key);

    /**
     * @param string $key
     * @param string $value
     *
     * @return void
     */
    public function set($key, $value);

    /**
     * @param string $key
     *
     * @return void
     */
    public function remove($key);
}
