<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Admin Contact
 */
Auth::require('admin');

// ── Marquer message comme lu ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['read_msg'] ?? 0)) {
    try { Database::run("UPDATE cc_contact_messages SET read_at=NOW() WHERE id=?", [(int)$_POST['read_msg']]); } catch(Exception $e) {}
    Helpers::redirect(u('/admin/contact?tab=messages'));
}

// ── Supprimer message ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['delete_msg'] ?? 0)) {
    try { Database::run("DELETE FROM cc_contact_messages WHERE id=?", [(int)$_POST['delete_msg']]); } catch(Exception $e) {}
    Helpers::redirect(u('/admin/contact?tab=messages'));
}

// ── Boîte mail du club (IMAP / SMTP) ──────────────────────────
$mbxAccounts = Mailbox::accounts();
$mbxAcc = function (string $id) use ($mbxAccounts): array {
    foreach ($mbxAccounts as $a) if ($a['id'] === $id) return $a;
    if ($mbxAccounts) return $mbxAccounts[0];
    Helpers::json(['ok' => false, 'error' => 'Aucune boîte mail n\'est reliée.']);
};
$mbxErr = fn(Throwable $e) => Helpers::json(['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300)]);

// Comptes : ajout / modification / suppression / test
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mbx_account_save'])) {
    $id = preg_replace('/[^a-z0-9]/', '', (string)($_POST['acc_id'] ?? ''));
    $old = $id !== '' ? Mailbox::account($id) : null;
    $a = [
        'id' => $old['id'] ?? ('m' . bin2hex(random_bytes(4))),
        'email' => trim((string)($_POST['email'] ?? '')),
        'name' => trim(mb_substr(str_replace(["\r", "\n", '"'], '', (string)($_POST['name'] ?? '')), 0, 80)),
        'user' => trim((string)($_POST['user'] ?? '')),
        'imap_host' => strtolower(trim((string)($_POST['imap_host'] ?? ''))), 'imap_port' => (int)($_POST['imap_port'] ?? 993), 'imap_sec' => ($_POST['imap_sec'] ?? 'ssl') === 'tls' ? 'tls' : 'ssl',
        'smtp_host' => strtolower(trim((string)($_POST['smtp_host'] ?? ''))), 'smtp_port' => (int)($_POST['smtp_port'] ?? 465), 'smtp_sec' => ($_POST['smtp_sec'] ?? 'ssl') === 'tls' ? 'tls' : 'ssl',
        'pass' => $old['pass'] ?? '',
    ];
    if ($a['user'] === '') $a['user'] = $a['email'];
    if (($pw = (string)($_POST['pass'] ?? '')) !== '') $a['pass'] = Mailbox::seal($pw);
    $err = !filter_var($a['email'], FILTER_VALIDATE_EMAIL) ? 'Adresse email invalide.' : (Mailbox::checkServer($a['imap_host'], $a['imap_port'], false) ?: Mailbox::checkServer($a['smtp_host'], $a['smtp_port'], true));
    if (!$err && $a['pass'] === '') $err = 'Indiquez le mot de passe de la boîte mail.';
    if (!$err) {
        try { $c = Mailbox::imap($a); $c->logout(); }
        catch (Throwable $e) { $err = 'Réception : ' . $e->getMessage(); }
    }
    if (!$err) {
        try { (new MailSmtp())->check($a['smtp_host'], $a['smtp_port'], $a['smtp_sec'], $a['user'], Mailbox::open($a['pass'])); }
        catch (Throwable $e) { $err = 'Envoi : ' . $e->getMessage(); }
    }
    if ($err) { adminFlash('error', $err); $_SESSION['mbx_form'] = array_diff_key($a, ['pass' => 1]); }
    else {
        $list = array_values(array_filter(Mailbox::accounts(), fn($x) => $x['id'] !== $a['id']));
        if ($old) { $pos = array_search($old['id'], array_column(Mailbox::accounts(), 'id')); array_splice($list, (int)$pos, 0, [$a]); } else $list[] = $a;
        Mailbox::saveAccounts($list);
        Config::set('mailbox_unread', '', 'mailbox');
        adminFlash('success', 'Boîte mail « ' . $a['email'] . ' » reliée : réception et envoi vérifiés.');
    }
    Helpers::redirect(u('/admin/contact?tab=mail' . ($err ? '&comptes=1' : '')));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mbx_account_del'])) {
    $id = (string)$_POST['mbx_account_del'];
    Mailbox::saveAccounts(array_values(array_filter(Mailbox::accounts(), fn($x) => $x['id'] !== $id)));
    Config::set('mailbox_unread', '', 'mailbox');
    adminFlash('success', 'Boîte mail retirée de l\'administration (rien n\'est supprimé sur le serveur de messagerie).');
    Helpers::redirect(u('/admin/contact?tab=mail&comptes=1'));
}

// Lecture (appels de la page) : la session est libérée pour ne pas bloquer les autres pages
if (isset($_GET['mbx']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    @session_write_close(); @set_time_limit(90);
    $what = (string)$_GET['mbx'];
    if ($what === 'unread') Helpers::json(['ok' => true, 'n' => Mailbox::refreshUnread()]);
    $acc = $mbxAcc((string)($_GET['acc'] ?? ''));
    $folder = (string)($_GET['f'] ?? 'INBOX');
    try {
        $c = Mailbox::imap($acc);
        if ($what === 'folders') {
            $fs = $c->folders();
            foreach ($fs as &$f) if (in_array($f['role'], ['inbox', 'junk'], true)) { try { $f['unseen'] = $c->unseen($f['name']); } catch (Throwable $e) {} }
            unset($f);
            $c->logout();
            Helpers::json(['ok' => true, 'folders' => $fs]);
        }
        if ($what === 'list') {
            $c->select($folder, true);
            $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
            $uids = $c->search($q);
            $page = max(0, (int)($_GET['page'] ?? 0)); $per = 25;
            $items = $c->headers(array_slice($uids, $page * $per, $per));
            $c->logout();
            foreach ($items as &$it) { $it['date'] = date('Y-m-d') === date('Y-m-d', $it['time']) ? date('H:i', $it['time']) : Helpers::dateFormat(date('Y-m-d', $it['time'])); } unset($it);
            Helpers::json(['ok' => true, 'items' => $items, 'total' => count($uids), 'page' => $page, 'pages' => (int)ceil(count($uids) / $per)]);
        }
        if ($what === 'read' || $what === 'att') {
            $uid = (int)($_GET['uid'] ?? 0);
            $c->select($folder, $what === 'att');
            $raw = $c->raw($uid, $what === 'att');
            $c->logout();
            if ($what === 'read') Config::set('mailbox_unread', json_encode(['n' => Mailbox::unread(), 't' => 0]), 'mailbox'); // compteur du menu à actualiser
            $m = Mailbox::parse($raw);
            if ($what === 'att') {
                $a = $m['attachments'][(int)($_GET['i'] ?? -1)] ?? null;
                if (!$a) { http_response_code(404); exit('Pièce jointe introuvable'); }
                while (ob_get_level()) ob_end_clean();
                $fn = preg_replace('/[\x00-\x1f"\\\\\/]/', '_', $a['name']);
                header('Content-Type: application/octet-stream');
                header('X-Content-Type-Options: nosniff');
                header('Content-Security-Policy: sandbox');
                header("Content-Disposition: attachment; filename=\"" . preg_replace('/[^\x20-\x7e]/', '_', $fn) . "\"; filename*=UTF-8''" . rawurlencode($fn));
                header('Content-Length: ' . strlen($a['data']));
                echo $a['data']; exit;
            }
            $h = $m['headers'];
            $html = $m['html'] !== '' ? $m['html'] : '<div style="white-space:pre-wrap">' . htmlspecialchars($m['text'], ENT_QUOTES, 'UTF-8') . '</div>';
            $hasRemote = (bool)preg_match('~<img[^>]+src\s*=\s*["\']?\s*https?:~i', $m['html']);
            $atts = [];
            foreach ($m['attachments'] as $i => $a) if (!$a['inline'] || !str_contains($m['html'], 'cid:')) $atts[] = ['i' => $i, 'name' => $a['name'], 'size' => $a['size'], 'type' => $a['type']];
            // texte cité pour répondre / transférer
            $quote = $m['text'] !== '' ? $m['text'] : trim(html_entity_decode(strip_tags(preg_replace(['~<br\s*/?>~i', '~</(p|div|tr|h\d|li)>~i'], "\n", preg_replace('~<(style|script|head)[^>]*>.*?</\1>~is', '', $m['html']))), ENT_QUOTES, 'UTF-8'));
            Helpers::json(['ok' => true, 'uid' => $uid,
                'subject' => Mailbox::decodeHeader($h['subject'] ?? ''), 'from' => Mailbox::addresses($h['from'] ?? ''), 'to' => Mailbox::addresses($h['to'] ?? ''), 'cc' => Mailbox::addresses($h['cc'] ?? ''),
                'reply_to' => Mailbox::addresses($h['reply-to'] ?? ''), 'date' => Helpers::dateTimeFormat(date('Y-m-d H:i:s', strtotime($h['date'] ?? 'now') ?: time())),
                'message_id' => trim((string)($h['message-id'] ?? '')), 'references' => trim((string)($h['references'] ?? '')),
                'doc' => Mailbox::safeHtml($html, $m['attachments'], !empty($_GET['img'])), 'remote' => $hasRemote, 'attachments' => $atts, 'quote' => mb_substr($quote, 0, 20000)]);
        }
        $c->logout();
    } catch (Throwable $e) { $mbxErr($e); }
    Helpers::json(['ok' => false, 'error' => 'Action inconnue.']);
}

// Actions : lu / non lu / suivi / corbeille / déplacer
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mbx_act'])) {
    @session_write_close();
    $acc = $mbxAcc((string)($_POST['acc'] ?? ''));
    $folder = (string)($_POST['f'] ?? 'INBOX');
    $uids = array_slice(array_filter(array_map('intval', explode(',', (string)($_POST['uids'] ?? '')))), 0, 200);
    if (!$uids) Helpers::json(['ok' => false, 'error' => 'Aucun message choisi.']);
    try {
        $c = Mailbox::imap($acc);
        $c->select($folder);
        $act = (string)$_POST['mbx_act'];
        $fs = null;
        foreach ($uids as $uid) {
            if ($act === 'seen' || $act === 'unseen') $c->flag($uid, '\\Seen', $act === 'seen');
            elseif ($act === 'flag' || $act === 'unflag') $c->flag($uid, '\\Flagged', $act === 'flag');
            elseif ($act === 'delete') {
                $fs ??= $c->folders();
                $trash = array_values(array_filter($fs, fn($f) => $f['role'] === 'trash'))[0]['name'] ?? null;
                if ($trash && $trash !== $folder) $c->move($uid, $trash);
                else { $c->flag($uid, '\\Deleted', true); $c->expunge($uid); }
            } elseif ($act === 'move') {
                $to = (string)($_POST['to'] ?? '');
                $fs ??= $c->folders();
                if (!in_array($to, array_column($fs, 'name'), true)) throw new RuntimeException('Dossier inconnu.');
                $c->move($uid, $to);
            }
        }
        $c->logout();
        Config::set('mailbox_unread', '', 'mailbox');
        Helpers::json(['ok' => true]);
    } catch (Throwable $e) { $mbxErr($e); }
}

// Envoi : nouveau message, réponse, transfert (pièces jointes comprises)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mbx_send'])) {
    @session_write_close(); @set_time_limit(120);
    $acc = $mbxAcc((string)($_POST['acc'] ?? ''));
    $split = fn($v) => preg_split('/[,;\s]+/', (string)$v, -1, PREG_SPLIT_NO_EMPTY);
    $body = trim((string)($_POST['body'] ?? ''));
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">' . nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8')) . '</div>';
    if (($q = trim((string)($_POST['quote'] ?? ''))) !== '') $html .= '<br><blockquote style="border-left:3px solid #cbd5e1;margin:0;padding-left:12px;color:#475569">' . nl2br(htmlspecialchars(mb_substr($q, 0, 20000), ENT_QUOTES, 'UTF-8')) . '</blockquote>';
    $files = []; $total = 0;
    if (!empty($_FILES['files']['name'][0])) foreach ($_FILES['files']['tmp_name'] as $i => $tmp) {
        if (($_FILES['files']['error'][$i] ?? 4) !== UPLOAD_ERR_OK) continue;
        $total += (int)$_FILES['files']['size'][$i];
        if ($total > 20 * 1048576) Helpers::json(['ok' => false, 'error' => 'Pièces jointes trop lourdes (20 Mo au total).']);
        $files[] = ['name' => mb_substr(basename((string)$_FILES['files']['name'][$i]), 0, 120), 'type' => (string)(mime_content_type($tmp) ?: 'application/octet-stream'), 'data' => (string)file_get_contents($tmp)];
    }
    try {
        $orig = null; $c = null;
        $ouid = (int)($_POST['orig_uid'] ?? 0); $of = (string)($_POST['orig_f'] ?? 'INBOX');
        if ($ouid) { $c = Mailbox::imap($acc); $c->select($of); $orig = Mailbox::parse($c->raw($ouid, true)); }
        // transfert : on joint aussi les pièces du message d'origine
        if ($orig && ($_POST['mode'] ?? '') === 'forward') foreach ($orig['attachments'] as $a) { $total += $a['size']; if ($total <= 20 * 1048576) $files[] = ['name' => $a['name'], 'type' => $a['type'], 'data' => $a['data']]; }
        $reply = ($orig && ($_POST['mode'] ?? '') !== 'forward') ? ['message_id' => trim((string)($orig['headers']['message-id'] ?? '')), 'references' => (string)($orig['headers']['references'] ?? '')] : [];
        $raw = Mailbox::send($acc, $split($_POST['to'] ?? ''), $split($_POST['cc'] ?? ''), (string)($_POST['subject'] ?? ''), $html, $files, $reply);
        // rangé dans « Envoyés » (Gmail le fait déjà tout seul) et message d'origine marqué « répondu »
        try {
            $c ??= Mailbox::imap($acc);
            if ($ouid && $reply) { $c->select($of); $c->flag($ouid, '\\Answered', true); }
            if (!str_contains($acc['smtp_host'], 'gmail.com')) {
                $sent = array_values(array_filter($c->folders(), fn($f) => $f['role'] === 'sent'))[0]['name'] ?? null;
                if ($sent) $c->append($sent, $raw);
            }
            $c->logout();
        } catch (Throwable $e) { error_log('Boîte mail (après envoi) : ' . $e->getMessage()); }
        if (class_exists('ActivityLog')) ActivityLog::log('mail_sent', 'mailbox', 0, ['de' => $acc['email'], 'a' => (string)($_POST['to'] ?? '')]);
        Helpers::json(['ok' => true]);
    } catch (Throwable $e) { $mbxErr($e); }
}

