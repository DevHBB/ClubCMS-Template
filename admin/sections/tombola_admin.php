<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Admin Tombola
 */
Auth::require('admin');

// Migrations
try { Database::run("CREATE TABLE IF NOT EXISTS cc_tombola (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, description TEXT, status ENUM('draft','active','closed','done') DEFAULT 'draft', paid TINYINT(1) DEFAULT 0, price DECIMAL(10,2) DEFAULT 0.00, product_id INT DEFAULT NULL, multi_entry TINYINT(1) DEFAULT 0, visibility ENUM('all','members') DEFAULT 'all', close_at DATETIME DEFAULT NULL, msg_waiting VARCHAR(500) DEFAULT 'Le tirage au sort aura lieu prochainement !', winner_id INT DEFAULT NULL, winner_name VARCHAR(200) DEFAULT NULL, drawn_at DATETIME DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola MODIFY COLUMN status ENUM('draft','active','closed','done') DEFAULT 'draft'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS paid TINYINT(1) DEFAULT 0"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) DEFAULT 0.00"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS product_id INT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS multi_entry TINYINT(1) DEFAULT 0"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS visibility ENUM('all','members') DEFAULT 'all'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS close_at DATETIME DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS msg_waiting VARCHAR(500) DEFAULT 'Le tirage au sort aura lieu prochainement !'"); } catch(Exception $e) {}
try { Database::run("CREATE TABLE IF NOT EXISTS cc_tombola_participants (id INT AUTO_INCREMENT PRIMARY KEY, tombola_id INT NOT NULL, user_id INT DEFAULT NULL, name VARCHAR(200) NOT NULL, email VARCHAR(200) DEFAULT NULL, tickets INT DEFAULT 1, order_id INT DEFAULT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP)"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola_participants ADD COLUMN IF NOT EXISTS order_id INT DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola_participants ADD COLUMN IF NOT EXISTS extra_data JSON DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS participation ENUM('all','members') DEFAULT 'all'"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS guest_fields JSON DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola_participants ADD COLUMN IF NOT EXISTS extra_data JSON DEFAULT NULL"); } catch(Exception $e) {}
try { Database::run("ALTER TABLE cc_tombola ADD COLUMN IF NOT EXISTS participation ENUM('all','members','benevole','coach','admin') DEFAULT 'all'"); } catch(Exception $e) {}

Tombola::migrate();
$planTypes = [];
try { $planTypes = Database::all("SELECT slug, label, color FROM cc_planning_types ORDER BY sort_order, id"); } catch (Throwable $e) {}

$tab    = $_GET['tab'] ?? 'list';
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : -1;

// ── Handlers ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf()) {

    if (isset($_POST['save_tombola'])) {
        $paid       = ($_POST['paid'] ?? '0') === '1' ? 1 : 0; // boutons radio 0/1 : « isset » rendait toute tombola payante
        $price      = max(0, (float)str_replace(',','.',($_POST['price']??'0')));
        $productId  = (int)($_POST['product_id']??0) ?: null;
        $multiEntry = isset($_POST['multi_entry']) ? 1 : 0;
        $visibility = in_array($_POST['visibility']??'',['all','members']) ? $_POST['visibility'] : 'all';
        $closeAt    = !empty($_POST['close_at']) ? $_POST['close_at'] : null;
        $msgWaiting = Helpers::sanitize($_POST['msg_waiting'] ?? 'Le tirage aura lieu prochainement !');
        $data = [
            'name'        => Helpers::sanitize($_POST['name']??''),
            'description' => Helpers::sanitize($_POST['description']??''),
            'status'      => in_array($_POST['status']??'',['draft','active','done']) ? $_POST['status'] : 'draft',
            'paid'        => $paid,
            'price'       => $price,
            'product_id'  => $productId,
            'multi_entry' => $multiEntry,
            'visibility'  => $visibility,
            'close_at'    => $closeAt,
            'msg_waiting'   => $msgWaiting,
            'participation' => isset(Tombola::WHO[$_POST['participation'] ?? '']) ? $_POST['participation'] : 'all',
            'elig_rule'     => json_encode([
                'types' => array_values(array_intersect((array)($_POST['elig_types'] ?? []), array_column($planTypes, 'slug'))),
                'from'  => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['elig_from'] ?? '')) ? $_POST['elig_from'] : '',
                'to'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['elig_to'] ?? '')) ? $_POST['elig_to'] : '',
            ]),
            'conditions'    => (function () {
                $out = [];
                foreach ((array)($_POST['cond_label'] ?? []) as $i => $l) {
                    $l = mb_substr(Helpers::sanitize((string)$l), 0, 200);
                    if ($l === '') continue;
                    $url = trim((string)($_POST['cond_url'][$i] ?? ''));
                    $out[] = ['label' => $l, 'url' => preg_match('~^https?://~i', $url) ? mb_substr($url, 0, 500) : '', 'ask' => mb_substr(Helpers::sanitize((string)($_POST['cond_ask'][$i] ?? '')), 0, 120)];
                }
                return $out ? json_encode(array_slice($out, 0, 10), JSON_UNESCAPED_UNICODE) : null;
            })(),
            'guest_fields'  => (function(){
                $labels = $_POST['gf_label'] ?? [];
                $reqs   = $_POST['gf_required'] ?? [];
                $fields = [];
                foreach ($labels as $i => $label) {
                    $label = trim($label);
                    if ($label === '') continue;
                    $fields[] = ['label' => $label, 'required' => isset($reqs[$i]) ? 1 : 0];
                }
                return empty($fields) ? null : json_encode($fields, JSON_UNESCAPED_UNICODE);
            })(),
        ];
        if ($editId > 0) {
            $sets = implode(',', array_map(fn($k)=>"`$k`=?", array_keys($data)));
            Database::run("UPDATE cc_tombola SET $sets WHERE id=?", [...array_values($data), $editId]);
            adminFlash('success','Tombola mise à jour.');
            Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$editId));
        } else {
            $newId = Database::insert("INSERT INTO cc_tombola (".implode(',',array_map(fn($k)=>"`$k`",array_keys($data))).") VALUES (".implode(',',array_fill(0,count($data),'?')).")", array_values($data));
            adminFlash('success','Tombola créée.');
            Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$newId));
        }
    }

    if (isset($_POST['delete_tombola'])) {
        $tid = (int)$_POST['tombola_id'];
        Database::run("DELETE FROM cc_tombola_participants WHERE tombola_id=?", [$tid]);
        Database::run("DELETE FROM cc_tombola WHERE id=?", [$tid]);
        adminFlash('success','Tombola supprimée.');
        Helpers::redirect(u('/admin/tombola'));
    }

    if (isset($_POST['add_participant'])) {
        $tid     = (int)$_POST['tombola_id'];
        $name    = Helpers::sanitize($_POST['pname']??'');
        $email   = Helpers::sanitize($_POST['pemail']??'');
        $tickets = max(1,(int)($_POST['tickets']??1));
        if ($name) Database::run("INSERT INTO cc_tombola_participants (tombola_id,name,email,tickets) VALUES (?,?,?,?)",[$tid,$name,$email,$tickets]);
        Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$tid));
    }

    if (isset($_POST['import_members'])) {
        $tid = (int)$_POST['tombola_id'];
        $t   = Database::one("SELECT multi_entry FROM cc_tombola WHERE id=?",[$tid]);
        foreach ($_POST['member_ids']??[] as $uid) {
            $uid = (int)$uid;
            $m = Database::one("SELECT id,firstname,lastname,email FROM cc_users WHERE id=?",[$uid]);
            if (!$m) continue;
            if (!($t['multi_entry']??0)) {
                $exists = Database::scalar("SELECT id FROM cc_tombola_participants WHERE tombola_id=? AND user_id=?",[$tid,$uid]);
                if ($exists) continue;
            }
            Database::run("INSERT INTO cc_tombola_participants (tombola_id,user_id,name,email) VALUES (?,?,?,?)",
                [$tid,$uid,$m['firstname'].' '.$m['lastname'],$m['email']]);
        }
        adminFlash('success','Membres importés.');
        Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$tid));
    }

    // Inscrire d'office toutes les personnes concernées par la règle
    if (isset($_POST['enroll_eligible'])) {
        $tid = (int)$_POST['tombola_id'];
        $t = Database::one("SELECT * FROM cc_tombola WHERE id=?", [$tid]);
        $n = 0;
        if ($t) foreach (Tombola::eligibleMembers($t) as $m) {
            if (Database::scalar("SELECT 1 FROM cc_tombola_participants WHERE tombola_id=? AND user_id=?", [$tid, $m['id']])) continue;
            Database::run("INSERT INTO cc_tombola_participants (tombola_id,user_id,name,email) VALUES (?,?,?,?)", [$tid, $m['id'], trim($m['firstname'] . ' ' . $m['lastname']), $m['email']]);
            if (!empty($_POST['notify']) && class_exists('Community')) Community::notify((int)$m['id'], 'info', 'Vous participez à la tombola « ' . $t['name'] . ' ». Bonne chance !', '/tombola/' . $tid);
            $n++;
        }
        adminFlash('success', $n ? $n . ' personne' . ($n > 1 ? 's' : '') . ' inscrite' . ($n > 1 ? 's' : '') . '.' : 'Tout le monde est déjà inscrit.');
        Helpers::redirect(u('/admin/tombola?tab=participants&edit=' . $tid));
    }

    if (isset($_POST['remove_participant'])) {
        $pid = (int)$_POST['participant_id'];
        $tid = (int)$_POST['tombola_id'];
        Database::run("DELETE FROM cc_tombola_participants WHERE id=?",[$pid]);
        Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$tid));
    }

    if (isset($_POST['update_tickets'])) {
        Database::run("UPDATE cc_tombola_participants SET tickets=? WHERE id=?",
            [max(1,(int)$_POST['tickets']),(int)$_POST['participant_id']]);
        Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$_POST['tombola_id']));
    }

    if (isset($_POST['reset_draw'])) {
        $tid = (int)$_POST['tombola_id'];
        Database::run("UPDATE cc_tombola SET winner_id=NULL,winner_name=NULL,drawn_at=NULL,status='active' WHERE id=?",[$tid]);
        adminFlash('success','Tirage réinitialisé.');
        Helpers::redirect(u('/admin/tombola?tab=participants&edit='.$tid));
    }
}

