<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_5($module)
{
    // Harness 1.1.5 needed no schema; preserve the necklace price table upgrade.
    return $module->installNecklacePricing();
}
