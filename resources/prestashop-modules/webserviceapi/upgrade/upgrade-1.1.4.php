<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_4($module)
{
    // The harness configurator reuses the existing per-product JSON storage.
    return true;
}