$tombolas    = Database::all("SELECT * FROM cc_tombola ORDER BY created_at DESC");
$editTombola = ($editId >= 0) ? Database::one("SELECT * FROM cc_tombola WHERE id=?",[$editId]) : null;
$allProducts = Database::all("SELECT id,name,price FROM cc_shop_products WHERE published=1 ORDER BY name");
$allMembers  = Database::all("SELECT id,firstname,lastname,email FROM cc_users ORDER BY firstname,lastname");

$pageTitle = 'Tombola';
ob_start();
?>
<div class="page-head">
  <h1><?=Theme::icon('ticket',16)?> Tombola</h1>
  <a href="<?=u('/tombola')?>" target="_blank" class="btn btn-ghost btn-sm"><?=Theme::icon('eye',16)?> Voir la page</a>
</div>

<?php if($editId < 0): ?>
<!-- ── Liste ── -->
<div style="display:flex;justify-content:flex-end;margin-bottom:1rem">
  <a href="<?=u('/admin/tombola?edit=0')?>" class="btn btn-primary">+ Nouvelle tombola</a>
</div>
<?php if(empty($tombolas)): ?>
<div style="background:#f8fafc;border-radius:12px;padding:3rem;text-align:center;color:#94a3b8">
  <div style="font-size:3rem;margin-bottom:.5rem"><?=Theme::icon('ticket',16)?></div>
  Aucune tombola. <a href="<?=u('/admin/tombola?edit=0')?>">Créer la première →</a>
