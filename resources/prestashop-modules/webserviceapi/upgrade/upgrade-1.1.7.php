<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_7($module)
{
    // The quote uses the native front controller URL, with no new storage.
    return true;
}
