<?php
// Occupation en temps réel de la salle de sport, réservée aux adhérents connectés.
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respondOccupancy(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respondOccupancy(405, ['error' => 'Méthode non autorisée.']);
}

$user = currentUser();
if (!$user || $user['role'] !== 'adherent') {
    respondOccupancy(403, ['error' => 'Cette information est réservée aux adhérents.']);
}

try {
    $db = getDatabaseConnection();
    $statement = $db->prepare('SELECT 1 FROM adherents WHERE id_compte = :account_id');
    $statement->execute(['account_id' => $user['id_compte']]);
    if (!$statement->fetchColumn()) {
        respondOccupancy(403, ['error' => 'Un profil adhérent est nécessaire.']);
    }

    respondOccupancy(200, getGymOccupancy($db));
} catch (PDOException $e) {
    error_log('Occupation de la salle : ' . $e->getMessage());
    respondOccupancy(503, ['error' => 'L’occupation de la salle est indisponible pour le moment.']);
}
