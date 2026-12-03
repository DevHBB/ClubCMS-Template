<?php defined('CC_ROOT') || exit; // accès direct interdit
// Redirige vers modules_admin qui gère aussi config
$section = 'config';
include CC_ROOT . '/admin/sections/modules_admin.php';