</div>
<?php else: ?>
<div class="at-wrap"><table class="at">
  <thead><tr><th>#</th><th>Nom</th><th>Type</th><th>Visibilité</th><th>Statut</th><th>Participants</th><th>Gagnant</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($tombolas as $t):
    $nb = (int)Database::scalar("SELECT COUNT(*) FROM cc_tombola_participants WHERE tombola_id=?",[$t['id']]);
    $tickets = (int)Database::scalar("SELECT COALESCE(SUM(tickets),0) FROM cc_tombola_participants WHERE tombola_id=?",[$t['id']]);
    $colors=['draft'=>'#94a3b8','active'=>'#16a34a','closed'=>'#f59e0b','done'=>'#6366f1'];
    $labels=['draft'=>'Brouillon','active'=>'Active','closed'=>'Inscriptions closes','done'=>'Terminée'];
  ?>
  <tr>
    <td>#<?=$t['id']?></td>
    <td><strong><?=Helpers::e($t['name'])?></strong></td>
    <td><?=$t['paid']?'Payante ('.Helpers::price($t['price']).')':'Gratuite'?></td>
    <td><?=$t['visibility']==='members'?'Membres':'Tout le monde'?></td>
    <td><span style="background:<?=$colors[$t['status']]?>;color:#fff;border-radius:99px;padding:.15rem .5rem;font-size:.72rem;font-weight:700"><?=$labels[$t['status']]?></span></td>
    <td><?=$nb?> pers. · <?=$tickets?> ticket<?=$tickets>1?'s':''?></td>
    <td><?=$t['winner_name']?Helpers::e($t['winner_name']):'—'?></td>
    <td style="display:flex;gap:.35rem;flex-wrap:wrap">
      <a href="<?=u('/admin/tombola?tab=participants&edit='.$t['id'])?>" class="btn btn-primary btn-sm"><?=Theme::icon('edit',16)?> Gérer</a>
      <a href="<?=u('/tombola/'.$t['id'])?>" target="_blank" class="btn btn-ghost btn-sm"><?=Theme::icon('ticket',16)?></a>
      <form method="post" onsubmit="return confirm('Supprimer ?')" style="margin:0">
        <?=Auth::csrfField()?><input type="hidden" name="tombola_id" value="<?=$t['id']?>">
        <button type="submit" name="delete_tombola" class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca"><?=Theme::icon('trash',16)?></button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php endif; ?>

<?php else: ?>
<!-- ── Édition ── -->
<div style="display:flex;gap:.35rem;margin-bottom:1.5rem;flex-wrap:wrap">
  <a href="<?=u('/admin/tombola?edit='.$editId)?>"                 class="btn <?=$tab!=='participants'?'btn-primary':'btn-ghost'?>"><?=Theme::icon('settings',16)?> Paramètres</a>
  <a href="<?=u('/admin/tombola?tab=participants&edit='.$editId)?>" class="btn <?=$tab==='participants'?'btn-primary':'btn-ghost'?>">
    <?=Theme::icon('users',16)?> Participants
    <?php if($editId>0): $nb2=(int)Database::scalar("SELECT COUNT(*) FROM cc_tombola_participants WHERE tombola_id=?",[$editId]); ?>
    <span style="background:rgba(0,0,0,.15);border-radius:99px;padding:.05rem .4rem;font-size:.72rem;margin-left:.25rem"><?=$nb2?></span>
    <?php endif; ?>
  </a>
  <?php if($editId>0): ?>
  <a href="<?=u('/tombola/'.$editId)?>" target="_blank" class="btn btn-ghost"><?=Theme::icon('ticket',16)?> Voir →</a>
  <?php endif; ?>
  <a href="<?=u('/admin/tombola')?>" class="btn btn-ghost" style="margin-left:auto">← Retour</a>
</div>

