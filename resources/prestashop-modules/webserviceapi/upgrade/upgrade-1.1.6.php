<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_6($module)
{
    // Reuse product/shop JSON storage and both existing product form hooks.
    return $module->installConfigurator();
}
