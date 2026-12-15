<?php defined('CC_ROOT') || exit; // accès direct interdit
// Boîtes mail reliées : réglage unique (Paramètres > Emails). Les formulaires sont traités par admin/contact.
$mbxAccounts = Mailbox::accounts();
$form = $_SESSION['mbx_form'] ?? null; unset($_SESSION['mbx_form']);
$edit = isset($_GET['edit']) ? Mailbox::account((string)$_GET['edit']) : null;
$showForm = !$mbxAccounts || $edit || $form || isset($_GET['compte']);
$f = $form ?: ($edit ?: ['id' => '', 'email' => '', 'name' => Config::get('club_name', ''), 'user' => '', 'imap_host' => '', 'imap_port' => 993, 'imap_sec' => 'ssl', 'smtp_host' => '', 'smtp_port' => 465, 'smtp_sec' => 'ssl']);
?>
<div class="mbx-accs">
  <?php if ($mbxAccounts): ?>
  <div class="mbx-card">
    <div class="mbx-card-h"><h2>Boîtes mail reliées</h2><span style="display:flex;gap:.4rem;flex-wrap:wrap"><a href="<?=u('/admin/contact?tab=mail')?>" class="btn btn-primary btn-sm">Lire mes emails</a><?php if (!$showForm): ?><a href="<?=u('/admin/config?tab=email&compte=1#boite')?>" class="btn btn-ghost btn-sm">Relier une autre boîte</a><?php endif; ?></span></div>
    <?php foreach ($mbxAccounts as $a): ?>
    <div class="mbx-acc"><span class="mbx-av"><?=Helpers::e(mb_strtoupper(mb_substr($a['email'], 0, 1)))?></span><div><b><?=Helpers::e($a['email'])?></b><small><?=Helpers::e($a['imap_host'])?></small></div>
      <a class="btn btn-ghost btn-sm" href="<?=u('/admin/config?tab=email&edit=' . urlencode($a['id']) . '#boite')?>">Modifier</a>
      <form method="post" action="<?=u('/admin/contact')?>" onsubmit="return confirm('Retirer cette boîte mail de l\'administration ? (Aucun email n\'est supprimé.)')"><?=Auth::csrfField()?><button class="btn btn-sm mbx-danger" name="mbx_account_del" value="<?=Helpers::e($a['id'])?>">Retirer</button></form></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php if ($showForm): ?>
  <form method="post" action="<?=u('/admin/contact')?>" class="mbx-card mbx-accform" autocomplete="off">
    <?=Auth::csrfField()?><input type="hidden" name="acc_id" value="<?=Helpers::e($f['id'] ?? '')?>">
    <h2><?=$edit ? 'Modifier ' . Helpers::e($edit['email']) : ($mbxAccounts ? 'Relier une autre boîte mail' : 'Relier la boîte mail du club')?></h2>
    <p class="mbx-sub">Choisissez le type de boîte, puis tapez l'adresse et le mot de passe : les serveurs se remplissent tout seuls. Le mot de passe est enregistré chiffré.</p>
    <div class="mbx-presets"><span>Type de boîte :</span>
      <?php foreach (Mailbox::PRESETS as $pk => $pv): ?><button type="button" data-p='<?=Helpers::e(json_encode($pv))?>' data-k="<?=$pk?>"><?=Helpers::e($pv['label'])?></button><?php endforeach; ?>
    </div>
    <div class="mbx-help" data-for="gmail" hidden><b>Gmail :</b> Google refuse le mot de passe habituel. Créez un <b>mot de passe d'application</b> : <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a> (la validation en deux étapes doit être activée sur le compte), puis collez les 16 lettres dans « Mot de passe ».</div>
    <div class="mbx-help" data-for="autre" hidden><b>Adresse du site (IGLAO…) :</b> le serveur est en général <code>mail.<?=Helpers::e(preg_replace('/^www\./', '', parse_url(Seo::origin(), PHP_URL_HOST) ?: 'votresite.fr'))?></code> ou directement <code><?=Helpers::e(preg_replace('/^www\./', '', parse_url(Seo::origin(), PHP_URL_HOST) ?: 'votresite.fr'))?></code> (chez IGLAO / Plesk) : si l'un ne répond pas, l'autre est essayé automatiquement. Les réglages exacts (serveur « IMAP » et « SMTP ») sont dans l'espace client de l'hébergeur, rubrique Emails. Le mot de passe est celui de la boîte mail.</div>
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
    <button type="submit" name="mbx_diag" value="1" formnovalidate class="btn btn-ghost">Diagnostiquer la connexion</button>
    <?php if (!empty($_SESSION['mbx_diag'])): $dg = $_SESSION['mbx_diag']; unset($_SESSION['mbx_diag']);
      $open = fn($ip, $port) => (bool)array_filter($dg['rows'], fn($r) => $r['ip'] === $ip && $r['port'] === $port && $r['open']); ?>
    <div class="mbx-diag" id="diag">
      <h3>Diagnostic de <?=Helpers::e($dg['host'])?></h3>
      <?php if (!empty($dg['error'])): ?><p class="bad"><?=Helpers::e($dg['error'])?></p><?php else: ?>
      <ul class="mbx-diag-sum">
        <li class="<?=$dg['ips'] ? 'ok' : 'bad'?>">Adresse du serveur : <b><?=$dg['ips'] ? Helpers::e(implode(', ', $dg['ips'])) : 'introuvable'?></b><?=$dg['server'] !== '' ? ' (serveur du site : ' . Helpers::e($dg['server']) . ')' : ''?></li>
        <?php if ($dg['cloudflare']): ?><li class="bad">Ce nom passe encore par <b>Cloudflare</b> (nuage orange) : Cloudflare bloque la messagerie. Mettez-le en « DNS only » (nuage gris) ; le changement peut demander quelques minutes.</li><?php endif; ?>
        <?php if (!$dg['php']): ?><li class="bad">Votre hébergement interdit au site d'ouvrir des connexions (fonction désactivée) : demandez à l'hébergeur de l'autoriser.</li><?php endif; ?>
      </ul>
      <table class="mbx-diag-t"><thead><tr><th>Chemin</th><th>993 réception</th><th>465 envoi</th><th>587 envoi</th><th>143</th><th>25</th></tr></thead><tbody>
        <?php foreach (array_unique(array_column($dg['rows'], 'ip')) as $ip): $what = ''; foreach ($dg['rows'] as $r) if ($r['ip'] === $ip) $what = $r['what']; ?>
        <tr><td><b><?=Helpers::e($ip)?></b><small><?=Helpers::e($what)?></small></td>
          <?php foreach ([993, 465, 587, 143, 25] as $pt): $r = array_values(array_filter($dg['rows'], fn($x) => $x['ip'] === $ip && $x['port'] === $pt))[0] ?? null; ?>
          <td class="<?=$r && $r['open'] ? 'ok' : 'bad'?>"><?=$r && $r['open'] ? 'ouvert' : 'fermé'?><?php if ($r && $r['cert'] !== ''): ?><small><?=Helpers::e($r['cert'])?></small><?php endif; ?></td>
          <?php endforeach; ?></tr>
        <?php endforeach; ?>
      </tbody></table>
      <p class="mbx-diag-note">« Ouvert » = le site arrive à joindre ce port. S'il est ouvert mais que le certificat n'est « pas valide », mettez dans « Serveurs » le nom indiqué sur le certificat. Si tout est « fermé », l'hébergeur bloque ces connexions : envoyez-lui cette page. En attendant, l'envoi de secours continue de fonctionner.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($mbxAccounts): ?><a href="<?=u('/admin/config?tab=email')?>" class="btn btn-ghost">Annuler</a><?php endif; ?>
  </form>
  <?php endif; ?>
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
<style>
.mbx-card{background:#fff;border:1px solid #e5e9f0;border-radius:18px;padding:1.25rem;margin-bottom:1rem;max-width:860px}
.mbx-card h2{font-size:1.1rem;margin:0 0 .3rem}.mbx-card-h{display:flex;justify-content:space-between;align-items:center;gap:.6rem;margin-bottom:.6rem}
.mbx-sub{color:#64748b;font-size:.88rem;margin:0 0 .9rem}
.mbx-acc{display:flex;align-items:center;gap:.8rem;padding:.6rem 0;border-top:1px solid #eef1f6}.mbx-acc div{flex:1;display:flex;flex-direction:column}.mbx-acc small{color:#94a3b8}
.mbx-diag{margin-top:1rem;border:1px solid #e2e8f0;border-radius:10px;padding:.9rem 1rem;background:#f8fafc}
.mbx-diag h3{margin:0 0 .5rem;font-size:.95rem}
.mbx-diag-sum{margin:0 0 .7rem;padding:0;list-style:none;font-size:.83rem;display:flex;flex-direction:column;gap:.3rem}
.mbx-diag-sum li.bad{color:#b91c1c}.mbx-diag-sum li.ok{color:#166534}
.mbx-diag-t{width:100%;border-collapse:collapse;font-size:.78rem;display:block;overflow-x:auto}
.mbx-diag-t th,.mbx-diag-t td{border:1px solid #e2e8f0;padding:.35rem .45rem;text-align:left;vertical-align:top;background:#fff}
.mbx-diag-t td small{display:block;color:#64748b;font-size:.7rem;max-width:220px}
.mbx-diag-t td.ok{color:#166534;font-weight:600}.mbx-diag-t td.bad{color:#b91c1c}
.mbx-diag-note{font-size:.78rem;color:#475569;margin:.6rem 0 0}
.mbx-presets{display:flex;gap:.4rem;flex-wrap:wrap;align-items:center;margin-bottom:.7rem;font-size:.85rem;color:#475569;font-weight:600}
.mbx-presets button{border:1.5px solid #e2e8f0;background:#fff;border-radius:999px;padding:.4rem .85rem;font:inherit;font-weight:600;cursor:pointer}.mbx-presets button.on{border-color:var(--accent,#d32f2f);color:var(--accent,#d32f2f)}
.mbx-help{background:#f0f9ff;border:1px solid #bae6fd;border-radius:12px;padding:.7rem .9rem;font-size:.86rem;margin-bottom:.8rem;color:#0c4a6e}
.mbx-grid{display:grid;grid-template-columns:1fr 1fr;gap:.7rem .9rem;margin-bottom:.8rem}
.mbx-grid label,.mbx-comp label{display:flex;flex-direction:column;gap:.3rem;font-size:.8rem;font-weight:700;color:#475569;text-transform:none;letter-spacing:normal}
.mbx-grid input,.mbx-grid select,.mbx-comp input,.mbx-comp select,.mbx-comp textarea{font:inherit;font-weight:400;font-size:.95rem;padding:.6rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;width:100%;box-sizing:border-box}
.mbx-pair{display:flex;gap:.4rem}.mbx-pair input{width:90px}
.mbx-adv{margin-bottom:1rem}.mbx-adv summary{cursor:pointer;font-weight:600;color:#475569;font-size:.88rem;margin-bottom:.6rem}
.mbx-danger{background:#fee2e2!important;color:#dc2626!important;border:0!important}
.mbx-av{width:36px;height:36px;border-radius:50%;background:#e2e8f0;color:#475569;font-weight:800;display:grid;place-items:center;flex:none;font-size:.9rem}
.mbx-card{max-width:none}
@media(max-width:640px){.mbx-grid{grid-template-columns:1fr}.mbx-acc{flex-wrap:wrap;gap:.5rem}.mbx-acc .mbx-av{display:none}.mbx-acc div{min-width:100%}.mbx-acc b{overflow-wrap:anywhere}.mbx-card-h{flex-wrap:wrap}}
</style>
