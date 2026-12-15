<?php defined('CC_ROOT') || exit; // accès direct interdit
// Créer la table si elle n'existe pas
Database::run("CREATE TABLE IF NOT EXISTS `cc_newsletter_subscribers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(191) NOT NULL,
  `firstname` varchar(100) DEFAULT NULL,
  `active` tinyint(1) DEFAULT 1,
  `token` varchar(64) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

Database::run("CREATE TABLE IF NOT EXISTS `cc_newsletter_campaigns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `subject` varchar(255) NOT NULL,
  `body` text NOT NULL,
  `sent_at` datetime DEFAULT NULL,
  `sent_count` int(11) DEFAULT 0,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !Auth::verifyCsrf()) { adminFlash('error','CSRF'); Helpers::redirect(u('/admin/newsletter')); }

// Envoyer une campagne (ou un test à soi-même)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['send_campaign']) || isset($_POST['send_test']))) {
    Auth::require('admin');
    $subject = Helpers::sanitize($_POST['subject'] ?? '');
    $raw     = trim((string)($_POST['body'] ?? ''));
    if (!$subject || $raw === '') { adminFlash('error','Indiquez l\'objet et le message.'); Helpers::redirect(u('/admin/newsletter')); }
    // Texte simple : chaque paragraphe devient un bloc ; le HTML éventuel est nettoyé
    $body = preg_match('/<(p|h[1-6]|div|br|ul|table|img|a)\b/i', $raw)
        ? Security::cleanHtml($raw)
        : implode('', array_map(fn($para) => '<p>' . nl2br(htmlspecialchars(trim($para))) . '</p>', preg_split('/\n\s*\n/', str_replace("\r", '', $raw))));
    $origin = class_exists('Seo') ? Seo::origin() : CC_URL;
    $build = function (array $sub) use ($body, $subject, $origin) {
        $unsub = $origin . u('/newsletter/unsubscribe?token=' . rawurlencode((string)($sub['token'] ?? '')));
        $html = str_replace(['{firstname}','{club_name}','{unsubscribe_url}'],
            [Helpers::e($sub['firstname'] ?? ''), Helpers::e(Config::get('club_name', '')), Helpers::e($unsub)], $body);
        if (stripos($body, '{unsubscribe_url}') === false) {
            $html .= '<p style="margin-top:2rem;font-size:12px;color:#94a3b8">Vous recevez cet email car vous êtes inscrit à la newsletter. <a href="' . Helpers::e($unsub) . '" style="color:#94a3b8">Se désinscrire</a></p>';
        }
        return Mailer::template($subject, $html);
    };
    if (isset($_POST['send_test'])) {
        $me = Auth::user();
        $ok = Mailer::send($me['email'], (string)$me['firstname'], '[Test] ' . $subject, $build(['firstname' => $me['firstname'] ?? '', 'token' => 'test']));
        adminFlash($ok ? 'success' : 'warning', $ok ? 'Test envoyé à ' . $me['email'] . '.' : 'Le test n\'a pas pu partir : vérifiez l\'envoi des emails dans Paramètres.');
        $_SESSION['nl_draft'] = ['subject' => $subject, 'body' => $raw];
        Helpers::redirect(u('/admin/newsletter'));
    }
    $subscribers = Database::all("SELECT * FROM cc_newsletter_subscribers WHERE active=1");
    if (!$subscribers) { adminFlash('error','Personne n\'est encore inscrit à la newsletter : rien n\'a été envoyé.'); $_SESSION['nl_draft'] = ['subject' => $subject, 'body' => $raw]; Helpers::redirect(u('/admin/newsletter')); }
    @set_time_limit(600);
    $sent = 0; $fail = 0;
    foreach ($subscribers as $i => $sub) {
        Mailer::$keepCopy = ($i === 0); // une seule copie de la newsletter dans « Envoyés », pas une par abonné
        Mailer::$unsubscribe = $origin . u('/newsletter/unsubscribe?token=' . rawurlencode((string)($sub['token'] ?? '')));
        Mailer::send($sub['email'], $sub['firstname'] ?? '', $subject, $build($sub)) ? $sent++ : $fail++;
    }
    Mailer::$keepCopy = true; Mailer::$unsubscribe = '';
    Database::insert("INSERT INTO cc_newsletter_campaigns (subject, body, sent_at, sent_count) VALUES (?,?,NOW(),?)", [$subject, $body, $sent]);
    adminFlash($fail ? 'warning' : 'success', "Newsletter envoyée à {$sent} abonné" . ($sent > 1 ? 's' : '') . '.' . ($fail ? " {$fail} envoi(s) en échec." : ''));
    Helpers::redirect(u('/admin/newsletter'));
}

// Désabonner manuellement
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unsubscribe_id'])) {
    Database::run("UPDATE cc_newsletter_subscribers SET active=0 WHERE id=?",[(int)$_POST['unsubscribe_id']]);
    adminFlash('success','Abonné désabonné.'); Helpers::redirect(u('/admin/newsletter'));
}

// Supprimer abonné
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_sub_id'])) {
    Database::run("DELETE FROM cc_newsletter_subscribers WHERE id=?",[(int)$_POST['delete_sub_id']]);
    adminFlash('success','Abonné supprimé.'); Helpers::redirect(u('/admin/newsletter'));
}

