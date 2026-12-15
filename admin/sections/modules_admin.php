<?php defined('CC_ROOT') || exit; // accès direct interdit
// ═══ Ce fichier crée les sections manquantes ═══
// modules_admin, config_admin, licences, planning_admin, gallery_admin

// Détection de la section appelée
$currentFile = basename(__FILE__, '.php');

// ── MODULES ───────────────────────────────────────────────────
if ($section === 'modules') {
    Auth::require('superadmin');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf()) {
        $slug  = Helpers::sanitize($_POST['slug'] ?? '');
        $field = in_array($_POST['field']??'',['enabled','require_login']) ? $_POST['field'] : null;
        $val   = (int)($_POST['value'] ?? 0);
        if ($slug && $field) Database::run("UPDATE cc_modules SET `$field`=? WHERE slug=?",[$val,$slug]);
        if (Helpers::isAjax()) Helpers::json(['success'=>true]);
        adminFlash('success','Module mis à jour.'); Helpers::redirect(u('/admin/modules'));
    }
    $modules = Database::all("SELECT * FROM cc_modules");
    $pageTitle = 'Modules';
    ob_start();
    ?>
    <div class="page-head"><h1><?=Theme::icon('settings',16)?> Modules</h1></div>
    <div class="ac">
      <div class="ac-body">
        <p style="color:#64748b;font-size:.875rem;margin-bottom:1.25rem">Activez ou désactivez les modules et définissez si une connexion est requise pour y accéder.</p>
        <div class="at-wrap"><table class="at">
          <thead><tr><th>Module</th><th>Activé</th><th>Connexion requise</th></tr></thead>
          <tbody>
            <?php foreach($modules as $m): ?>
            <tr>
              <td><strong><?=Helpers::e($m['label'])?></strong><br><small style="color:#94a3b8">/<?=$m['slug']?></small></td>
              <td><label class="toggle"><input type="checkbox" <?=$m['enabled']?'checked':''?> onchange="toggleModule('<?=$m['slug']?>','enabled',this.checked?1:0)"><span class="toggle-track"></span></label></td>
              <td><label class="toggle"><input type="checkbox" <?=$m['require_login']?'checked':''?> onchange="toggleModule('<?=$m['slug']?>','require_login',this.checked?1:0)"><span class="toggle-track"></span></label></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table></div>
      </div>
    </div>
    <script>
    async function toggleModule(slug,field,value){
      const r=await apiPost('/admin/modules',{slug,field,value});
      if(r.success)Toast.show('Mis à jour','success');
    }
    </script>
    <?php
    $content=ob_get_clean(); include CC_ROOT.'/admin/layout.php'; return;
}

