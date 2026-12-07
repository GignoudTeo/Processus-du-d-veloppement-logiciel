<?php
// Statistiques des refus et des désinscriptions, pour les administrateurs (US8)
require_once __DIR__ . '/history.php';

const STAT_TYPES = ['refus' => 'Refus', 'desinscription' => 'Désinscriptions'];

// Filtres de la page : ['du' => ?DateTimeImmutable, 'au' => ?DateTimeImmutable (inclus), 'type' => null|'refus'|'desinscription']
function parseStatisticsFilters(array $input): array
{
    $type = $input['type'] ?? null;

    return parsePeriod($input) + ['type' => isset(STAT_TYPES[$type]) ? $type : null];
}

// Clause WHERE commune aux statistiques : refus et désinscriptions seulement, filtrés par période et par type
function statisticsWhere(array $filters): array
{
    [$where, $params] = periodCondition($filters, 'h.date_evenement');

    if ($filters['type'] !== null) {
        $where         .= ' AND h.type = :type';
        $params['type'] = $filters['type'];
    }

    return [" WHERE h.type IN ('refus', 'desinscription')" . $where, $params];
}

// Renvoie ['total' => ['refus' => n, 'desinscription' => n],
//          'par_motif' => [['motif', 'refus', 'desinscription', 'total'], ...] (du plus fréquent au moins fréquent),
//          'par_coach' => [['coach', 'refus', 'desinscription', 'total'], ...],
//          'evenements' => derniers événements (100 au plus)]
function getRefusalStatistics(PDO $db, array $filters): array
{
    [$where, $params] = statisticsWhere($filters);

    $grouped = function (string $column, string $alias) use ($db, $where, $params): array {
        $statement = $db->prepare(
            "SELECT $column AS $alias,
                    SUM(CASE WHEN h.type = 'refus' THEN 1 ELSE 0 END) AS refus,
                    SUM(CASE WHEN h.type = 'desinscription' THEN 1 ELSE 0 END) AS desinscription,
                    COUNT(*) AS total
             FROM historique_seances h
             $where
             GROUP BY $column
             ORDER BY total DESC, $alias"
        );
        $statement->execute($params);

        return array_map(fn (array $row) => [
            $alias           => $row[$alias],
            'refus'          => (int) $row['refus'],
            'desinscription' => (int) $row['desinscription'],
            'total'          => (int) $row['total'],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    };

    $byReason = $grouped('h.motif', 'motif');
    // Coach supprimé entre-temps : son nom reste dans l'historique
    $byCoach  = $grouped("COALESCE(h.nom_coach, 'Coach inconnu')", 'coach');

    $statement = $db->prepare(
        "SELECT h.type, h.date_evenement, h.motif, h.titre_cours, h.date_cours, h.nom_coach, h.nom_adherent
         FROM historique_seances h
         $where
         ORDER BY h.date_evenement DESC, h.id_evenement DESC
         LIMIT 100"
    );
    $statement->execute($params);

    return [
        'total' => [
            'refus'          => array_sum(array_column($byReason, 'refus')),
            'desinscription' => array_sum(array_column($byReason, 'desinscription')),
        ],
        'par_motif'  => $byReason,
        'par_coach'  => $byCoach,
        'evenements' => $statement->fetchAll(PDO::FETCH_ASSOC),
    ];
}

// ---------- Fréquentation de la salle (US37) ----------

// Jours de la semaine dans l'ordre d'affichage (numéro ISO : 1 = lundi … 7 = dimanche)
const ATTENDANCE_WEEKDAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];

// Statistiques de fréquentation sur la période (filtre sur l'heure d'entrée). Seules les venues terminées comptent
// (sortie badgée, ou clôturée automatiquement à 1 h : US29) ; les personnes encore dans la salle sont exclues.
// Les jours sans aucune venue comptent dans les moyennes : la période va du 'du' (ou de la première venue)
// au 'au' (ou à aujourd'hui), sans dépasser aujourd'hui.
// Renvoie ['venues' => nombre de venues, 'jours' => nombre de jours de la période,
//          'duree_moyenne' => minutes ou null, 'par_jour' => [['jour' => 'Lundi', 'moyenne' => 4.5], ...],
//          'par_heure' => [0 => [24 moyennes, tous les jours], 1 => [lundi], ..., 7 => [dimanche]],
//          'pic' => ['jour' => 'Lundi', 'heure' => 18, 'moyenne' => 6.0] ou null]
function getAttendanceStatistics(PDO $db, array $period, DateTimeImmutable $now): array
{
    $timezone = new DateTimeZone(PLANNING_TIMEZONE);
    [$range, $params] = periodCondition($period, 'p.entree');

    $statement = $db->prepare(
        "SELECT p.id_adherent, p.entree, p.sortie FROM passages p
         WHERE p.sortie IS NOT NULL $range
         ORDER BY p.entree"
    );
    $statement->execute($params);
    $passages = $statement->fetchAll(PDO::FETCH_ASSOC);

    $empty = [
        'venues'        => 0,
        'jours'         => 0,
        'duree_moyenne' => null,
        'par_jour'      => array_map(fn ($label) => ['jour' => $label, 'moyenne' => 0.0], array_values(ATTENDANCE_WEEKDAYS)),
        'par_heure'     => array_fill(0, 8, array_fill(0, 24, 0.0)),
        'pic'           => null,
    ];
    if ($passages === []) {
        return $empty;
    }

    // Personnes présentes, par date et par tranche d'une heure (une personne compte une fois par tranche)
    // et personnes venues, par date
    $present  = [];
    $visitors = [];
    $minutes  = 0;
    foreach ($passages as $passage) {
        $member = (int) $passage['id_adherent'];
        $entry  = (new DateTimeImmutable($passage['entree']))->setTimezone($timezone);
        $exit   = (new DateTimeImmutable($passage['sortie']))->setTimezone($timezone);
        $minutes += intdiv($exit->getTimestamp() - $entry->getTimestamp(), 60);

        $visitors[$entry->format('Y-m-d')][$member] = true;
        for ($slot = $entry->setTime((int) $entry->format('G'), 0); $slot < $exit; $slot = $slot->modify('+1 hour')) {
            $present[$slot->format('Y-m-d')][(int) $slot->format('G')][$member] = true;
        }
    }

    // Jours de la période, et combien de lundis, de mardis… elle contient
    $today = $now->setTimezone($timezone)->setTime(0, 0);
    $first = $period['du'] ?? (new DateTimeImmutable($passages[0]['entree']))->setTimezone($timezone)->setTime(0, 0);
    $last  = min($period['au'] ?? $today, $today);
    $occurrences = array_fill(1, 7, 0);
    $dates       = [];
    for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
        $occurrences[(int) $day->format('N')]++;
        $dates[] = $day;
    }
    if ($dates === []) {
        return $empty;
    }

    $visitorSums  = array_fill(1, 7, 0);
    $presenceSums = array_fill(1, 7, array_fill(0, 24, 0));
    foreach ($dates as $day) {
        $key     = $day->format('Y-m-d');
        $weekday = (int) $day->format('N');
        $visitorSums[$weekday] += count($visitors[$key] ?? []);
        foreach ($present[$key] ?? [] as $hour => $members) {
            $presenceSums[$weekday][$hour] += count($members);
        }
    }

    $average = fn (int $sum, int $count) => $count > 0 ? round($sum / $count, 1) : 0.0;

    $byDay  = [];
    $byHour = [0 => []];
    $peak   = null;
    foreach (ATTENDANCE_WEEKDAYS as $weekday => $label) {
        $byDay[] = ['jour' => $label, 'moyenne' => $average($visitorSums[$weekday], $occurrences[$weekday])];
        foreach (range(0, 23) as $hour) {
            $value = $average($presenceSums[$weekday][$hour], $occurrences[$weekday]);
            $byHour[$weekday][$hour] = $value;
            if ($value > 0 && ($peak === null || $value > $peak['moyenne'])) {
                $peak = ['jour' => $label, 'heure' => $hour, 'moyenne' => $value];
            }
        }
    }
    foreach (range(0, 23) as $hour) {
        $byHour[0][$hour] = $average(array_sum(array_column($presenceSums, $hour)), count($dates));
    }

    return [
        'venues'        => count($passages),
        'jours'         => count($dates),
        'duree_moyenne' => (int) round($minutes / count($passages)),
        'par_jour'      => $byDay,
        'par_heure'     => $byHour,
        'pic'           => $peak,
    ];
}

// Nombre d'adhérents par abonnement aujourd'hui, du moins au plus avantageux, puis ceux qui n'en ont plus.
// Renvoie [['abonnement' => 'Basic', 'adherents' => 12], ..., ['abonnement' => 'Sans abonnement', 'adherents' => 1]]
function getMembersBySubscription(PDO $db): array
{
    $rows = $db->query(
        'SELECT ab.nom AS abonnement, COUNT(a.id_adherent) AS adherents
         FROM abonnements ab
         LEFT JOIN adherents a ON a.id_abonnement = ab.id_abonnement
         GROUP BY ab.id_abonnement, ab.nom, ab.priorite_liste_attente
         ORDER BY ab.priorite_liste_attente, ab.id_abonnement'
    )->fetchAll(PDO::FETCH_ASSOC);

    $rows   = array_map(fn (array $row) => ['abonnement' => $row['abonnement'], 'adherents' => (int) $row['adherents']], $rows);
    $without = (int) $db->query('SELECT COUNT(*) FROM adherents WHERE id_abonnement IS NULL')->fetchColumn();

    return [...$rows, ['abonnement' => 'Sans abonnement', 'adherents' => $without]];
}
