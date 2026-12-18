<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Administration › Sondages
 * Liste, création / modification (questions et choix), résultats filtrables (qui, dates, réponse donnée),
 * réponses une par une, export tableur, partage (page, bloc, code [sondage:…], iframe).
 */
Auth::require('admin');
Poll::ensure();

$e = fn($s) => Helpers::e((string)$s);
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : (isset($_GET['new']) ? 0 : -1);
$viewId = (int)($_GET['view'] ?? 0);

/** Adresse libre et unique */
$uniqueSlug = function (string $want, int $id): string {
    $base = Helpers::slug($want) ?: 'sondage';
    $base = mb_substr($base, 0, 100);
    $s = $base; $i = 2;
    while (Database::scalar("SELECT COUNT(*) FROM cc_polls WHERE slug=? AND id<>?", [$s, $id])) $s = $base . '-' . $i++;
    return $s;
};
$dt = function (string $v): ?string {
    $v = trim($v);
    if ($v === '') return null;
    $t = strtotime(str_replace('T', ' ', $v));
    return $t ? date('Y-m-d H:i:s', $t) : null;
};

// ── Actions ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Image d'une question ou d'un choix (envoyée tout de suite depuis l'éditeur)
    if (isset($_POST['upload_image'])) {
        if (empty($_FILES['image'])) Helpers::json(['ok' => false, 'error' => 'Aucune image reçue.']);
        $up = Helpers::uploadImage($_FILES['image'], CC_ROOT . '/assets/uploads/polls', 10);
        if (!$up['success']) Helpers::json(['ok' => false, 'error' => $up['error']]);
        $path = 'assets/uploads/polls/' . $up['filename'];
        Helpers::json(['ok' => true, 'path' => $path, 'url' => Poll::img($path)]);
    }
    $pid = (int)($_POST['poll_id'] ?? 0);
    $imgOk = fn($v) => preg_match('~^assets/uploads/polls/[\w.-]+\.(jpe?g|png|gif|webp)$~i', (string)$v) ? (string)$v : null;

    if (isset($_POST['save_poll'])) {
        $title = trim(mb_substr((string)($_POST['title'] ?? ''), 0, 200));
        $qsIn = json_decode((string)($_POST['questions_json'] ?? '[]'), true);
        $qsIn = is_array($qsIn) ? $qsIn : [];
        $clean = [];
        foreach ($qsIn as $q) {
            $label = trim(mb_substr((string)($q['label'] ?? ''), 0, 300));
            if ($label === '') continue;
            $type = isset(Poll::TYPES[$q['type'] ?? '']) ? $q['type'] : 'single';
            $opts = [];
            foreach ((array)($q['options'] ?? []) as $o) {
                $l = trim(mb_substr((string)($o['label'] ?? ''), 0, 200));
                if ($l !== '') $opts[] = ['id' => (int)($o['id'] ?? 0), 'label' => $l, 'image' => $imgOk($o['image'] ?? '')];
            }
            if ($type !== 'text' && count($opts) < 2) { adminFlash('error', 'La question « ' . $label . ' » doit avoir au moins 2 choix.'); Helpers::redirect(u('/admin/polls?' . ($pid ? 'edit=' . $pid : 'new=1'))); }
            $clean[] = ['id' => (int)($q['id'] ?? 0), 'label' => $label, 'help' => trim(mb_substr((string)($q['help'] ?? ''), 0, 300)), 'type' => $type, 'image' => $imgOk($q['image'] ?? ''),
                'required' => !empty($q['required']) ? 1 : 0, 'max_choices' => $type === 'multiple' ? max(0, min(50, (int)($q['max_choices'] ?? 0))) : 0, 'options' => $type === 'text' ? [] : $opts];
        }
        if ($title === '' || !$clean) { adminFlash('error', $title === '' ? 'Donnez un titre au sondage.' : 'Ajoutez au moins une question.'); Helpers::redirect(u('/admin/polls?' . ($pid ? 'edit=' . $pid : 'new=1'))); }

        $starts = $dt((string)($_POST['starts_at'] ?? ''));
        $ends = $dt((string)($_POST['ends_at'] ?? ''));
        if ($starts && $ends && strtotime($ends) <= strtotime($starts)) { adminFlash('error', 'La date de fin doit être après la date de début.'); Helpers::redirect(u('/admin/polls?' . ($pid ? 'edit=' . $pid : 'new=1'))); }
        $data = [
            'title' => $title,
            'description' => trim(mb_substr((string)($_POST['description'] ?? ''), 0, 3000)),
            'audience' => isset(Poll::AUDIENCE[$_POST['audience'] ?? '']) ? $_POST['audience'] : 'all',
            'results_mode' => isset(Poll::RESULTS[$_POST['results_mode'] ?? '']) ? $_POST['results_mode'] : 'after_vote',
            'anonymous' => !empty($_POST['anonymous']) ? 1 : 0,
            'listed' => !empty($_POST['listed']) ? 1 : 0,
            'status' => ($_POST['status'] ?? '') === 'published' ? 'published' : 'draft',
            'starts_at' => $starts, 'ends_at' => $ends,
            'thanks' => trim(mb_substr((string)($_POST['thanks'] ?? ''), 0, 300)) ?: null,
        ];
        $data['slug'] = $uniqueSlug(trim((string)($_POST['slug'] ?? '')) ?: $title, $pid);
        $old = $pid ? Poll::find($pid) : null;
        // Date de fin repoussée dans le futur : le sondage clos à la main reste clos, sinon il rouvre
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            if ($old) {
                $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($data)));
                Database::run("UPDATE cc_polls SET $sets WHERE id=?", array_merge(array_values($data), [$pid]));
            } else {
                $data['created_by'] = Auth::id();
                $pid = (int)Database::insert("INSERT INTO cc_polls (" . implode(',', array_keys($data)) . ") VALUES (" . implode(',', array_fill(0, count($data), '?')) . ")", array_values($data));
            }
            // Questions : modifiées, ajoutées, retirées (les réponses d'une question ou d'un choix retiré partent avec)
            $keepQ = [];
            foreach ($clean as $pos => $q) {
                $qid = $q['id'] && Database::scalar("SELECT 1 FROM cc_poll_questions WHERE id=? AND poll_id=?", [$q['id'], $pid]) ? $q['id'] : 0;
                if ($qid) Database::run("UPDATE cc_poll_questions SET position=?, label=?, help=?, type=?, required=?, max_choices=?, image=? WHERE id=?", [$pos, $q['label'], $q['help'] ?: null, $q['type'], $q['required'], $q['max_choices'], $q['image'], $qid]);
                else $qid = (int)Database::insert("INSERT INTO cc_poll_questions (poll_id, position, label, help, type, required, max_choices, image) VALUES (?,?,?,?,?,?,?,?)", [$pid, $pos, $q['label'], $q['help'] ?: null, $q['type'], $q['required'], $q['max_choices'], $q['image']]);
                $keepQ[] = $qid;
                $keepO = [];
                foreach ($q['options'] as $opos => $o) {
                    $oid = $o['id'] && Database::scalar("SELECT 1 FROM cc_poll_options WHERE id=? AND question_id=?", [$o['id'], $qid]) ? $o['id'] : 0;
                    if ($oid) Database::run("UPDATE cc_poll_options SET position=?, label=?, image=? WHERE id=?", [$opos, $o['label'], $o['image'], $oid]);
                    else $oid = (int)Database::insert("INSERT INTO cc_poll_options (question_id, position, label, image) VALUES (?,?,?,?)", [$qid, $opos, $o['label'], $o['image']]);
                    $keepO[] = $oid;
                }
                $gone = Database::all("SELECT id FROM cc_poll_options WHERE question_id=?" . ($keepO ? " AND id NOT IN (" . implode(',', $keepO) . ")" : ''), [$qid]);
                foreach ($gone as $g) { Database::run("DELETE FROM cc_poll_answers WHERE option_id=?", [(int)$g['id']]); Database::run("DELETE FROM cc_poll_options WHERE id=?", [(int)$g['id']]); }
                if ($q['type'] === 'text') Database::run("DELETE FROM cc_poll_answers WHERE question_id=? AND option_id IS NOT NULL", [$qid]);
                else Database::run("DELETE FROM cc_poll_answers WHERE question_id=? AND option_id IS NULL", [$qid]);
            }
            foreach (Database::all("SELECT id FROM cc_poll_questions WHERE poll_id=? AND id NOT IN (" . implode(',', $keepQ) . ")", [$pid]) as $g) {
                $gid = (int)$g['id'];
                Database::run("DELETE FROM cc_poll_answers WHERE question_id=?", [$gid]);
                Database::run("DELETE FROM cc_poll_options WHERE question_id=?", [$gid]);
                Database::run("DELETE FROM cc_poll_questions WHERE id=?", [$gid]);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Sondage : ' . $ex->getMessage());
            adminFlash('error', 'Enregistrement impossible : ' . $ex->getMessage());
            Helpers::redirect(u('/admin/polls?' . ($old ? 'edit=' . $pid : 'new=1')));
        }
        ActivityLog::log($old ? 'poll_updated' : 'poll_created', 'poll', $pid, ['titre' => $title]);
        adminFlash('success', $data['status'] === 'published' ? 'Sondage enregistré et publié.' : 'Sondage enregistré (brouillon : pas encore visible sur le site).');
        Helpers::redirect(u('/admin/polls?view=' . $pid . '&tab=share'));
    }

    $p = $pid ? Poll::find($pid) : null;
    if (!$p) { adminFlash('error', 'Sondage introuvable.'); Helpers::redirect(u('/admin/polls')); }

    if (isset($_POST['close_now'])) {
        Database::run("UPDATE cc_polls SET closed_at=NOW() WHERE id=?", [$pid]);
        ActivityLog::log('poll_closed', 'poll', $pid, ['titre' => $p['title']]);
        adminFlash('success', 'Sondage terminé : plus personne ne peut répondre.');
    } elseif (isset($_POST['reopen'])) {
        $ends = $p['ends_at'] && strtotime((string)$p['ends_at']) <= time() ? null : $p['ends_at'];
        Database::run("UPDATE cc_polls SET closed_at=NULL, ends_at=?, status='published' WHERE id=?", [$ends, $pid]);
        ActivityLog::log('poll_reopened', 'poll', $pid, ['titre' => $p['title']]);
        adminFlash('success', 'Sondage rouvert' . ($ends ? '' : ' (sans date de fin : ajoutez-en une dans Modifier si besoin)') . '.');
    } elseif (isset($_POST['publish'])) {
        Database::run("UPDATE cc_polls SET status='published' WHERE id=?", [$pid]);
        adminFlash('success', 'Sondage publié.');
    } elseif (isset($_POST['reset_votes'])) {
        $n = Poll::voters($pid);
        Poll::resetVotes($pid);
        ActivityLog::log('poll_reset', 'poll', $pid, ['titre' => $p['title'], 'reponses' => $n]);
        adminFlash('success', $n . ' réponse(s) effacée(s).');
    } elseif (isset($_POST['duplicate'])) {
        $d = $p; unset($d['id'], $d['created_at'], $d['updated_at']);
        $d['title'] = mb_substr('Copie de ' . $p['title'], 0, 200); $d['slug'] = $uniqueSlug($d['title'], 0); $d['status'] = 'draft'; $d['closed_at'] = null; $d['created_by'] = Auth::id();
        $nid = (int)Database::insert("INSERT INTO cc_polls (" . implode(',', array_keys($d)) . ") VALUES (" . implode(',', array_fill(0, count($d), '?')) . ")", array_values($d));
        foreach (Poll::questions($pid) as $q) {
            $nq = (int)Database::insert("INSERT INTO cc_poll_questions (poll_id, position, label, help, type, required, max_choices, image) VALUES (?,?,?,?,?,?,?,?)", [$nid, $q['position'], $q['label'], $q['help'], $q['type'], $q['required'], $q['max_choices'], $q['image'] ?? null]);
            foreach ($q['options'] as $o) Database::run("INSERT INTO cc_poll_options (question_id, position, label, image) VALUES (?,?,?,?)", [$nq, $o['position'], $o['label'], $o['image'] ?? null]);
        }
        adminFlash('success', 'Copie créée (brouillon, sans les réponses).');
        Helpers::redirect(u('/admin/polls?edit=' . $nid));
    } elseif (isset($_POST['delete_poll'])) {
        Poll::delete($pid);
        ActivityLog::log('poll_deleted', 'poll', $pid, ['titre' => $p['title']]);
        adminFlash('success', 'Sondage supprimé avec ses réponses.');
        Helpers::redirect(u('/admin/polls'));
    }
    Helpers::redirect(u('/admin/polls?view=' . $pid));
}

