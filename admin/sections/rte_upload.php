<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * Envoi d'une image depuis l'éditeur de texte (blocs Paragraphe) — réponse JSON
 */
header('Content-Type: application/json; charset=utf-8');
if (!Auth::isAdmin() || $_SERVER['REQUEST_METHOD'] !== 'POST' || !Auth::verifyCsrf()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Session expirée : rechargez la page.']); exit;
}
$f = $_FILES['image'] ?? null;
if (!$f || empty($f['tmp_name'])) { echo json_encode(['ok' => false, 'error' => 'Aucune image reçue.']); exit; }
// Images classiques uniquement (pas de SVG dans le contenu)
$info = @getimagesize($f['tmp_name']);
if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
    echo json_encode(['ok' => false, 'error' => 'Format non reconnu (JPG, PNG, WEBP ou GIF).']); exit;
}
$up = Helpers::uploadImage($f, CC_ROOT . '/assets/uploads/content', 8);
echo json_encode($up['success']
    ? ['ok' => true, 'url' => asset('assets/uploads/content/' . $up['filename']), 'path' => 'assets/uploads/content/' . $up['filename']]
    : ['ok' => false, 'error' => $up['error'] ?? 'Envoi impossible.']);
exit;
