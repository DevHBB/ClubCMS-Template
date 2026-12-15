<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Planning : formulaire complet d'un créneau (« Tous les réglages »)
 * Variables attendues : $editSlot (ou null), $slotTypes, $coaches, $allCriteria
 * Préremplissage depuis la fenêtre rapide : ?edit=0&title=…&day=…&start=…&end=…&type=…&max=…&booking=1&mode=…
 */
$es  = $editSlot ?: [];
$pre = fn(string $k, $def = '') => isset($_GET[$k]) && !$es ? (string)$_GET[$k] : $def;
$ds  = !empty($es['date_start']) ? strtotime($es['date_start']) : null;
$de  = !empty($es['date_end']) ? strtotime($es['date_end']) : null;
$vDay   = $ds ? date('Y-m-d', $ds) : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $pre('day')) ? $pre('day') : '');
$vStart = $ds ? date('H:i', $ds) : (preg_match('/^\d{2}:\d{2}$/', $pre('start')) ? $pre('start') : '');
$vEnd   = $de ? date('H:i', $de) : (preg_match('/^\d{2}:\d{2}$/', $pre('end')) ? $pre('end') : '');
$vEndDay = ($ds && $de && date('Y-m-d', $de) !== date('Y-m-d', $ds)) ? date('Y-m-d', $de) : '';
$vType  = $es['type'] ?? $pre('type', $slotTypes[0]['slug'] ?? 'open');
$vBook  = (int)($es['require_booking'] ?? $pre('booking', '0'));
$vMode  = $es['booking_mode'] ?? ($pre('mode') === 'manual' ? 'manual' : 'auto');
$vMax   = $es['max_participants'] ?? $pre('max');
$vPub   = (int)($es['published'] ?? 1);
$typeColors = [];
foreach ($slotTypes as $t) $typeColors[$t['slug']] = $t['color'] ?? '#3b82f6';
if (!$slotTypes) $slotTypes = [['slug' => 'open', 'label' => 'Libre', 'color' => '#22c55e'], ['slug' => 'training', 'label' => 'Entraînement', 'color' => '#3b82f6'], ['slug' => 'event', 'label' => 'Événement', 'color' => '#f59e0b'], ['slug' => 'maintenance', 'label' => 'Fermé', 'color' => '#6b7280'], ['slug' => 'competition', 'label' => 'Compétition', 'color' => '#ef4444']];
$slotCriteriaIds = array_map('intval', json_decode($es['criteria_ids'] ?? '[]', true) ?: []);
$slotRequiredIds = array_map('intval', json_decode($es['criteria_required'] ?? '[]', true) ?: []);
$slotQuotas = SlotQuota::of($es);
$customColor = !empty($es['color']) && strcasecmp((string)$es['color'], (string)($typeColors[$vType] ?? '')) !== 0;
?>
<form method="post" class="sf" id="sf" novalidate>
  <?=Auth::csrfField()?>
  <?php if ($es): ?><input type="hidden" name="slot_id" value="<?=(int)$es['id']?>"><?php endif; ?>
  <input type="hidden" name="sf" value="1">

  <div class="sf-top">
    <a href="<?=u('/admin/planning')?>" class="sf-back"><?=Theme::icon('left', 16)?> Planning</a>
    <h2><?=$es ? 'Modifier le créneau' : 'Nouveau créneau'?></h2>
  </div>

  <!-- 1. L'essentiel -->
  <section class="sf-card">
    <header><span class="sf-n">1</span><div><h3>L'essentiel</h3><p>Ce que les membres voient en premier.</p></div></header>
    <label class="sf-f"><span>Titre</span><input type="text" name="title" maxlength="255" required value="<?=Helpers::e($es['title'] ?? $pre('title'))?>" placeholder="Ex : Roulage libre, École de pilotage…"></label>
    <div class="sf-f"><span>Type</span>
      <div class="sf-types">
        <?php foreach ($slotTypes as $t): ?>
        <label><input type="radio" name="type" value="<?=Helpers::e($t['slug'])?>" data-color="<?=Helpers::e($t['color'] ?? '#3b82f6')?>" <?=$vType === $t['slug'] ? 'checked' : ''?>><span><i style="background:<?=Helpers::e($t['color'] ?? '#3b82f6')?>"></i><?=Helpers::e($t['label'])?></span></label>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="sf-2">
      <label class="sf-f"><span>Encadrant</span>
        <select name="coach_id"><option value="">Personne</option>
          <?php foreach ($coaches as $c): ?><option value="<?=(int)$c['id']?>" <?=(int)($es['coach_id'] ?? 0) === (int)$c['id'] ? 'selected' : ''?>><?=Helpers::e(trim($c['firstname'] . ' ' . $c['lastname']))?></option><?php endforeach; ?>
        </select></label>
      <div class="sf-f"><span>Couleur dans le planning</span>
        <div class="sf-color">
          <label class="sf-chk"><input type="checkbox" name="color_custom" value="1" id="sf-cc" <?=$customColor ? 'checked' : ''?>> <span>Couleur personnalisée</span></label>
          <input type="color" name="color" id="sf-color" value="<?=Helpers::e($es['color'] ?? ($typeColors[$vType] ?? '#3b82f6'))?>" <?=$customColor ? '' : 'hidden'?> aria-label="Couleur">
          <small id="sf-cc-help" <?=$customColor ? 'hidden' : ''?>>Celle du type choisi.</small>
        </div>
      </div>
    </div>
    <label class="sf-f"><span>Description <em>(facultatif)</em></span><textarea name="description" rows="3" maxlength="2000" placeholder="Infos utiles : matériel, niveau, consignes…"><?=Helpers::e($es['description'] ?? '')?></textarea></label>
  </section>

  <!-- 2. Quand -->
  <section class="sf-card">
    <header><span class="sf-n">2</span><div><h3>Quand</h3><p>Le jour et les horaires, puis les répétitions si besoin.</p></div></header>
    <div class="sf-3">
      <label class="sf-f"><span>Jour</span><input type="date" name="day" id="sf-day" required value="<?=Helpers::e($vDay)?>"></label>
      <label class="sf-f"><span>Début</span><input type="time" name="start" required step="300" value="<?=Helpers::e($vStart)?>"></label>
      <label class="sf-f"><span>Fin</span><input type="time" name="end" required step="300" value="<?=Helpers::e($vEnd)?>"></label>
    </div>
    <label class="sf-chk sf-mt"><input type="checkbox" id="sf-multi" <?=$vEndDay ? 'checked' : ''?>> <span>Se termine un autre jour (stage, week-end…)</span></label>
    <label class="sf-f sf-endday" <?=$vEndDay ? '' : 'hidden'?>><span>Jour de fin</span><input type="date" name="end_day" value="<?=Helpers::e($vEndDay)?>"></label>

    <div class="sf-sub"><?=$es ? 'Copier ce créneau à d\'autres dates' : 'Répéter'?></div>
    <div class="sf-rep">
      <label><input type="radio" name="rep_mode" value="none" checked><span><b><?=$es ? 'Non' : 'Une seule fois'?></b></span></label>
      <label><input type="radio" name="rep_mode" value="every"><span><b>À intervalle régulier</b><small>Ex. toutes les 2 semaines</small></span></label>
      <label><input type="radio" name="rep_mode" value="dates"><span><b>Dates au choix</b><small>Cochez-les sur un calendrier</small></span></label>
    </div>
    <div class="sf-rp" data-rep="every" hidden>
      <div class="sf-every">
        <span>Tous les</span>
        <input type="number" name="rep_n" min="1" max="365" value="1" inputmode="numeric" aria-label="Intervalle">
        <select name="rep_unit" aria-label="Unité"><option value="week">semaine(s)</option><option value="day">jour(s)</option><option value="month">mois</option></select>
        <span>jusqu'au</span>
        <input type="date" name="rep_until" aria-label="Jusqu'au">
      </div>
      <p class="sf-prev" id="sf-prev-every"></p>
    </div>
    <div class="sf-rp" data-rep="dates" hidden>
      <div class="sf-cal" id="sf-cal">
        <div class="sf-cal-h"><button type="button" data-m="-1" aria-label="Mois précédent"><?=Theme::icon('left', 16)?></button><b id="sf-cal-t"></b><button type="button" data-m="1" aria-label="Mois suivant"><?=Theme::icon('right', 16)?></button></div>
        <div class="sf-cal-g" id="sf-cal-g"></div>
      </div>
      <input type="hidden" name="rep_dates" id="sf-dates">
      <p class="sf-prev" id="sf-prev-dates">Touchez les jours voulus : le créneau y sera recopié, aux mêmes horaires.</p>
      <div class="sf-chips" id="sf-chips"></div>
    </div>
  </section>

  <!-- 3. Inscriptions -->
  <section class="sf-card">
    <header><span class="sf-n">3</span><div><h3>Inscriptions</h3><p>Réservation en ligne, places, informations demandées.</p></div></header>
    <label class="sf-sw"><span><b>Inscription sur le site</b><small>Les membres réservent leur place en ligne.</small></span><input type="checkbox" name="require_booking" value="1" id="sf-book" <?=$vBook ? 'checked' : ''?>><i></i></label>
    <div class="sf-dep" id="sf-dep" <?=$vBook ? '' : 'hidden'?>>
      <div class="sf-2">
        <label class="sf-f"><span>Places</span><input type="number" name="max_participants" min="1" max="100000" inputmode="numeric" value="<?=Helpers::e((string)$vMax)?>" placeholder="Sans limite"></label>
        <div class="sf-f"><span>Les inscriptions sont</span>
          <div class="sf-seg">
            <label><input type="radio" name="booking_mode" value="auto" <?=$vMode !== 'manual' ? 'checked' : ''?>><span>Validées tout de suite</span></label>
            <label><input type="radio" name="booking_mode" value="manual" <?=$vMode === 'manual' ? 'checked' : ''?>><span>Validées par moi</span></label>
          </div>
        </div>
      </div>
      <div class="sf-f"><span>Où se fait l'inscription</span>
        <div class="sf-seg sf-seg-row">
          <label><input type="radio" name="booking_form" value="internal" <?=($es['booking_form'] ?? 'internal') !== 'external' ? 'checked' : ''?>><span>Sur le site</span></label>
          <label><input type="radio" name="booking_form" value="external" <?=($es['booking_form'] ?? '') === 'external' ? 'checked' : ''?>><span>Formulaire externe (Google Forms…)</span></label>
        </div>
      </div>
      <label class="sf-f sf-ext" <?=($es['booking_form'] ?? '') === 'external' ? '' : 'hidden'?>><span>Adresse du formulaire</span><input type="url" name="external_url" value="<?=Helpers::e($es['external_url'] ?? '')?>" placeholder="https://forms.google.com/…"></label>

      <?php if ($allCriteria): ?>
      <div class="sf-sub">Informations demandées <small>(critères : <a href="<?=u('/admin/planning?tab=criteria')?>">gérer la liste</a>)</small></div>
      <div class="sf-crits">
        <?php foreach ($allCriteria as $cr):
          $cid = (int)$cr['id'];
          $on = in_array($cid, $slotCriteriaIds, true);
          $req = in_array($cid, $slotRequiredIds, true);
          $qOpts = in_array($cr['field_type'] ?? '', ['select', 'radio'], true) ? array_values(array_filter(array_map(fn($o) => is_array($o) ? (string)($o['label'] ?? '') : (string)$o, json_decode($cr['options'] ?? '[]', true) ?: []), 'strlen')) : [];
          $qCur = $slotQuotas[$cid] ?? [];
        ?>
        <div class="sf-crit <?=$on ? 'on' : ''?>">
          <label class="sf-crit-h"><input type="checkbox" name="criteria_ids[]" value="<?=$cid?>" <?=$on ? 'checked' : ''?>>
            <span><b><?=Helpers::e($cr['name'])?></b><?php if (!empty($cr['required'])): ?><small>Toujours obligatoire</small><?php endif; ?></span></label>
          <div class="sf-crit-b">
            <?php if (empty($cr['required'])): ?><label class="sf-chk"><input type="checkbox" name="criteria_required[]" value="<?=$cid?>" <?=$req ? 'checked' : ''?>> <span>Obligatoire pour ce créneau</span></label><?php endif; ?>
            <?php if ($qOpts): ?>
            <label class="sf-chk"><input type="checkbox" name="quota_on[<?=$cid?>]" value="1" class="sf-qon" <?=$qCur ? 'checked' : ''?>> <span>Limiter les places par choix</span></label>
            <div class="sf-q" <?=$qCur ? '' : 'hidden'?>>
              <?php foreach ($qOpts as $qo): ?>
              <label><span><?=Helpers::e($qo)?></span><input type="number" min="0" max="100000" inputmode="numeric" name="quota[<?=$cid?>][<?=Helpers::e($qo)?>]" value="<?=isset($qCur[$qo]) ? (int)$qCur[$qo] : ''?>" placeholder="sans limite"></label>
              <?php endforeach; ?>
              <small>Ex. 60 Pro et 60 Confirmé. Vide = pas de limite pour ce choix. Le choix devient obligatoire.</small>
            </div>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <!-- 4. Visibilité -->
  <section class="sf-card">
    <header><span class="sf-n">4</span><div><h3>Qui le voit</h3><p>Public, membres seulement, ou caché le temps de le préparer.</p></div></header>
    <input type="hidden" name="published" value="0">
    <label class="sf-sw"><span><b>Visible sur le site</b><small>Décochez pour le préparer sans le montrer.</small></span><input type="checkbox" name="published" value="1" <?=$vPub ? 'checked' : ''?>><i></i></label>
    <label class="sf-sw"><span><b>Réservé aux membres connectés</b><small>Les visiteurs ne voient pas ce créneau.</small></span><input type="checkbox" name="members_only" value="1" <?=!empty($es['members_only']) ? 'checked' : ''?>><i></i></label>
    <label class="sf-sw"><span><b>Message aux non-membres</b><small>Le créneau reste visible, sans bouton de réservation, avec votre message.</small></span><input type="checkbox" name="members_message" value="1" id="sf-mm" <?=!empty($es['members_message']) ? 'checked' : ''?>><i></i></label>
    <label class="sf-f sf-mmt" <?=!empty($es['members_message']) ? '' : 'hidden'?>><span>Message</span><input type="text" name="members_msg_text" maxlength="500" value="<?=Helpers::e($es['members_msg_text'] ?? 'Il faut être membre pour participer.')?>"></label>
  </section>

  <div class="sf-bar">
    <a href="<?=u('/admin/planning')?>" class="btn btn-ghost">Annuler</a>
    <button type="submit" name="save_slot" value="1" class="btn btn-primary"><?=Theme::icon('save', 16)?> Enregistrer</button>
  </div>
