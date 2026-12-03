<?php defined('CC_ROOT') || exit; // accès direct interdit
// Les en-têtes des pages se règlent désormais dans Admin > Pages (une seule page pour tout)
Auth::require('admin');
Helpers::redirect(u('/admin/pages?tab=pages#pages-modules'));
