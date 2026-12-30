<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_9($module)
{
    // Both independent releases used 1.1.9; provision every shared dependency.
    return $module->installProductConfigurators();
}
