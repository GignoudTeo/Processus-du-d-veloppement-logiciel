<?php
// Abonnements Basic, Plus et Premium (US30, US31, US32). Aucun paiement n'est géré.
// Chaque abonnement (table abonnements) donne :
//   - seances_coach_par_mois : séances avec coach par mois (NULL = illimitées), vérifié à l'inscription
//   - heure_debut / heure_fin : plage horaire d'accès à la salle (heure de Paris), pour le QR code et les séances
//   - priorite_liste_attente : plus elle est grande, plus l'adhérent passe devant dans les listes d'attente
// adherents.id_abonnement vaut NULL quand l'administrateur a accepté l'arrêt de l'abonnement : plus aucun avantage.
require_once __DIR__ . '/planning.php';
require_once __DIR__ . '/reservations.php';

// Abonnement donné à un nouvel adhérent qui n'en a pas choisi (comptes créés hors du formulaire d'inscription)
const DEFAULT_SUBSCRIPTION_CODE = 'basic';
const SUBSCRIPTION_TEXT_MAX     = 1000;
const STOP_REQUEST_STATUSES     = ['en_attente', 'acceptee', 'refusee'];
// Motif des désinscriptions faites automatiquement quand l'arrêt est accepté
const SUBSCRIPTION_STOP_REASON = 'Arrêt de l\'abonnement';

// Les 3 abonnements, du moins au plus avantageux
function getSubscriptions(PDO $db): array
{
    return $db->query(
        'SELECT id_abonnement, code, nom, description, seances_coach_par_mois, heure_debut, heure_fin, priorite_liste_attente
         FROM abonnements
         ORDER BY priorite_liste_attente, id_abonnement'
    )->fetchAll(PDO::FETCH_ASSOC);
}

