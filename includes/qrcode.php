<?php
// Contenu du QR code : <id_compte>:<signature>
// La signature change toutes les QR_VALIDITY secondes et dépend du mot de passe du compte :
// changer de mot de passe rend les anciens QR codes inutilisables.

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/subscriptions.php';

// Raison pour laquelle le compte ne peut pas entrer dans la salle maintenant, ou null s'il peut entrer.
// Seuls les adhérents dépendent de leur abonnement (plage horaire) ; coachs et administrateurs entrent toujours
function gymAccessDenial(PDO $db, int $accountId, DateTimeImmutable $now): ?string
{
    $adherentId = getAdherentIdByAccount($db, $accountId);
    if ($adherentId === null) {
        return null;
    }

    $subscription = getMemberSubscription($db, $adherentId);
    if ($subscription === null) {
        return 'Tu n\'as plus d\'abonnement : l\'accès à la salle n\'est pas possible. Choisis un abonnement depuis ton profil.';
    }
    if (!canEnterGymAt($subscription, $now)) {
        return 'Ton abonnement ' . $subscription['nom'] . ' donne accès à la salle ' . formatAccessHours($subscription)
            . ' : ton QR code sera disponible pendant cette plage horaire.';
    }

    return null;
}

// Hash du mot de passe du compte (il entre dans la signature), ou null si le compte n'existe pas
function getPasswordHash(PDO $db, int $accountId): ?string
{
    $statement = $db->prepare('SELECT mot_de_passe_hash FROM comptes WHERE id_compte = :id');
    $statement->execute(['id' => $accountId]);
    $hash = $statement->fetchColumn();

    return $hash === false ? null : $hash;
}

// Signature HMAC-SHA256 d'un compte pour une tranche de temps ($timeWindow = time() ÷ QR_VALIDITY)
function qrSignature(int $accountId, int $timeWindow, string $passwordHash): string
{
    return hash_hmac('sha256', $accountId . '|' . $timeWindow . '|' . $passwordHash, QR_SECRET);
}

// null si le compte n'existe plus
function generateAccessToken(PDO $db, int $accountId): ?string
{
    $passwordHash = getPasswordHash($db, $accountId);
    if ($passwordHash === null) {
        return null;
    }

    $timeWindow = intdiv(time(), QR_VALIDITY);

    return $accountId . ':' . qrSignature($accountId, $timeWindow, $passwordHash);
}

// Pour la borne d'entrée : renvoie l'id du compte, ou null si le code est faux ou expiré.
// La minute précédente est acceptée aussi, sinon un code affiché juste avant le changement serait refusé.
function verifyAccessToken(PDO $db, string $token): ?int
{
    if (!preg_match('/^(\d+):([0-9a-f]{64})$/', $token, $matches)) {
        return null;
    }

    $accountId    = (int) $matches[1];
    $passwordHash = getPasswordHash($db, $accountId);
    if ($passwordHash === null) {
        return null;
    }

    $timeWindow = intdiv(time(), QR_VALIDITY);
    foreach ([$timeWindow, $timeWindow - 1] as $window) {
        if (hash_equals(qrSignature($accountId, $window, $passwordHash), $matches[2])) {
            return $accountId;
        }
    }

    return null;
}
