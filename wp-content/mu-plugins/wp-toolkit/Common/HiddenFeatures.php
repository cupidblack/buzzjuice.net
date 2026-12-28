<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\Common;

/**
 * Canonical list of feature identifiers that WP Toolkit can hide via the
 * `hiddenFeatures` JWT claim. This is the single source of truth for PHP.
 *
 * The frontend mirror lives in
 * `src/UI/frontend/common/constants/hiddenFeatures.ts` — keep both lists in sync.
 */
final class HiddenFeatures
{
    const AUTO_UPDATE_SETTINGS = 'autoUpdateSettings';
    const WP_CRON_TAKEOVER = 'wpCronTakeover';
    const PASSWORD_PROTECTION = 'passwordProtection';
    const SECURITY = 'security';
    const VULNERABILITIES = 'vulnerabilities';
    const INDEXING = 'indexing';
    const MAINTENANCE_MODE = 'maintenanceMode';
    const DEBUG_MODE = 'debugMode';
    const HOTLINK_PROTECTION = 'hotlinkProtection';
    const INTEGRITY_CHECK = 'integrityCheck';

    /**
     * @return string[]
     */
    public static function all()
    {
        return [
            self::AUTO_UPDATE_SETTINGS,
            self::WP_CRON_TAKEOVER,
            self::PASSWORD_PROTECTION,
            self::SECURITY,
            self::VULNERABILITIES,
            self::INDEXING,
            self::MAINTENANCE_MODE,
            self::DEBUG_MODE,
            self::HOTLINK_PROTECTION,
            self::INTEGRITY_CHECK,
        ];
    }

    private function __construct()
    {
    }
}
