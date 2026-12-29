<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_10($module)
{
    // Runs even for shops already marked 1.1.9 by either independent release.
    // All tables use CREATE IF NOT EXISTS and hook registration is idempotent.
    return $module->installProductConfigurators();
}
