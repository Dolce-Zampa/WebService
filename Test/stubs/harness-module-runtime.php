<?php
// Any cart construction is already a preflight failure in this isolated test.
class ModuleFrontController { public $context; public $module; }
class Cart { public function __construct() { throw new LogicException('Cart must not be constructed.'); } }