</form>

<style>
.sf{max-width:860px;margin:0 auto;display:grid;gap:1rem;padding-bottom:5rem}
.sf-top{display:flex;flex-direction:column;gap:.25rem}
.sf-top h2{margin:0;font-size:1.35rem}
.sf-back{display:inline-flex;align-items:center;gap:.25rem;font-size:.82rem;font-weight:600;color:#64748b;text-decoration:none;width:max-content}
.sf-back:hover{color:var(--color-primary)}
.sf-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:1.25rem 1.35rem;display:grid;gap:1rem;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.sf-card>header{display:flex;gap:.8rem;align-items:flex-start}
.sf-card h3{margin:0;font-size:1.02rem;color:#0f172a}
.sf-card header p{margin:.15rem 0 0;font-size:.82rem;color:#64748b}
.sf-n{flex:none;width:28px;height:28px;border-radius:50%;display:grid;place-items:center;font-size:.82rem;font-weight:800;background:color-mix(in srgb,var(--color-primary) 12%,transparent);color:var(--color-primary)}
.sf-f{display:flex;flex-direction:column;gap:.35rem;margin:0;font-size:.8rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:normal;min-width:0}
.sf-f[hidden]{display:none}
.sf-f em{font-style:normal;font-weight:400;color:#94a3b8}
.sf-f input:not([type=checkbox]):not([type=radio]):not([type=color]),.sf-f select,.sf-f textarea,.sf-every input,.sf-every select{font:inherit;font-size:.95rem;font-weight:400;color:#0f172a;border:1.5px solid #e2e8f0;border-radius:10px;padding:.62rem .75rem;background:#fff;width:100%;box-sizing:border-box;min-width:0}
.sf-f input:focus,.sf-f select:focus,.sf-f textarea:focus,.sf-every input:focus,.sf-every select:focus{outline:none;border-color:var(--color-primary);box-shadow:0 0 0 3px color-mix(in srgb,var(--color-primary) 15%,transparent)}
.sf-2{display:grid;grid-template-columns:1fr 1fr;gap:.9rem}
.sf-3{display:grid;grid-template-columns:1.4fr 1fr 1fr;gap:.9rem}
.sf-types{display:flex;flex-wrap:wrap;gap:.4rem}
.sf-types label,.sf-seg label,.sf-rep label{position:relative;margin:0;text-transform:none;letter-spacing:normal}
.sf-types input,.sf-seg input,.sf-rep input{position:absolute;opacity:0}
.sf-types span{display:inline-flex;align-items:center;gap:.4rem;padding:.5rem .85rem;border:1.5px solid #e2e8f0;border-radius:999px;font-size:.86rem;font-weight:600;color:#334155;cursor:pointer}
.sf-types i{width:10px;height:10px;border-radius:50%}
.sf-types input:checked+span{border-color:#0f172a;background:#0f172a;color:#fff}
.sf-types input:focus-visible+span,.sf-seg input:focus-visible+span,.sf-rep input:focus-visible+span{outline:2px solid var(--color-primary);outline-offset:2px}
.sf-seg{display:grid;gap:.35rem}
.sf-seg-row{grid-template-columns:1fr 1fr}
.sf-seg span{display:block;padding:.55rem .75rem;border:1.5px solid #e2e8f0;border-radius:10px;font-size:.85rem;font-weight:600;color:#334155;cursor:pointer;height:100%;box-sizing:border-box}
.sf-seg input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 8%,transparent);color:#0f172a}
.sf-color{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;min-height:44px}
.sf-color input[type=color]{width:44px;height:36px;border:1.5px solid #e2e8f0;border-radius:8px;padding:2px;background:#fff;cursor:pointer}
.sf-color input[hidden]{display:none}
.sf-color small{color:#94a3b8;font-weight:400}
.sf-chk{display:inline-flex;align-items:center;gap:.45rem;font-size:.86rem;font-weight:500;color:#334155;cursor:pointer;margin:0;text-transform:none;letter-spacing:normal}
.sf-chk input{width:17px;height:17px;accent-color:var(--color-primary);margin:0;flex:none}
.sf-mt{margin-top:-.25rem}
.sf-sub{font-size:.78rem;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#64748b;margin-top:.35rem;padding-top:.9rem;border-top:1px dashed #e2e8f0}
.sf-sub small{text-transform:none;letter-spacing:normal;font-weight:500}
.sf-rep{display:grid;grid-template-columns:repeat(3,1fr);gap:.5rem}
.sf-rep span{display:flex;flex-direction:column;justify-content:center;gap:.15rem;padding:.7rem .85rem;border:1.5px solid #e2e8f0;border-radius:12px;cursor:pointer;height:100%;box-sizing:border-box}
.sf-rep b{font-size:.88rem;color:#0f172a}.sf-rep small{font-size:.75rem;color:#64748b}
.sf-rep input:checked+span{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 7%,transparent)}
.sf-rp{display:grid;gap:.6rem;padding:.9rem;border-radius:12px;background:#f8fafc}
.sf-rp[hidden]{display:none}
.sf-every{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem;font-size:.9rem;color:#334155}
.sf-every input[name=rep_n]{width:78px}
.sf-every select{width:auto}
.sf-every input[type=date]{width:auto;flex:1 1 160px}
.sf-prev{margin:0;font-size:.8rem;color:#475569;line-height:1.55}
.sf-prev b{color:#0f172a}
.sf-cal{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:.6rem;max-width:340px}
.sf-cal-h{display:flex;align-items:center;justify-content:space-between;margin-bottom:.4rem}
.sf-cal-h b{font-size:.9rem;text-transform:capitalize}
.sf-cal-h button{border:0;background:#f1f5f9;border-radius:8px;width:34px;height:34px;display:grid;place-items:center;cursor:pointer;color:#334155}
.sf-cal-g{display:grid;grid-template-columns:repeat(7,1fr);gap:3px}
.sf-cal-g .dw{font-size:.68rem;font-weight:700;color:#94a3b8;text-align:center;padding:.2rem 0}
.sf-cal-g button{aspect-ratio:1;border:0;border-radius:8px;background:transparent;font:inherit;font-size:.85rem;color:#0f172a;cursor:pointer;min-height:36px}
.sf-cal-g button:hover{background:#f1f5f9}
.sf-cal-g button.base{box-shadow:inset 0 0 0 2px #0f172a;font-weight:700}
.sf-cal-g button.sel{background:var(--color-primary);color:#fff;font-weight:700}
.sf-cal-g button:disabled{color:#cbd5e1;cursor:default;background:transparent}
.sf-chips{display:flex;flex-wrap:wrap;gap:.35rem}
.sf-chips button{border:0;background:#fff;border:1px solid #e2e8f0;border-radius:999px;padding:.3rem .45rem .3rem .7rem;font:inherit;font-size:.78rem;display:inline-flex;align-items:center;gap:.3rem;cursor:pointer;color:#334155}
.sf-chips button:hover{border-color:#ef4444;color:#b91c1c}
.sf-sw{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:.75rem .9rem;background:#f8fafc;border-radius:12px;cursor:pointer;margin:0;position:relative;text-transform:none;letter-spacing:normal}
.sf-sw b{display:block;font-size:.9rem;color:#0f172a}.sf-sw small{display:block;font-size:.78rem;color:#64748b;font-weight:400;margin-top:.1rem}
.sf-sw input{position:absolute;opacity:0}
.sf-sw i{flex:none;width:44px;height:26px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s}
.sf-sw i::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.sf-sw input:checked+i{background:var(--color-primary)}.sf-sw input:checked+i::after{left:21px}
.sf-sw input:focus-visible+i{outline:2px solid var(--color-primary);outline-offset:2px}
.sf-dep{display:grid;gap:1rem}.sf-dep[hidden]{display:none}
.sf-crits{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:.6rem}
.sf-crit{border:1.5px solid #e2e8f0;border-radius:12px;padding:.7rem .8rem;display:grid;gap:.5rem;background:#fff}
.sf-crit.on{border-color:var(--color-primary);background:color-mix(in srgb,var(--color-primary) 4%,#fff)}
.sf-crit-h{display:flex;gap:.55rem;align-items:flex-start;cursor:pointer;margin:0;text-transform:none;letter-spacing:normal}
.sf-crit-h input{width:18px;height:18px;margin:.1rem 0 0;accent-color:var(--color-primary);flex:none}
.sf-crit-h b{display:block;font-size:.9rem;color:#0f172a}.sf-crit-h small{display:block;font-size:.72rem;color:#64748b}
.sf-crit-b{display:grid;gap:.45rem;padding-left:1.6rem}
.sf-crit:not(.on) .sf-crit-b{display:none}
.sf-crit .sf-chk{font-size:.8rem}
.sf-q{display:grid;gap:.35rem}.sf-q[hidden]{display:none}
.sf-q label{display:flex;align-items:center;justify-content:space-between;gap:.5rem;font-size:.82rem;color:#334155;margin:0;text-transform:none;letter-spacing:normal}
.sf-q input{width:100px;border:1.5px solid #e2e8f0;border-radius:8px;padding:.4rem .5rem;font:inherit;font-size:.85rem}
.sf-q small{font-size:.72rem;color:#94a3b8;line-height:1.4}
.sf-bar{position:sticky;bottom:0;z-index:5;display:flex;justify-content:flex-end;gap:.6rem;padding:.8rem 1rem;background:rgba(255,255,255,.92);backdrop-filter:blur(8px);border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 -6px 20px rgba(15,23,42,.06)}
.sf-err{border-color:#ef4444!important}
@media (max-width:720px){
  .sf-card{padding:1rem;border-radius:14px}
  .sf-2,.sf-seg-row,.sf-rep{grid-template-columns:1fr}
  .sf-3{grid-template-columns:1fr 1fr}.sf-3>:first-child{grid-column:1/-1}
  .sf-bar{margin:0 -.25rem}.sf-bar .btn{flex:1;justify-content:center;min-height:46px}
  .sf-cal{max-width:none}
}
</style>
<script>
(function(){
  var f=document.getElementById('sf'); if(!f) return;
  var $=function(s){return f.querySelector(s)}, $$=function(s){return Array.prototype.slice.call(f.querySelectorAll(s))};
  var show=function(el,on){ if(el) el.hidden=!on; };
  // Couleur : celle du type, sauf si personnalisée
  var cc=$('#sf-cc'), col=$('#sf-color'), help=$('#sf-cc-help');
  function syncColor(){ show(col,cc.checked); show(help,!cc.checked); if(!cc.checked){ var t=$('input[name=type]:checked'); if(t) col.value=t.dataset.color; } }
  cc.addEventListener('change',syncColor); $$('input[name=type]').forEach(function(r){r.addEventListener('change',syncColor);});
  // Jour de fin
  $('#sf-multi').addEventListener('change',function(){ show($('.sf-endday'),this.checked); if(!this.checked) $('input[name=end_day]').value=''; });
  // Inscriptions
  $('#sf-book').addEventListener('change',function(){ show($('#sf-dep'),this.checked); });
  $$('input[name=booking_form]').forEach(function(r){ r.addEventListener('change',function(){ show($('.sf-ext'),$('input[name=booking_form]:checked').value==='external'); }); });
  $$('.sf-crit-h input').forEach(function(c){ c.addEventListener('change',function(){ c.closest('.sf-crit').classList.toggle('on',c.checked); }); });
  $$('.sf-qon').forEach(function(c){ c.addEventListener('change',function(){ show(c.closest('.sf-crit-b').querySelector('.sf-q'),c.checked); }); });
  $('#sf-mm').addEventListener('change',function(){ show($('.sf-mmt'),this.checked); });

  // ── Répétition ──
  var MOIS=['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'], JOURS=['dim.','lun.','mar.','mer.','jeu.','ven.','sam.'];
  var iso=function(d){ return d.getFullYear()+'-'+('0'+(d.getMonth()+1)).slice(-2)+'-'+('0'+d.getDate()).slice(-2); };
  var parse=function(s){ var p=(s||'').split('-'); return p.length===3?new Date(+p[0],+p[1]-1,+p[2]):null; };
  var MC=['janv.','févr.','mars','avr.','mai','juin','juil.','août','sept.','oct.','nov.','déc.'];
  var nice=function(d){ return JOURS[d.getDay()]+' '+d.getDate()+' '+MC[d.getMonth()]; };
  function repMode(){ var m=$('input[name=rep_mode]:checked').value; $$('.sf-rp').forEach(function(p){ show(p,p.dataset.rep===m); }); if(m==='every') every(); if(m==='dates') cal(); }
  $$('input[name=rep_mode]').forEach(function(r){ r.addEventListener('change',repMode); });
  function everyDates(){
    var b=parse($('#sf-day').value), u=parse($('input[name=rep_until]').value), n=Math.max(1,parseInt($('input[name=rep_n]').value,10)||1), unit=$('select[name=rep_unit]').value, out=[];
    if(!b||!u) return null;
    for(var k=1;k<=200;k++){ var d=new Date(b.getFullYear(),b.getMonth()+(unit==='month'?k*n:0),b.getDate()+(unit==='day'?k*n:(unit==='week'?k*n*7:0))); if(d>u) break; out.push(d); }
    return out;
  }
  function every(){
    var p=$('#sf-prev-every'), ds=everyDates();
    if(!$('#sf-day').value){ p.textContent='Choisissez d\'abord le jour du créneau.'; return; }
    if(!ds){ p.textContent='Choisissez jusqu\'à quand.'; return; }
    if(!ds.length){ p.textContent='Aucune date avant la date de fin choisie.'; return; }
    p.innerHTML='<b>'+(ds.length+1)+' créneaux</b> en tout : '+[parse($('#sf-day').value)].concat(ds).slice(0,8).map(nice).join(', ')+(ds.length>7?'… jusqu\'au '+nice(ds[ds.length-1]):'')+'.'+(ds.length>=200?' (200 copies au maximum)':'');
  }
  ['input[name=rep_n]','select[name=rep_unit]','input[name=rep_until]','#sf-day'].forEach(function(s){ $(s).addEventListener('input',function(){ every(); cal(); }); $(s).addEventListener('change',function(){ every(); cal(); }); });
  // Calendrier à cocher
  var picked={}, view=null;
  function cal(){
    var base=parse($('#sf-day').value)||new Date(); if(!view) view=new Date(base.getFullYear(),base.getMonth(),1);
    $('#sf-cal-t').textContent=MOIS[view.getMonth()]+' '+view.getFullYear();
    var g=$('#sf-cal-g'), h=''; ['lun','mar','mer','jeu','ven','sam','dim'].forEach(function(j){ h+='<span class="dw">'+j+'</span>'; });
    var first=(view.getDay()+6)%7, days=new Date(view.getFullYear(),view.getMonth()+1,0).getDate(), today=iso(new Date()), b=$('#sf-day').value;
    for(var i=0;i<first;i++) h+='<span></span>';
    for(var d=1;d<=days;d++){ var k=iso(new Date(view.getFullYear(),view.getMonth(),d)); h+='<button type="button" data-d="'+k+'" class="'+(picked[k]?'sel':'')+(k===b?' base':'')+'"'+(k<today||k===b?' disabled':'')+' aria-pressed="'+(picked[k]?'true':'false')+'">'+d+'</button>'; }
    g.innerHTML=h; chips();
  }
  function chips(){
    var ks=Object.keys(picked).sort(); $('#sf-dates').value=ks.join(',');
    $('#sf-chips').innerHTML=ks.map(function(k){ return '<button type="button" data-rm="'+k+'">'+nice(parse(k))+' <span aria-hidden="true">×</span></button>'; }).join('');
    $('#sf-prev-dates').innerHTML=ks.length?'<b>'+(ks.length+1)+' créneaux</b> en tout (celui-ci + '+ks.length+' copie'+(ks.length>1?'s':'')+').':'Touchez les jours voulus : le créneau y sera recopié, aux mêmes horaires.';
  }
  $('#sf-cal').addEventListener('click',function(e){
    var m=e.target.closest('[data-m]'); if(m){ view=new Date(view.getFullYear(),view.getMonth()+(+m.dataset.m),1); cal(); return; }
    var b=e.target.closest('[data-d]'); if(b&&!b.disabled){ var k=b.dataset.d; if(picked[k]) delete picked[k]; else picked[k]=1; cal(); }
  });
  $('#sf-chips').addEventListener('click',function(e){ var b=e.target.closest('[data-rm]'); if(b){ delete picked[b.dataset.rm]; cal(); } });
  // Vérification avant envoi
  f.addEventListener('submit',function(e){
    var bad=null;
    ['input[name=title]','#sf-day','input[name=start]','input[name=end]'].forEach(function(s){ var el=$(s); el.classList.toggle('sf-err',!el.value); if(!el.value&&!bad) bad=el; });
    var m=$('input[name=rep_mode]:checked').value;
    if(!bad&&m==='every'&&!$('input[name=rep_until]').value){ bad=$('input[name=rep_until]'); bad.classList.add('sf-err'); }
    if(!bad&&m==='dates'&&!$('#sf-dates').value){ bad=$('#sf-cal-g button:not(:disabled)'); }
    if(bad){ e.preventDefault(); bad.scrollIntoView({behavior:'smooth',block:'center'}); try{bad.focus();}catch(x){} }
  });
  syncColor();
})();
</script>