// ── Export tableur des réponses ──
if ($viewId && ($_GET['export'] ?? '') === 'csv') {
    $p = Poll::find($viewId);
    if (!$p) Helpers::redirect(u('/admin/polls'));
    $f = ['who' => $_GET['who'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'opt' => (int)($_GET['opt'] ?? 0)];
    $qs = Poll::questions($viewId);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sondage-' . $p['slug'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($out, array_merge(['Date', 'Participant', 'Email'], array_map(fn($q) => $q['label'], $qs)), ';');
    $off = 0;
    do {
        $rows = Poll::responses($p, $f, 500, $off);
        foreach ($rows as $r) {
            $who = $r['user_id'] ? ($p['anonymous'] ? 'Membre' : trim($r['firstname'] . ' ' . $r['lastname'])) : 'Visiteur';
            $line = [date('d/m/Y H:i', strtotime($r['created_at'])), $who, $r['user_id'] && !$p['anonymous'] ? $r['email'] : ''];
            foreach ($qs as $q) $line[] = implode(' / ', $r['answers'][(int)$q['id']] ?? []);
            fputcsv($out, array_map($cell, $line), ';');
        }
        $off += 500;
    } while (count($rows) === 500);
    fclose($out);
    exit;
}

$pageTitle = 'Sondages';
ob_start();

// ═════════════ Création / modification ═════════════
if ($editId >= 0):
    $p = $editId ? Poll::find($editId) : null;
    if ($editId && !$p) Helpers::redirect(u('/admin/polls'));
    $p = $p ?: ['id' => 0, 'title' => '', 'slug' => '', 'description' => '', 'audience' => 'all', 'results_mode' => 'after_vote', 'anonymous' => 0, 'listed' => 1, 'status' => 'published', 'starts_at' => null, 'ends_at' => null, 'thanks' => ''];
    $qs = $p['id'] ? Poll::questions((int)$p['id']) : [['id' => 0, 'label' => '', 'help' => '', 'type' => 'single', 'required' => 1, 'max_choices' => 0, 'options' => [['id' => 0, 'label' => ''], ['id' => 0, 'label' => '']]]];
    $nVotes = $p['id'] ? Poll::voters((int)$p['id']) : 0;
    $qJson = json_encode(array_map(fn($q) => ['id' => (int)$q['id'], 'label' => $q['label'], 'help' => (string)$q['help'], 'type' => $q['type'], 'required' => (int)$q['required'], 'max_choices' => (int)$q['max_choices'],
        'image' => (string)($q['image'] ?? ''), 'image_url' => Poll::img($q['image'] ?? ''),
        'options' => array_map(fn($o) => ['id' => (int)$o['id'], 'label' => $o['label'], 'image' => (string)($o['image'] ?? ''), 'image_url' => Poll::img($o['image'] ?? '')], $q['options'])], $qs), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $fmt = fn($v) => $v ? date('Y-m-d\TH:i', strtotime((string)$v)) : '';
?>
<div class="page-head"><div><a href="<?=u('/admin/polls' . ($p['id'] ? '?view=' . (int)$p['id'] : ''))?>" class="pa-back"><?=Theme::icon('left', 14)?> <?=$p['id'] ? 'Résultats' : 'Sondages'?></a><h1><?=$p['id'] ? 'Modifier le sondage' : 'Nouveau sondage'?></h1></div></div>
<?php if ($nVotes): ?><div class="pa-warn"><?=Theme::icon('alert', 16)?> Ce sondage a déjà <?=$nVotes?> réponse<?=$nVotes > 1 ? 's' : ''?>. Corriger un texte ne change rien ; retirer un choix ou une question efface les réponses qui y sont liées.</div><?php endif; ?>

<form method="post" id="pa-form" class="pa-edit">
  <?=Auth::csrfField()?>
  <input type="hidden" name="poll_id" value="<?=(int)$p['id']?>">
  <input type="hidden" name="questions_json" id="pa-qjson">
  <div class="pa-cols">
    <div class="pa-main">
      <div class="ac"><div class="ac-body">
        <label class="pa-f"><span>Titre du sondage</span><input type="text" name="title" value="<?=$e($p['title'])?>" required maxlength="200" placeholder="Ex. : Quel jour pour la sortie du printemps ?"></label>
        <label class="pa-f"><span>Présentation <em>(facultatif)</em></span><textarea name="description" rows="3" maxlength="3000" placeholder="Quelques mots pour expliquer le sondage"><?=$e($p['description'])?></textarea></label>
      </div></div>

      <div class="pa-qhead"><h2>Questions</h2><span>Glissez avec les flèches pour changer l'ordre</span></div>
      <div id="pa-qs"></div>
      <button type="button" class="pa-addq" id="pa-addq"><?=Theme::icon('plus', 16)?> Ajouter une question</button>
    </div>

    <aside class="pa-side">
      <div class="ac"><div class="ac-body">
        <div class="pa-f"><span>Visible sur le site</span>
          <div class="pa-seg"><label><input type="radio" name="status" value="published" <?=$p['status'] === 'published' ? 'checked' : ''?>><b>Publié</b></label><label><input type="radio" name="status" value="draft" <?=$p['status'] !== 'published' ? 'checked' : ''?>><b>Brouillon</b></label></div></div>
        <label class="pa-f"><span>Qui peut répondre ?</span><select name="audience"><?php foreach (Poll::AUDIENCE as $k => $l): ?><option value="<?=$k?>" <?=$p['audience'] === $k ? 'selected' : ''?>><?=$e($l)?></option><?php endforeach; ?></select></label>
        <label class="pa-f"><span>Résultats visibles par le public</span><select name="results_mode"><?php foreach (Poll::RESULTS as $k => $l): ?><option value="<?=$k?>" <?=$p['results_mode'] === $k ? 'selected' : ''?>><?=$e($l)?></option><?php endforeach; ?></select></label>
        <label class="pa-f"><span>Début <em>(facultatif)</em></span><input type="datetime-local" name="starts_at" value="<?=$fmt($p['starts_at'])?>"></label>
        <label class="pa-f"><span>Fin (échéance) <em>(facultatif)</em></span><input type="datetime-local" name="ends_at" id="pa-end" value="<?=$fmt($p['ends_at'])?>"></label>
        <div class="pa-quick"><button type="button" data-d="3">3 jours</button><button type="button" data-d="7">1 semaine</button><button type="button" data-d="14">2 semaines</button><button type="button" data-d="30">1 mois</button><button type="button" data-d="0">Sans fin</button></div>
        <label class="pa-sw"><input type="checkbox" name="anonymous" value="1" <?=$p['anonymous'] ? 'checked' : ''?>><i></i><span><b>Réponses anonymes</b><small>Même l'administration ne voit pas qui a répondu quoi</small></span></label>
        <label class="pa-sw"><input type="checkbox" name="listed" value="1" <?=$p['listed'] ? 'checked' : ''?>><i></i><span><b>Dans la page « Sondages »</b><small>Sinon, seulement là où vous l'intégrez</small></span></label>
        <label class="pa-f"><span>Message après la réponse <em>(facultatif)</em></span><input type="text" name="thanks" value="<?=$e($p['thanks'])?>" maxlength="300" placeholder="Merci, votre réponse est enregistrée."></label>
        <label class="pa-f"><span>Adresse de la page</span><span class="pa-slug"><small>/sondage/</small><input type="text" name="slug" value="<?=$e($p['slug'])?>" maxlength="100" placeholder="créée à partir du titre"></span></label>
        <button type="submit" name="save_poll" value="1" class="btn btn-primary pa-save"><?=Theme::icon('save', 16)?> Enregistrer</button>
      </div></div>
    </aside>
  </div>
</form>

<template id="pa-tq">
  <div class="pa-q">
    <div class="pa-qtop"><span class="pa-qn"></span>
      <select class="pa-type"><?php foreach (Poll::TYPES as $k => $l): ?><option value="<?=$k?>"><?=$e($l)?></option><?php endforeach; ?></select>
      <span class="pa-qact"><button type="button" class="pa-ib" data-a="up" aria-label="Monter"><?=Theme::icon('left', 14)?></button><button type="button" class="pa-ib" data-a="down" aria-label="Descendre"><?=Theme::icon('right', 14)?></button><button type="button" class="pa-ib del" data-a="del" aria-label="Supprimer la question"><?=Theme::icon('trash', 14)?></button></span></div>
    <input type="text" class="pa-ql" maxlength="300" placeholder="La question">
    <input type="text" class="pa-qh" maxlength="300" placeholder="Précision sous la question (facultatif)">
    <div class="pa-qimg"></div>
    <div class="pa-opts"></div>
    <button type="button" class="pa-addo"><?=Theme::icon('plus', 14)?> Ajouter un choix</button>
    <div class="pa-qopt"><label class="pa-chk"><input type="checkbox" class="pa-req"> Réponse obligatoire</label><label class="pa-max">Choix au plus <input type="number" class="pa-mx" min="0" max="50" placeholder="illimité"></label></div>
  </div>
</template>

<script>
(function(){
  var data=<?=$qJson?>, box=document.getElementById('pa-qs'), tq=document.getElementById('pa-tq');
  var IMG='<?=str_replace(["\n", "'"], ['', "\\'"], Theme::icon('image', 16))?>', CSRF='<?=$e(Auth::csrfToken())?>', API='<?=$e(u('/admin/polls'))?>';
  /* Zone image : vignette + changer / retirer, envoi immédiat */
  function pic(el, path, url, big){
    el.classList.add('pa-pic'); if(big) el.classList.add('big'); el.dataset.path=path||'';
    /* Un vrai <label> autour du champ fichier : le sélecteur s'ouvre sans script (ordinateur, iPhone, Android) */
    el.innerHTML='<label class="pa-pic-l">'+(url?'<img src="'+url+'" alt="">':'<span class="pa-pic-e">'+IMG+(big?'<b>Ajouter une image</b><small>facultatif</small>':'')+'</span>')
      +'<input type="file" accept="image/*" class="pa-file"></label>'+(url?'<button type="button" class="pa-pic-x" aria-label="Retirer l\'image">&times;</button>':'');
    el.classList.toggle('has',!!url);
  }
  function upload(el, file){
    var f=new FormData(); f.append('csrf_token',CSRF); f.append('upload_image','1'); f.append('image',file);
    el.classList.add('busy');
    fetch(API,{method:'POST',body:f,credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}).then(function(r){ return r.json(); }).then(function(j){
      el.classList.remove('busy'); if(!j.ok){ alert(j.error||'Image refusée.'); return; } pic(el,j.path,j.url,el.classList.contains('big'));
    }).catch(function(){ el.classList.remove('busy'); alert('Envoi impossible, réessayez.'); });
  }
  function opt(o){ var d=document.createElement('div'); d.className='pa-o'; d.innerHTML='<span class="pa-dot"></span><span class="pa-oimg"></span><input type="text" maxlength="200" placeholder="Choix"><button type="button" class="pa-ib del" aria-label="Retirer ce choix"><?=str_replace(["\n", "'"], ['', "\\'"], Theme::icon('close', 13))?></button>'; d.dataset.id=o.id||0; d.querySelector('input[type=text]').value=o.label||''; pic(d.querySelector('.pa-oimg'),o.image,o.image_url,false); return d; }
  function add(q){
    var n=tq.content.firstElementChild.cloneNode(true); n.dataset.id=q.id||0;
    n.querySelector('.pa-type').value=q.type||'single'; n.querySelector('.pa-ql').value=q.label||''; n.querySelector('.pa-qh').value=q.help||'';
    n.querySelector('.pa-req').checked=q.required===undefined?true:!!+q.required; n.querySelector('.pa-mx').value=+q.max_choices||'';
    var os=n.querySelector('.pa-opts'); (q.options&&q.options.length?q.options:[{},{}]).forEach(function(o){ os.appendChild(opt(o)); });
    pic(n.querySelector('.pa-qimg'),q.image,q.image_url,true);
    box.appendChild(n); sync(); return n;
  }
  function sync(){
    box.querySelectorAll('.pa-q').forEach(function(q,i){
      q.querySelector('.pa-qn').textContent='Question '+(i+1);
      var t=q.querySelector('.pa-type').value; q.classList.toggle('is-text',t==='text'); q.classList.toggle('is-multi',t==='multiple');
    });
  }
  data.forEach(add);
  document.getElementById('pa-addq').onclick=function(){ var n=add({}); n.querySelector('.pa-ql').focus(); };
  box.addEventListener('change',function(e){ if(e.target.classList.contains('pa-type')) sync(); });
  box.addEventListener('change',function(e){ if(e.target.type==='file'&&e.target.files[0]) upload(e.target.closest('.pa-pic'),e.target.files[0]); });
  box.addEventListener('click',function(e){
    var pc=e.target.closest('.pa-pic');
    if(pc){ if(e.target.closest('.pa-pic-x')){ e.preventDefault(); pic(pc,'','',pc.classList.contains('big')); } return; }
    var b=e.target.closest('button'); if(!b) return; var q=b.closest('.pa-q');
    if(b.classList.contains('pa-addo')){ var o=opt({}); q.querySelector('.pa-opts').appendChild(o); o.querySelector('input[type=text]').focus(); return; }
    if(b.closest('.pa-o')){ var os=q.querySelectorAll('.pa-o'); if(os.length>2) b.closest('.pa-o').remove(); else { var oo=b.closest('.pa-o'); oo.querySelector('input[type=text]').value=''; pic(oo.querySelector('.pa-oimg'),'','',false); } return; }
    var a=b.dataset.a;
    if(a==='up'&&q.previousElementSibling) box.insertBefore(q,q.previousElementSibling);
    if(a==='down'&&q.nextElementSibling) box.insertBefore(q.nextElementSibling,q);
    if(a==='del'){ if(box.querySelectorAll('.pa-q').length<2){ q.querySelector('.pa-ql').value=''; return; } if(+q.dataset.id&&!confirm('Supprimer cette question et ses réponses ?')) return; q.remove(); }
    sync();
  });
  box.addEventListener('keydown',function(e){ if(e.key==='Enter'&&e.target.closest('.pa-o')){ e.preventDefault(); var q=e.target.closest('.pa-q'), o=opt({}); e.target.closest('.pa-o').after(o); o.querySelector('input[type=text]').focus(); } });
  document.querySelectorAll('.pa-quick button').forEach(function(b){ b.onclick=function(){ var el=document.getElementById('pa-end'), d=+b.dataset.d; if(!d){ el.value=''; return; } var t=new Date(Date.now()+d*864e5); t.setHours(20,0,0,0); el.value=t.getFullYear()+'-'+('0'+(t.getMonth()+1)).slice(-2)+'-'+('0'+t.getDate()).slice(-2)+'T20:00'; }; });
  document.getElementById('pa-form').addEventListener('submit',function(){
    var out=[]; box.querySelectorAll('.pa-q').forEach(function(q){
      out.push({id:+q.dataset.id, label:q.querySelector('.pa-ql').value, help:q.querySelector('.pa-qh').value, type:q.querySelector('.pa-type').value, required:q.querySelector('.pa-req').checked?1:0, max_choices:+q.querySelector('.pa-mx').value||0,
        image:q.querySelector('.pa-qimg').dataset.path||'',
        options:[].map.call(q.querySelectorAll('.pa-o'),function(o){ return {id:+o.dataset.id, label:o.querySelector('input[type=text]').value, image:o.querySelector('.pa-oimg').dataset.path||''}; })});
    });
    document.getElementById('pa-qjson').value=JSON.stringify(out);
  });
})();
</script>

<?php
// ═════════════ Résultats d'un sondage ═════════════
elseif ($viewId):
    $p = Poll::find($viewId);
    if (!$p) Helpers::redirect(u('/admin/polls'));
    $tab = in_array($_GET['tab'] ?? '', ['results', 'answers', 'share'], true) ? $_GET['tab'] : 'results';
    $f = ['who' => in_array($_GET['who'] ?? '', ['members', 'guests'], true) ? $_GET['who'] : '', 'from' => (string)($_GET['from'] ?? ''), 'to' => (string)($_GET['to'] ?? ''),
          'opt' => (int)($_GET['opt'] ?? 0), 'sort' => ($_GET['sort'] ?? '') === 'votes' ? 'votes' : ''];
    $all = Poll::stats($p);
    $s = array_filter([$f['who'], $f['from'], $f['to'], $f['opt']]) ? Poll::stats($p, $f) : ($f['sort'] ? Poll::stats($p, $f) : $all);
    $filtered = (bool)array_filter([$f['who'], $f['from'], $f['to'], $f['opt']]);
    $st = Poll::state($p);
    $qsArr = array_filter(['who' => $f['who'], 'from' => $f['from'], 'to' => $f['to'], 'opt' => $f['opt'] ?: '', 'sort' => $f['sort']]);
    $link = fn(array $over) => u('/admin/polls?' . http_build_query(array_filter(array_merge(['view' => $viewId, 'tab' => $tab], $qsArr, $over), fn($v) => $v !== '' && $v !== null && $v !== 0)));
    $optLabel = '';
    foreach ($all['questions'] as $q) foreach ($q['options'] as $o) if ((int)$o['id'] === $f['opt']) $optLabel = '« ' . $o['label'] . ' » à « ' . $q['label'] . ' »';
?>
<div class="page-head pa-vhead">
  <div><a href="<?=u('/admin/polls')?>" class="pa-back"><?=Theme::icon('left', 14)?> Sondages</a>
    <h1><?=$e($p['title'])?></h1>
    <div class="pa-chips"><span class="pa-st pa-st-<?=$st?>"><?=$e(Poll::stateLabel($st))?></span><span><?=$e(Poll::AUDIENCE[$p['audience']])?></span>
      <?php if ($p['ends_at'] && $st !== 'closed'): ?><span>Fin : <?=$e(Poll::when((string)$p['ends_at']))?></span><?php endif; ?>
      <?php if ($p['anonymous']): ?><span>Anonyme</span><?php endif; ?></div>
  </div>
  <div class="pa-hact">
    <a class="btn btn-ghost btn-sm" href="<?=$e(Poll::url($p))?>" target="_blank" rel="noopener"><?=Theme::icon('eye', 14)?> Voir</a>
    <a class="btn btn-ghost btn-sm" href="<?=u('/admin/polls?edit=' . $viewId)?>"><?=Theme::icon('edit', 14)?> Modifier</a>
    <form method="post"><?=Auth::csrfField()?><input type="hidden" name="poll_id" value="<?=$viewId?>">
      <?php if ($st === 'draft'): ?><button class="btn btn-primary btn-sm" name="publish" value="1"><?=Theme::icon('send', 14)?> Publier</button>
      <?php elseif ($st === 'closed'): ?><button class="btn btn-ghost btn-sm" name="reopen" value="1"><?=Theme::icon('refresh', 14)?> Rouvrir</button>
      <?php else: ?><button class="btn btn-ghost btn-sm" name="close_now" value="1" onclick="return confirm('Terminer le sondage maintenant ? Plus personne ne pourra répondre.')"><?=Theme::icon('stop', 14)?> Terminer maintenant</button><?php endif; ?>
    </form>
  </div>
</div>

<div class="pa-tabs">
  <a href="<?=$e($link(['tab' => 'results']))?>" class="<?=$tab === 'results' ? 'on' : ''?>"><?=Theme::icon('chart', 15)?> Résultats</a>
  <a href="<?=$e($link(['tab' => 'answers']))?>" class="<?=$tab === 'answers' ? 'on' : ''?>"><?=Theme::icon('list', 15)?> Réponses (<?=$all['voters']?>)</a>
  <a href="<?=u('/admin/polls?view=' . $viewId . '&tab=share')?>" class="<?=$tab === 'share' ? 'on' : ''?>"><?=Theme::icon('link', 15)?> Partager / intégrer</a>
</div>

<?php if ($tab !== 'share'): ?>
<div class="pa-kpis">
  <div><b><?=$s['voters']?></b><span>participant<?=$s['voters'] > 1 ? 's' : ''?><?=$filtered ? ' (filtre)' : ''?></span></div>
  <div><b><?=$s['members']?></b><span>membre<?=$s['members'] > 1 ? 's' : ''?> connecté<?=$s['members'] > 1 ? 's' : ''?></span></div>
  <div><b><?=$s['guests']?></b><span>visiteur<?=$s['guests'] > 1 ? 's' : ''?></span></div>
  <div><b><?=$s['last'] ? $e(Helpers::timeAgo($s['last'])) : '—'?></b><span>dernière réponse</span></div>
</div>

<form method="get" action="<?=$e(CC_BASE . '/index.php')?>" class="ac pa-filter">
  <input type="hidden" name="route" value="admin/polls"><input type="hidden" name="view" value="<?=$viewId?>"><input type="hidden" name="tab" value="<?=$e($tab)?>">
  <label><span>Participants</span><select name="who"><option value="">Tous</option><option value="members" <?=$f['who'] === 'members' ? 'selected' : ''?>>Membres connectés</option><option value="guests" <?=$f['who'] === 'guests' ? 'selected' : ''?>>Visiteurs</option></select></label>
  <label><span>Du</span><input type="date" name="from" value="<?=$e($f['from'])?>"></label>
  <label><span>Au</span><input type="date" name="to" value="<?=$e($f['to'])?>"></label>
  <label class="pa-fopt"><span>Seulement ceux qui ont répondu</span><select name="opt"><option value="">— Toutes les réponses —</option>
    <?php foreach ($all['questions'] as $q): if ($q['type'] === 'text') continue; ?><optgroup label="<?=$e(mb_substr($q['label'], 0, 70))?>"><?php foreach ($q['options'] as $o): ?><option value="<?=(int)$o['id']?>" <?=$f['opt'] === (int)$o['id'] ? 'selected' : ''?>><?=$e($o['label'])?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></label>
  <?php if ($tab === 'results'): ?><label><span>Ordre des choix</span><select name="sort"><option value="">Comme dans le sondage</option><option value="votes" <?=$f['sort'] === 'votes' ? 'selected' : ''?>>Du plus voté au moins voté</option></select></label><?php endif; ?>
  <button type="submit" class="btn btn-primary"><?=Theme::icon('search', 15)?> Appliquer</button>
  <?php if ($filtered || $f['sort']): ?><a class="btn btn-ghost" href="<?=u('/admin/polls?view=' . $viewId . '&tab=' . $tab)?>">Effacer</a><?php endif; ?>
</form>
<?php if ($f['opt'] && $optLabel): ?><div class="pa-note">Seulement les personnes qui ont répondu <?=$e($optLabel)?> : comparez ce qu'elles ont choisi ailleurs.</div><?php endif; ?>
<?php endif; ?>

<?php if ($tab === 'results'): ?>
  <?php if (!$all['voters']): ?>
  <div class="ac"><div class="ac-body pa-empty">Pas encore de réponse. <a href="<?=u('/admin/polls?view=' . $viewId . '&tab=share')?>">Partagez le sondage</a> pour recevoir les premières.</div></div>
  <?php else: ?>
  <?php if (count($s['days']) > 1): $mx = max($s['days']); ?>
  <div class="ac"><div class="ac-header"><h2><?=Theme::icon('chart', 16)?> Réponses par jour</h2></div><div class="ac-body"><div class="pa-days">
    <?php foreach ($s['days'] as $d => $n): ?><div class="pa-day"><b><?=$n?></b><i style="height:<?=max(4, round($n * 100 / $mx))?>%"></i><small><?=date('d/m', strtotime($d))?></small></div><?php endforeach; ?>
  </div></div></div>
  <?php endif; ?>
  <?php foreach ($s['questions'] as $i => $q): ?>
  <div class="ac pa-rq">
    <div class="ac-header"><h2><span class="pa-qnum"><?=$i + 1?></span> <?=$e($q['label'])?></h2><span class="pa-qmeta"><?=$e(Poll::TYPES[$q['type']])?> · <?=$q['answered']?> réponse<?=$q['answered'] > 1 ? 's' : ''?><?=$s['voters'] && $q['answered'] < $s['voters'] ? ' sur ' . $s['voters'] : ''?></span></div>
    <div class="ac-body">
    <?php if ($q['type'] === 'text'): ?>
      <?php if (empty($q['texts'])): ?><p class="pa-empty">Aucune réponse écrite.</p><?php else: ?>
      <input type="search" class="pa-tsearch" placeholder="Rechercher dans les réponses">
      <div class="pa-texts"><?php foreach ($q['texts'] as $t): ?><div class="pa-text"><?=nl2br($e($t['text']))?><small><?=$e(date('d/m/Y H:i', strtotime($t['created_at'])))?> · <?=$t['user_id'] ? 'membre' : 'visiteur'?></small></div><?php endforeach; ?></div>
      <?php endif; ?>
    <?php else: ?>
      <?php foreach ($q['stats'] as $o): ?>
      <a class="pa-bar<?=$o['top'] && $o['count'] ? ' top' : ''?><?=$f['opt'] === $o['id'] ? ' sel' : ''?>" href="<?=$e($link(['opt' => $f['opt'] === $o['id'] ? '' : $o['id']]))?>">
        <span class="pa-bt"><span><?php if ($oi = Poll::img($o['image'] ?? '')): ?><img class="pa-th" src="<?=$e($oi)?>" alt=""><?php endif; ?><?=$e($o['label'])?></span><b><?=str_replace('.', ',', (string)$o['pct'])?> %</b></span>
        <span class="pa-bg"><i style="width:<?=$o['pct']?>%"></i></span>
        <small><?=$o['count']?> vote<?=$o['count'] > 1 ? 's' : ''?><?=$q['type'] === 'multiple' ? ' · % des personnes ayant répondu' : ''?></small>
      </a>
      <?php endforeach; ?>
      <p class="pa-hint">Touchez un choix pour ne garder que les personnes qui l'ont choisi.</p>
    <?php endif; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>

<?php elseif ($tab === 'answers'):
    $per = 50; $pg = max(1, (int)($_GET['page'] ?? 1));
    $rows = Poll::responses($p, $f, $per, ($pg - 1) * $per);
    $qs = Poll::questions($viewId);
?>
  <div class="ac">
    <div class="ac-header pa-ah"><h2><?=$s['voters']?> réponse<?=$s['voters'] > 1 ? 's' : ''?></h2>
      <div class="pa-ahb"><a class="btn btn-ghost btn-sm" href="<?=$e(u('/admin/polls?' . http_build_query(array_merge(['view' => $viewId, 'export' => 'csv'], $qsArr))))?>"><?=Theme::icon('download', 14)?> Tableur</a>
      <form method="post" onsubmit="return confirm('Effacer toutes les réponses de ce sondage ? Les questions restent.')"><?=Auth::csrfField()?><input type="hidden" name="poll_id" value="<?=$viewId?>"><button class="btn btn-ghost btn-sm" name="reset_votes" value="1"><?=Theme::icon('trash', 14)?> Effacer les réponses</button></form></div></div>
    <?php if (!$rows): ?><div class="ac-body pa-empty">Aucune réponse<?=$filtered ? ' pour ce filtre' : ''?>.</div>
    <?php else: ?>
    <div class="at-wrap"><table class="at pa-at"><thead><tr><th>Quand</th><th>Qui</th><?php foreach ($qs as $q): ?><th><?=$e(mb_strimwidth($q['label'], 0, 50, '…'))?></th><?php endforeach; ?></tr></thead><tbody>
      <?php foreach ($rows as $r): ?><tr>
        <td data-l="Quand"><?=$e(date('d/m/Y H:i', strtotime($r['created_at'])))?></td>
        <td data-l="Qui"><?=$r['user_id'] ? ($p['anonymous'] ? 'Membre' : '<b>' . $e(trim($r['firstname'] . ' ' . $r['lastname'])) . '</b>') : '<span class="pa-g">Visiteur</span>'?></td>
        <?php foreach ($qs as $q): ?><td data-l="<?=$e(mb_strimwidth($q['label'], 0, 40, '…'))?>"><?=nl2br($e(implode(', ', $r['answers'][(int)$q['id']] ?? ['—'])))?></td><?php endforeach; ?>
      </tr><?php endforeach; ?>
    </tbody></table></div>
    <?php if ($s['voters'] > $per): $np = (int)ceil($s['voters'] / $per); ?>
    <div class="pa-pag"><?php for ($i = 1; $i <= $np; $i++): ?><a href="<?=$e($link(['page' => $i]))?>" class="<?=$i === $pg ? 'on' : ''?>"><?=$i?></a><?php endfor; ?></div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

<?php else: // Partager
    $pageUrl = Poll::absUrl($p);
    $embedUrl = Poll::absUrl($p, true);
    $iframe = '<iframe src="' . $embedUrl . '" title="' . $e($p['title']) . '" style="width:100%;max-width:720px;border:0" height="520" loading="lazy" id="sondage-' . (int)$p['id'] . '"></iframe>'
        . '<script>addEventListener("message",function(e){if(e.data&&e.data.ccPoll){var f=document.getElementById("sondage-' . (int)$p['id'] . '");if(f&&e.source===f.contentWindow)f.style.height=e.data.h+"px";}});</script>';
?>
  <?php if ($st === 'draft'): ?><div class="pa-warn"><?=Theme::icon('alert', 16)?> Brouillon : publiez le sondage pour qu'il s'affiche sur le site.</div><?php endif; ?>
  <div class="pa-share">
    <div class="ac"><div class="ac-body">
      <h3><?=Theme::icon('page', 16)?> Sa propre page</h3>
      <p>Un lien à envoyer (WhatsApp, email, réseaux sociaux) ou à ajouter dans le menu.</p>
      <div class="pa-copy"><input type="text" readonly value="<?=$e($pageUrl)?>"><button type="button" class="btn btn-primary btn-sm" data-copy>Copier</button></div>
      <a href="<?=$e(Poll::url($p))?>" target="_blank" rel="noopener" class="pa-open">Ouvrir la page <?=Theme::icon('external', 13)?></a>
    </div></div>
    <div class="ac"><div class="ac-body">
      <h3><?=Theme::icon('news', 16)?> Dans un article ou une page du site</h3>
      <p>Dans l'éditeur, ajoutez le bloc <b>Sondage</b> (catégorie Interactif) et choisissez ce sondage. Ou écrivez ce code n'importe où dans un texte :</p>
      <div class="pa-copy"><input type="text" readonly value="[sondage:<?=$e($p['slug'])?>]"><button type="button" class="btn btn-primary btn-sm" data-copy>Copier</button></div>
    </div></div>
    <div class="ac pa-wide"><div class="ac-body">
      <h3><?=Theme::icon('link', 16)?> Sur un autre site (iframe)</h3>
      <p>Collez ce code dans un bloc HTML d'un autre site : le sondage s'affiche et s'adapte à la hauteur. Les membres doivent être connectés sur votre site ; un sondage « tout le monde » marche partout.</p>
      <div class="pa-copy pa-code"><textarea readonly rows="4"><?=$e($iframe)?></textarea><button type="button" class="btn btn-primary btn-sm" data-copy>Copier</button></div>
      <p class="pa-small">Aperçu de la version intégrée :</p>
      <iframe src="<?=$e(Poll::url($p, true))?>" style="width:100%;max-width:720px;border:1.5px dashed #e2e8f0;border-radius:14px;background:#fff" height="420" title="Aperçu" id="pa-prev"></iframe>
    </div></div>
  </div>
  <div class="ac pa-danger"><div class="ac-body">
    <form method="post"><?=Auth::csrfField()?><input type="hidden" name="poll_id" value="<?=$viewId?>"><button class="btn btn-ghost btn-sm" name="duplicate" value="1"><?=Theme::icon('template', 14)?> Dupliquer</button></form>
    <form method="post" onsubmit="return confirm('Supprimer définitivement ce sondage et toutes ses réponses ?')"><?=Auth::csrfField()?><input type="hidden" name="poll_id" value="<?=$viewId?>"><button class="btn btn-ghost btn-sm pa-del" name="delete_poll" value="1"><?=Theme::icon('trash', 14)?> Supprimer le sondage</button></form>
  </div></div>
  <script>
  document.querySelectorAll('[data-copy]').forEach(function(b){ b.onclick=function(){ var f=b.parentNode.querySelector('input,textarea'); f.select(); (navigator.clipboard?navigator.clipboard.writeText(f.value):Promise.reject()).catch(function(){ document.execCommand('copy'); }).finally(function(){ b.textContent='Copié'; setTimeout(function(){ b.textContent='Copier'; },1600); }); }; });
  addEventListener('message',function(e){ var f=document.getElementById('pa-prev'); if(f&&e.data&&e.data.ccPoll&&e.source===f.contentWindow) f.style.height=(e.data.h+4)+'px'; });
  </script>
<?php endif; ?>
<script>
document.querySelectorAll('.pa-tsearch').forEach(function(i){ i.oninput=function(){ var v=i.value.toLowerCase(); i.nextElementSibling.querySelectorAll('.pa-text').forEach(function(t){ t.hidden=v&&t.textContent.toLowerCase().indexOf(v)<0; }); }; });
</script>

<?php
// ═════════════ Liste ═════════════
else:
    $polls = Database::all("SELECT p.*, (SELECT COUNT(*) FROM cc_poll_votes v WHERE v.poll_id=p.id) AS votes, (SELECT MAX(created_at) FROM cc_poll_votes v WHERE v.poll_id=p.id) AS last_vote FROM cc_polls p ORDER BY p.id DESC");
?>
<div class="page-head"><div><h1><?=Theme::icon('chart', 18)?> Sondages</h1><p class="pa-sub">Posez une ou plusieurs questions aux membres et aux visiteurs, avec une date de fin, puis suivez les résultats en direct.</p></div>
  <a href="<?=u('/admin/polls?new=1')?>" class="btn btn-primary"><?=Theme::icon('plus', 16)?> Nouveau sondage</a></div>
<?php if (!$polls): ?>
<div class="ac"><div class="ac-body pa-first">
  <span class="pa-fi"><?=Theme::icon('chart', 28)?></span>
  <b>Aucun sondage pour l'instant</b>
  <p>Exemples : choisir la date d'une sortie, le modèle du prochain maillot, l'avis sur une course…</p>
  <a href="<?=u('/admin/polls?new=1')?>" class="btn btn-primary"><?=Theme::icon('plus', 16)?> Créer le premier sondage</a>
</div></div>
<?php else: ?>
<div class="pa-list">
  <?php foreach ($polls as $p): $st = Poll::state($p); ?>
  <a class="pa-card" href="<?=u('/admin/polls?view=' . (int)$p['id'])?>">
    <span class="pa-ctop"><span class="pa-st pa-st-<?=$st?>"><?=$e(Poll::stateLabel($st))?></span><span class="pa-aud"><?=$e(['all' => 'Tout le monde', 'members' => 'Membres', 'guests' => 'Visiteurs'][$p['audience']])?></span></span>
    <b><?=$e($p['title'])?></b>
    <span class="pa-cnum"><strong><?=(int)$p['votes']?></strong> réponse<?=(int)$p['votes'] > 1 ? 's' : ''?><?=$p['last_vote'] ? ' · dernière ' . $e(Helpers::timeAgo($p['last_vote'])) : ''?></span>
    <span class="pa-cend"><?php if ($st === 'open' && $p['ends_at']): ?>Se termine le <?=$e(Poll::when((string)$p['ends_at']))?><?php elseif ($st === 'closed'): ?>Terminé<?php elseif ($st === 'scheduled'): ?>Ouvre le <?=$e(Poll::when((string)$p['starts_at']))?><?php elseif ($st === 'open'): ?>Sans date de fin<?php else: ?>Pas encore publié<?php endif; ?></span>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<style>
.pa-sub{color:#64748b;font-size:.9rem;margin:.25rem 0 0;max-width:680px}
.pa-back{display:inline-flex;align-items:center;gap:.3rem;font-size:.82rem;color:#64748b;text-decoration:none;margin-bottom:.3rem}
.pa-warn{display:flex;gap:.5rem;align-items:flex-start;background:#fffbeb;border:1.5px solid #fde68a;color:#92400e;border-radius:12px;padding:.8rem 1rem;margin:0 0 1rem;font-size:.88rem}
.pa-note{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:12px;padding:.7rem 1rem;margin:0 0 1rem;font-size:.86rem}
.pa-empty{color:#94a3b8;text-align:center;padding:1.5rem}
.pa-first{display:flex;flex-direction:column;align-items:center;text-align:center;gap:.5rem;padding:2.5rem 1rem}
.pa-fi{width:60px;height:60px;border-radius:18px;display:grid;place-items:center;background:color-mix(in srgb,var(--color-primary) 12%,#fff);color:var(--color-primary)}
.pa-first p{color:#64748b;margin:0 0 .5rem;font-size:.9rem}
.pa-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:.9rem}
.pa-card{display:flex;flex-direction:column;gap:.45rem;padding:1.1rem 1.15rem;background:#fff;border:1.5px solid #e2e8f0;border-radius:16px;text-decoration:none;color:#0f172a;transition:border-color .15s,transform .15s,box-shadow .15s}
.pa-card:hover{border-color:var(--color-primary);transform:translateY(-2px);box-shadow:0 14px 30px -20px rgba(15,23,42,.45)}
.pa-card b{font-size:1rem;line-height:1.35}
.pa-ctop{display:flex;justify-content:space-between;align-items:center;gap:.5rem}
.pa-aud{font-size:.74rem;color:#64748b}
.pa-cnum{font-size:.84rem;color:#475569}.pa-cnum strong{font-size:1.15rem;color:#0f172a}
.pa-cend{font-size:.78rem;color:#94a3b8}
.pa-st{display:inline-block;font-size:.72rem;font-weight:700;border-radius:999px;padding:.18rem .6rem;background:#f1f5f9;color:#475569}
.pa-st-open{background:#dcfce7;color:#15803d}.pa-st-scheduled{background:#e0f2fe;color:#0369a1}.pa-st-draft{background:#fef3c7;color:#92400e}
/* Édition */
.pa-cols{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:1.25rem;align-items:start}
.pa-side{position:sticky;top:80px}
.pa-f{display:flex;flex-direction:column;gap:.3rem;margin:0 0 .95rem;font-size:.8rem;font-weight:600;color:#475569;text-transform:none;letter-spacing:normal}
.pa-f em{font-weight:400;color:#94a3b8;font-style:normal}
.pa-f input[type=text],.pa-f input[type=datetime-local],.pa-f textarea,.pa-f select,.pa-q input[type=text],.pa-q select,.pa-q input[type=number]{width:100%;box-sizing:border-box;padding:.6rem .75rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:.92rem;background:#fff;color:#0f172a;min-height:42px}
.pa-f input:focus,.pa-f textarea:focus,.pa-f select:focus,.pa-q input:focus,.pa-q select:focus{outline:none;border-color:var(--color-primary)}
.pa-slug{display:flex;align-items:center;border:1.5px solid #e2e8f0;border-radius:10px;overflow:hidden;background:#f8fafc}.pa-slug small{padding:0 .1rem 0 .65rem;color:#94a3b8;font-weight:500}
.pa-slug input{border:0!important;background:#fff!important;border-radius:0!important}
.pa-seg{display:grid;grid-template-columns:1fr 1fr;background:#f1f5f9;border-radius:12px;padding:3px}
.pa-seg label{margin:0;cursor:pointer}.pa-seg input{position:absolute;opacity:0}
.pa-seg b{display:block;text-align:center;padding:.55rem;border-radius:9px;font-size:.86rem;color:#64748b;transition:.15s}
.pa-seg input:checked+b{background:#fff;color:#0f172a;box-shadow:0 1px 3px rgba(15,23,42,.12)}
.pa-quick{display:flex;flex-wrap:wrap;gap:.35rem;margin:-.5rem 0 1rem}
.pa-quick button{border:1.5px solid #e2e8f0;background:#fff;border-radius:999px;padding:.35rem .7rem;font:600 .75rem/1 inherit;color:#475569;cursor:pointer}
.pa-quick button:hover{border-color:var(--color-primary);color:var(--color-primary)}
.pa-sw{display:flex;align-items:flex-start;gap:.7rem;margin:0 0 .95rem;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:400}
.pa-sw input{position:absolute;opacity:0}
.pa-sw i{flex:none;width:40px;height:24px;border-radius:999px;background:#cbd5e1;position:relative;transition:.2s;margin-top:2px}
.pa-sw i::after{content:'';position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:.2s}
.pa-sw input:checked+i{background:var(--color-primary)}.pa-sw input:checked+i::after{left:19px}
.pa-sw span{display:flex;flex-direction:column;line-height:1.35}.pa-sw b{font-size:.86rem;color:#0f172a}.pa-sw small{font-size:.74rem;color:#64748b}
.pa-save{width:100%;justify-content:center;min-height:46px}
.pa-qhead{display:flex;align-items:baseline;justify-content:space-between;gap:.5rem;margin:1.2rem 0 .6rem}.pa-qhead h2{font-size:1.05rem;margin:0}.pa-qhead span{font-size:.75rem;color:#94a3b8}
.pa-q{background:#fff;border:1.5px solid #e2e8f0;border-radius:16px;padding:1rem;margin:0 0 .8rem;display:grid;gap:.55rem;animation:paIn .25s ease}
.pa-qtop{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap}
.pa-qn{font-weight:800;font-size:.8rem;color:var(--color-primary);text-transform:uppercase;letter-spacing:.04em}
.pa-qtop .pa-type{width:auto;flex:0 1 200px;min-height:36px;padding:.35rem .6rem;font-size:.85rem}
.pa-qact{margin-left:auto;display:flex;gap:.25rem}
.pa-qact .pa-ib:nth-child(1) svg{transform:rotate(90deg)}.pa-qact .pa-ib:nth-child(2) svg{transform:rotate(90deg)}
.pa-ib{width:34px;height:34px;border:1.5px solid #e2e8f0;background:#fff;border-radius:10px;display:grid;place-items:center;color:#475569;cursor:pointer;padding:0}
.pa-ib:hover{border-color:#cbd5e1}.pa-ib.del:hover{border-color:#fca5a5;color:#dc2626}
.pa-ql{font-weight:600}
.pa-qh{font-size:.85rem!important;color:#475569!important}
.pa-opts{display:grid;gap:.4rem}
.pa-o{display:flex;align-items:center;gap:.5rem}
.pa-dot{flex:none;width:16px;height:16px;border:2px solid #cbd5e1;border-radius:50%}
.pa-q.is-multi .pa-dot{border-radius:5px}
.pa-o .pa-ib{width:30px;height:30px;flex:none}
.pa-addo{justify-self:start;border:0;background:none;color:var(--color-primary);font:700 .84rem/1 inherit;display:inline-flex;align-items:center;gap:.3rem;cursor:pointer;padding:.35rem 0}
.pa-qopt{display:flex;flex-wrap:wrap;gap:.6rem 1.2rem;align-items:center;border-top:1px dashed #e2e8f0;padding-top:.6rem;font-size:.82rem;color:#475569}
.pa-chk{display:inline-flex;align-items:center;gap:.4rem;margin:0;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:500}
.pa-max{display:none;align-items:center;gap:.4rem;margin:0;text-transform:none;letter-spacing:normal;font-weight:500}.pa-max input{width:90px!important;min-height:34px!important;padding:.3rem .5rem!important}
.pa-q.is-multi .pa-max{display:inline-flex}
.pa-q.is-text .pa-opts,.pa-q.is-text .pa-addo{display:none}
.pa-pic{position:relative;cursor:pointer;flex:none}
.pa-oimg{width:42px;height:42px;border:1.5px dashed #cbd5e1;border-radius:10px;display:grid;place-items:center;color:#94a3b8;overflow:hidden;background:#f8fafc}
.pa-oimg.has{border-style:solid;border-color:#e2e8f0}
.pa-pic img{width:100%;height:100%;object-fit:cover;display:block}
.pa-pic-x{position:absolute;top:2px;right:2px;width:20px;height:20px;border-radius:50%;border:0;background:rgba(15,23,42,.75);color:#fff;font-size:14px;line-height:1;cursor:pointer;padding:0;display:grid;place-items:center}
.pa-pic.busy{opacity:.5;pointer-events:none}
.pa-pic-e{display:flex;align-items:center;gap:.45rem}
.pa-pic-l{display:flex;align-items:center;justify-content:center;width:100%;height:100%;margin:0;cursor:pointer;text-transform:none;letter-spacing:normal;font-weight:inherit;color:inherit;padding:0 .8rem;box-sizing:border-box}
.pa-oimg .pa-pic-l,.pa-pic.has .pa-pic-l{padding:0}
.pa-file{position:absolute;width:1px;height:1px;opacity:0;overflow:hidden;pointer-events:none}
.pa-qimg{display:flex;align-items:center;justify-content:center;border:1.5px dashed #cbd5e1;border-radius:12px;background:#f8fafc;color:#64748b;min-height:46px;max-width:360px}
.pa-qimg .pa-pic-e b{font-size:.84rem}.pa-qimg .pa-pic-e small{font-size:.72rem;color:#94a3b8}
.pa-qimg.has{border-style:solid;border-color:#e2e8f0;height:160px;overflow:hidden}
.pa-qimg:hover,.pa-oimg:hover{border-color:var(--color-primary);color:var(--color-primary)}
.pa-th{width:28px;height:28px;border-radius:7px;object-fit:cover;margin-right:.5rem;vertical-align:middle}
.pa-bt>span{display:flex;align-items:center}
.pa-addq{width:100%;border:2px dashed #cbd5e1;background:#f8fafc;border-radius:16px;padding:1rem;font:700 .92rem/1 inherit;color:#475569;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:.4rem;transition:.15s}
.pa-addq:hover{border-color:var(--color-primary);color:var(--color-primary);background:#fff}
/* Résultats */
.pa-vhead{align-items:flex-start}
.pa-chips{display:flex;flex-wrap:wrap;gap:.35rem .8rem;align-items:center;font-size:.8rem;color:#64748b;margin-top:.35rem}
.pa-hact{display:flex;gap:.4rem;flex-wrap:wrap;align-items:center}.pa-hact form{margin:0}
.pa-tabs{display:flex;gap:.4rem;flex-wrap:wrap;margin:0 0 1rem}
.pa-tabs a{display:inline-flex;align-items:center;gap:.4rem;padding:.55rem .95rem;border:1.5px solid #e2e8f0;border-radius:999px;background:#fff;color:#334155;text-decoration:none;font-weight:600;font-size:.86rem}
.pa-tabs a.on{background:var(--color-primary);border-color:var(--color-primary);color:#fff}
.pa-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:.8rem;margin:0 0 1rem}
.pa-kpis div{background:#fff;border:1.5px solid #e2e8f0;border-radius:14px;padding:.9rem 1rem;display:flex;flex-direction:column;gap:.15rem}
.pa-kpis b{font-size:1.35rem;color:#0f172a}.pa-kpis span{font-size:.76rem;color:#64748b}
.pa-filter{display:flex;flex-wrap:wrap;gap:.7rem;align-items:flex-end;padding:1rem;margin-bottom:1rem}
.pa-filter label{display:flex;flex-direction:column;gap:.25rem;font-size:.74rem;font-weight:600;color:#64748b;margin:0;text-transform:none;letter-spacing:normal}
.pa-filter select,.pa-filter input{padding:.5rem .65rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:.88rem;min-height:42px;background:#fff}
.pa-fopt{flex:1 1 220px}.pa-fopt select{width:100%}
.pa-days{display:flex;align-items:flex-end;gap:4px;height:130px;overflow-x:auto;padding-top:1rem}
.pa-day{flex:1 0 24px;max-width:46px;height:100%;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:3px}
.pa-day i{display:block;width:100%;background:color-mix(in srgb,var(--color-primary) 70%,#fff);border-radius:6px 6px 2px 2px;animation:paGrow .7s cubic-bezier(.2,.8,.2,1);transform-origin:bottom}
.pa-day b{font-size:.68rem;color:#475569}.pa-day small{font-size:.62rem;color:#94a3b8;white-space:nowrap}
.pa-rq .ac-header{flex-wrap:wrap;gap:.3rem .8rem}
.pa-rq h2{display:flex;align-items:center;gap:.5rem}
.pa-qnum{flex:none;width:24px;height:24px;border-radius:50%;display:grid;place-items:center;background:var(--color-primary);color:#fff;font-size:.74rem}
.pa-qmeta{font-size:.78rem;color:#64748b}
.pa-bar{display:block;text-decoration:none;color:#0f172a;padding:.55rem .6rem;margin:0 -.6rem .2rem;border-radius:12px;transition:background .15s}
.pa-bar:hover{background:#f8fafc}.pa-bar.sel{background:color-mix(in srgb,var(--color-primary) 8%,#fff);outline:1.5px solid var(--color-primary)}
.pa-bt{display:flex;justify-content:space-between;gap:.8rem;font-size:.9rem;margin-bottom:.3rem}.pa-bt b{flex:none}
.pa-bg{display:block;height:14px;border-radius:999px;background:#f1f5f9;overflow:hidden}
.pa-bg i{display:block;height:100%;border-radius:inherit;background:color-mix(in srgb,var(--color-primary) 40%,#cbd5e1);animation:paBar .9s cubic-bezier(.2,.8,.2,1);transform-origin:left}
.pa-bar.top .pa-bg i{background:var(--color-primary)}.pa-bar.top .pa-bt b{color:var(--color-primary)}
.pa-bar small{font-size:.74rem;color:#94a3b8}
.pa-hint{font-size:.75rem;color:#94a3b8;margin:.4rem 0 0}
.pa-tsearch{width:100%;box-sizing:border-box;padding:.55rem .75rem;border:1.5px solid #e2e8f0;border-radius:10px;font:inherit;font-size:.88rem;margin-bottom:.6rem}
.pa-texts{display:grid;gap:.45rem;max-height:420px;overflow:auto}
.pa-text{background:#f8fafc;border-radius:12px;padding:.65rem .8rem;font-size:.9rem;line-height:1.5;color:#1e293b}
.pa-text small{display:block;font-size:.72rem;color:#94a3b8;margin-top:.25rem}.pa-text[hidden]{display:none}
.pa-ah{display:flex;justify-content:space-between;align-items:center;gap:.6rem;flex-wrap:wrap}.pa-ahb{display:flex;gap:.4rem;flex-wrap:wrap}.pa-ahb form{margin:0}
.pa-at td{vertical-align:top;font-size:.86rem}.pa-g{color:#94a3b8}
.pa-pag{display:flex;gap:.3rem;flex-wrap:wrap;padding:1rem}.pa-pag a{min-width:34px;height:34px;display:grid;place-items:center;border:1.5px solid #e2e8f0;border-radius:10px;text-decoration:none;color:#334155;font-size:.85rem}.pa-pag a.on{background:var(--color-primary);border-color:var(--color-primary);color:#fff}
/* Partager */
.pa-share{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.pa-wide{grid-column:1/-1}
.pa-share h3{display:flex;align-items:center;gap:.45rem;font-size:.98rem;margin:0 0 .35rem}
.pa-share p{color:#64748b;font-size:.86rem;line-height:1.5;margin:0 0 .75rem}
.pa-copy{display:flex;gap:.5rem;align-items:stretch}
.pa-copy input,.pa-copy textarea{flex:1;min-width:0;padding:.55rem .7rem;border:1.5px solid #e2e8f0;border-radius:10px;font:500 .85rem/1.4 ui-monospace,Menlo,monospace;background:#f8fafc;color:#0f172a}
.pa-code{align-items:flex-start}.pa-code textarea{resize:vertical}
.pa-open{display:inline-flex;align-items:center;gap:.3rem;font-size:.82rem;margin-top:.6rem;color:var(--color-primary);font-weight:600;text-decoration:none}
.pa-small{font-size:.78rem!important;margin:1rem 0 .4rem!important}
.pa-danger{margin-top:1rem}.pa-danger .ac-body{display:flex;gap:.5rem;flex-wrap:wrap;justify-content:flex-end}.pa-danger form{margin:0}.pa-del{color:#dc2626!important}
@keyframes paBar{from{transform:scaleX(0)}}@keyframes paGrow{from{transform:scaleY(0)}}@keyframes paIn{from{opacity:0;transform:translateY(6px)}}
@media (max-width:980px){.pa-cols{grid-template-columns:1fr}.pa-side{position:static}.pa-share{grid-template-columns:1fr}}
@media (max-width:700px){
  .pa-kpis{grid-template-columns:1fr 1fr}
  .pa-at thead{display:none}.pa-at tr{display:block;padding:.75rem;border-bottom:1px solid #e2e8f0}
  .pa-at td{display:flex;gap:.6rem;border:0!important;padding:.2rem 0!important}.pa-at td::before{content:attr(data-l);flex:0 0 38%;color:#94a3b8;font-size:.76rem}
  .pa-filter label{flex:1 1 140px}.pa-filter select,.pa-filter input{width:100%}
}
@media (prefers-reduced-motion:reduce){.pa-bg i,.pa-day i,.pa-q{animation:none}}
</style>
<?php
$content = ob_get_clean();
include CC_ROOT . '/admin/layout.php';
