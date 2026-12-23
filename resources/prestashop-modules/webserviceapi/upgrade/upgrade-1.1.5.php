<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_5($module)
{
    // Quote validation and cart flags reuse the configurator table from 1.1.4.
    return true;
}
