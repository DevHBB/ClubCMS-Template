<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Pop-up d'annonce (inclus dans layout.php)
 */
if (!class_exists('Popup')) require_once CC_ROOT . '/core/Popup.php';
$ccPop = Popup::config();
if (Popup::shouldShow($ccPop, trim((string)($_GET['route'] ?? ''), '/') ?: 'home')) echo Popup::render($ccPop);