// ── Réponse par email à un message du formulaire ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (int)($_POST['reply_msg'] ?? 0)) {
    $msg = Database::one("SELECT * FROM cc_contact_messages WHERE id=?", [(int)$_POST['reply_msg']]);
    $text = trim((string)($_POST['reply_text'] ?? ''));
    if (!$msg || $text === '' || !filter_var($msg['email'], FILTER_VALIDATE_EMAIL)) { adminFlash('error', 'Écrivez votre réponse.'); Helpers::redirect(u('/admin/contact?tab=messages')); }
    $subject = 'Re: ' . ($msg['subject'] !== '' ? $msg['subject'] : 'Votre message au ' . Config::get('club_name', 'club'));
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;line-height:1.5">' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</div><br><blockquote style="border-left:3px solid #cbd5e1;margin:0;padding-left:12px;color:#475569">'
        . '<small>Le ' . htmlspecialchars(Helpers::dateTimeFormat($msg['created_at']), ENT_QUOTES, 'UTF-8') . ', ' . htmlspecialchars($msg['name'], ENT_QUOTES, 'UTF-8') . ' a écrit :</small><br>' . nl2br(htmlspecialchars($msg['message'], ENT_QUOTES, 'UTF-8')) . '</blockquote>';
    $ok = false; $err = '';
    $acc = $mbxAccounts[0] ?? null;
    if ($acc) {
        try {
            $raw = Mailbox::send($acc, [$msg['email']], [], $subject, $html);
            $ok = true;
            try { if (!str_contains($acc['smtp_host'], 'gmail.com')) { $c = Mailbox::imap($acc); $sent = array_values(array_filter($c->folders(), fn($f) => $f['role'] === 'sent'))[0]['name'] ?? null; if ($sent) $c->append($sent, $raw); $c->logout(); } } catch (Throwable $e) {}
        } catch (Throwable $e) { $err = $e->getMessage(); }
    } else $ok = Mailer::send($msg['email'], $msg['name'], $subject, $html);
    if ($ok) {
        Database::run("UPDATE cc_contact_messages SET replied_at=NOW(), reply=?, read_at=COALESCE(read_at, NOW()) WHERE id=?", [mb_substr($text, 0, 10000), (int)$msg['id']]);
        adminFlash('success', 'Réponse envoyée à ' . $msg['email'] . '.');
    } else adminFlash('error', 'L\'email n\'a pas pu partir' . ($err ? ' : ' . $err : ' (vérifiez la boîte mail reliée ou les réglages d\'envoi).'));
    Helpers::redirect(u('/admin/contact?tab=messages'));
}

