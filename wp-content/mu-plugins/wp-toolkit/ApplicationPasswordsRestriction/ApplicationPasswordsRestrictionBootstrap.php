<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\ApplicationPasswordsRestriction;

use Webpros\WptkWpPlugin\WpToolkit\Common\CliHelper;

final class ApplicationPasswordsRestrictionBootstrap
{
    const MODULE_STATUS_OPTION = 'wp-toolkit_application_passwords_restriction_status';

    /**
     * @return void
     */
    public static function init()
    {
        if (CliHelper::is_cli() && class_exists(\WP_CLI::class, false)) {
            \WP_CLI::add_command('wp-toolkit application-passwords-restriction', ApplicationPasswordsRestrictionCommand::class);
        }

        if (!get_option(self::MODULE_STATUS_OPTION, false)) {
            return;
        }

        add_filter('wp_is_application_passwords_available', '__return_false');
    }
}
