<?php
// Enregistrement des scans QR d'entrée et de sortie.
require_once __DIR__ . '/qrcode.php';
require_once __DIR__ . '/planning.php';

const PASSAGE_AUTO_CLOSE_AFTER_HOURS = 24;
const PASSAGE_AUTO_CLOSE_DURATION_MINUTES = 60;

// Renvoie 'invalid_token', 'not_eligible', 'access_denied', 'entry', 'exit' ou 'recovered_entry'.
// 'access_denied' : entrée refusée, l'adhérent n'a pas d'abonnement ou est hors de sa plage horaire
// (la sortie, elle, est toujours enregistrée).
function recordQrScan(PDO $db, string $token, ?DateTimeImmutable $now = null): string
{
    $accountId = verifyAccessToken($db, $token);
    if ($accountId === null) {
        return 'invalid_token';
    }

    $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
    $lock   = $driver === 'pgsql' ? ' FOR UPDATE OF c' : '';

    $db->beginTransaction();

    try {
        $statement = $db->prepare(
            "SELECT c.role, a.id_adherent
             FROM comptes c
             LEFT JOIN adherents a ON a.id_compte = c.id_compte
             WHERE c.id_compte = :account_id$lock"
        );
        $statement->execute(['account_id' => $accountId]);
        $member = $statement->fetch(PDO::FETCH_ASSOC);

        if (!$member || $member['role'] !== 'adherent' || $member['id_adherent'] === null) {
            $db->commit();

            return 'not_eligible';
        }

        $adherentId = (int) $member['id_adherent'];
        $statement  = $db->prepare(
            'SELECT id_passage, entree FROM passages
             WHERE id_adherent = :adherent_id AND sortie IS NULL
             ORDER BY entree DESC, id_passage DESC LIMIT 1'
        );
        $statement->execute(['adherent_id' => $adherentId]);
        $openPassage = $statement->fetch(PDO::FETCH_ASSOC);

        if ($openPassage) {
            $entry = new DateTimeImmutable($openPassage['entree'], new DateTimeZone('UTC'));
            $age   = $now->getTimestamp() - $entry->getTimestamp();

            if ($age < 0) {
                $db->commit();

                return 'invalid_time';
            }

            if ($age >= PASSAGE_AUTO_CLOSE_AFTER_HOURS * 3600) {
                $closedAt = $entry->modify('+' . PASSAGE_AUTO_CLOSE_DURATION_MINUTES . ' minutes');
                $statement = $db->prepare(
                    'UPDATE passages SET sortie = :sortie, sortie_badgee = FALSE
                     WHERE id_passage = :passage_id AND sortie IS NULL'
                );
                $statement->execute([
                    'sortie'     => toUtcString($closedAt),
                    'passage_id' => $openPassage['id_passage'],
                ]);
                $status = 'recovered_entry';
            } else {
                $statement = $db->prepare(
                    'UPDATE passages SET sortie = :sortie, sortie_badgee = TRUE
                     WHERE id_passage = :passage_id AND sortie IS NULL'
                );
                $statement->execute([
                    'sortie'     => toUtcString($now),
                    'passage_id' => $openPassage['id_passage'],
                ]);
                $db->commit();

                return 'exit';
            }
        } else {
            $status = 'entry';
        }

        // Entrée : l'abonnement doit être actif et l'heure dans sa plage d'accès
        $subscription = getMemberSubscription($db, $adherentId);
        if ($subscription === null || !canEnterGymAt($subscription, $now)) {
            $db->commit();

            return 'access_denied';
        }

        $statement = $db->prepare(
            'INSERT INTO passages (id_adherent, entree, sortie, sortie_badgee)
             VALUES (:adherent_id, :entree, NULL, TRUE)'
        );
        $statement->execute([
            'adherent_id' => $adherentId,
            'entree'      => toUtcString($now),
        ]);
        $db->commit();

        return $status;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

// Présences ouvertes dans la salle de sport et capacité cumulée de ses salles.
// Les passages oubliés depuis au moins 24 h sont clôturés à +1 h avant le comptage.
function getGymOccupancy(PDO $db, ?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
    $cutoff = $now->modify('-' . PASSAGE_AUTO_CLOSE_AFTER_HOURS . ' hours');
    $lock   = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';

    $db->beginTransaction();

    try {
        $statement = $db->prepare(
            'SELECT id_passage, entree FROM passages
             WHERE sortie IS NULL AND entree <= :cutoff' . $lock
        );
        $statement->execute(['cutoff' => toUtcString($cutoff)]);
        $expiredPassages = $statement->fetchAll(PDO::FETCH_ASSOC);
        $update = $db->prepare(
            'UPDATE passages SET sortie = :sortie, sortie_badgee = FALSE
             WHERE id_passage = :passage_id AND sortie IS NULL'
        );

        foreach ($expiredPassages as $passage) {
            $entry = new DateTimeImmutable($passage['entree'], new DateTimeZone('UTC'));
            $update->execute([
                'sortie'     => toUtcString($entry->modify('+' . PASSAGE_AUTO_CLOSE_DURATION_MINUTES . ' minutes')),
                'passage_id' => $passage['id_passage'],
            ]);
        }

        $present = (int) $db->query('SELECT COUNT(*) FROM passages WHERE sortie IS NULL')->fetchColumn();
        $capacity = (int) $db->query('SELECT COALESCE(SUM(capacite), 0) FROM salles')->fetchColumn();
        $db->commit();

        return ['present' => $present, 'capacity' => $capacity];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}
