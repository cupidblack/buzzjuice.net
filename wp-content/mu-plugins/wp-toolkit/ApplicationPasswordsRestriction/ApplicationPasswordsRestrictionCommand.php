<?php
// Copyright 1999-2026. WebPros International GmbH. All rights reserved.

namespace Webpros\WptkWpPlugin\WpToolkit\ApplicationPasswordsRestriction;

use Webpros\WptkWpPlugin\WpToolkit\Common\SwitchableCommand;

final class ApplicationPasswordsRestrictionCommand extends SwitchableCommand
{
    protected function getSwitchOption()
    {
        return ApplicationPasswordsRestrictionBootstrap::MODULE_STATUS_OPTION;
    }
}
