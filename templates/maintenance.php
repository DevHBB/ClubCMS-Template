<?php defined('CC_ROOT') || exit; ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Maintenance — <?php echo htmlspecialchars($club ?? 'ClubCMS'); ?></title>
<?=class_exists('Theme') ? Theme::faviconTags(false) : ''?>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:#0f172a;color:#e2e8f0;min-height:100vh;display:flex;align-items:center;justify-content:center;text-align:center;padding:2rem}
.icon{font-size:4rem;margin-bottom:1.5rem}
h1{font-size:2rem;font-weight:700;margin-bottom:.5rem}
p{color:#94a3b8;font-size:1rem;max-width:420px;line-height:1.6}
</style>
</head>
<body>
<div>
  <div class="icon"><?=Theme::icon('settings',40)?></div>
  <h1>Site en maintenance</h1>
  <p>Nous effectuons une mise à jour. Le site sera de retour très prochainement.<br>Merci de votre compréhension.</p>
</div>
</body>
</html>