// ── Sauvegarder config ────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['save_contact']) && Auth::verifyCsrf()) {
    $cFields = ['contact_title','contact_subtitle','contact_address','contact_city',
                'contact_phone','contact_email','contact_hours','contact_map_embed'];
    foreach ($cFields as $cf) {
        Config::set($cf, Helpers::sanitize($_POST[$cf] ?? ''), 'contact');
    }
    foreach (['contact_show_form','contact_show_info'] as $cb) {
        Config::set($cb, isset($_POST[$cb]) ? '1' : '0', 'contact');
    }
    adminFlash('success', 'Page contact sauvegardée.');
    Helpers::redirect(u('/admin/contact?tab=config'));
}

// Créer la table si besoin
try {
    Database::run("CREATE TABLE IF NOT EXISTS cc_contact_messages (
        id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL,
        email VARCHAR(200) NOT NULL, subject VARCHAR(300) DEFAULT '',
        message TEXT NOT NULL, ip VARCHAR(45) DEFAULT '',
        read_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
} catch(Exception $e) {}

$tab = in_array($_GET['tab'] ?? '', ['mail', 'messages', 'config'], true) ? $_GET['tab'] : 'mail';
try { $unread = (int)Database::scalar("SELECT COUNT(*) FROM cc_contact_messages WHERE read_at IS NULL"); }
catch(Exception $e) { $unread = 0; }

$cc = [
    'title'     => Config::get('contact_title',     'Nous contacter'),
    'subtitle'  => Config::get('contact_subtitle',  "Une question ? N'hésitez pas à nous écrire."),
    'show_form' => Config::get('contact_show_form', '1'),
    'show_info' => Config::get('contact_show_info', '1'),
    'address'   => Config::get('contact_address',   Config::get('club_address','')),
    'city'      => Config::get('contact_city',      Config::get('club_city','')),
    'phone'     => Config::get('contact_phone',     Config::get('club_phone','')),
    'email'     => Config::get('contact_email',     Config::get('club_email','')),
    'hours'     => Config::get('contact_hours',     ''),
    'map_embed' => Config::get('contact_map_embed', ''),
];

$pageTitle = 'Contact';
ob_start();
?>

<div class="page-head">
  <h1><?=Theme::icon('mail',16)?> Contact</h1>
  <a href="<?=u('/contact')?>" target="_blank" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',16)?> Voir la page →</a>
</div>

<!-- Onglets -->
<div class="ct-tabs">
  <a href="<?=u('/admin/contact?tab=mail')?>" class="btn <?=$tab==='mail'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('mail',16)?> Boîte mail<?php $mbxN = Mailbox::unread(); if ($mbxN > 0): ?><span class="ct-nb"><?=$mbxN?></span><?php endif; ?></a>
  <a href="<?=u('/admin/contact?tab=messages')?>" class="btn <?=$tab==='messages'?'btn-primary':'btn-ghost'?>">
    <?=Theme::icon('download',16)?> Messages du site
    <?php if($unread>0): ?><span class="ct-nb"><?=$unread?></span><?php endif; ?>
  </a>
  <a href="<?=u('/admin/contact?tab=config')?>" class="btn <?=$tab==='config'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('settings',16)?> Page contact</a>
</div>
<style>
.ct-tabs{display:flex;gap:.35rem;margin-bottom:1.5rem;overflow-x:auto;scrollbar-width:none}.ct-tabs::-webkit-scrollbar{display:none}.ct-tabs .btn{flex:none;white-space:nowrap}
.ct-nb{background:#dc2626;color:#fff;border-radius:99px;font-size:.65rem;padding:.1rem .45rem;margin-left:.25rem;font-weight:700}
</style>

<?php if($tab==='mail'):
  $showAcc = !$mbxAccounts || isset($_GET['comptes']) || isset($_GET['edit']);
  $form = $_SESSION['mbx_form'] ?? null; unset($_SESSION['mbx_form']);
  $edit = isset($_GET['edit']) ? Mailbox::account((string)$_GET['edit']) : null;
  $f = $form ?: ($edit ?: ['id' => '', 'email' => '', 'name' => Config::get('club_name', ''), 'user' => '', 'imap_host' => '', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => '', 'smtp_port' => 465, 'smtp_sec' => 'ssl']);
?>
<?php if ($showAcc): ?>
<div class="mbx-accs">
  <?php if ($mbxAccounts): ?>
  <div class="mbx-card">
    <div class="mbx-card-h"><h2>Boîtes mail reliées</h2><a href="<?=u('/admin/contact?tab=mail')?>" class="btn btn-primary btn-sm">Ouvrir la boîte mail</a></div>
    <?php foreach ($mbxAccounts as $a): ?>
    <div class="mbx-acc"><span class="mbx-av"><?=Helpers::e(mb_strtoupper(mb_substr($a['email'], 0, 1)))?></span><div><b><?=Helpers::e($a['email'])?></b><small><?=Helpers::e($a['imap_host'])?></small></div>
      <a class="btn btn-ghost btn-sm" href="<?=u('/admin/contact?tab=mail&edit=' . urlencode($a['id']))?>">Modifier</a>
      <form method="post" onsubmit="return confirm('Retirer cette boîte mail de l\'administration ? (Aucun email n\'est supprimé.)')"><?=Auth::csrfField()?><button class="btn btn-sm mbx-danger" name="mbx_account_del" value="<?=Helpers::e($a['id'])?>">Retirer</button></form></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <form method="post" class="mbx-card mbx-accform" autocomplete="off">
    <?=Auth::csrfField()?><input type="hidden" name="acc_id" value="<?=Helpers::e($f['id'] ?? '')?>">
    <h2><?=$edit ? 'Modifier ' . Helpers::e($edit['email']) : ($mbxAccounts ? 'Relier une autre boîte mail' : 'Relier la boîte mail du club')?></h2>
    <p class="mbx-sub">Pour lire, répondre et envoyer vos emails directement depuis l'administration. Le mot de passe est enregistré chiffré.</p>
    <div class="mbx-presets"><span>Type de boîte :</span>
      <?php foreach (Mailbox::PRESETS as $pk => $pv): ?><button type="button" data-p='<?=Helpers::e(json_encode($pv))?>' data-k="<?=$pk?>"><?=Helpers::e($pv['label'])?></button><?php endforeach; ?>
    </div>
    <div class="mbx-help" data-for="gmail" hidden><b>Gmail :</b> Google refuse le mot de passe habituel. Créez un <b>mot de passe d'application</b> : <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a> (la validation en deux étapes doit être activée sur le compte), puis collez les 16 lettres dans « Mot de passe ».</div>
    <div class="mbx-help" data-for="autre" hidden><b>Adresse du site (IGLAO…) :</b> le serveur est en général <code>mail.<?=Helpers::e(parse_url(Seo::origin(), PHP_URL_HOST) ?: 'votresite.fr')?></code> ; les réglages exacts (serveur « IMAP » et « SMTP ») sont dans l'espace client de l'hébergeur, rubrique Emails. Le mot de passe est celui de la boîte mail.</div>
    <div class="mbx-grid">
      <label>Adresse email<input type="email" name="email" required value="<?=Helpers::e($f['email'])?>" placeholder="contact@motoclubcabannais.fr"></label>
      <label>Nom affiché aux destinataires<input name="name" value="<?=Helpers::e($f['name'] ?? '')?>" maxlength="80"></label>
      <label>Identifiant (souvent l'adresse email)<input name="user" value="<?=Helpers::e($f['user'] ?? '')?>" placeholder="identique à l'adresse"></label>
      <label>Mot de passe<input type="password" name="pass" autocomplete="new-password" placeholder="<?=$edit ? '•••••••• (inchangé si vide)' : ''?>"></label>
    </div>
    <details class="mbx-adv" <?=$form ? 'open' : ''?>><summary>Serveurs (rempli automatiquement)</summary>
      <div class="mbx-grid">
        <label>Serveur de réception (IMAP)<input name="imap_host" value="<?=Helpers::e($f['imap_host'])?>" placeholder="mail.motoclubcabannais.fr"></label>
        <label>Port<span class="mbx-pair"><input name="imap_port" type="number" value="<?=(int)$f['imap_port']?>"><select name="imap_sec"><option value="ssl">SSL</option><option value="tls" <?=$f['imap_sec'] === 'tls' ? 'selected' : ''?>>STARTTLS</option></select></span></label>
        <label>Serveur d'envoi (SMTP)<input name="smtp_host" value="<?=Helpers::e($f['smtp_host'])?>" placeholder="mail.motoclubcabannais.fr"></label>
        <label>Port<span class="mbx-pair"><input name="smtp_port" type="number" value="<?=(int)$f['smtp_port']?>"><select name="smtp_sec"><option value="ssl">SSL</option><option value="tls" <?=$f['smtp_sec'] === 'tls' ? 'selected' : ''?>>STARTTLS</option></select></span></label>
      </div>
    </details>
    <button type="submit" name="mbx_account_save" value="1" class="btn btn-primary">Vérifier et enregistrer</button>
  </form>
</div>
<script>
(function(){var f=document.querySelector('.mbx-accform');if(!f)return;
  f.querySelectorAll('[data-p]').forEach(function(b){b.onclick=function(){var p=JSON.parse(b.dataset.p);
    f.querySelectorAll('[data-p]').forEach(function(x){x.classList.toggle('on',x===b)});
    f.querySelectorAll('.mbx-help').forEach(function(h){h.hidden=h.dataset.for!==b.dataset.k});
    var dom=(f.email.value.split('@')[1]||location.hostname.replace(/^www\./,''));
    f.imap_host.value=p.imap_host||('mail.'+dom);f.imap_port.value=p.imap_port;f.imap_sec.value=p.imap_sec;
    f.smtp_host.value=p.smtp_host||('mail.'+dom);f.smtp_port.value=p.smtp_port;f.smtp_sec.value=p.smtp_sec;}});
  f.email.addEventListener('change',function(){var d=f.email.value.split('@')[1]||'';if(!f.imap_host.value&&d){var k=/gmail\.com$/i.test(d)?'gmail':/(outlook|hotmail|live)\./i.test(d)?'outlook':'autre';f.querySelector('[data-k="'+k+'"]').click()}});
})();
</script>
<?php else: ?>
<div id="mbx" class="mbx" data-cfg="<?=Helpers::e(json_encode(['csrf' => Auth::csrfToken(), 'base' => u('/admin/contact?tab=mail'), 'accounts' => array_map(fn($a) => ['id' => $a['id'], 'email' => $a['email']], $mbxAccounts)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))?>">
  <div class="mbx-top">
    <button type="button" id="mbx-fbtn" class="mbx-fbtn">Dossiers</button>
    <?php if (count($mbxAccounts) > 1): ?><select id="mbx-acc"><?php foreach ($mbxAccounts as $a): ?><option value="<?=Helpers::e($a['id'])?>"><?=Helpers::e($a['email'])?></option><?php endforeach; ?></select><?php else: ?><b class="mbx-me"><?=Helpers::e($mbxAccounts[0]['email'])?></b><?php endif; ?>
    <input id="mbx-q" type="search" placeholder="Rechercher…">
    <button type="button" id="mbx-refresh" class="btn btn-ghost btn-sm">Actualiser</button>
    <button type="button" id="mbx-new" class="btn btn-primary btn-sm">Nouveau message</button>
    <a href="<?=u('/admin/contact?tab=mail&comptes=1')?>" class="btn btn-ghost btn-sm">Comptes</a>
  </div>
  <div class="mbx-body">
    <nav class="mbx-folders" id="mbx-folders"></nav>
    <div class="mbx-col"><div class="mbx-ftitle" id="mbx-ftitle"></div><div class="mbx-list" id="mbx-list"></div></div>
    <div class="mbx-read" id="mbx-read"><p class="mbx-pick">Choisissez un message.</p></div>
  </div>
</div>
<script src="<?=asset('assets/js/mailbox.js')?>?v=<?=filemtime(CC_ROOT . '/assets/js/mailbox.js')?>" defer></script>
<?php endif; ?>
<style>
.mbx-card{background:#fff;border:1px solid #e5e9f0;border-radius:18px;padding:1.25rem;margin-bottom:1rem;max-width:860px}
.mbx-card h2{font-size:1.1rem;margin:0 0 .3rem}.mbx-card-h{display:flex;justify-content:space-between;align-items:center;gap:.6rem;margin-bottom:.6rem}
.mbx-sub{color:#64748b;font-size:.88rem;margin:0 0 .9rem}
.mbx-acc{display:flex;align-items:center;gap:.8rem;padding:.6rem 0;border-top:1px solid #eef1f6}.mbx-acc div{flex:1;display:flex;flex-direction:column}.mbx-acc small{color:#94a3b8}
.mbx-presets{display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-bottom:.7rem;font-size:.85rem;color:#475569;font-weight:600}
.mbx-presets button{border:1.5px solid #e2e8f0;background:#fff;border-radius:999px;padding:.4rem .85rem;font:inherit;font-weight:600;cursor:pointer}.mbx-presets button.on{border-color:var(--accent,#d32f2f);color:var(--accent,#d32f2f)}
.mbx-help{background:#f0f9ff;border:1px solid #bae6fd;border-radius:12px;padding:.7rem .9rem;font-size:.86rem;margin-bottom:.8rem;color:#0c4a6e}
.mbx-grid{display:grid;grid-template-columns:1fr 1fr;gap:.7rem .9rem;margin-bottom:.8rem}
.mbx-grid label,.mbx-comp label{display:flex;flex-direction:column;gap:.3rem;font-size:.8rem;font-weight:700;color:#475569;text-transform:none;letter-spacing:normal}
.mbx-grid input,.mbx-grid select,.mbx-comp input,.mbx-comp select,.mbx-comp textarea{font:inherit;font-weight:400;font-size:.95rem;padding:.6rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;width:100%;box-sizing:border-box}
.mbx-pair{display:flex;gap:.4rem}.mbx-pair input{width:90px}
.mbx-adv{margin-bottom:1rem}.mbx-adv summary{cursor:pointer;font-weight:600;color:#475569;font-size:.88rem;margin-bottom:.6rem}
.mbx-danger{background:#fee2e2!important;color:#dc2626!important;border:0!important}
/* boîte mail */
.mbx{background:#fff;border:1px solid #e5e9f0;border-radius:18px;overflow:hidden;display:flex;flex-direction:column;height:calc(100dvh - 230px);min-height:520px}
.mbx-top{display:flex;gap:.5rem;align-items:center;padding:.7rem .9rem;border-bottom:1px solid #eef1f6;flex-wrap:wrap}
.mbx-top input[type=search]{flex:1;min-width:140px;font:inherit;padding:.5rem .8rem;border:1.5px solid #e2e8f0;border-radius:999px}
.mbx-top select{font:inherit;padding:.45rem .6rem;border-radius:10px;border:1.5px solid #e2e8f0}
.mbx-me{font-size:.9rem;color:#334155}
.mbx-fbtn{display:none;border:1.5px solid #e2e8f0;background:#fff;border-radius:10px;padding:.45rem .7rem;font:inherit;font-weight:600;cursor:pointer}
.mbx-body{flex:1;min-height:0;display:grid;grid-template-columns:190px 340px 1fr}
.mbx-folders{border-right:1px solid #eef1f6;padding:.5rem;overflow-y:auto}
.mbx-folders button{display:flex;width:100%;justify-content:space-between;align-items:center;border:0;background:none;font:inherit;font-size:.9rem;padding:.55rem .7rem;border-radius:10px;cursor:pointer;color:#334155;text-align:left}
.mbx-folders button.on{background:color-mix(in srgb,var(--accent,#d32f2f) 10%,#fff);color:var(--accent,#d32f2f);font-weight:700}
.mbx-folders i{font-style:normal;font-size:.72rem;font-weight:800;background:var(--accent,#d32f2f);color:#fff;border-radius:999px;padding:.05rem .45rem}
.mbx-col{border-right:1px solid #eef1f6;display:flex;flex-direction:column;min-height:0}
.mbx-ftitle{font-weight:800;font-size:.8rem;letter-spacing:.06em;text-transform:uppercase;color:#64748b;padding:.7rem .9rem .3rem}
.mbx-list{overflow-y:auto;flex:1}
.mbx-it{display:flex;gap:.6rem;width:100%;border:0;border-bottom:1px solid #f1f5f9;background:none;padding:.7rem .9rem;text-align:left;font:inherit;cursor:pointer;align-items:flex-start}
.mbx-it:hover{background:#f8fafc}.mbx-it.on{background:#eff6ff}
.mbx-av{width:36px;height:36px;border-radius:50%;background:#e2e8f0;color:#475569;font-weight:800;display:grid;place-items:center;flex:none;font-size:.9rem}.mbx-av.big{width:44px;height:44px}
.mbx-itb{flex:1;min-width:0;display:flex;flex-direction:column;gap:.15rem}
.mbx-l1{display:flex;justify-content:space-between;gap:.5rem}.mbx-l1 b{font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:#334155}.mbx-l1 small{color:#94a3b8;font-size:.75rem;flex:none}
.mbx-l2{font-size:.85rem;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.mbx-l2 em{font-style:normal;font-size:.65rem;font-weight:800;background:#f1f5f9;color:#475569;border-radius:6px;padding:.05rem .3rem}
.mbx-it.new .mbx-l1 b,.mbx-it.new .mbx-l2{font-weight:800;color:#0f172a}.mbx-it.new .mbx-av{background:var(--accent,#d32f2f);color:#fff}
.mbx-more{width:100%;border:0;background:none;padding:.9rem;font:inherit;font-weight:700;color:var(--accent,#d32f2f);cursor:pointer}
.mbx-read{overflow-y:auto;padding:1rem 1.2rem;min-width:0}
.mbx-rbar{display:flex;gap:.35rem;flex-wrap:wrap;margin-bottom:.8rem}
.mbx-rbar select{width:auto!important;max-width:180px}
.mbx-rbar button,.mbx-rbar select{border:1.5px solid #e2e8f0;background:#fff;border-radius:10px;padding:.4rem .7rem;font:inherit;font-size:.85rem;font-weight:600;cursor:pointer}
.mbx-back{display:none}
.mbx-subj{font-size:1.25rem;margin:.2rem 0 .7rem;line-height:1.3}
.mbx-meta{display:flex;gap:.7rem;align-items:flex-start;margin-bottom:.8rem}.mbx-meta div{display:flex;flex-direction:column;font-size:.9rem}.mbx-meta small{color:#64748b;font-size:.8rem}
.mbx-img{background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:.5rem .8rem;font-size:.85rem;margin-bottom:.7rem;display:flex;gap:.6rem;align-items:center;flex-wrap:wrap}
.mbx-img button{border:0;background:#f59e0b;color:#fff;font:inherit;font-weight:700;border-radius:8px;padding:.3rem .7rem;cursor:pointer}
.mbx-atts{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:.8rem}
.mbx-atts a{display:flex;flex-direction:column;border:1.5px solid #e2e8f0;border-radius:10px;padding:.45rem .7rem;text-decoration:none;color:#0f172a;font-size:.85rem;max-width:220px}.mbx-atts b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.mbx-atts small{color:#64748b}
.mbx-frame{width:100%;border:0;min-height:240px;background:#fff}
.mbx-pick,.mbx-empty{color:#94a3b8;text-align:center;padding:2rem 1rem}
.mbx-err{color:#b91c1c;padding:.8rem}
.mbx-skel{height:56px;margin:.5rem;border-radius:12px;background:linear-gradient(90deg,#f1f5f9 25%,#e2e8f0 50%,#f1f5f9 75%);background-size:200% 100%;animation:mbxSk 1.1s infinite linear}.mbx-skel.big{height:260px}
@keyframes mbxSk{to{background-position:-200% 0}}
html.mbx-noscroll,html.mbx-noscroll body{overflow:hidden}
.mbx-comp{position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,.45);display:flex;align-items:flex-end;justify-content:flex-end;padding:1rem}
.mbx-comp form{background:#fff;border-radius:18px;width:min(640px,100%);max-height:calc(100dvh - 2rem);overflow-y:auto;padding:1rem 1.1rem;display:flex;flex-direction:column;gap:.6rem;box-shadow:0 20px 60px rgba(0,0,0,.3)}
.mbx-chead{display:flex;justify-content:space-between;align-items:center}.mbx-chead b{font-size:1.05rem}
.mbx-x,.mbx-addcc{border:0;background:none;font:inherit;font-weight:700;color:#64748b;cursor:pointer;align-self:flex-start;padding:.2rem 0}
.mbx-comp textarea{resize:vertical;min-height:160px}
.mbx-q summary{cursor:pointer;font-size:.85rem;color:#64748b}.mbx-q pre{white-space:pre-wrap;font:inherit;font-size:.85rem;color:#64748b;border-left:3px solid #e2e8f0;padding-left:.7rem;max-height:200px;overflow:auto}
.mbx-files{display:flex;flex-wrap:wrap;gap:.4rem}.mbx-files span{background:#f1f5f9;border-radius:8px;padding:.3rem .5rem;font-size:.82rem}.mbx-files button{border:0;background:none;cursor:pointer;font-size:1rem}
.mbx-cfoot{display:flex;align-items:center;gap:.7rem;flex-wrap:wrap}.mbx-cfoot .btn{margin-left:auto}
.mbx-attach{cursor:pointer;font-weight:700;color:#475569;font-size:.88rem;flex-direction:row!important;border:1.5px dashed #cbd5e1;border-radius:10px;padding:.45rem .8rem}
@media (max-width:1100px){.mbx-body{grid-template-columns:170px 300px 1fr}}
@media (max-width:860px){
  .mbx{height:calc(100dvh - 190px)}
  .mbx-body{display:block;position:relative}
  .mbx-folders,.mbx-col,.mbx-read{position:absolute;inset:0;display:none;border:0}
  .mbx[data-view=folders] .mbx-folders,.mbx[data-view=list] .mbx-col,.mbx[data-view=read] .mbx-read{display:flex;flex-direction:column}
  .mbx[data-view=read] .mbx-read{display:block}
  .mbx-fbtn,.mbx-back{display:inline-block}
  .mbx-top input[type=search]{order:5;flex-basis:100%}
  .mbx-grid{grid-template-columns:1fr}
  .mbx-comp{padding:0}.mbx-comp form{border-radius:0;max-height:100dvh;height:100dvh;width:100%}
}
</style>

<?php elseif($tab==='config'): ?>
<!-- ── Configuration ── -->
<form method="post" style="max-width:700px">
  <?=Auth::csrfField()?>

  <div class="ac" style="margin-bottom:1.25rem">
    <div class="ac-header"><h2><?=Theme::icon('tag',16)?> Titre & Description</h2></div>
    <div class="ac-body">
      <div class="fg"><label>Titre de la page</label>
        <input type="text" name="contact_title" class="input-std" value="<?=Helpers::e($cc['title'])?>">
      </div>
      <div class="fg"><label>Sous-titre</label>
        <input type="text" name="contact_subtitle" class="input-std" value="<?=Helpers::e($cc['subtitle'])?>">
      </div>
      <div style="display:flex;gap:1.5rem;margin-top:.5rem;flex-wrap:wrap">
        <label style="display:flex;align-items:center;gap:.5rem;font-size:.875rem;cursor:pointer">
          <input type="checkbox" name="contact_show_form" value="1" <?=$cc['show_form']?'checked':''?>>
          Afficher le formulaire de contact
        </label>
        <label style="display:flex;align-items:center;gap:.5rem;font-size:.875rem;cursor:pointer">
          <input type="checkbox" name="contact_show_info" value="1" <?=$cc['show_info']?'checked':''?>>
          Afficher les coordonnées
        </label>
      </div>
    </div>
  </div>

  <div class="ac" style="margin-bottom:1.25rem">
    <div class="ac-header"><h2><?=Theme::icon('pin',16)?> Coordonnées</h2></div>
    <div class="ac-body">
      <div class="form-row">
        <div class="fg"><label>Adresse</label>
          <input type="text" name="contact_address" class="input-std" value="<?=Helpers::e($cc['address'])?>" placeholder="12 rue des Sports">
        </div>
        <div class="fg"><label>Ville / Code postal</label>
          <input type="text" name="contact_city" class="input-std" value="<?=Helpers::e($cc['city'])?>" placeholder="75001 Paris">
        </div>
      </div>
      <div class="form-row">
        <div class="fg"><label>Téléphone</label>
          <input type="tel" name="contact_phone" class="input-std" value="<?=Helpers::e($cc['phone'])?>">
        </div>
        <div class="fg"><label>Email de contact affiché</label>
          <input type="email" name="contact_email" class="input-std" value="<?=Helpers::e($cc['email'])?>">
        </div>
      </div>
      <div class="fg"><label>Horaires d'ouverture</label>
        <textarea name="contact_hours" class="input-std" rows="3"
          placeholder="Lun-Ven : 9h-18h&#10;Sam : 9h-12h"><?=Helpers::e($cc['hours'])?></textarea>
      </div>
    </div>
  </div>

  <div class="ac" style="margin-bottom:1.25rem">
    <div class="ac-header"><h2><?=Theme::icon('dot',16)?> Carte (optionnel)</h2></div>
    <div class="ac-body">
      <div class="fg">
        <label>Adresse à afficher sur la carte</label>
        <input type="text" name="contact_map_embed" class="input-std"
          value="<?=Helpers::e($cc['map_embed'])?>"
          placeholder="12 rue des Sports, 75001 Paris">
        <small style="color:#64748b;font-size:.75rem">
          Entrez l'adresse complète — la carte sera générée automatiquement via Google Maps.
        </small>
      </div>
    </div>
  </div>

  <button type="submit" name="save_contact" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
</form>

<?php else: ?>
<!-- ── Messages reçus ── -->
<?php
try { $msgs = Database::all("SELECT * FROM cc_contact_messages ORDER BY created_at DESC LIMIT 100"); }
catch(Exception $e) { $msgs = []; }
?>
<div style="max-width:800px">
  <?php if(empty($msgs)): ?>
  <div style="background:#f8fafc;border-radius:12px;padding:3rem;text-align:center;color:#94a3b8">
    <div style="font-size:2.5rem;margin-bottom:.5rem"><?=Theme::icon('dot',16)?></div>
    Aucun message reçu pour le moment.
  </div>
  <?php else: ?>
  <?php foreach($msgs as $msg): ?>
  <div class="ct-msg" style="background:#fff;border:1.5px solid <?=$msg['read_at']?'#e2e8f0':'#bfdbfe'?>;border-radius:12px;padding:1.25rem;margin-bottom:.875rem">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-bottom:.75rem">
      <div>
        <strong><?=Helpers::e($msg['name'])?></strong>
        <span style="color:#64748b;font-size:.82rem;margin-left:.5rem">&lt;<?=Helpers::e($msg['email'])?>&gt;</span>
        <?php if(!$msg['read_at']): ?>
        <span style="background:#1d4ed8;color:#fff;border-radius:99px;font-size:.65rem;padding:.1rem .45rem;margin-left:.5rem;font-weight:700">Nouveau</span>
        <?php elseif(!empty($msg['replied_at'])): ?>
        <span style="background:#dcfce7;color:#166534;border-radius:99px;font-size:.65rem;padding:.1rem .45rem;margin-left:.5rem;font-weight:700">Répondu</span>
        <?php endif; ?>
      </div>
      <div style="font-size:.75rem;color:#94a3b8">
        <?=(new DateTime($msg['created_at']))->format('d/m/Y H:i')?>
      </div>
    </div>
    <?php if($msg['subject']): ?>
    <div style="font-size:.82rem;font-weight:600;color:#475569;margin-bottom:.5rem">Sujet : <?=Helpers::e($msg['subject'])?></div>
    <?php endif; ?>
    <div style="font-size:.875rem;color:#374151;line-height:1.6;background:#f8fafc;border-radius:8px;padding:.75rem;white-space:pre-wrap"><?=Helpers::e($msg['message'])?></div>
    <?php if (!empty($msg['replied_at'])): ?>
    <div style="margin-top:.6rem;font-size:.85rem;border-left:3px solid #16a34a;padding:.3rem .75rem;color:#166534;white-space:pre-wrap"><b>Répondu le <?=Helpers::e(Helpers::dateTimeFormat($msg['replied_at']))?> :</b>
<?=Helpers::e($msg['reply'] ?? '')?></div>
    <?php endif; ?>
    <form method="post" class="ct-reply" hidden style="margin-top:.75rem"><?=Auth::csrfField()?>
      <textarea name="reply_text" rows="5" required placeholder="Votre réponse à <?=Helpers::e($msg['name'])?>…" style="width:100%;font:inherit;padding:.7rem;border:1.5px solid #e2e8f0;border-radius:10px;box-sizing:border-box"></textarea>
      <div style="display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap;margin-top:.4rem"><small style="color:#64748b">Envoyée à <?=Helpers::e($msg['email'])?><?=$mbxAccounts ? ' depuis ' . Helpers::e($mbxAccounts[0]['email']) : ''?>, avec son message en citation.</small>
      <button type="submit" name="reply_msg" value="<?=(int)$msg['id']?>" class="btn btn-primary btn-sm">Envoyer la réponse</button></div>
    </form>
    <div style="display:flex;gap:.5rem;margin-top:.75rem;flex-wrap:wrap">
      <button type="button" class="btn btn-primary btn-sm" onclick="var f=this.closest('.ct-msg').querySelector('.ct-reply');f.hidden=!f.hidden;if(!f.hidden)f.querySelector('textarea').focus()"><?=Theme::icon('send',16)?> Répondre</button>
      <?php if(!$msg['read_at']): ?>
      <form method="post" style="display:inline"><?=Auth::csrfField()?><button type="submit" name="read_msg" value="<?=(int)$msg['id']?>" class="btn btn-ghost btn-sm"><?=Theme::icon('check',16)?> Marquer comme lu</button></form>
      <?php endif; ?>
      <form method="post" style="display:inline" onsubmit="return confirm('Supprimer ce message ?')"><?=Auth::csrfField()?><button type="submit" name="delete_msg" value="<?=(int)$msg['id']?>"
        class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca"><?=Theme::icon('trash',16)?> Supprimer</button></form>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