$subscribers = Database::all("SELECT * FROM cc_newsletter_subscribers ORDER BY created_at DESC");
$campaigns   = Database::all("SELECT * FROM cc_newsletter_campaigns ORDER BY created_at DESC LIMIT 20");
$tab = $_GET['tab'] ?? 'send';

$pageTitle = 'Newsletter';
ob_start();
?>
<div class="page-head">
  <h1><?=Theme::icon('mail',16)?> Newsletter</h1>
  <div style="display:flex;gap:.5rem">
    <a href="<?=u('/admin/newsletter?tab=send')?>" class="btn <?=$tab==='send'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('mail',16)?> Envoyer</a>
    <a href="<?=u('/admin/newsletter?tab=subscribers')?>" class="btn <?=$tab==='subscribers'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('users',16)?> Abonnés (<?=count(array_filter($subscribers,fn($s)=>$s['active']))?> actifs)</a>
    <a href="<?=u('/admin/newsletter?tab=history')?>" class="btn <?=$tab==='history'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('list',16)?> Historique</a>
  </div>
</div>

<?php if($tab === 'send'): ?>
<div class="ac">
  <div class="ac-header"><h2>Nouvelle campagne</h2></div>
  <div class="ac-body">
    <form method="post">
      <?=Auth::csrfField()?>
      <?php $draft = $_SESSION['nl_draft'] ?? []; unset($_SESSION['nl_draft']); $nAct = count(array_filter($subscribers, fn($s) => $s['active'])); ?>
      <div class="fg"><label>Objet *</label><input type="text" name="subject" value="<?=Helpers::e($draft['subject'] ?? '')?>" placeholder="Ex : Les dates de roulage de janvier" required></div>
      <div class="fg">
        <label>Message</label>
        <textarea name="body" rows="12" placeholder="Bonjour {firstname},&#10;&#10;Écrivez votre message normalement. Laissez une ligne vide entre deux paragraphes.&#10;&#10;À bientôt au club !"><?=Helpers::e($draft['body'] ?? '')?></textarea>
        <small style="color:#64748b">Écrivez normalement, la mise en page est faite automatiquement. <code>{firstname}</code> = prénom de la personne. Le lien de désinscription est ajouté tout seul.</small>
      </div>
      <div style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
        <span style="color:#64748b;font-size:.875rem"><?=Theme::icon('users',16)?> <?=$nAct ? 'Sera envoyé à ' . $nAct . ' abonné' . ($nAct > 1 ? 's' : '') : 'Personne n\'est encore inscrit'?></span>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap">
          <button type="submit" name="send_test" value="1" class="btn btn-ghost"><?=Theme::icon('eye',16)?> M'envoyer un test</button>
          <?php if ($nAct): ?><button type="submit" name="send_campaign" class="btn btn-primary" onclick="return confirm('Envoyer la newsletter à <?=$nAct?> abonné<?=$nAct > 1 ? 's' : ''?> ?')"><?=Theme::icon('mail',16)?> Envoyer</button><?php endif; ?>
        </div>
      </div>
    </form>
  </div>
</div>

<?php elseif($tab === 'subscribers'): ?>
<div class="ac">
  <div class="ac-header"><h2>Abonnés newsletter</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Email</th><th>Prénom</th><th>Statut</th><th>Inscrit le</th><th>Actions</th></tr></thead>
    <tbody>
      <?php foreach($subscribers as $s): ?>
      <tr>
        <td><?=Helpers::e($s['email'])?></td>
        <td><?=Helpers::e($s['firstname']??'—')?></td>
        <td><span class="badge badge-<?=$s['active']?'success':'muted'?>"><?=$s['active']?'Actif':'Désabonné'?></span></td>
        <td style="font-size:.78rem"><?=Helpers::dateFormat($s['created_at'])?></td>
        <td style="display:flex;gap:.35rem">
          <?php if($s['active']): ?>
          <form method="post"><?=Auth::csrfField()?><input type="hidden" name="unsubscribe_id" value="<?=$s['id']?>"><button type="submit" class="btn btn-ghost btn-sm" onclick="return confirm('Désabonner ?')">Désabonner</button></form>
          <?php endif; ?>
          <form method="post"><?=Auth::csrfField()?><input type="hidden" name="delete_sub_id" value="<?=$s['id']?>"><button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Supprimer ?')"><?=Theme::icon('trash',16)?></button></form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($subscribers)): ?><tr><td colspan="5" style="text-align:center;padding:2rem;color:#64748b">Aucun abonné</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>

<?php elseif($tab === 'history'): ?>
<div class="ac">
  <div class="ac-header"><h2>Campagnes envoyées</h2></div>
  <div class="at-wrap"><table class="at">
    <thead><tr><th>Objet</th><th>Envoyés</th><th>Date</th></tr></thead>
    <tbody>
      <?php foreach($campaigns as $c): ?>
      <tr>
        <td><?=Helpers::e($c['subject'])?></td>
        <td><?=$c['sent_count']?> abonnés</td>
        <td><?=Helpers::dateTimeFormat($c['sent_at'])?></td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($campaigns)): ?><tr><td colspan="3" style="text-align:center;padding:2rem;color:#64748b">Aucune campagne envoyée</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<?php $content=ob_get_clean(); include CC_ROOT.'/admin/layout.php';