function getSubscription(PDO $db, int $subscriptionId): ?array
{
    $statement = $db->prepare(
        'SELECT id_abonnement, code, nom, description, seances_coach_par_mois, heure_debut, heure_fin, priorite_liste_attente
         FROM abonnements WHERE id_abonnement = :id'
    );
    $statement->execute(['id' => $subscriptionId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Abonnement actuel de l'adhérent, avec 'date_debut_abonnement', ou null s'il n'en a plus
function getMemberSubscription(PDO $db, int $adherentId): ?array
{
    $statement = $db->prepare(
        'SELECT ab.id_abonnement, ab.code, ab.nom, ab.description, ab.seances_coach_par_mois,
                ab.heure_debut, ab.heure_fin, ab.priorite_liste_attente, a.date_debut_abonnement
         FROM adherents a
         INNER JOIN abonnements ab ON ab.id_abonnement = a.id_abonnement
         WHERE a.id_adherent = :id'
    );
    $statement->execute(['id' => $adherentId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---------- Affichage des avantages ----------

// « 2 séances par mois », « Illimitées »
function formatCoachSessions(array $subscription): string
{
    $limit = $subscription['seances_coach_par_mois'];
    if ($limit === null) {
        return 'Illimitées';
    }

    return (int) $limit . ' séance' . ((int) $limit > 1 ? 's' : '') . ' par mois';
}

// « 9 h – 17 h », « 24 h/24 »
function formatAccessHours(array $subscription): string
{
    $start = (int) $subscription['heure_debut'];
    $end   = (int) $subscription['heure_fin'];

    return $start === 0 && $end === 24 ? '24 h/24, 7 j/7' : "{$start} h – {$end} h, 7 j/7";
}

function formatWaitingListPriority(array $subscription): string
{
    return match ((int) $subscription['priorite_liste_attente']) {
        1       => 'Normale',
        2       => 'Prioritaire',
        default => 'Maximale (passe en premier)',
    };
}

// ---------- Application des avantages ----------

// Minutes depuis minuit (heure de Paris) du début et de la fin du créneau, la fin comptée depuis le jour du début
function minutesOfDay(DateTimeInterface $start, DateTimeInterface $end): array
{
    $local    = DateTimeImmutable::createFromInterface($start)->setTimezone(new DateTimeZone(PLANNING_TIMEZONE));
    $midnight = $local->setTime(0, 0);

    return [
        intdiv($local->getTimestamp() - $midnight->getTimestamp(), 60),
        intdiv($end->getTimestamp() - $midnight->getTimestamp(), 60),
    ];
}

// Le créneau [début, fin] tient-il dans la plage horaire de l'abonnement ?
function isWithinAccessHours(array $subscription, DateTimeInterface $start, DateTimeInterface $end): bool
{
    [$from, $to] = minutesOfDay($start, $end);

    return $from >= (int) $subscription['heure_debut'] * 60 && $to <= (int) $subscription['heure_fin'] * 60;
}

// Entrée dans la salle (QR code) : l'heure actuelle doit être dans la plage horaire
function canEnterGymAt(array $subscription, DateTimeInterface $now): bool
{
    [$minute] = minutesOfDay($now, $now);

    return $minute >= (int) $subscription['heure_debut'] * 60 && $minute < (int) $subscription['heure_fin'] * 60;
}

// Séances avec coach déjà prises dans le mois (heure de Paris) de cette date, sans compter $exceptCourseId.
// Comptent : demandes en attente, inscriptions validées et listes d'attente
function countCoachSessionsInMonth(PDO $db, int $adherentId, DateTimeInterface $date, int $exceptCourseId = 0): int
{
    $monthStart = DateTimeImmutable::createFromInterface($date)
        ->setTimezone(new DateTimeZone(PLANNING_TIMEZONE))
        ->modify('first day of this month')
        ->setTime(0, 0);

    $placeholders = implode(', ', array_fill(0, count(BOOKING_ACTIVE_STATUSES), '?'));
    $statement    = $db->prepare(
        "SELECT COUNT(*) FROM reservations r
         INNER JOIN cours c ON c.id_cours = r.id_cours
         WHERE r.id_adherent = ? AND r.statut IN ($placeholders) AND c.id_cours <> ?
           AND c.date_debut >= ? AND c.date_debut < ?"
    );
    $statement->execute([
        $adherentId,
        ...BOOKING_ACTIVE_STATUSES,
        $exceptCourseId,
        toUtcString($monthStart),
        toUtcString($monthStart->modify('+1 month')),
    ]);

    return (int) $statement->fetchColumn();
}

// Séances avec coach du mois de $date (heure de Paris), pour le profil (US33).
// Renvoie ['mois' => 'décembre', 'limite' => int|null, 'prises' => int, 'restantes' => int|null] : limite et restantes
// valent null pour un abonnement illimité, et 0 sans abonnement. Le compte est recalculé à chaque fois :
// il suit tout de suite une inscription, un refus, une désinscription ou un changement d'abonnement.
function getRemainingCoachSessions(PDO $db, int $adherentId, DateTimeImmutable $date): array
{
    $subscription = getMemberSubscription($db, $adherentId);
    $taken        = countCoachSessionsInMonth($db, $adherentId, $date);
    $limit        = $subscription === null ? 0 : $subscription['seances_coach_par_mois'];
    $month        = MONTH_NAMES[(int) $date->setTimezone(new DateTimeZone(PLANNING_TIMEZONE))->format('n') - 1];

    return [
        'mois'      => $month,
        'limite'    => $limit === null ? null : (int) $limit,
        'prises'    => $taken,
        'restantes' => $limit === null ? null : max(0, (int) $limit - $taken),
    ];
}

// « 1 sur 2 », « Illimitées »
function formatRemainingCoachSessions(array $remaining): string
{
    if ($remaining['limite'] === null) {
        return 'Illimitées';
    }

    return $remaining['restantes'] . ' sur ' . $remaining['limite'];
}

// Vérifie que l'abonnement permet de s'inscrire à cette séance.
// Renvoie null si c'est possible, sinon ['status' => 'no_subscription', 'outside_hours' ou 'quota_reached', 'subscription' => ...]
function checkSubscriptionForCourse(PDO $db, int $adherentId, int $courseId, DateTimeImmutable $start, DateTimeImmutable $end): ?array
{
    $subscription = getMemberSubscription($db, $adherentId);
    if ($subscription === null) {
        return ['status' => 'no_subscription', 'subscription' => null];
    }
    if (!isWithinAccessHours($subscription, $start, $end)) {
        return ['status' => 'outside_hours', 'subscription' => $subscription];
    }

    $limit = $subscription['seances_coach_par_mois'];
    if ($limit !== null && countCoachSessionsInMonth($db, $adherentId, $start, $courseId) >= (int) $limit) {
        return ['status' => 'quota_reached', 'subscription' => $subscription];
    }

    return null;
}

// Expression SQL : priorité en liste d'attente de l'adhérent de la réservation $alias (0 sans abonnement)
function waitingListPrioritySql(string $alias): string
{
    return "COALESCE((SELECT ab.priorite_liste_attente FROM adherents ad
                      INNER JOIN abonnements ab ON ab.id_abonnement = ad.id_abonnement
                      WHERE ad.id_adherent = $alias.id_adherent), 0)";
}

// ---------- Changement d'abonnement (US31) ----------

// Enregistre un changement dans l'historique : type 'souscription', 'changement' ou 'arret'
function logSubscriptionChange(PDO $db, int $adherentId, ?int $oldId, ?int $newId, string $type, DateTimeImmutable $now): void
{
    $db->prepare(
        'INSERT INTO changements_abonnement (id_adherent, ancien_abonnement, nouvel_abonnement, type, date_changement)
         VALUES (:adherent, :ancien, :nouveau, :type, :date)'
    )->execute([
        'adherent' => $adherentId,
        'ancien'   => $oldId,
        'nouveau'  => $newId,
        'type'     => $type,
        'date'     => toUtcString($now),
    ]);
}

// Choix de l'abonnement dans le formulaire d'inscription (champ 'abonnement' = id_abonnement), obligatoire.
// $subscriptions : getSubscriptions(). Renvoie [id_abonnement ou null, message d'erreur ou null]
function validateSubscriptionChoice(array $input, array $subscriptions): array
{
    $choice = filter_var($input['abonnement'] ?? null, FILTER_VALIDATE_INT);
    if ($choice === false || !in_array($choice, array_map('intval', array_column($subscriptions, 'id_abonnement')), true)) {
        return [null, 'Choisis ton abonnement.'];
    }

    return [$choice, null];
}

// Donne au nouvel adhérent l'abonnement choisi à l'inscription, ou Basic s'il n'en a pas choisi.
// À appeler dans la transaction de création du compte
function assignInitialSubscription(PDO $db, int $adherentId, ?int $subscriptionId, DateTimeImmutable $now): void
{
    if ($subscriptionId === null) {
        $statement = $db->prepare('SELECT id_abonnement FROM abonnements WHERE code = :code');
        $statement->execute(['code' => DEFAULT_SUBSCRIPTION_CODE]);
        $subscriptionId = $statement->fetchColumn();
        if ($subscriptionId === false) {
            return;
        }
    }

    $db->prepare('UPDATE adherents SET id_abonnement = :abonnement, date_debut_abonnement = :date WHERE id_adherent = :id')
        ->execute(['abonnement' => (int) $subscriptionId, 'date' => toUtcString($now), 'id' => $adherentId]);
    logSubscriptionChange($db, $adherentId, null, (int) $subscriptionId, 'souscription', $now);
}

// Passe l'adhérent à un autre abonnement, tout de suite (pas de paiement).
// Sans abonnement (arrêt accepté), il peut en reprendre un.
// Renvoie 'changed', 'subscribed' (il n'en avait plus), 'same' ou 'not_found'
function changeSubscription(PDO $db, int $adherentId, int $subscriptionId, DateTimeImmutable $now): string
{
    if (getSubscription($db, $subscriptionId) === null) {
        return 'not_found';
    }

    $current   = getMemberSubscription($db, $adherentId);
    $currentId = $current ? (int) $current['id_abonnement'] : null;
    if ($currentId === $subscriptionId) {
        return 'same';
    }

    $db->beginTransaction();
    try {
        $db->prepare('UPDATE adherents SET id_abonnement = :abonnement, date_debut_abonnement = :date WHERE id_adherent = :id')
            ->execute(['abonnement' => $subscriptionId, 'date' => toUtcString($now), 'id' => $adherentId]);
        logSubscriptionChange($db, $adherentId, $currentId, $subscriptionId, $currentId === null ? 'souscription' : 'changement', $now);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }

    return $currentId === null ? 'subscribed' : 'changed';
}

// ---------- Demande d'arrêt (US32) ----------

// Envoie une demande d'arrêt à l'admin (motif facultatif).
// Renvoie 'requested', 'no_subscription', 'already_pending' ou 'too_long'
function requestSubscriptionStop(PDO $db, int $adherentId, string $reason, DateTimeImmutable $now): string
{
    $reason = trim($reason);
    if (mb_strlen($reason) > SUBSCRIPTION_TEXT_MAX) {
        return 'too_long';
    }

    $subscription = getMemberSubscription($db, $adherentId);
    if ($subscription === null) {
        return 'no_subscription';
    }
    if (getPendingStopRequest($db, $adherentId) !== null) {
        return 'already_pending';
    }

    try {
        $db->prepare(
            "INSERT INTO demandes_arret_abonnement (id_adherent, id_abonnement, motif, statut, date_demande)
             VALUES (:adherent, :abonnement, :motif, 'en_attente', :date)"
        )->execute([
            'adherent'   => $adherentId,
            'abonnement' => (int) $subscription['id_abonnement'],
            'motif'      => $reason === '' ? null : $reason,
            'date'       => toUtcString($now),
        ]);
    } catch (PDOException $e) {
        // L'index unique refuse une deuxième demande en attente (double clic)
        if (in_array($e->getCode(), ['23505', '23000'], true)) {
            return 'already_pending';
        }
        throw $e;
    }

    return 'requested';
}

function getPendingStopRequest(PDO $db, int $adherentId): ?array
{
    $statement = $db->prepare(
        "SELECT * FROM demandes_arret_abonnement WHERE id_adherent = :id AND statut = 'en_attente'"
    );
    $statement->execute(['id' => $adherentId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Dernière demande de l'adhérent (en attente ou traitée), pour afficher la réponse de l'admin sur son profil
function getLatestStopRequest(PDO $db, int $adherentId): ?array
{
    $statement = $db->prepare(
        'SELECT d.*, ab.nom AS nom_abonnement
         FROM demandes_arret_abonnement d
         LEFT JOIN abonnements ab ON ab.id_abonnement = d.id_abonnement
         WHERE d.id_adherent = :id
         ORDER BY d.date_demande DESC, d.id_demande DESC
         LIMIT 1'
    );
    $statement->execute(['id' => $adherentId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

function getStopRequest(PDO $db, int $requestId): ?array
{
    $statement = $db->prepare('SELECT * FROM demandes_arret_abonnement WHERE id_demande = :id');
    $statement->execute(['id' => $requestId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Adhérent concerné par la demande, pour lui envoyer la décision : ['prenom', 'email', 'nom_abonnement'], ou null
function getStopRequestMember(PDO $db, int $requestId): ?array
{
    $statement = $db->prepare(
        'SELECT a.prenom, cpt.email, ab.nom AS nom_abonnement
         FROM demandes_arret_abonnement d
         INNER JOIN adherents a ON a.id_adherent = d.id_adherent
         INNER JOIN comptes cpt ON cpt.id_compte = a.id_compte
         LEFT JOIN abonnements ab ON ab.id_abonnement = d.id_abonnement
         WHERE d.id_demande = :id'
    );
    $statement->execute(['id' => $requestId]);

    return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Demandes pour la page admin, avec le nom de l'adhérent et de l'abonnement.
// $status : 'en_attente' (plus anciennes d'abord) ou null pour les demandes traitées (plus récentes d'abord)
function getStopRequests(PDO $db, ?string $status = 'en_attente'): array
{
    $where = $status === null ? "d.statut <> 'en_attente'" : 'd.statut = :statut';
    $order = $status === null ? 'd.date_traitement DESC, d.id_demande DESC' : 'd.date_demande, d.id_demande';

    $statement = $db->prepare(
        "SELECT d.id_demande, d.id_adherent, d.motif, d.statut, d.reponse, d.date_demande, d.date_traitement,
                a.prenom, a.nom, cpt.email, ab.nom AS nom_abonnement
         FROM demandes_arret_abonnement d
         INNER JOIN adherents a ON a.id_adherent = d.id_adherent
         INNER JOIN comptes cpt ON cpt.id_compte = a.id_compte
         LEFT JOIN abonnements ab ON ab.id_abonnement = d.id_abonnement
         WHERE $where
         ORDER BY $order"
    );
    $statement->execute($status === null ? [] : ['statut' => $status]);

    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function countPendingStopRequests(PDO $db): int
{
    return (int) $db->query("SELECT COUNT(*) FROM demandes_arret_abonnement WHERE statut = 'en_attente'")->fetchColumn();
}

// Passe la demande en 'acceptee' ou 'refusee' si elle est encore en attente. false si elle a déjà été traitée
function markStopRequest(PDO $db, int $requestId, string $status, int $adminAccountId, ?string $response, DateTimeImmutable $now): bool
{
    $statement = $db->prepare(
        "UPDATE demandes_arret_abonnement
         SET statut = :statut, reponse = :reponse, date_traitement = :date, id_admin_traitement = :admin
         WHERE id_demande = :id AND statut = 'en_attente'"
    );
    $statement->execute([
        'statut'  => $status,
        'reponse' => $response,
        'date'    => toUtcString($now),
        'admin'   => $adminAccountId,
        'id'      => $requestId,
    ]);

    return $statement->rowCount() === 1;
}

// Accepte l'arrêt : l'adhérent n'a plus d'abonnement, donc plus d'avantages. Ses inscriptions aux séances
// à venir sont retirées (désinscription avec motif, ou sortie de la liste d'attente).
// Renvoie ['status' => 'accepted', 'not_found', 'already_processed' ou 'too_long', 'cancelled' => nombre de séances retirées]
function acceptStopRequest(PDO $db, int $requestId, int $adminAccountId, string $response, DateTimeImmutable $now): array
{
    $response = trim($response);
    if (mb_strlen($response) > SUBSCRIPTION_TEXT_MAX) {
        return ['status' => 'too_long', 'cancelled' => 0];
    }

    $request = getStopRequest($db, $requestId);
    if ($request === null) {
        return ['status' => 'not_found', 'cancelled' => 0];
    }
    $adherentId = (int) $request['id_adherent'];

    $db->beginTransaction();
    try {
        if (!markStopRequest($db, $requestId, 'acceptee', $adminAccountId, $response === '' ? null : $response, $now)) {
            $db->rollBack();
            return ['status' => 'already_processed', 'cancelled' => 0];
        }

        $current = getMemberSubscription($db, $adherentId);
        $db->prepare('UPDATE adherents SET id_abonnement = NULL, date_debut_abonnement = NULL WHERE id_adherent = :id')
            ->execute(['id' => $adherentId]);
        logSubscriptionChange($db, $adherentId, $current ? (int) $current['id_abonnement'] : null, null, 'arret', $now);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return ['status' => 'accepted', 'cancelled' => cancelFutureBookings($db, $adherentId, $now)];
}

// Refuse l'arrêt avec une réponse obligatoire (affichée sur le profil de l'adhérent).
// Renvoie 'refused', 'not_found', 'already_processed', 'reason_required' ou 'too_long'
function refuseStopRequest(PDO $db, int $requestId, int $adminAccountId, string $response, DateTimeImmutable $now): string
{
    $response = trim($response);
    if ($response === '') {
        return 'reason_required';
    }
    if (mb_strlen($response) > SUBSCRIPTION_TEXT_MAX) {
        return 'too_long';
    }
    if (getStopRequest($db, $requestId) === null) {
        return 'not_found';
    }

    return markStopRequest($db, $requestId, 'refusee', $adminAccountId, $response, $now) ? 'refused' : 'already_processed';
}

// Retire l'adhérent des séances à venir. Une place validée libérée est proposée à la liste d'attente.
// Renvoie le nombre de séances retirées
function cancelFutureBookings(PDO $db, int $adherentId, DateTimeImmutable $now): int
{
    $placeholders = implode(', ', array_fill(0, count(BOOKING_ACTIVE_STATUSES), '?'));
    $statement    = $db->prepare(
        "SELECT r.id_cours, r.statut FROM reservations r
         INNER JOIN cours c ON c.id_cours = r.id_cours
         WHERE r.id_adherent = ? AND r.statut IN ($placeholders) AND c.date_debut > ?"
    );
    $statement->execute([$adherentId, ...BOOKING_ACTIVE_STATUSES, toUtcString($now)]);

    $cancelled = 0;
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $booking) {
        $done = $booking['statut'] === 'liste_attente'
            ? leaveWaitingList($db, $adherentId, (int) $booking['id_cours'])
            : unregisterFromCourse($db, $adherentId, (int) $booking['id_cours'], $now, SUBSCRIPTION_STOP_REASON)['status'] === 'unregistered';
        $cancelled += $done ? 1 : 0;
    }

    return $cancelled;
}