<?php if($tab !== 'participants'): ?>
<!-- Paramètres -->
<div class="ac" style="max-width:680px">
  <div class="ac-header"><h2><?=$editId>0?'Modifier la tombola':'+ Nouvelle tombola'?></h2></div>
  <div class="ac-body">
    <form method="post" id="tombola-form">
      <?=Auth::csrfField()?>
      <!-- Infos de base -->
      <div class="fg"><label>Nom de la tombola *</label>
        <input type="text" name="name" class="input-std" required value="<?=Helpers::e($editTombola['name']??'')?>"></div>
      <div class="fg"><label>Description</label>
        <textarea name="description" class="input-std" rows="2"><?=Helpers::e($editTombola['description']??'')?></textarea></div>
      <div class="form-row">
        <div class="fg"><label>Statut</label>
          <select name="status" class="input-std">
            <option value="draft"  <?=($editTombola['status']??'')==='draft' ?'selected':''?>>Brouillon</option>
            <option value="active" <?=($editTombola['status']??'')==='active'?'selected':''?>>Active</option>
            <option value="closed" <?=($editTombola['status']??'')==='closed'?'selected':''?>>Inscriptions closes (tirage à venir)</option>
            <option value="done"   <?=($editTombola['status']??'')==='done'  ?'selected':''?>>Terminée</option>
          </select></div>
        <div class="fg"><label>Visibilité de la page</label>
          <select name="visibility" class="input-std">
            <option value="all"     <?=($editTombola['visibility']??'all')==='all'    ?'selected':''?>>Tout le monde</option>
            <option value="members" <?=($editTombola['visibility']??'')==='members'   ?'selected':''?>>Membres connectés uniquement</option>
          </select></div>

      </div>

      <!-- Qui peut participer -->
      <?php $who = $editTombola['participation'] ?? 'all'; $rule = Tombola::rule($editTombola ?? []); $conds = Tombola::conditions($editTombola ?? []); ?>
      <div class="tbx">
        <div class="tbx-t"><?=Theme::icon('users',16)?> Qui peut participer ?</div>
        <div class="tbx-who">
          <?php foreach (['all' => ['Tout le monde', 'Même sans compte : nom et email suffisent.'], 'members' => ['Les membres du club', 'Il faut être connecté avec son compte.'], 'slots' => ['Ceux inscrits à certaines dates', 'Par exemple : venus au cours de pilotage du 14 décembre.']] as $k => [$l, $d]): ?>
          <label><input type="radio" name="participation" value="<?=$k?>"<?=$who === $k ? ' checked' : ''?>><span><b><?=$l?></b><small><?=$d?></small></span></label>
          <?php endforeach; ?>
        </div>
        <details class="tbx-more"<?=in_array($who, ['benevole', 'coach', 'admin'], true) ? ' open' : ''?>><summary>Réserver à l'équipe…</summary>
          <div class="tbx-who"><?php foreach (['benevole', 'coach', 'admin'] as $k): ?><label><input type="radio" name="participation" value="<?=$k?>"<?=$who === $k ? ' checked' : ''?>><span><b><?=Tombola::WHO[$k]?></b></span></label><?php endforeach; ?></div>
        </details>
        <div class="tbx-slots" id="tbx-slots"<?=$who === 'slots' ? '' : ' hidden'?>>
          <div class="tbx-l">Inscrits à :</div>
          <div class="tbx-types">
            <?php foreach ($planTypes as $pt): ?><label><input type="checkbox" name="elig_types[]" value="<?=Helpers::e($pt['slug'])?>"<?=in_array($pt['slug'], $rule['types'], true) ? ' checked' : ''?>><span><i style="background:<?=Helpers::e($pt['color'])?>"></i><?=Helpers::e($pt['label'])?></span></label><?php endforeach; ?>
          </div>
          <small class="tbx-h">Rien de coché = n'importe quel créneau.</small>
          <div class="form-row" style="margin:.6rem 0 0">
            <div class="fg"><label>Entre le</label><input type="date" name="elig_from" class="input-std" value="<?=Helpers::e($rule['from'])?>"></div>
            <div class="fg"><label>et le</label><input type="date" name="elig_to" class="input-std" value="<?=Helpers::e($rule['to'])?>"></div>
          </div>
          <small class="tbx-h">Une date passée = ceux qui sont venus. Une date à venir = ceux qui sont inscrits (ou qui s'inscriront).</small>
        </div>
      </div>

      <!-- Conditions -->
      <div class="tbx">
        <div class="tbx-t"><?=Theme::icon('check',16)?> Conditions à remplir <span style="font-weight:400;text-transform:none;letter-spacing:0">(facultatif)</span></div>
        <small class="tbx-h" style="margin-top:-.4rem">Chaque condition devra être cochée pour participer. Vous pourrez vérifier les réponses dans « Participants ».</small>
        <div id="tbx-conds" class="tbx-conds">
          <?php foreach ($conds ?: [] as $c): ?>
          <div class="tbx-cond"><input type="text" name="cond_label[]" class="input-std" maxlength="200" value="<?=Helpers::e($c['label'])?>" placeholder="Ex : Suivre notre page Facebook"><input type="url" name="cond_url[]" class="input-std" maxlength="500" value="<?=Helpers::e($c['url'])?>" placeholder="Lien (facultatif)"><input type="text" name="cond_ask[]" class="input-std" maxlength="120" value="<?=Helpers::e($c['ask'])?>" placeholder="Question (facultatif), ex : votre pseudo Instagram"><button type="button" class="tbx-del" onclick="this.parentNode.remove()" aria-label="Retirer"><?=Theme::icon('trash',15)?></button></div>
          <?php endforeach; ?>
        </div>
        <div class="tbx-sugg">
          <?php $fb = (string)Config::get('social_facebook', ''); $ig = (string)Config::get('social_instagram', '');
          foreach ([['Suivre notre page Facebook', $fb, 'Votre nom sur Facebook'], ['Suivre notre compte Instagram', $ig, 'Votre pseudo Instagram'], ['Partager une story en identifiant le club', '', 'Votre pseudo Instagram'], ['Aimer et partager la publication de la tombola', '', '']] as [$l, $url, $ask]): ?>
          <button type="button" class="btn btn-ghost btn-sm" data-l="<?=Helpers::e($l)?>" data-u="<?=Helpers::e(preg_match('~^https?://~i', $url) ? $url : '')?>" data-a="<?=Helpers::e($ask)?>">+ <?=Helpers::e($l)?></button>
          <?php endforeach; ?>
          <button type="button" class="btn btn-ghost btn-sm" data-l="" data-u="" data-a="">+ Autre condition</button>
        </div>
      </div>

      <!-- Participation -->
      <div style="border:1.5px solid #e2e8f0;border-radius:10px;padding:1rem;margin-bottom:1rem">
        <div style="font-weight:700;font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin-bottom:.875rem"><?=Theme::icon('ticket',16)?> Participation</div>
        <div style="display:flex;flex-direction:column;gap:.75rem">
          <!-- Gratuit / Payant -->
          <div style="display:flex;gap:1rem">
            <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer;font-size:.875rem">
              <input type="radio" name="paid" value="0" id="paid-no" <?=!($editTombola['paid']??0)?'checked':''?> onchange="togglePaid(false)">
              <span><?=Theme::icon('dot',16)?> <strong>Gratuite</strong> — inscription libre</span>
            </label>
            <label style="display:flex;align-items:center;gap:.5rem;cursor:pointer;font-size:.875rem">
              <input type="radio" name="paid" value="1" id="paid-yes" <?=($editTombola['paid']??0)?'checked':''?> onchange="togglePaid(true)">
              <span><?=Theme::icon('receipt',16)?> <strong>Payante</strong> — via la boutique</span>
            </label>
          </div>
          <!-- Options payant -->
          <div id="paid-opts" style="display:<?=($editTombola['paid']??0)?'flex':'none'?>;flex-direction:column;gap:.75rem;background:#f8fafc;border-radius:8px;padding:.875rem;border:1px solid #e2e8f0">
            <div class="form-row" style="margin-bottom:0">
              <div class="fg"><label>Prix du ticket (€)</label>
                <input type="number" name="price" class="input-std" min="0" step="0.01" value="<?=($editTombola['price']??'0.00')?>"></div>
              <div class="fg"><label>Produit boutique lié</label>
                <select name="product_id" class="input-std">
                  <option value="">— Sélectionner un produit —</option>
                  <?php foreach($allProducts as $p): ?>
                  <option value="<?=$p['id']?>" <?=($editTombola['product_id']??0)==$p['id']?'selected':''?>><?=Helpers::e($p['name'])?> (<?=Helpers::price($p['price'])?>)</option>
                  <?php endforeach; ?>
                </select>
                <small style="color:#64748b;font-size:.73rem">Créez d'abord un produit "Ticket tombola" dans la boutique</small>
              </div>
            </div>
          </div>
          <!-- Inscriptions multiples -->
          <label style="display:flex;align-items:flex-start;gap:.5rem;cursor:pointer;font-size:.875rem">
            <input type="checkbox" name="multi_entry" value="1" style="margin-top:2px" <?=($editTombola['multi_entry']??0)?'checked':''?>>
            <span><strong>Inscriptions multiples autorisées</strong><br>
            <span style="font-size:.78rem;color:#64748b">Si payant : chaque achat ajoute un ticket supplémentaire. Si gratuit : un membre peut s'inscrire plusieurs fois.</span></span>
          </label>
        </div>
      </div>

      <!-- Date de clôture & message -->
      <div class="form-row">
        <div class="fg"><label>Date de clôture des inscriptions (optionnel)</label>
          <input type="datetime-local" name="close_at" class="input-std"
            value="<?=!empty($editTombola['close_at'])?date('Y-m-d\TH:i',strtotime($editTombola['close_at'])):'';?>"></div>
        <div class="fg"><label>Message affiché aux visiteurs</label>
          <input type="text" name="msg_waiting" class="input-std"
            value="<?=Helpers::e($editTombola['msg_waiting']??'Le tirage aura lieu prochainement !')?>"
            placeholder="Inscrivez-vous avant le tirage !"></div>
      </div>

      <!-- Champs visiteurs non connectés -->
      <?php
      $guestFields = json_decode($editTombola['guest_fields']??'[]',true) ?: [];
      ?>
      <div id="guest-fields-section" style="<?=($editTombola['participation']??'all')==='members'?'display:none':'';?>border:1.5px solid #e2e8f0;border-radius:10px;padding:1rem;margin-bottom:1rem">
        <div style="font-weight:700;font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin-bottom:.875rem"><?=Theme::icon('list',16)?> Champs du formulaire visiteur</div>
        <div style="font-size:.8rem;color:#94a3b8;margin-bottom:.875rem">Nom et email sont toujours inclus. Ajoutez ici des champs supplémentaires (ex: téléphone, ville, âge…)</div>
        <div id="gf-list" style="display:flex;flex-direction:column;gap:.5rem;margin-bottom:.75rem">
          <?php foreach($guestFields as $i=>$gf): ?>
          <div class="gf-row" style="display:flex;align-items:center;gap:.5rem">
            <input type="text" name="gf_label[]" value="<?=Helpers::e($gf['label']??'')?>" class="bi" placeholder="Ex: Téléphone" style="flex:1">
            <label style="display:flex;align-items:center;gap:.3rem;font-size:.8rem;white-space:nowrap;cursor:pointer">
              <input type="checkbox" name="gf_required[<?=$i?>]" value="1" <?=($gf['required']??0)?'checked':''?>>
              Obligatoire
            </label>
            <button type="button" onclick="this.closest('.gf-row').remove()" style="background:#fee2e2;border:none;border-radius:6px;color:#dc2626;cursor:pointer;padding:.3rem .5rem;font-size:.9rem">✕</button>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="button" onclick="addGfRow()" class="btn btn-ghost btn-sm">+ Ajouter un champ</button>
      </div>
      <script>
      function addGfRow(){
        var list  = document.getElementById('gf-list');
        var idx   = list.querySelectorAll('.gf-row').length;
        var row   = document.createElement('div');
        row.className = 'gf-row';
        row.style.cssText = 'display:flex;align-items:center;gap:.5rem';

        var inp = document.createElement('input');
        inp.type = 'text'; inp.name = 'gf_label[]'; inp.className = 'bi';
        inp.placeholder = 'Ex: Téléphone, Ville, Age...'; inp.style.flex = '1';

        var lbl = document.createElement('label');
        lbl.style.cssText = 'display:flex;align-items:center;gap:.3rem;font-size:.8rem;white-space:nowrap;cursor:pointer';
        var chk = document.createElement('input');
        chk.type = 'checkbox'; chk.name = 'gf_required[' + idx + ']'; chk.value = '1';
        lbl.appendChild(chk);
        lbl.appendChild(document.createTextNode(' Obligatoire'));

        var del = document.createElement('button');
        del.type = 'button';
        del.textContent = '✕';
        del.style.cssText = 'background:#fee2e2;border:none;border-radius:6px;color:#dc2626;cursor:pointer;padding:.3rem .5rem';
        del.onclick = function(){ row.remove(); };

        row.appendChild(inp); row.appendChild(lbl); row.appendChild(del);
        list.appendChild(row);
        inp.focus();
      }
      document.addEventListener('DOMContentLoaded', function(){
        document.querySelectorAll('select[name="participation"]').forEach(function(s){
          s.addEventListener('change', function(){
            var sec = document.getElementById('guest-fields-section');
            if (sec) sec.style.display = this.value === 'members' ? 'none' : '';
          });
        });
      });
      </script>

      <button type="submit" name="save_tombola" class="btn btn-primary"><?=Theme::icon('save',16)?> Sauvegarder</button>
    </form>
  </div>
</div>
<script>
function togglePaid(on){
  document.getElementById('paid-opts').style.display=on?'flex':'none';
}
(function(){
  var f=document.getElementById('tombola-form'); if(!f) return;
  f.addEventListener('change',function(e){ if(e.target.name==='participation'){ document.getElementById('tbx-slots').hidden=e.target.value!=='slots'; var gs=document.getElementById('guest-fields-section'); if(gs) gs.style.display=e.target.value==='all'?'':'none'; } });
  var box=document.getElementById('tbx-conds'), tpl=<?=json_encode('<input type="text" name="cond_label[]" class="input-std" maxlength="200" placeholder="Ex : Suivre notre page Facebook"><input type="url" name="cond_url[]" class="input-std" maxlength="500" placeholder="Lien (facultatif)"><input type="text" name="cond_ask[]" class="input-std" maxlength="120" placeholder="Question (facultatif), ex : votre pseudo Instagram"><button type="button" class="tbx-del" aria-label="Retirer">' . Theme::icon('trash', 15) . '</button>')?>;
  document.querySelectorAll('.tbx-sugg [data-l]').forEach(function(b){ b.onclick=function(){
    var d=document.createElement('div'); d.className='tbx-cond'; d.innerHTML=tpl;
    var i=d.querySelectorAll('input'); i[0].value=b.dataset.l; i[1].value=b.dataset.u; i[2].value=b.dataset.a;
    d.querySelector('.tbx-del').onclick=function(){ d.remove(); };
    box.appendChild(d); (b.dataset.l?i[1]:i[0]).focus();
  }; });
})();
</script>
<style>
.tbx{border:1.5px solid #e2e8f0;border-radius:12px;padding:1rem;margin-bottom:1rem;display:flex;flex-direction:column;gap:.6rem}
.tbx-t{font-weight:700;font-size:.82rem;text-transform:uppercase;letter-spacing:.05em;color:#64748b;display:flex;align-items:center;gap:.4rem}
.tbx-who{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.5rem}
.tbx-who label{position:relative;margin:0;cursor:pointer;text-transform:none;letter-spacing:normal}
.tbx-who input{position:absolute;opacity:0}
.tbx-who span{display:flex;flex-direction:column;gap:.15rem;height:100%;box-sizing:border-box;padding:.7rem .8rem;border:2px solid #e2e8f0;border-radius:12px;transition:.15s}
.tbx-who b{font-size:.88rem;color:#0f172a}.tbx-who small{font-size:.76rem;color:#64748b;font-weight:400}
.tbx-who input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 6%,#fff)}
.tbx-who input:focus-visible+span{outline:2px solid var(--color-primary);outline-offset:2px}
.tbx-more summary{cursor:pointer;font-size:.8rem;color:#64748b;font-weight:600}.tbx-more .tbx-who{margin-top:.5rem}
.tbx-slots{background:#f8fafc;border-radius:10px;padding:.8rem}.tbx-slots[hidden]{display:none}
.tbx-l{font-weight:700;font-size:.85rem;margin-bottom:.4rem}
.tbx-types{display:flex;flex-wrap:wrap;gap:.35rem}
.tbx-types label{position:relative;margin:0;text-transform:none;letter-spacing:normal}
.tbx-types input{position:absolute;opacity:0}
.tbx-types span{display:inline-flex;align-items:center;gap:.35rem;padding:.45rem .8rem;border:1.5px solid #e2e8f0;border-radius:999px;background:#fff;font-size:.85rem;font-weight:600;cursor:pointer}
.tbx-types i{width:10px;height:10px;border-radius:50%}
.tbx-types input:checked+span{background:#0f172a;border-color:#0f172a;color:#fff}
.tbx-h{display:block;font-size:.75rem;color:#64748b}
.tbx-conds{display:flex;flex-direction:column;gap:.5rem}
.tbx-cond{display:grid;grid-template-columns:1.3fr 1fr 1.2fr auto;gap:.4rem;align-items:center}
.tbx-del{border:0;background:#fee2e2;color:#dc2626;border-radius:8px;width:36px;height:36px;display:flex;align-items:center;justify-content:center;cursor:pointer}
.tbx-sugg{display:flex;flex-wrap:wrap;gap:.35rem}
@media(max-width:700px){.tbx-cond{grid-template-columns:1fr auto;padding:.5rem;border:1px solid #e2e8f0;border-radius:10px}.tbx-cond input{grid-column:1}.tbx-cond .tbx-del{grid-column:2;grid-row:1}}
</style>

<?php else: ?>
<!-- ── Participants ── -->
<?php
$tombola     = Database::one("SELECT * FROM cc_tombola WHERE id=?",[$editId]);
$participants= Database::all("SELECT * FROM cc_tombola_participants WHERE tombola_id=? ORDER BY name",[$editId]);
$totalTickets= array_sum(array_column($participants,'tickets'));
$existingUids= array_column($participants,'user_id');
?>
<div style="display:grid;grid-template-columns:1fr 320px;gap:1.25rem;align-items:start">
  <div class="ac">
    <div class="ac-header"><h2><?=Theme::icon('users',16)?> Participants (<?=count($participants)?> · <?=$totalTickets?> ticket<?=$totalTickets>1?'s':''?>)</h2></div>
    <?php if(empty($participants)): ?>
    <div class="ac-body" style="text-align:center;color:#94a3b8;padding:2rem">Aucun participant.</div>
    <?php else: ?>
    <div class="at-wrap"><table class="at">
      <thead><tr><th>Nom</th><th>Email</th><th>Tickets</th><th>Source</th><th></th></tr></thead>
      <tbody>
      <?php foreach($participants as $p): ?>
      <tr>
        <td><strong><?=Helpers::e($p['name'])?></strong><?php if($p['user_id']): ?><span style="font-size:.7rem;color:#6366f1;margin-left:.35rem">membre</span><?php endif; ?></td>
        <td style="font-size:.78rem;color:#64748b">
          <?=Helpers::e($p['email']??'')?>
        </td>
        <td>
          <form method="post" style="display:flex;align-items:center;gap:.25rem;margin:0">
            <?=Auth::csrfField()?>
            <input type="hidden" name="participant_id" value="<?=$p['id']?>">
            <input type="hidden" name="tombola_id" value="<?=$editId?>">
            <input type="number" name="tickets" value="<?=$p['tickets']?>" min="1" max="99"
              style="width:52px;border:1px solid #e2e8f0;border-radius:6px;padding:.2rem .4rem;font-size:.82rem;text-align:center">
            <button type="submit" name="update_tickets" class="btn btn-ghost btn-sm">✓</button>
          </form>
        </td>
        <td style="font-size:.75rem;color:#64748b">
  <?=$p['order_id']?'Boutique #'.$p['order_id']:($p['user_id']?'Membre':'Visiteur')?>
  <?php if(!empty($p['extra_data'])): $ex=json_decode($p['extra_data'],true); ?>
  <?php foreach (is_array($ex) ? $ex : [] as $k => $v): ?><div style="color:#64748b;font-size:.72rem"><?=Helpers::e($k)?> : <strong><?=Helpers::e(is_scalar($v) ? (string)$v : '')?></strong></div><?php endforeach; ?>
  <?php endif; ?>
</td>
        <td>
          <form method="post" style="margin:0" onsubmit="return confirm('Retirer ce participant ?')">
            <?=Auth::csrfField()?>
            <input type="hidden" name="participant_id" value="<?=$p['id']?>">
            <input type="hidden" name="tombola_id" value="<?=$editId?>">
            <button type="submit" name="remove_participant" class="btn btn-sm" style="background:#fee2e2;color:#dc2626;border:1.5px solid #fecaca">✕</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <?php if($tombola['winner_name']??false): ?>
    <div style="background:#f0fdf4;border-top:1px solid #bbf7d0;padding:1rem;display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap">
      <div><strong style="color:#166534"><?=Theme::icon('trophy',16)?> <?=Helpers::e($tombola['winner_name'])?></strong>
        <span style="color:#64748b;font-size:.78rem;margin-left:.5rem">le <?=(new DateTime($tombola['drawn_at']))->format('d/m/Y à H:i')?></span></div>
      <form method="post" style="margin:0">
        <?=Auth::csrfField()?><input type="hidden" name="tombola_id" value="<?=$editId?>">
        <button type="submit" name="reset_draw" class="btn btn-ghost btn-sm" onclick="return confirm('Réinitialiser le tirage ?')"><?=Theme::icon('refresh',16)?> Réinitialiser</button>
      </form>
    </div>
    <?php endif; ?>
  </div>

  <div style="display:flex;flex-direction:column;gap:1rem">
    <?php $tw = (string)($tombola['participation'] ?? 'all'); if ($tw !== 'all'):
      $elig = Tombola::eligibleMembers($tombola); $notIn = array_filter($elig, fn($m) => !in_array($m['id'], $existingUids)); ?>
    <div class="ac">
      <div class="ac-header"><h2><?=Theme::icon('users',16)?> Personnes concernées</h2></div>
      <div class="ac-body">
        <p style="font-size:.85rem;margin:0 0 .6rem"><?= $tw === 'slots' ? 'Membres inscrits à ' . Helpers::e(Tombola::ruleText($tombola)) : Helpers::e(Tombola::WHO[$tw] ?? '') ?> : <strong><?=count($elig)?></strong><?= count($elig) ? ' dont <strong>' . count($notIn) . '</strong> pas encore dans la tombola' : '' ?>.</p>
        <?php if ($notIn): ?>
        <form method="post">
          <?=Auth::csrfField()?><input type="hidden" name="tombola_id" value="<?=$editId?>">
          <label style="display:flex;align-items:center;gap:.45rem;font-size:.82rem;margin:0 0 .6rem;text-transform:none;letter-spacing:normal"><input type="checkbox" name="notify" value="1" checked> Les prévenir dans leur espace membre</label>
          <button type="submit" name="enroll_eligible" class="btn btn-primary btn-sm" style="width:100%">Les inscrire tous d'un coup (<?=count($notIn)?>)</button>
        </form>
        <?php endif; ?>
        <small style="display:block;color:#64748b;font-size:.75rem;margin-top:.5rem">Ils peuvent aussi s'inscrire eux-mêmes depuis la page de la tombola.</small>
      </div>
    </div>
    <?php endif; ?>
    <?php if (($tombola['paid'] ?? 0) && Tombola::conditions($tombola)):
      $acks = Database::all("SELECT a.*, u.firstname, u.lastname FROM cc_tombola_acks a LEFT JOIN cc_users u ON u.id=a.user_id WHERE a.tombola_id=? ORDER BY a.created_at DESC", [$editId]); ?>
    <div class="ac">
      <div class="ac-header"><h2><?=Theme::icon('check',16)?> Conditions acceptées avant achat</h2></div>
      <div class="ac-body" style="font-size:.82rem">
        <?php if (!$acks): ?><span style="color:#94a3b8">Personne pour l'instant.</span><?php endif; ?>
        <?php foreach ($acks as $a): ?><div style="padding:.35rem 0;border-bottom:1px solid #f1f5f9"><strong><?=Helpers::e(trim($a['firstname'] . ' ' . $a['lastname']))?></strong><?php foreach (json_decode((string)$a['answers'], true) ?: [] as $k => $v): ?><div style="color:#64748b"><?=Helpers::e($k)?> : <?=Helpers::e($v)?></div><?php endforeach; ?></div><?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
    <!-- Import membres -->
    <div class="ac">
      <div class="ac-header"><h2><?=Theme::icon('user',16)?> Importer des membres</h2></div>
      <div class="ac-body">
        <form method="post">
          <?=Auth::csrfField()?>
          <input type="hidden" name="tombola_id" value="<?=$editId?>">
          <div style="max-height:200px;overflow-y:auto;border:1.5px solid #e2e8f0;border-radius:8px;padding:.5rem;margin-bottom:.75rem">
            <?php foreach($allMembers as $m):
              $already = in_array($m['id'], $existingUids) && !($tombola['multi_entry']??0);
            ?>
            <label style="display:flex;align-items:center;gap:.5rem;padding:.25rem .3rem;font-size:.82rem;cursor:<?=$already?'default':'pointer'?>;opacity:<?=$already?.5:1?>">
              <input type="checkbox" name="member_ids[]" value="<?=$m['id']?>" <?=$already?'disabled':''?>>
              <?=Helpers::e($m['firstname'].' '.$m['lastname'])?>
            </label>
            <?php endforeach; ?>
          </div>
          <button type="submit" name="import_members" class="btn btn-primary btn-sm" style="width:100%"><?=Theme::icon('download',16)?> Importer</button>
        </form>
      </div>
    </div>
    <!-- Ajout manuel -->
    <div class="ac">
      <div class="ac-header"><h2><?=Theme::icon('dot',16)?> Ajouter manuellement</h2></div>
      <div class="ac-body">
        <form method="post">
          <?=Auth::csrfField()?>
          <input type="hidden" name="tombola_id" value="<?=$editId?>">
          <div class="fg"><label>Nom *</label><input type="text" name="pname" class="input-std" required placeholder="Prénom Nom"></div>
          <div class="fg"><label>Email</label><input type="email" name="pemail" class="input-std" placeholder="email@..."></div>
          <div class="fg"><label>Tickets</label><input type="number" name="tickets" class="input-std" value="1" min="1" max="99"></div>
          <button type="submit" name="add_participant" class="btn btn-primary btn-sm" style="width:100%">+ Ajouter</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
