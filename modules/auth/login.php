<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Connexion
 */

if (Auth::check()) Helpers::redirect(u('/membre'));

$error  = '';
$return = (string)($_POST['return'] ?? $_GET['return'] ?? '/membre');

$twofa = false;
$info  = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf()) {
        $error = 'Requête invalide. Réessayez.';
    } elseif (isset($_POST['twofa_code'])) {
        // Étape 2 : code reçu par email
        $result = Auth::verifyTwoFa((string)$_POST['twofa_code'], !empty($_POST['trust']));
        if ($result['success']) Helpers::redirect(Helpers::safeReturn($return));
        $error = $result['error'];
        $twofa = empty($result['restart']);
    } elseif (isset($_POST['twofa_resend'])) {
        $st = Auth::twoFaPending();
        $u2 = $st ? Database::one("SELECT * FROM cc_users WHERE id=?", [$st['uid']]) : null;
        if ($u2 && Auth::sendTwoFaCode($u2)) { $info = 'Un nouveau code vient de vous être envoyé (patientez 30 secondes entre deux envois).'; $twofa = true; }
        else $error = 'Impossible de renvoyer le code : reconnectez-vous.';
    } else {
        $result = Auth::login($_POST['email'] ?? '', $_POST['password'] ?? '');
        if ($result['success']) {
            if (!empty($_POST['remember'])) Auth::remember((int)$result['user']['id']);
            Helpers::redirect(Helpers::safeReturn($return));
        } elseif (!empty($result['twofa'])) {
            if (!empty($_POST['remember'])) $_SESSION['twofa']['remember'] = true; // la case suit jusqu'au code
            $twofa = true;
        } else {
            $error = $result['error'];
        }
    }
}
if (isset($_GET['cancel2fa'])) unset($_SESSION['twofa']);
// Messages de la connexion avec Google / Facebook / Discord
if (!empty($_SESSION['oauth_error'])) { $error = (string)$_SESSION['oauth_error']; unset($_SESSION['oauth_error']); }
$info = $info ?? '';
if (!empty($_SESSION['oauth_msg'])) { $info = (string)$_SESSION['oauth_msg']; unset($_SESSION['oauth_msg']); }
// Retour depuis une connexion Google... avec double authentification : le code a déjà été envoyé
if (!$twofa && Auth::twoFaPending() && isset($_GET['return'])) $twofa = true;

$club          = Config::get('club_name', 'Mon Club');
$recaptchaSite = Config::get('recaptcha_site', '');
$pageTitle     = 'Connexion — ' . $club;
ob_start();
?>
<div class="auth-container">
  <div class="auth-card">
    <div class="auth-logo">
      <?php if (Config::get('logo')): ?>
        <img src="<?=asset(Config::get('logo'))?>" alt="<?= Helpers::e($club) ?>" class="auth-club-logo">
      <?php endif; ?>
      <h1 class="auth-title">Connexion</h1>
      <p class="auth-subtitle"><?= Helpers::e($club) ?></p>
    </div>

    <?php if ($error): ?>
      <div class="alert alert-error"><?= Helpers::e($error) ?></div>
    <?php endif; ?>

    <?php if ($_GET['verified'] ?? false): ?>
      <div class="alert alert-success">Email vérifié ! Vous pouvez vous connecter.</div>
    <?php endif; ?>
    <?php if ($_GET['reset'] ?? false): ?>
      <div class="alert alert-success">Mot de passe réinitialisé. Connectez-vous.</div>
    <?php endif; ?>

    <?php if ($info): ?><div class="alert alert-success"><?= Helpers::e($info) ?></div><?php endif; ?>
    <?php if ($twofa && Auth::twoFaPending()): ?>
    <div style="text-align:center;margin-bottom:1rem">
      <div style="display:inline-grid;place-items:center;width:58px;height:58px;border-radius:16px;background:color-mix(in srgb,var(--color-primary,#e3122d) 12%,transparent);color:var(--color-primary,#e3122d);margin-bottom:.6rem"><?= Theme::icon('shield', 28) ?></div>
      <p style="margin:0;color:var(--color-muted)">Un code à 6 chiffres vient d'être envoyé à votre adresse email. Saisissez-le pour terminer la connexion.</p>
    </div>
    <form method="post" id="twofa-form" autocomplete="off">
      <?= Auth::csrfField() ?>
      <input type="hidden" name="return" value="<?= Helpers::e($return) ?>">
      <div class="form-group">
        <label for="twofa_code">Code de connexion</label>
        <input type="text" id="twofa_code" name="twofa_code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus
               autocomplete="one-time-code" placeholder="123456" style="font-size:1.6rem;letter-spacing:.4em;text-align:center">
      </div>
      <div class="form-group checkbox-group">
        <label class="checkbox-label"><input type="checkbox" name="trust" value="1"><span>Faire confiance à cet appareil pendant 30 jours</span></label>
      </div>
      <button type="submit" class="btn-submit">Valider</button>
    </form>
    <form method="post" style="text-align:center;margin-top:.9rem">
      <?= Auth::csrfField() ?><input type="hidden" name="return" value="<?= Helpers::e($return) ?>">
      <button type="submit" name="twofa_resend" value="1" style="background:none;border:0;color:var(--color-primary);cursor:pointer;font:inherit;text-decoration:underline">Renvoyer le code</button>
      <span style="color:var(--color-muted)"> - </span><a href="<?= u('/login?cancel2fa=1') ?>">Annuler</a>
    </form>
    <?php else: ?>
    <form method="post" id="login-form">
      <?= Auth::csrfField() ?>
      <input type="hidden" name="return" value="<?= Helpers::e($return) ?>">

      <div class="form-group">
        <label for="email">Adresse email</label>
        <input type="email" id="email" name="email"
               value="<?= Helpers::e($_POST['email'] ?? '') ?>"
               placeholder="jean.dupont@email.fr"
               required autocomplete="email" autofocus>
      </div>

      <div class="form-group">
        <label for="password">
          Mot de passe
          <a href="<?=u('/forgot-password')?>" style="float:right;font-weight:400;font-size:.8rem;text-transform:none;letter-spacing:0">Mot de passe oublié ?</a>
        </label>
        <div class="input-icon-wrap">
          <input type="password" id="password" name="password"
                 placeholder="Votre mot de passe"
                 required autocomplete="current-password">
          <button type="button" class="toggle-pass" onclick="togglePass('password')" tabindex="-1" aria-label="Afficher le mot de passe"><?= Theme::icon('eye', 16) ?></button>
        </div>
      </div>

      <div class="form-group checkbox-group">
        <label class="checkbox-label">
          <input type="checkbox" name="remember" value="1">
          <span>Se souvenir de moi</span>
        </label>
      </div>

      <button type="submit" class="btn-submit">Se connecter</button>
    </form>
    <?= class_exists('OAuth') ? OAuth::buttons($return) : '' ?>
    <?php endif; ?>

    <?php if (Config::get('allow_register', '1')): ?>
    <p class="auth-switch">
      Pas encore membre ? <a href="<?=u('/register')?>">Créer un compte</a>
    </p>
    <?php endif; ?>
  </div>
</div>

<script>
function togglePass(id) {
  const el = document.getElementById(id);
  el.type = el.type === 'password' ? 'text' : 'password';
}
</script>
<?php
$content = ob_get_clean();
include CC_ROOT . '/templates/layout.php';
