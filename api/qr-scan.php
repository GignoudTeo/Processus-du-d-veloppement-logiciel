<?php
// API JSON appelée par la borne après lecture du QR code d'un adhérent.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Méthode non autorisée.']);
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input) || !is_string($input['token'] ?? null)) {
    respond(400, ['error' => 'Le QR code est manquant ou invalide.']);
}

try {
    $status = recordQrScan(getDatabaseConnection(), $input['token']);
} catch (PDOException $e) {
    error_log('Scan QR : ' . $e->getMessage());
    respond(503, ['error' => 'Le scan est indisponible pour le moment.']);
}

$responses = [
    'invalid_token'   => [401, ['error' => 'QR code inconnu ou expiré.']],
    'not_eligible'    => [403, ['error' => 'Ce compte ne possède pas de profil adhérent autorisé.']],
    'access_denied'   => [403, ['error' => 'Entrée refusée : pas d\'abonnement, ou en dehors de la plage horaire de l\'abonnement.']],
    'invalid_time'    => [409, ['error' => 'Le scan est antérieur à la dernière entrée enregistrée.']],
    'entry'           => [200, ['status' => 'entry', 'message' => 'Entrée enregistrée.']],
    'exit'            => [200, ['status' => 'exit', 'message' => 'Sortie enregistrée.']],
    'recovered_entry' => [200, [
        'status'  => 'entry',
        'message' => 'La venue précédente a été clôturée après une heure (sortie non badgée). Nouvelle entrée enregistrée.',
    ]],
];

[$code, $body] = $responses[$status];
respond($code, $body);