// ── CONFIG ────────────────────────────────────────────────────
if ($section === 'config') {
    Auth::require('superadmin');

    // ── Handler : Design du site ─────────────────────────────
    include __DIR__ . '/design_save.php';

    // ── Handler : accès inscription/connexion ────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf() && isset($_POST['save_access_settings'])) {
        Config::set('allow_register', isset($_POST['allow_register']) ? '1' : '0', 'auth');
        Config::set('allow_login',    isset($_POST['allow_login'])    ? '1' : '0', 'auth');
        adminFlash('success', "Paramètres d'accès sauvegardés.");
        Helpers::redirect(u('/admin/config?tab=registration'));
    }

    // ── Handler : critères d'inscription ───────────────────
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf() && isset($_POST['save_registration_criteria'])) {
        $displays = array_map('intval', $_POST['crit_display']  ?? []); // IDs cochés
        $requires = array_map('intval', $_POST['crit_required'] ?? []); // IDs cochés
        $result   = [];
        try {
            $allC = Database::all("SELECT id FROM cc_planning_criteria WHERE active=1");
            foreach ($allC as $c) {
                $cid = (string)$c['id'];
                $result[$cid] = [
                    'display'  => in_array((int)$cid, $displays) ? 1 : 0,
                    'required' => in_array((int)$cid, $requires) ? 1 : 0,
                ];
            }
        } catch(Exception $e) {}
        Config::set('registration_criteria', json_encode($result), 'auth');
        adminFlash('success', "Paramètres d'inscription sauvegardés.");
        Helpers::redirect(u('/admin/config?tab=registration'));
    }

    // Email de test : vérifie l'envoi avec les réglages actuels
    // Aperçu de la mise en page des emails
    if (isset($_GET['email_preview'])) {
        header('Content-Type: text/html; charset=utf-8');
        echo Mailer::template('Aperçu', '<p>Bonjour Valentin,</p><p>Voici à quoi ressemblent les emails du club : confirmations, réponses écrites depuis la boîte mail, rappels…</p><p>Sportivement,<br>Le bureau</p>');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mail_send_test']) && Auth::verifyCsrf()) {
        $me = Auth::user();
        $mode = Mailer::route();
        if ($mode === '') adminFlash('error', 'Aucun envoi possible : reliez une boîte mail ou activez l\'envoi de secours.');
        else {
            $ok = Mailer::send($me['email'], (string)$me['firstname'], 'Email de test - ' . Config::get('club_name', 'Club'),
                Mailer::template('Email de test', '<p>Bonjour ' . htmlspecialchars((string)$me['firstname']) . ',</p><p>Si vous lisez ceci, les emails du site partent bien.</p>'));
            // On dit par où l'email est VRAIMENT parti (et pas seulement par où il devait partir)
            $acc = Mailer::siteAccount(); $why = Mailer::$lastError !== '' ? ' Raison : ' . mb_substr(Mailer::$lastError, 0, 200) : '';
            if (!$ok) adminFlash('error', 'L\'envoi a échoué.' . $why . ' Vérifiez les réglages.');
            elseif (Mailer::$lastRoute === 'box') adminFlash('success', 'Email de test envoyé à ' . $me['email'] . ' par la boîte ' . ($acc['email'] ?? '') . ' (pas par le secours). Vous le retrouverez aussi dans ses « Envoyés ».');
            elseif (Mailer::$lastRoute === 'smtp') adminFlash('success', 'Email de test envoyé à ' . $me['email'] . ' par le serveur ' . Config::get('mail_host') . ' (pas par le secours).');
            elseif ($acc || Config::get('mail_host')) adminFlash('error', 'Attention : la boîte mail n\'a pas pu envoyer, l\'email de test est parti par le SECOURS de l\'hébergeur.' . $why . ' Vérifiez le mot de passe et les serveurs de la boîte.');
            else adminFlash('success', 'Email de test envoyé à ' . $me['email'] . ' par l\'envoi de secours de l\'hébergeur (aucune boîte reliée). Pensez à regarder les spams.');
        }
        Helpers::redirect(u('/admin/config?tab=email'));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf() && isset($_POST['save_config'])) {
        $group = Helpers::sanitize($_POST['group'] ?? 'general');
        $skip  = ['csrf_token','save_config','group'];
        // Checkboxes qui doivent pouvoir être décochées (valeur '0' si absentes du POST)
        $checkboxes = ['maintenance_mode','translation_enabled','cookie_banner_enabled',
            'shop_invoice_auto','shop_wallet_pay','pwa_enabled'];
        foreach(['shop_tva_rate','shop_price_mode','shop_siret','shop_invoice_prefix','sumup_api_key','sumup_merchant'] as $sf){
            if(isset($_POST[$sf])) Config::set($sf, Helpers::sanitize($_POST[$sf]??''), 'shop');
        }
        // Champs texte cookies
        foreach(['cookie_text','cookie_link_label','cookie_link_url'] as $ck) {
            if(isset($_POST[$ck])) Config::set($ck, Helpers::sanitize($_POST[$ck]), $group);
        }
        // Ces cases n'existent que dans l'onglet « Général » : on ne les remet à 0 que quand c'est lui qu'on enregistre
        // (avant : enregistrer Emails, Paiements ou Apparence désactivait le bandeau cookies, la maintenance, les notifications...)
        if (isset($_POST['club_name'])) {
            foreach (array_diff($checkboxes, ['shop_invoice_auto','shop_wallet_pay']) as $cb) {
                Config::set($cb, isset($_POST[$cb]) ? '1' : '0', $group);
            }
        }
        // Champs sociaux
        foreach(['social_facebook','social_instagram','social_twitter','social_youtube','weather_city'] as $sk) {
            if(array_key_exists($sk, $_POST)) Config::set($sk, Helpers::sanitize($_POST[$sk] ?? ''), $group);
        }
        // Clés secrètes : un champ laissé vide garde la valeur enregistrée (avant : il l'effaçait)
        $secretKeys = ['stripe_secret','paypal_secret','helloasso_client_secret','mail_pass'];
        // Paiements : cases à cocher + clés publiques nettoyées
        if (isset($_POST['_auto_form'])) {
            foreach (['rem_licence_on','rem_slot_on'] as $cb) Config::set($cb, isset($_POST[$cb]) ? '1' : '0', 'automation');
            Config::set('rem_licence_days', (string)max(1, min(90, (int)($_POST['rem_licence_days'] ?? 30))), 'automation');
            Config::set('backup_freq', in_array($_POST['backup_freq'] ?? '', ['off','daily','weekly'], true) ? $_POST['backup_freq'] : 'off', 'automation');
            Config::set('backup_keep', (string)max(2, min(60, (int)($_POST['backup_keep'] ?? 10))), 'automation');
            if (!empty($_POST['cron_regen'])) Config::set('cron_key', '', 'system');
            adminFlash('success', 'Réglages enregistrés.');
            Helpers::redirect(u('/admin/config?tab=automation'));
        }
        if (isset($_POST['_pay_form'])) {
            foreach (['pay_helloasso_on','pay_stripe_on','pay_paypal_on','helloasso_sandbox','shop_offline_pay'] as $cb) Config::set($cb, isset($_POST[$cb]) ? '1' : '0', 'api');
            unset($_POST['pay_helloasso_on'],$_POST['pay_stripe_on'],$_POST['pay_paypal_on'],$_POST['helloasso_sandbox'],$_POST['shop_offline_pay']);
            foreach (['helloasso_client_id','helloasso_client_secret','helloasso_org_slug','stripe_public','stripe_secret','paypal_client','paypal_secret'] as $pk) {
                if (isset($_POST[$pk])) $_POST[$pk] = preg_replace('/[^A-Za-z0-9_\-.]/', '', trim((string)$_POST[$pk]));
            }
            if (isset($_POST['helloasso_org_slug'])) $_POST['helloasso_org_slug'] = strtolower($_POST['helloasso_org_slug']);
            Config::set('helloasso_token_cache', '', 'system');
            if (isset($_POST['paypal_mode']) && !in_array($_POST['paypal_mode'], ['sandbox','live'], true)) $_POST['paypal_mode'] = 'sandbox';
        }
        // Apparence des emails (onglet Emails)
        if (isset($_POST['email_footer'])) {
            Config::set('email_footer', mb_substr((string)$_POST['email_footer'], 0, 2000), 'email');
            $hc = trim((string)($_POST['email_header_color'] ?? ''));
            Config::set('email_header_color', preg_match('/^#[0-9a-f]{6}$/i', $hc) ? $hc : '', 'email');
            Config::set('email_logo_height', (string)max(40, min(140, (int)($_POST['email_logo_height'] ?? 80))), 'email');
            Config::set('email_wrap_mailbox', !empty($_POST['email_wrap_mailbox']) ? '1' : '0', 'email');
            if (!empty($_FILES['email_logo_file']['tmp_name'])) {
                @mkdir(CC_ROOT . '/assets/uploads/email', 0755, true);
                $up = Helpers::uploadImage($_FILES['email_logo_file'], CC_ROOT . '/assets/uploads/email');
                if (!empty($up['success'])) {
                    $old = (string)Config::get('email_logo', '');
                    if (preg_match('~^assets/uploads/email/[\w.-]+$~', $old) && is_file(CC_ROOT . '/' . $old)) @unlink(CC_ROOT . '/' . $old);
                    Config::set('email_logo', 'assets/uploads/email/' . $up['filename'], 'email');
                }
            } elseif (!empty($_POST['email_logo_rm'])) {
                $old = (string)Config::get('email_logo', '');
                if (preg_match('~^assets/uploads/email/[\w.-]+$~', $old) && is_file(CC_ROOT . '/' . $old)) @unlink(CC_ROOT . '/' . $old);
                Config::set('email_logo', '', 'email');
            }
            foreach (['email_footer','email_header_color','email_logo_height','email_wrap_mailbox','email_logo_rm','email_logo'] as $k) unset($_POST[$k]);
        }
        if (isset($_POST['notify_emails'])) {
            $ok = []; $bad = [];
            foreach (preg_split('/[\s,;]+/', (string)$_POST['notify_emails']) as $em) { $em = strtolower(trim($em)); if ($em === '') continue; if (filter_var($em, FILTER_VALIDATE_EMAIL)) $ok[] = $em; else $bad[] = $em; }
            if ($bad) { adminFlash('error', 'Adresse incorrecte : ' . implode(', ', $bad)); Helpers::redirect(u('/admin/config?tab=email')); }
            Config::set('notify_emails', implode(', ', array_unique($ok)), 'notify');
            unset($_POST['notify_emails']);
        }
        // Serveur SMTP avancé : nom de serveur valide et port de messagerie uniquement (pas d'accès aux autres services du serveur)
        if (isset($_POST['mail_host'])) {
            $mh = strtolower(trim((string)$_POST['mail_host'])); $mp = (int)($_POST['mail_port'] ?? 587);
            if ($mh !== '' && (!preg_match('/^(?=.{1,253}$)[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $mh) || !in_array($mp, [25, 465, 587, 2525], true))) {
                adminFlash('error', 'Serveur SMTP : nom de serveur invalide ou port non autorisé (25, 465, 587 ou 2525).'); Helpers::redirect(u('/admin/config?tab=email'));
            }
            $_POST['mail_host'] = $mh;
        }
        foreach($_POST as $k => $v) {
            if (in_array($k,$skip) || str_starts_with($k,'_')) continue;
            if (in_array($k, $secretKeys, true) && trim((string)$v) === '') continue;
            Config::set(Helpers::sanitize($k), $v, $group);
        }
        foreach(['logo','hero_image'] as $img) {
            if (!empty($_FILES[$img]['tmp_name'])) {
                $dir = $img==='logo' ? CC_ROOT.'/assets/uploads/logos' : CC_ROOT.'/assets/uploads/heroes';
                $up  = Helpers::uploadImage($_FILES[$img], $dir, 10, $img === 'logo' ? ['image/svg+xml'] : null);
                if ($up['success']) Config::set($img, 'assets/uploads/'.($img==='logo'?'logos':'heroes').'/'.$up['filename'], 'general');
            }
        }
        // Upload image fond carte membre
        if (!empty($_FILES['card_bg_image']['tmp_name'])) {
            @mkdir(CC_ROOT.'/assets/uploads/card', 0755, true);
            $up = Helpers::uploadImage($_FILES['card_bg_image'], CC_ROOT.'/assets/uploads/card');
            if ($up['success']) Config::set('card_bg_image', 'assets/uploads/card/'.$up['filename'], 'membercard');
        }
        if (!empty($_POST['card_bg_image_remove'])) {
            $old = Config::get('card_bg_image');
            if ($old && preg_match('~^assets/uploads/card/[\w.-]+$~', $old) && is_file(CC_ROOT.'/'.$old)) @unlink(CC_ROOT.'/'.$old);
            Config::set('card_bg_image', '', 'membercard');
        }
        // Checkboxes carte membre (sentinel pattern)
        foreach (['card_show_sport','card_show_expiry','card_show_hash'] as $cb) {
            if ($group === 'membercard') Config::set($cb, isset($_POST[$cb]) ? '1' : '0', 'membercard');
        }
        adminFlash('success','Configuration sauvegardée.'); Helpers::redirect(u('/admin/config?tab='.($_POST['group']??'general')));
    }
    $tab = $_GET['tab'] ?? 'general';
    if ($tab === 'appearance') $tab = 'design'; // ancien onglet fusionné dans « Design du site »
    $pageTitle = 'Paramètres';
    ob_start();
    ?>
    <div class="page-head"><h1><?=Theme::icon('settings',16)?> Paramètres</h1></div>
    <div style="display:flex;gap:.35rem;margin-bottom:1.25rem;flex-wrap:wrap">
      <style>
        /* Cases à cocher des Paramètres : case à gauche, texte lisible (pas en petites majuscules) */
        .admin-content label:not(.pay-switch):not(.toggle):not(.reg-toggle-label):not(.ml-acc):not(.ml-fb):has(>input[type=checkbox],>input[type=radio]){display:flex!important;align-items:flex-start;gap:.6rem;text-transform:none!important;letter-spacing:normal!important;font-size:.88rem;font-weight:500;color:#334155;cursor:pointer;line-height:1.45}
        .admin-content label:not(.pay-switch):not(.toggle):not(.reg-toggle-label)>input[type=checkbox], .admin-content label:not(.pay-switch):not(.toggle)>input[type=radio]{width:18px!important;height:18px;flex:none;margin:.1rem 0 0;padding:0}
      </style>
      <?php foreach(['general'=>'Général','design'=>'Design du site','email'=>'Emails','payments'=>'Paiements','automation'=>'Rappels & sauvegardes','registration'=>'Inscription','membercard'=>'Carte membre'] as $k=>$l): ?>
        <a href="<?=u('/admin/config?tab='.$k)?>" class="btn <?=$tab===$k?'btn-primary':'btn-ghost'?>"><?=$l?></a>
      <?php endforeach; ?>
    </div>

    <?php if($tab==='general'): ?>
    <form method="post" class="ac"><div class="ac-body"><?=Auth::csrfField()?><input type="hidden" name="group" value="general">
      <div class="form-row">
        <div class="fg"><label>Nom du club</label><input type="text" name="club_name" value="<?=Helpers::e(Config::get('club_name'))?>"></div>
        <div class="fg"><label>Sport</label><input type="text" name="club_sport" value="<?=Helpers::e(Config::get('club_sport'))?>"></div>
        <div class="fg"><label>Email</label><input type="email" name="club_email" value="<?=Helpers::e(Config::get('club_email'))?>"></div>
        <div class="fg"><label>Téléphone</label><input type="tel" name="club_phone" value="<?=Helpers::e(Config::get('club_phone'))?>"></div>
        <div class="fg span2"><label>Adresse</label><input type="text" name="club_address" value="<?=Helpers::e(Config::get('club_address'))?>"></div>
        <div class="fg"><label>Ville</label><input type="text" name="club_city" value="<?=Helpers::e(Config::get('club_city'))?>"></div>
      </div>
      <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none"><input type="checkbox" name="maintenance_mode" value="1" <?=Config::get('maintenance_mode')?'checked':''?>> Mode maintenance (seuls les super admins accèdent au site)</label></div>
      <div class="fg">
        <label><?=Theme::icon('sun',16)?> Ville pour le widget météo (accueil)</label>
        <input type="text" name="weather_city" class="input-std" value="<?=Helpers::e(Config::get('weather_city',''))?>" placeholder="Ex: Paris, Lyon, Marseille…">
        <small style="color:#64748b;font-size:.78rem">Laissez vide pour ne pas afficher. Utilise wttr.in (gratuit, sans clé API, RGPD friendly).</small>
      </div>
      <div style="border-top:1px solid #f1f5f9;margin:.75rem 0;padding-top:.75rem">
        <div style="font-weight:600;font-size:.82rem;color:#475569;margin-bottom:.625rem"><?=Theme::icon('phone',16)?> Réseaux sociaux (footer)</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
          <div class="fg"><label>Facebook</label><input type="url" name="social_facebook" class="input-std" value="<?=Helpers::e(Config::get('social_facebook',''))?>" placeholder="https://facebook.com/..."></div>
          <div class="fg"><label>Instagram</label><input type="url" name="social_instagram" class="input-std" value="<?=Helpers::e(Config::get('social_instagram',''))?>" placeholder="https://instagram.com/..."></div>
          <div class="fg"><label>X / Twitter</label><input type="url" name="social_twitter" class="input-std" value="<?=Helpers::e(Config::get('social_twitter',''))?>" placeholder="https://twitter.com/..."></div>
          <div class="fg"><label>YouTube</label><input type="url" name="social_youtube" class="input-std" value="<?=Helpers::e(Config::get('social_youtube',''))?>" placeholder="https://youtube.com/..."></div>
        </div>
      </div>
      <div class="fg">
        <label>Mention pied de page</label>
        <textarea name="footer_mention" class="input-std" rows="3" style="font-family:ui-monospace,Menlo,monospace;font-size:.85rem" placeholder="© {annee} Mon Club — Site réalisé par &lt;a href=&quot;https://exemple.fr&quot;&gt;Valentin&lt;/a&gt;"><?=Helpers::e(Config::get('footer_mention',''))?></textarea>
        <small style="color:#64748b;font-size:.78rem;line-height:1.5;display:block">Laissez vide pour le texte automatique (« © <?=date('Y')?> <?=Helpers::e(Config::get('club_name','ClubCMS'))?> — Propulsé par ClubCMS »).<br>
        HTML accepté : liens <code>&lt;a href="https://..."&gt;texte&lt;/a&gt;</code>, gras <code>&lt;strong&gt;</code>, italique <code>&lt;em&gt;</code>, retour à la ligne <code>&lt;br&gt;</code>. <code>{annee}</code> affiche l'année en cours.</small>
      </div>
      <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none"><input type="checkbox" name="translation_enabled" value="1" <?=Config::get('translation_enabled')?'checked':''?>> Activer le bouton de traduction sur le site (Google Translate, gratuit)</label></div>
      <div class="fg"><label style="display:flex;align-items:center;gap:.5rem;text-transform:none"><input type="checkbox" name="pwa_enabled" value="1" <?=Config::get('pwa_enabled','1')==='1'?'checked':''?>> Application installable : les visiteurs peuvent ajouter le site sur l'écran d'accueil de leur téléphone, comme une appli</label></div>
      <div class="fg"><label>Nom court de l'application (sous l'icône, 12 caractères conseillés)</label><input type="text" name="pwa_short_name" maxlength="20" value="<?=Helpers::e(Config::get('pwa_short_name',''))?>" placeholder="<?=Helpers::e(mb_substr((string)Config::get('club_name',''),0,14))?>"></div>
      <!-- Alertes par email : réglées dans L'essentiel (« Me prévenir… ») et l'adresse dans l'onglet Emails -->
      <div style="border-top:1px solid #f1f5f9;margin:.75rem 0;padding-top:.75rem;font-size:.85rem;color:#475569">
        <?=Theme::icon('bell',16)?> Les alertes par email (nouvelle commande, inscription, réservation…) se règlent dans <a href="<?=u('/admin/essentiel')?>">L'essentiel</a>, et l'adresse qui les reçoit dans l'onglet <a href="<?=u('/admin/config?tab=email')?>">Emails</a>.
      </div>
      <!-- Cookies -->
      <div style="border-top:1px solid #f1f5f9;margin:.75rem 0;padding-top:.75rem">
        <div style="font-weight:600;font-size:.82rem;color:#475569;margin-bottom:.625rem"><?=Theme::icon('cookie',16)?> Bandeau cookies</div>
        <div class="fg" style="margin-bottom:.5rem">
          <label style="display:flex;align-items:center;gap:.5rem;text-transform:none">
            <input type="checkbox" name="cookie_banner_enabled" value="1" <?=Config::get('cookie_banner_enabled','1')?'checked':''?>> Afficher le bandeau de consentement aux cookies
          </label>
        </div>
        <div class="fg" style="margin-bottom:.5rem">
          <label>Texte du bandeau</label>
          <textarea name="cookie_text" class="input-std" rows="2" placeholder="Ce site utilise des cookies..."><?=Helpers::e(Config::get('cookie_text','Ce site utilise des cookies pour améliorer votre expérience. En continuant à naviguer, vous acceptez leur utilisation.'))?></textarea>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.5rem">
          <div class="fg">
            <label>Lien "En savoir plus" — Label</label>
            <?php $ckL = (string)Config::get('cookie_link_label','En savoir plus'); $ckU = (string)Config::get('cookie_link_url',''); if (preg_match('~^(https?://|/)~i', $ckL)) { if ($ckU === '') $ckU = $ckL; $ckL = 'En savoir plus'; } ?>
            <input type="text" name="cookie_link_label" class="input-std" value="<?=Helpers::e($ckL)?>" placeholder="En savoir plus">
          </div>
          <div class="fg">
            <label>Lien "En savoir plus" — URL</label>
            <input type="text" name="cookie_link_url" class="input-std" value="<?=Helpers::e($ckU)?>" placeholder="/confidentialite">
          </div>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end"><button type="submit" name="save_config" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button></div>
    </div></form>

    <?php elseif($tab==='design'): ?>
    <?php include __DIR__ . '/design_tab.php'; ?>

    <?php elseif($tab==='appearance'): ?>
    <form method="post" enctype="multipart/form-data" class="ac"><div class="ac-body"><?=Auth::csrfField()?><input type="hidden" name="group" value="general">
      <div class="form-row">
        <div class="fg"><label>Couleur principale</label><div style="display:flex;gap:.5rem;align-items:center"><input type="color" name="primary_color" value="<?=Helpers::e(Config::get('primary_color','#1d4ed8'))?>" style="width:44px;height:38px;border-radius:6px;border:1px solid #e2e8f0;cursor:pointer;padding:2px" oninput="this.nextElementSibling.value=this.value"><input type="text" value="<?=Helpers::e(Config::get('primary_color','#1d4ed8'))?>" style="flex:1" oninput="this.previousElementSibling.value=this.value" name="primary_color_txt"></div></div>
        <div class="fg"><label>Couleur secondaire</label><div style="display:flex;gap:.5rem;align-items:center"><input type="color" name="secondary_color" value="<?=Helpers::e(Config::get('secondary_color','#f59e0b'))?>" style="width:44px;height:38px;border-radius:6px;border:1px solid #e2e8f0;cursor:pointer;padding:2px" oninput="this.nextElementSibling.value=this.value"><input type="text" value="<?=Helpers::e(Config::get('secondary_color','#f59e0b'))?>" style="flex:1" oninput="this.previousElementSibling.value=this.value" name="secondary_color_txt"></div></div>
        <div class="fg">
          <label>Couleur de la barre de défilement</label>
          <div style="display:flex;gap:.5rem;align-items:center">
            <input type="color" name="scrollbar_color" value="<?=Helpers::e(Config::get('scrollbar_color',Config::get('primary_color','#1d4ed8')))?>" style="width:44px;height:38px;border-radius:6px;border:1px solid #e2e8f0;cursor:pointer;padding:2px" oninput="this.nextElementSibling.value=this.value">
            <input type="text" value="<?=Helpers::e(Config::get('scrollbar_color',Config::get('primary_color','#1d4ed8')))?>" style="flex:1" oninput="this.previousElementSibling.value=this.value" name="scrollbar_color_txt">
          </div>
          <small style="color:#94a3b8;font-size:.72rem">Couleur de l'ascenseur dans le navigateur (Chrome, Edge...)</small>
        </div>
        <div class="fg"><label>Police titres</label><input type="text" name="font_heading" value="<?=Helpers::e(Config::get('font_heading','Bebas Neue'))?>"></div>
        <div class="fg"><label>Police texte</label><input type="text" name="font_body" value="<?=Helpers::e(Config::get('font_body','DM Sans'))?>"></div>
        <div class="fg"><label>Logo</label><input type="file" name="logo" accept="image/*"><?php if(Config::get('logo')): ?><img src="<?=asset(Config::get('logo'))?>" style="height:36px;margin-top:.35rem"><?php endif; ?></div>
        <div class="fg"><label>Image Hero</label><input type="file" name="hero_image" accept="image/*"></div>
        <div class="fg span2"><label>CSS personnalisé</label><textarea name="custom_css" rows="6" style="font-family:monospace;font-size:.82rem"><?=Helpers::e(Config::get('custom_css',''))?></textarea></div>
      </div>
      <div style="display:flex;justify-content:flex-end"><button type="submit" name="save_config" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button></div>
    </div></form>

    <?php elseif($tab==='email'): ?>
    <?php $accs = Mailbox::accounts(); $siteAcc = Mailer::siteAccount(); $fb = Config::get('mail_fallback', '1') === '1'; $route = Mailer::route();
          $notifyEmails = (string)Config::get('notify_emails', '') ?: (string)Config::get('club_email', ''); ?>
    <div class="ac"><div class="ac-body">
      <p class="ml-p" style="margin-bottom:1rem"><b>Tous les réglages des emails sont ici, et seulement ici</b> : la boîte mail du club (pour lire vos emails dans Contact), l'envoi des emails du site, et l'adresse qui reçoit les alertes.</p>
      <form method="post" class="ml-state <?=$route !== '' ? 'ok' : 'ko'?>"><?=Auth::csrfField()?><?=Theme::icon($route !== '' ? 'check' : 'alert', 18)?>
        <div><b><?=$route !== '' ? 'Les emails du site partent par ' . Helpers::e($route) . '.' : 'Aucun email ne peut partir.'?></b>
        <small>Confirmations d'inscription, réservations, commandes, mots de passe oubliés, newsletter.</small></div>
        <button type="submit" name="mail_send_test" value="1" class="btn btn-ghost btn-sm"><?=Theme::icon('mail',15)?> M'envoyer un test</button>
      </form>

      <h3 class="ml-h" id="boite"><span>1</span> La boîte mail du club</h3>
      <p class="ml-p">Pour lire et répondre à vos emails dans <b>Contact</b>. Elle sert aussi à envoyer les emails du site.</p>
      <?php include __DIR__ . '/mailbox_accounts.php'; ?>

    <form method="post" enctype="multipart/form-data"><?=Auth::csrfField()?><input type="hidden" name="group" value="api">
      <h3 class="ml-h"><span>2</span> Envoi des emails du site</h3>
      <?php if ($accs): ?>
        <?php foreach ($accs as $a): ?>
        <label class="ml-acc"><input type="radio" name="mail_via" value="<?=Helpers::e($a['id'])?>" <?=$siteAcc && $siteAcc['id'] === $a['id'] ? 'checked' : ''?>>
          <span class="ml-acc-t"><b>Par la boîte <?=Helpers::e($a['email'])?></b><small>Les emails du site partent de cette adresse.</small></span></label>
        <?php endforeach; ?>
        <label class="ml-acc"><input type="radio" name="mail_via" value="none" <?=!$siteAcc ? 'checked' : ''?>><span class="ml-acc-t"><b>Par le serveur de l'hébergeur</b><small>Sans passer par la boîte mail.</small></span></label>
      <?php else: ?>
        <p class="ml-p">Pas encore de boîte reliée : les emails partent par le serveur de l'hébergeur (si l'envoi de secours ci-dessous est coché).</p>
      <?php endif; ?>
      <input type="hidden" name="mail_fallback" value="0">
      <label class="ml-fb"><input type="checkbox" name="mail_fallback" value="1" <?=$fb ? 'checked' : ''?>>
        <span><b>Envoi de secours par l'hébergeur</b><small>Si aucune boîte n'est reliée, ou si elle ne répond pas, les emails partent quand même. Rien à régler.</small></span></label>

      <h3 class="ml-h"><span>3</span> Adresse qui reçoit les alertes</h3>
      <p class="ml-p">Tous les « Me prévenir » (nouvelle commande, réservation, message de contact…) arrivent à cette adresse. Plusieurs adresses possibles, séparées par une virgule.</p>
      <input type="text" name="notify_emails" value="<?=Helpers::e($notifyEmails)?>" placeholder="contact@motoclubcabannais.fr" inputmode="email" style="width:100%">

      <h3 class="ml-h" id="apparence"><span>4</span> Apparence des emails</h3>
      <p class="ml-p">Le bandeau et le bas de page de tous les emails du club (confirmations, commandes, rappels…) et, si vous le cochez, de ceux que vous écrivez depuis la boîte mail.</p>
      <p class="ml-p"><a href="<?=u('/admin/mails')?>" style="font-weight:600"><?=Theme::icon('edit',14)?> Modifier le texte de chaque email et la mise en page complète</a> (Modèles d'emails)</p>
      <?php $eLogo = (string)Config::get('email_logo', ''); $siteLogo = (string)Config::get('logo', ''); ?>
      <div class="ml-look">
        <div class="ml-look-form">
          <div class="fg"><label>Logo des emails</label>
            <div class="ml-logo">
              <?php if ($eLogo !== '' || $siteLogo !== ''): ?><span class="ml-logo-pv" style="background:<?=Helpers::e(Config::get('email_header_color', '') ?: Config::get('primary_color', '#1d4ed8'))?>"><img src="<?=asset(Helpers::e($eLogo !== '' ? $eLogo : $siteLogo))?>" alt=""></span><?php endif; ?>
              <div><input type="file" name="email_logo_file" accept="image/png,image/jpeg,image/webp,image/gif">
                <small><?=$eLogo !== '' ? 'Logo propre aux emails.' : 'Vide = le logo du site.'?> Un PNG sans fond rend le mieux.</small>
                <?php if ($eLogo !== ''): ?><label class="ml-inl"><input type="checkbox" name="email_logo_rm" value="1"> Revenir au logo du site</label><?php endif; ?></div>
            </div>
          </div>
          <div class="form-row">
            <div class="fg"><label>Couleur du bandeau</label><input type="color" name="email_header_color" value="<?=Helpers::e(Config::get('email_header_color', '') ?: Config::get('primary_color', '#1d4ed8'))?>" style="height:42px;padding:3px"></div>
            <div class="fg"><label>Taille du logo</label><select name="email_logo_height"><?php foreach ([50 => 'Petit', 80 => 'Moyen', 110 => 'Grand', 140 => 'Très grand'] as $hv => $hl): ?><option value="<?=$hv?>" <?=(int)Config::get('email_logo_height', 80) === $hv ? 'selected' : ''?>><?=$hl?></option><?php endforeach; ?></select></div>
          </div>
          <div class="fg"><label>Bas de page</label>
            <textarea name="email_footer" rows="3" placeholder="Vide = nom du club, adresse et site" style="font-family:ui-monospace,Menlo,monospace;font-size:.84rem"><?=Helpers::e(Config::get('email_footer', ''))?></textarea>
            <small style="color:#64748b;font-size:.76rem;line-height:1.5">Laissez vide pour le texte automatique. HTML accepté : liens <code>&lt;a href="https://..."&gt;texte&lt;/a&gt;</code>, gras <code>&lt;strong&gt;</code>, retour à la ligne <code>&lt;br&gt;</code>. <code>{annee}</code> = année en cours.</small></div>
          <label class="ml-fb"><input type="checkbox" name="email_wrap_mailbox" value="1" <?=Config::get('email_wrap_mailbox', '1') === '1' ? 'checked' : ''?>>
            <span><b>Mettre cette présentation sur les emails écrits depuis la boîte mail</b><small>Vos réponses et nouveaux messages (Contact) partent avec le bandeau et le bas de page du club.</small></span></label>
        </div>
        <div class="ml-look-pv"><div class="ml-look-bar">Aperçu <small>(enregistrez pour mettre à jour)</small></div><iframe src="<?=u('/admin/config?tab=email&email_preview=1')?>" title="Aperçu des emails" loading="lazy"></iframe></div>
      </div>

      <details class="ml-adv" <?=Config::get('mail_host') ? 'open' : ''?>><summary>Avancé : un autre serveur d'envoi (SMTP)</summary>
        <p class="ml-p">À remplir seulement si les emails du site doivent partir d'un serveur différent de la boîte mail reliée. Laissez vide sinon.</p>
        <div class="form-row">
          <div class="fg"><label>Serveur SMTP</label><input type="text" name="mail_host" value="<?=Helpers::e(Config::get('mail_host'))?>" placeholder="Vide = boîte mail reliée"></div>
          <div class="fg"><label>Port</label><input type="number" name="mail_port" value="<?=Helpers::e(Config::get('mail_port','587'))?>"></div>
          <div class="fg"><label>Identifiant</label><input type="email" name="mail_user" value="<?=Helpers::e(Config::get('mail_user'))?>"></div>
          <div class="fg"><label>Mot de passe</label><input type="password" name="mail_pass" placeholder="(inchangé si vide)"></div>
          <div class="fg"><label>Adresse d'envoi</label><input type="email" name="mail_from_email" value="<?=Helpers::e(Config::get('mail_from_email'))?>"></div>
          <div class="fg"><label>Nom affiché</label><input type="text" name="mail_from_name" value="<?=Helpers::e(Config::get('mail_from_name'))?>" placeholder="<?=Helpers::e(Config::get('club_name',''))?>"></div>
        </div>
      </details>
      <style>
        .ml-state{display:flex;gap:.7rem;align-items:center;flex-wrap:wrap;border-radius:12px;padding:.85rem 1rem;margin:0 0 1.25rem}
        .ml-state.ok{background:#f0fdf4;border:1.5px solid #bbf7d0;color:#166534}.ml-state.ko{background:#fef2f2;border:1.5px solid #fecaca;color:#991b1b}
        .ml-state div{display:flex;flex-direction:column;flex:1;min-width:200px}.ml-state small{opacity:.85;font-size:.8rem}
        .ml-h{display:flex;align-items:center;gap:.55rem;font-size:1rem;margin:1.5rem 0 .4rem}
        .ml-h span{width:24px;height:24px;border-radius:50%;background:#0f172a;color:#fff;display:grid;place-items:center;font-size:.78rem}
        .ml-p{color:#64748b;font-size:.85rem;margin:0 0 .9rem;line-height:1.5}
        .ml-acc{display:flex;align-items:center;gap:.7rem;border:1.5px solid #e2e8f0;border-radius:12px;padding:.7rem .85rem;margin-bottom:.5rem;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400}
        .ml-acc:has(input:checked){border-color:var(--color-primary,#e3122d);background:#fff7f7}
        .ml-acc input{width:18px;height:18px;flex:none}
        .ml-av{width:34px;height:34px;border-radius:50%;background:#0f172a;color:#fff;display:grid;place-items:center;font-weight:700;flex:none}
        .ml-acc-t{display:flex;flex-direction:column;flex:1;min-width:0}.ml-acc-t b{overflow-wrap:anywhere}.ml-acc-t small{color:#64748b;font-size:.8rem}
        .ml-none .ml-acc-t b{font-weight:600}
        .ml-links{display:flex;gap:.5rem;flex-wrap:wrap;margin-top:.6rem}
        .ml-cta{display:flex;align-items:center;gap:.8rem;border:2px dashed #cbd5e1;border-radius:14px;padding:1rem 1.1rem;text-decoration:none;color:#0f172a}
        .ml-cta:hover{border-color:var(--color-primary,#e3122d)}.ml-cta>svg:first-child{color:var(--color-primary,#e3122d)}
        .ml-cta span{display:flex;flex-direction:column;flex:1}.ml-cta small{color:#64748b;font-size:.82rem}
        .ml-fb{display:flex;gap:.65rem;align-items:flex-start;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400}
        .ml-fb input{width:18px;height:18px;flex:none;margin-top:.15rem}.ml-fb span{display:flex;flex-direction:column}.ml-fb small{color:#64748b;font-size:.8rem}
        .ml-look{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:1.25rem;align-items:start}
        .ml-look-form{display:flex;flex-direction:column;gap:.9rem}
        .ml-logo{display:flex;gap:.8rem;align-items:center}
        .ml-logo-pv{width:92px;height:56px;border-radius:10px;display:grid;place-items:center;flex:none}
        .ml-logo-pv img{max-width:80px;max-height:44px}
        .ml-logo>div{display:flex;flex-direction:column;gap:.3rem;min-width:0}.ml-logo small{color:#64748b;font-size:.76rem}
        .ml-inl{display:flex!important;align-items:center;gap:.4rem;font-size:.8rem;text-transform:none;letter-spacing:normal;font-weight:400;margin:0}
        .ml-inl input{width:auto!important}
        .ml-look-pv{border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;background:#f1f5f9}
        .ml-look-bar{padding:.45rem .75rem;font-size:.78rem;font-weight:700;color:#475569;background:#fff;border-bottom:1px solid #e2e8f0}.ml-look-bar small{font-weight:400;color:#94a3b8}
        .ml-look-pv iframe{width:100%;height:460px;border:0;display:block}
        @media(max-width:900px){.ml-look{grid-template-columns:1fr}}
        .ml-adv{margin-top:1.5rem;border-top:1px solid #f1f5f9;padding-top:1rem}.ml-adv summary{cursor:pointer;font-weight:600;color:#475569;font-size:.88rem;margin-bottom:.8rem}
      </style>
      <div style="display:flex;justify-content:flex-end;margin-top:1.25rem"><button type="submit" name="save_config" class="btn btn-primary"><?=Theme::icon('save',16)?> Enregistrer</button></div>
    </form>
    </div></div>

    <?php elseif($tab==='payments'): ?>
    <?php
      $webhookUrl = (Security::isHttps() ? 'https' : 'http') . '://' . preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? '') . u('/paiement-notification');
      $paySet = fn($k) => (string)Config::get($k, '') !== '';
      $payCard = function(string $key, string $title, bool $ready, string $help) { ?>
        <div class="pay-head">
          <label class="pay-switch"><input type="checkbox" name="pay_<?=$key?>_on" value="1" <?=Config::get('pay_'.$key.'_on','1')==='1'?'checked':''?>><span></span></label>
          <div><h3><?=$title?></h3><p><?=$help?></p></div>
          <span class="pay-state <?=$ready?'ok':''?>"><?=$ready?'Configuré':'Non configuré'?></span>
        </div>
      <?php };
    ?>
    <style>
      .pay-box{border:1px solid var(--ab,#e2e8f0);border-radius:14px;padding:1rem 1.1rem;margin-bottom:1rem}
      .pay-head{display:flex;gap:.9rem;align-items:flex-start;margin-bottom:.75rem}
      .pay-head h3{margin:0;font-size:.98rem;font-weight:700}.pay-head p{margin:.15rem 0 0;font-size:.8rem;color:#64748b}
      .pay-head>div{flex:1}
      .pay-state{font-size:.72rem;font-weight:700;padding:.25rem .6rem;border-radius:999px;background:#fee2e2;color:#991b1b;white-space:nowrap}
      .pay-state.ok{background:#dcfce7;color:#166534}
      .pay-switch{position:relative;width:42px;height:24px;flex:none;margin-top:2px}.pay-switch input{opacity:0;width:0;height:0}
      .pay-switch span{position:absolute;inset:0;border-radius:999px;background:#cbd5e1;cursor:pointer;transition:.2s}
      .pay-switch span:before{content:"";position:absolute;width:18px;height:18px;left:3px;top:3px;border-radius:50%;background:#fff;transition:.2s}
      .pay-switch input:checked+span{background:#16a34a}.pay-switch input:checked+span:before{transform:translateX(18px)}
      .pay-hint{font-size:.78rem;color:#64748b;margin:.4rem 0 0;line-height:1.5}
      .pay-hint code{background:#f1f5f9;padding:.1rem .35rem;border-radius:6px;word-break:break-all}
    </style>
    <form method="post" class="ac" autocomplete="off"><div class="ac-body"><?=Auth::csrfField()?><input type="hidden" name="group" value="api"><input type="hidden" name="_pay_form" value="1">
      <p style="font-size:.85rem;color:#475569;margin:0 0 1rem">Activez les moyens de paiement que vous voulez proposer dans la boutique (les tickets de tombola payants passent aussi par là). Le client paie sur la page sécurisée du prestataire ; la commande passe toute seule en « payée » une fois le paiement vérifié par le serveur.</p>

      <div class="pay-box">
        <?php $payCard('helloasso', 'HelloAsso', Payments::helloassoReady(), 'Gratuit pour les associations (contribution volontaire du payeur).'); ?>
        <div class="form-row">
          <div class="fg"><label>Client ID</label><input type="text" name="helloasso_client_id" value="<?=Helpers::e(Config::get('helloasso_client_id'))?>"></div>
          <div class="fg"><label>Client secret</label><input type="password" name="helloasso_client_secret" placeholder="<?=$paySet('helloasso_client_secret')?'•••••••• (inchangé si vide)':''?>" autocomplete="new-password"></div>
          <div class="fg"><label>Nom de l'association dans l'adresse HelloAsso</label><input type="text" name="helloasso_org_slug" value="<?=Helpers::e(Config::get('helloasso_org_slug'))?>" placeholder="motoclub-cabannais"></div>
        </div>
        <label style="display:flex;gap:.5rem;align-items:center;font-size:.85rem;margin-top:.4rem"><input type="checkbox" name="helloasso_sandbox" value="1" <?=Config::get('helloasso_sandbox','0')==='1'?'checked':''?>> Mode test (sandbox, aucun vrai paiement)</label>
        <p class="pay-hint">Clés : HelloAsso &gt; Mon compte &gt; Intégrations et API. Le nom de l'association est la partie après <code>helloasso.com/associations/</code>.<br>Notification de paiement (facultatif, conseillé) : collez <code><?=Helpers::e($webhookUrl)?></code> dans « URL de callback ».</p>
      </div>

      <div class="pay-box">
        <?php $payCard('stripe', 'Stripe', Payments::stripeReady(), 'Carte bancaire, Apple Pay, Google Pay.'); ?>
        <div class="form-row">
          <div class="fg"><label>Clé publique</label><input type="text" name="stripe_public" value="<?=Helpers::e(Config::get('stripe_public'))?>" placeholder="pk_live_..."></div>
          <div class="fg"><label>Clé secrète</label><input type="password" name="stripe_secret" placeholder="<?=$paySet('stripe_secret')?'•••••••• (inchangé si vide)':'sk_live_...'?>" autocomplete="new-password"></div>
        </div>
        <p class="pay-hint">Clés : Stripe &gt; Développeurs &gt; Clés API (<code>sk_test_</code> pour tester). Notification (facultatif) : Développeurs &gt; Webhooks, adresse <code><?=Helpers::e($webhookUrl)?></code>, événement <code>checkout.session.completed</code>.</p>
      </div>

      <div class="pay-box">
        <?php $payCard('paypal', 'PayPal', Payments::paypalReady(), 'Compte PayPal ou carte bancaire.'); ?>
        <div class="form-row">
          <div class="fg"><label>Client ID</label><input type="text" name="paypal_client" value="<?=Helpers::e(Config::get('paypal_client'))?>"></div>
          <div class="fg"><label>Secret</label><input type="password" name="paypal_secret" placeholder="<?=$paySet('paypal_secret')?'•••••••• (inchangé si vide)':''?>" autocomplete="new-password"></div>
          <div class="fg"><label>Mode</label><select name="paypal_mode"><option value="sandbox" <?=Config::get('paypal_mode','sandbox')==='sandbox'?'selected':''?>>Test (sandbox)</option><option value="live" <?=Config::get('paypal_mode')==='live'?'selected':''?>>Réel (live)</option></select></div>
        </div>
        <p class="pay-hint">Clés : developer.paypal.com &gt; Apps &amp; Credentials. Notification (facultatif) : webhook <code><?=Helpers::e($webhookUrl)?></code>, événements <code>CHECKOUT.ORDER.APPROVED</code> et <code>PAYMENT.CAPTURE.COMPLETED</code>.</p>
      </div>

      <div class="pay-box">
        <div class="pay-head">
          <label class="pay-switch"><input type="checkbox" name="shop_offline_pay" value="1" <?=Config::get('shop_offline_pay','1')==='1'?'checked':''?>><span></span></label>
          <div><h3>Paiement sur place / virement</h3><p>La commande reste « en attente » jusqu'à ce que vous la passiez en « payée » dans Boutique &gt; Commandes. Toujours proposé si aucun paiement en ligne n'est actif.</p></div>
        </div>
      </div>
      <div style="display:flex;justify-content:flex-end"><button type="submit" name="save_config" class="btn btn-primary">Sauvegarder</button></div>
    </div></form>
    <?php elseif($tab==='automation'): ?>
    <?php $cronUrl = Seo::origin() . u('/taches-auto?cle=' . Scheduler::cronKey()); $lastRun = Config::get('sched_last_run'); ?>
    <form method="post" class="ac"><div class="ac-body"><?=Auth::csrfField()?><input type="hidden" name="_auto_form" value="1"><input type="hidden" name="save_config" value="1">
      <h3 style="margin:0 0 .35rem;font-size:.98rem;font-weight:700">Rappels par email</h3>
      <p style="font-size:.82rem;color:#64748b;margin:0 0 .9rem">Envoyés automatiquement, une seule fois par personne et par rappel.</p>
      <label style="display:flex;gap:.6rem;align-items:flex-start;margin-bottom:.7rem"><input type="checkbox" name="rem_licence_on" value="1" <?=Config::get('rem_licence_on','1')==='1'?'checked':''?> style="margin-top:.2rem">
        <span><strong>Licence qui expire</strong><br><small style="color:#64748b">Un email <input type="number" name="rem_licence_days" min="1" max="90" value="<?=(int)Config::get('rem_licence_days',30)?>" style="width:60px;padding:.1rem .3rem"> jours avant, un autre 7 jours avant, puis un rappel de renouvellement le lendemain de l'expiration (la licence passe alors en « expirée »).</small></span></label>
      <label style="display:flex;gap:.6rem;align-items:flex-start;margin-bottom:1.2rem"><input type="checkbox" name="rem_slot_on" value="1" <?=Config::get('rem_slot_on','1')==='1'?'checked':''?> style="margin-top:.2rem">
        <span><strong>Roulage réservé demain</strong><br><small style="color:#64748b">La veille de chaque créneau, les inscrits (hors liste d'attente) reçoivent un rappel.</small></span></label>

      <h3 style="margin:0 0 .35rem;font-size:.98rem;font-weight:700">Sauvegarde automatique de la base</h3>
      <div class="form-row">
        <div class="fg"><label>Fréquence</label><select name="backup_freq">
          <?php foreach(['off'=>'Désactivée','daily'=>'Tous les jours','weekly'=>'Chaque semaine'] as $k=>$l): ?><option value="<?=$k?>" <?=Config::get('backup_freq','off')===$k?'selected':''?>><?=$l?></option><?php endforeach; ?>
        </select></div>
        <div class="fg"><label>Nombre de sauvegardes automatiques gardées</label><input type="number" name="backup_keep" min="2" max="60" value="<?=(int)Config::get('backup_keep',10)?>"></div>
      </div>
      <p style="font-size:.8rem;color:#64748b;margin:.2rem 0 1.2rem">Les plus anciennes sont supprimées automatiquement. Fichiers protégés (accès direct interdit), téléchargeables dans <a href="<?=u('/admin/logs?tab=backups')?>">Journal et sauvegardes</a>. Pensez à en télécharger une de temps en temps sur votre ordinateur.</p>

      <h3 style="margin:0 0 .35rem;font-size:.98rem;font-weight:700">Déclenchement</h3>
      <p style="font-size:.82rem;color:#475569;margin:0 0 .5rem">Rien à faire : ces tâches se lancent toutes seules (au plus une fois par heure) quand quelqu'un visite le site. Pour une exécution à heure fixe, même sans visite, vous pouvez ajouter cette adresse dans les « tâches cron » de votre hébergeur (facultatif) :</p>
      <code style="display:block;background:#f1f5f9;padding:.55rem .7rem;border-radius:8px;font-size:.76rem;word-break:break-all"><?=Helpers::e($cronUrl)?></code>
      <p style="font-size:.78rem;color:#64748b;margin:.4rem 0 0">Dernier passage : <?=$lastRun ? Helpers::e(date('d/m/Y H:i', strtotime($lastRun))) : 'jamais'?>. <label style="display:inline-flex;gap:.3rem;align-items:center;margin-left:.5rem"><input type="checkbox" name="cron_regen" value="1"> Générer une nouvelle adresse secrète</label></p>
      <div style="display:flex;justify-content:flex-end;margin-top:1rem"><button type="submit" class="btn btn-primary">Sauvegarder</button></div>
    </div></form>
    <?php elseif($tab==='registration'): ?>
    <?php
    $regCritSettings = json_decode(Config::get('registration_criteria','{}'), true) ?? [];
    $allRegCriteria  = [];
    try {
        Database::run("CREATE TABLE IF NOT EXISTS cc_planning_criteria (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            options TEXT DEFAULT NULL,
            required TINYINT(1) NOT NULL DEFAULT 1,
            allow_other TINYINT(1) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1
        )");
        $allRegCriteria = Database::all("SELECT * FROM cc_planning_criteria WHERE active=1 ORDER BY sort_order, name");
    } catch(Exception $e) {}
    ?>
    <style>
    .reg-toggle { display:none; }
    .reg-toggle-label {
        display:inline-flex;align-items:center;gap:.5rem;cursor:pointer;user-select:none;
    }
    .reg-toggle-track {
        width:44px;height:24px;border-radius:99px;background:#e2e8f0;
        position:relative;transition:background .2s;flex-shrink:0;
    }
    .reg-toggle-thumb {
        position:absolute;top:3px;left:3px;width:18px;height:18px;
        background:#fff;border-radius:50%;transition:left .2s;
        box-shadow:0 1px 3px rgba(0,0,0,.25);
    }
    .reg-toggle:checked + .reg-toggle-label .reg-toggle-track { background:var(--color-primary); }
    .reg-toggle:checked + .reg-toggle-label .reg-toggle-thumb { left:23px; }
    .reg-toggle.req-toggle:checked + .reg-toggle-label .reg-toggle-track { background:#ef4444; }
    </style>

    <!-- reCAPTCHA -->
    <form method="post" class="ac" style="margin-bottom:1.25rem">
      <div class="ac-header"><h2><?=Theme::icon('lock',16)?> Protection anti-robots (reCAPTCHA v3)</h2></div>
      <div class="ac-body">
        <?=Auth::csrfField()?><input type="hidden" name="group" value="auth">
        <div style="background:#f0f9ff;border:1.5px solid #bae6fd;border-radius:10px;padding:1rem;margin-bottom:1.25rem">
          <div style="font-weight:700;font-size:.9rem;color:#0369a1;margin-bottom:.5rem">Comment installer Google reCAPTCHA v3 ?</div>
          <ol style="font-size:.82rem;color:#0c4a6e;line-height:1.9;margin:0;padding-left:1.25rem">
            <li>Allez sur <a href="https://www.google.com/recaptcha/admin/create" target="_blank" style="color:#2563eb;font-weight:600">google.com/recaptcha/admin/create</a> (connecté à votre compte Google)</li>
            <li>Donnez un nom au site (ex: <em>MonClub</em>), choisissez le type <strong>reCAPTCHA v3</strong></li>
            <li>Ajoutez votre domaine (ex: <code style="background:#e0f2fe;padding:.1rem .3rem;border-radius:4px">monclub.fr</code> — sans https://)</li>
            <li>Acceptez les CGU et cliquez <strong>Enregistrer</strong></li>
            <li>Copiez la <strong>Clé du site</strong> (publique) et la <strong>Clé secrète</strong> ci-dessous</li>
          </ol>
          <div style="margin-top:.625rem;font-size:.78rem;color:#0369a1"><?=Theme::icon('bulb',16)?> reCAPTCHA v3 est invisible — aucun clic ni image à sélectionner pour l'utilisateur. Il analyse le comportement en arrière-plan et attribue un score de 0 à 1 (0 = robot, 1 = humain). Les soumissions avec score &lt; 0.5 sont bloquées.</div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:.75rem;margin-bottom:.75rem">
          <div>
            <label style="font-size:.78rem;font-weight:600;color:#64748b;display:block;margin-bottom:.3rem">Clé du site (Site Key) — publique</label>
            <input type="text" name="recaptcha_site" class="input-std" value="<?=Helpers::e(Config::get('recaptcha_site'))?>" placeholder="6Lc…">
          </div>
          <div>
            <label style="font-size:.78rem;font-weight:600;color:#64748b;display:block;margin-bottom:.3rem">Clé secrète (Secret Key) — privée</label>
            <input type="text" name="recaptcha_secret" class="input-std" value="<?=Helpers::e(Config::get('recaptcha_secret'))?>" placeholder="6Lc…">
          </div>
        </div>
        <?php if(Config::get('recaptcha_site') && Config::get('recaptcha_secret')): ?>
        <div style="background:#f0fdf4;border:1.5px solid #bbf7d0;border-radius:8px;padding:.625rem .875rem;font-size:.82rem;color:#15803d;margin-bottom:.75rem">
          <?=Theme::icon('check',16)?> reCAPTCHA v3 activé — les inscriptions sont protégées.
        </div>
        <?php else: ?>
        <div style="background:#fef3c7;border:1.5px solid #fde68a;border-radius:8px;padding:.625rem .875rem;font-size:.82rem;color:#92400e;margin-bottom:.75rem">
          <?=Theme::icon('alert',16)?> Non configuré — laisser vide pour désactiver le captcha.
        </div>
        <?php endif; ?>
        <button type="submit" name="save_config" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
      </div>
    </form>

    <?php
    $allowRegister = Config::get('allow_register', '1');
    $allowLogin    = Config::get('allow_login',    '1');
    ?>
    <div class="ac" style="margin-bottom:1.25rem">
      <div class="ac-header"><h2><?=Theme::icon('lock',16)?> Accès au site</h2></div>
      <div class="ac-body">
        <style>
        .acc-toggle-row{display:flex;align-items:center;justify-content:space-between;padding:.875rem;background:#f8fafc;border-radius:10px;border:1.5px solid #e2e8f0;margin-bottom:.75rem}
        .acc-switch{position:relative;width:44px;height:24px;flex-shrink:0}
        .acc-switch input{position:absolute;opacity:0;width:0;height:0}
        .acc-switch .track{position:absolute;inset:0;border-radius:99px;background:#e2e8f0;cursor:pointer;transition:background .2s}
        .acc-switch .thumb{position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .2s;pointer-events:none}
        .acc-switch input:checked ~ .track{background:var(--color-primary)}
        .acc-switch input:checked ~ .thumb{left:23px}
        </style>
        <form method="post"><?=Auth::csrfField()?>
          <!-- Connexion -->
          <div class="acc-toggle-row">
            <div>
              <div style="font-weight:600;font-size:.9rem">Autoriser la connexion</div>
              <div style="font-size:.78rem;color:#64748b">Si désactivé, le bouton "Connexion" disparaît du site</div>
            </div>
            <label class="acc-switch">
              <input type="checkbox" name="allow_login" value="1" <?=$allowLogin?'checked':''?>>
              <span class="track"></span>
              <span class="thumb"></span>
            </label>
          </div>
          <!-- Inscription -->
          <div class="acc-toggle-row">
            <div>
              <div style="font-weight:600;font-size:.9rem">Autoriser l'inscription</div>
              <div style="font-size:.78rem;color:#64748b">Si désactivé, le bouton "S'inscrire" disparaît du site</div>
            </div>
            <label class="acc-switch">
              <input type="checkbox" name="allow_register" value="1" <?=$allowRegister?'checked':''?>>
              <span class="track"></span>
              <span class="thumb"></span>
            </label>
          </div>
          <button type="submit" name="save_access_settings" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
        </form>
      </div>
    </div>

    <div class="ac">
      <div class="ac-header">
        <h2><?=Theme::icon('list',16)?> Critères demandés à l'inscription</h2>
        <a href="<?=u('/admin/planning?tab=criteria')?>" class="btn btn-ghost btn-sm">+ Créer un critère</a>
      </div>
      <div class="ac-body">
        <p style="color:#64748b;font-size:.875rem;margin-bottom:1.5rem;line-height:1.6">
          Partagés avec le Planning. Les réponses sont pré-remplies lors des inscriptions aux créneaux.
        </p>

        <?php if(empty($allRegCriteria)): ?>
        <div style="text-align:center;padding:2.5rem;color:#94a3b8;border:2px dashed #e2e8f0;border-radius:12px">
          <div style="font-size:2.5rem;margin-bottom:.75rem"><?=Theme::icon('tag',16)?></div>
          <div style="font-weight:600;margin-bottom:.4rem">Aucun critère créé</div>
          <div style="font-size:.875rem;margin-bottom:1rem">Créez des critères dans Planning pour les afficher ici.</div>
          <a href="<?=u('/admin/planning?tab=criteria')?>" class="btn btn-primary btn-sm"><?=Theme::icon('edit',16)?> Créer un critère →</a>
        </div>
        <?php else: ?>
        <form method="post">
          <?=Auth::csrfField()?>
          <div style="display:flex;flex-direction:column;gap:.75rem">
          <?php foreach($allRegCriteria as $cr):
            $cid   = (string)$cr['id'];
            $s     = $regCritSettings[$cid] ?? ['display'=>0,'required'=>0];
            $isOn  = (int)($s['display']  ?? 0);
            $isReq = (int)($s['required'] ?? 0);
            $opts  = json_decode($cr['options']??'[]',true)??[];
            $dispId = 'disp-'.$cr['id'];
            $reqId  = 'req-'.$cr['id'];
          ?>
          <div style="padding:1.1rem 1.25rem;border-radius:12px;border:2px solid #e2e8f0;background:#fff;transition:all .2s" id="card-<?=$cr['id']?>">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;flex-wrap:wrap">

              <!-- Info -->
              <div style="flex:1;min-width:180px">
                <div style="font-weight:700;font-size:.95rem;margin-bottom:.35rem"><?=Helpers::e($cr['name'])?></div>
                <div style="display:flex;flex-wrap:wrap;gap:.25rem">
                  <?php foreach($opts as $o):?>
                  <span style="background:<?=Helpers::e($o['color']??'#6366f1')?>;color:#fff;padding:.1rem .45rem;border-radius:99px;font-size:.72rem;font-weight:700"><?=Helpers::e($o['label'])?></span>
                  <?php endforeach;?>
                  <?php if($cr['allow_other']):?><span style="background:#f1f5f9;color:#64748b;padding:.1rem .45rem;border-radius:99px;font-size:.72rem">Autre…</span><?php endif;?>
                </div>
              </div>

              <!-- Toggles vrais checkboxes -->
              <div style="display:flex;flex-direction:column;gap:.625rem;align-items:flex-end">
                <!-- Toggle Demandé -->
                <input type="checkbox" class="reg-toggle" name="crit_display[]" value="<?=$cr['id']?>"
                  id="<?=$dispId?>" <?=$isOn?'checked':''?>
                  onchange="onToggleDisplay(<?=$cr['id']?>, this.checked)">
                <label for="<?=$dispId?>" class="reg-toggle-label">
                  <span style="font-size:.82rem;font-weight:600;color:#374151">Demandé à l'inscription</span>
                  <span class="reg-toggle-track"><span class="reg-toggle-thumb"></span></span>
                </label>

                <!-- Toggle Obligatoire -->
                <div id="req-row-<?=$cr['id']?>" style="display:<?=$isOn?'flex':'none'?>">
                  <input type="checkbox" class="reg-toggle req-toggle" name="crit_required[]" value="<?=$cr['id']?>"
                    id="<?=$reqId?>" <?=$isReq?'checked':''?>>
                  <label for="<?=$reqId?>" class="reg-toggle-label">
                    <span style="font-size:.82rem;font-weight:600;color:#ef4444">Obligatoire</span>
                    <span class="reg-toggle-track"><span class="reg-toggle-thumb"></span></span>
                  </label>
                </div>
              </div>
            </div>
          </div>
          <?php endforeach;?>
          </div>
          <div style="margin-top:1.25rem;display:flex;align-items:center;gap:.75rem">
            <button type="submit" name="save_registration_criteria" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
            <a href="<?=u('/admin/planning?tab=criteria')?>" class="btn btn-ghost btn-sm">+ Ajouter un critère</a>
          </div>
        </form>
        <?php endif;?>
      </div>
    </div>

    <script>
    function onToggleDisplay(id, checked) {
      var reqRow = document.getElementById('req-row-'+id);
      if (reqRow) reqRow.style.display = checked ? 'flex' : 'none';
      if (!checked) {
        var reqChk = document.getElementById('req-'+id);
        if (reqChk) reqChk.checked = false;
      }
      var card = document.getElementById('card-'+id);
      if (card) {
        card.style.border     = '2px solid ' + (checked ? 'var(--color-primary)' : '#e2e8f0');
        card.style.background = checked ? '#eff6ff' : '#fff';
      }
    }
    // Init état des cartes au chargement
    document.querySelectorAll('.reg-toggle').forEach(function(chk) {
      if (chk.name && chk.name.indexOf('crit_display') !== -1 && chk.checked) {
        var id = chk.value;
        var card = document.getElementById('card-'+id);
        if (card) { card.style.border = '2px solid var(--color-primary)'; card.style.background = '#eff6ff'; }
      }
    });
    </script>

    <?php elseif($tab==='membercard'): ?>
    <form method="post" enctype="multipart/form-data" class="ac">
      <div class="ac-header"><h2><?=Theme::icon('card',16)?> Personnalisation de la carte membre</h2></div>
      <div class="ac-body">
        <?=Auth::csrfField()?>
        <input type="hidden" name="group" value="membercard">

        <p style="color:#64748b;font-size:.85rem;margin-bottom:1.25rem">
          Personnalisez l'apparence de la carte membre. Le QR code et le hash de sécurité sont toujours conservés.
        </p>

        <!-- Aperçu en temps réel -->
        <div style="margin-bottom:1.5rem">
          <label style="font-size:.8rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;display:block;margin-bottom:.75rem">Aperçu</label>
          <div id="card-preview-admin" style="
            width:420px;max-width:100%;
            border-radius:14px;overflow:hidden;
            box-shadow:0 8px 30px rgba(0,0,0,.2);
            display:flex;aspect-ratio:1.586;
            background:linear-gradient(135deg,<?=Config::get('card_color1',Config::get('primary_color','#1d4ed8'))?>,<?=Config::get('card_color2','#0f172a')?>);
            position:relative;
          ">
            <!-- Fond image -->
            <?php if(Config::get('card_bg_image')): ?>
            <div style="position:absolute;inset:0;background:url(<?=asset(Config::get('card_bg_image'))?>);background-size:cover;background-position:center;opacity:<?=Config::get('card_bg_opacity','0.15')?>"></div>
            <?php endif; ?>
            <div style="position:absolute;inset:0;display:flex">
              <?php
              $cl = Config::get('card_layout','classic');
              $cColor1 = Config::get('card_color1', Config::get('primary_color','#1d4ed8'));
              $cColor2 = Config::get('card_color2','#0f172a');
              $cTextColor = Config::get('card_text_color','#ffffff');
              $cLogoPos = Config::get('card_logo_pos','left'); // left, right, top-center
              $cShowSport = Config::get('card_show_sport','1');
              $cShowExpiry = Config::get('card_show_expiry','1');
              $cShowHash = Config::get('card_show_hash','1');
              ?>
              <div style="padding:1.25rem;display:flex;flex-direction:column;flex:1">
                <!-- Logo + Club -->
                <div style="display:flex;align-items:center;gap:.6rem;margin-bottom:auto">
                  <?php if(Config::get('logo') && $cLogoPos !== 'none'): ?>
                  <img src="<?=asset(Config::get('logo'))?>" style="height:28px;object-fit:contain;filter:brightness(0) invert(1)">
                  <?php endif; ?>
                  <div>
                    <div style="color:<?=$cTextColor?>;font-weight:700;font-size:.85rem"><?=Helpers::e(Config::get('club_name','Mon Club'))?></div>
                    <?php if($cShowSport && Config::get('club_sport')): ?>
                    <div style="color:rgba(255,255,255,.65);font-size:.62rem;letter-spacing:.1em;text-transform:uppercase"><?=Helpers::e(Config::get('club_sport'))?></div>
                    <?php endif; ?>
                  </div>
                </div>
                <div style="color:rgba(255,255,255,.4);font-size:.6rem;letter-spacing:.15em">CARTE DE MEMBRE</div>
              </div>
              <!-- Partie droite -->
              <div style="background:rgba(0,0,0,.35);padding:1.1rem 1rem;display:flex;flex-direction:column;justify-content:flex-end;min-width:160px">
                <div style="color:<?=$cTextColor?>;font-weight:700;font-size:1rem;margin-bottom:.2rem">Prénom NOM</div>
                <div style="color:rgba(255,255,255,.75);font-size:.72rem">N° 000001</div>
                <div style="color:rgba(255,255,255,.55);font-size:.62rem">Émis le <?=date('d/m/Y')?></div>
                <?php if($cShowExpiry): ?>
                <div style="color:rgba(255,255,255,.55);font-size:.62rem">Licence exp. 31/08/<?=date('Y')+1?></div>
                <?php endif; ?>
                <?php if($cShowHash): ?>
                <div style="color:rgba(255,255,255,.3);font-size:.58rem;font-family:monospace;margin-top:.2rem">REF: ABCD-EFGH-</div>
                <?php endif; ?>
                <div style="margin-top:.5rem">
                  <div style="width:60px;height:60px;background:#fff;border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:.6rem;color:#000;font-weight:700">QR CODE</div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Couleurs -->
        <h3 style="font-size:.9rem;font-weight:700;margin-bottom:.75rem;padding-bottom:.4rem;border-bottom:1px solid #f1f5f9"><?=Theme::icon('palette',16)?> Couleurs</h3>
        <div class="form-row" style="grid-template-columns:1fr 1fr 1fr">
          <div class="fg">
            <label>Couleur principale</label>
            <input type="color" name="card_color1" value="<?=Config::get('card_color1',Config::get('primary_color','#1d4ed8'))?>"
              style="height:42px;width:100%;border-radius:8px;border:1.5px solid #e2e8f0;cursor:pointer;padding:3px">
          </div>
          <div class="fg">
            <label>Couleur secondaire (dégradé)</label>
            <input type="color" name="card_color2" value="<?=Config::get('card_color2','#0f172a')?>"
              style="height:42px;width:100%;border-radius:8px;border:1.5px solid #e2e8f0;cursor:pointer;padding:3px">
          </div>
          <div class="fg">
            <label>Couleur du texte</label>
            <input type="color" name="card_text_color" value="<?=Config::get('card_text_color','#ffffff')?>"
              style="height:42px;width:100%;border-radius:8px;border:1.5px solid #e2e8f0;cursor:pointer;padding:3px">
          </div>
        </div>

        <!-- Image de fond -->
        <h3 style="font-size:.9rem;font-weight:700;margin:1.25rem 0 .75rem;padding-bottom:.4rem;border-bottom:1px solid #f1f5f9"><?=Theme::icon('image',16)?> Image de fond</h3>
        <div class="form-row" style="grid-template-columns:1fr 1fr">
          <div class="fg">
            <label>Image de fond (optionnelle)</label>
            <input type="file" name="card_bg_image" accept="image/*">
            <?php if(Config::get('card_bg_image')): ?>
            <div style="margin-top:.4rem;display:flex;align-items:center;gap:.5rem">
              <img src="<?=asset(Config::get('card_bg_image'))?>" style="height:40px;border-radius:6px;object-fit:cover">
              <label style="display:flex;align-items:center;gap:.35rem;font-size:.8rem;cursor:pointer">
                <input type="checkbox" name="card_bg_image_remove" value="1"> Supprimer
              </label>
            </div>
            <?php endif; ?>
          </div>
          <div class="fg">
            <label>Opacité de l'image de fond (0 à 1)</label>
            <input type="range" name="card_bg_opacity" min="0" max="1" step="0.05"
              value="<?=Config::get('card_bg_opacity','0.15')?>"
              oninput="document.getElementById('opacityVal').textContent=this.value"
              style="width:100%">
            <span id="opacityVal" style="font-size:.8rem;color:#64748b"><?=Config::get('card_bg_opacity','0.15')?></span>
          </div>
        </div>

        <!-- Options d'affichage -->
        <h3 style="font-size:.9rem;font-weight:700;margin:1.25rem 0 .75rem;padding-bottom:.4rem;border-bottom:1px solid #f1f5f9"><?=Theme::icon('settings',16)?> Éléments affichés</h3>
        <div class="form-row" style="grid-template-columns:1fr 1fr 1fr">
          <label style="display:flex;align-items:center;gap:.5rem;font-size:.875rem;cursor:pointer;padding:.6rem;background:#f8fafc;border-radius:8px;border:1.5px solid #e2e8f0">
            <input type="checkbox" name="card_show_sport" value="1" <?=Config::get('card_show_sport','1')?'checked':''?>>
            Afficher le sport
          </label>
          <label style="display:flex;align-items:center;gap:.5rem;font-size:.875rem;cursor:pointer;padding:.6rem;background:#f8fafc;border-radius:8px;border:1.5px solid #e2e8f0">
            <input type="checkbox" name="card_show_expiry" value="1" <?=Config::get('card_show_expiry','1')?'checked':''?>>
            Afficher expiration licence
          </label>
          <label style="display:flex;align-items:center;gap:.5rem;font-size:.875rem;cursor:pointer;padding:.6rem;background:#f8fafc;border-radius:8px;border:1.5px solid #e2e8f0">
            <input type="checkbox" name="card_show_hash" value="1" <?=Config::get('card_show_hash','1')?'checked':''?>>
            Afficher la référence (REF)
          </label>
        </div>

        <button type="submit" name="save_config" class="btn btn-primary" style="margin-top:1.25rem"><?=Theme::icon('save',16)?> Sauvegarder</button>
      </div>
    </form>

    <?php endif; // fin tabs config ?>
    <?php
    $content=ob_get_clean(); include CC_ROOT.'/admin/layout.php'; return;
}
