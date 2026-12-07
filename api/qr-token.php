<?php
// API JSON appelée par assets/js/qrcode.js : renvoie un nouveau code d'accès quand l'ancien expire.
// 401 si la session a expiré, 404 si le compte a été supprimé (la page renvoie alors vers la connexion),
// 403 si l'abonnement ne permet plus d'entrer (plage horaire dépassée, arrêt) : la page se recharge et l'explique
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/qrcode.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Envoie la réponse JSON avec son code HTTP et arrête le script
function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

$user = currentUser();
if (!$user) {
    respond(401, ['error' => 'Non connecté']);
}

try {
    $db     = getDatabaseConnection();
    $denied = gymAccessDenial($db, $user['id_compte'], new DateTimeImmutable());
    if ($denied !== null) {
        respond(403, ['error' => $denied]);
    }
    $token = generateAccessToken($db, $user['id_compte']);
} catch (PDOException $e) {
    error_log('API QR code : ' . $e->getMessage());
    respond(500, ['error' => 'Code indisponible pour le moment']);
}

if ($token === null) {
    respond(404, ['error' => 'Compte introuvable']);
}

respond(200, ['token' => $token]);
