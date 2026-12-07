<?php

use PHPUnit\Framework\TestCase;

// Statistiques de fréquentation de la salle dans le panel admin (US37)
class AttendanceStatisticsTest extends TestCase
{
    private const NOW = '2026-11-20 12:00:00+00';

    private PDO $db;
    private DateTimeImmutable $now;
    private array $members = [];

    protected function setUp(): void
    {
        $this->db  = createTestDatabase();
        $this->now = new DateTimeImmutable(self::NOW);

        foreach (['a' => 'basic', 'b' => 'basic', 'c' => 'premium'] as $key => $code) {
            [$accountId] = createTestAdherent($this->db, ['email' => "$key@example.com"], true, $code);
            $this->members[$key] = getAdherentIdByAccount($this->db, $accountId);
        }

        // Heures UTC ; en novembre Paris = UTC+1
        $this->passage('a', '2026-11-02 17:30:00+00', '2026-11-02 18:15:00+00'); // lundi 18 h 30 – 19 h 15 (45 min)
        $this->passage('b', '2026-11-02 17:00:00+00', '2026-11-02 18:00:00+00'); // lundi 18 h – 19 h (1 h)
        $this->passage('a', '2026-11-02 19:00:00+00', '2026-11-02 20:00:00+00'); // lundi 20 h – 21 h, 2e venue du jour
        $this->passage('c', '2026-11-04 09:00:00+00', '2026-11-04 10:30:00+00'); // mercredi 10 h – 11 h 30 (1 h 30)
        $this->passage('b', '2026-11-04 09:00:00+00', null);                     // sortie jamais enregistrée : ignorée
        $this->passage('c', '2026-11-10 08:00:00+00', '2026-11-10 09:00:00+00'); // mardi de la semaine suivante
    }

    private function passage(string $member, string $entry, ?string $exit): void
    {
        $this->db->prepare('INSERT INTO passages (id_adherent, entree, sortie) VALUES (?, ?, ?)')
            ->execute([$this->members[$member], $entry, $exit]);
    }

    private function period(?string $from, ?string $to): array
    {
        return parsePeriod(array_filter(['du' => $from, 'au' => $to]));
    }

    public function testMoyennesSurUneSemaine(): void
    {
        $stats = getAttendanceStatistics($this->db, $this->period('2026-11-02', '2026-11-08'), $this->now);

        $this->assertSame(4, $stats['venues']);
        $this->assertSame(7, $stats['jours']);
        $this->assertSame(64, $stats['duree_moyenne']); // (45 + 60 + 60 + 90) / 4

        // Personnes venues par jour : A et B le lundi (A une seule fois malgré ses 2 venues), C le mercredi
        $this->assertSame(['jour' => 'Lundi', 'moyenne' => 2.0], $stats['par_jour'][0]);
        $this->assertSame(0.0, $stats['par_jour'][1]['moyenne']);
        $this->assertSame(['jour' => 'Mercredi', 'moyenne' => 1.0], $stats['par_jour'][2]);

        // Présents par tranche horaire le lundi : 18 h (A et B), 19 h (A), 20 h (A). B sort à 19 h pile : pas compté à 19 h
        $monday = $stats['par_heure'][1];
        $this->assertSame([0.0, 2.0, 1.0, 1.0, 0.0], array_slice($monday, 17, 5));
        $this->assertSame([1.0, 1.0], array_slice($stats['par_heure'][3], 10, 2));

        // Tous les jours : 2 présents à 18 h sur 7 jours
        $this->assertSame(0.3, $stats['par_heure'][0][18]);

        $this->assertSame(['jour' => 'Lundi', 'heure' => 18, 'moyenne' => 2.0], $stats['pic']);
    }

    public function testLesJoursSansVenueComptentDansLaMoyenne(): void
    {
        $stats = getAttendanceStatistics($this->db, $this->period('2026-11-02', '2026-11-15'), $this->now);

        $this->assertSame(5, $stats['venues']);
        $this->assertSame(14, $stats['jours']);
        $this->assertSame(1.0, $stats['par_jour'][0]['moyenne']); // 2 personnes sur 2 lundis
        $this->assertSame(0.5, $stats['par_jour'][1]['moyenne']); // 1 personne sur 2 mardis
    }

    public function testSansFiltreLaPeriodeVaDeLaPremiereVenueAAujourdhui(): void
    {
        $stats = getAttendanceStatistics($this->db, $this->period(null, null), $this->now);

        $this->assertSame(5, $stats['venues']);
        $this->assertSame(19, $stats['jours']); // du 2 au 20 novembre

        // Une fin de période dans le futur s'arrête à aujourd'hui
        $this->assertSame(19, getAttendanceStatistics($this->db, $this->period('2026-11-02', '2026-12-31'), $this->now)['jours']);
    }

    public function testPeriodeSansVenue(): void
    {
        $stats = getAttendanceStatistics($this->db, $this->period('2026-10-01', '2026-10-31'), $this->now);

        $this->assertSame(0, $stats['venues']);
        $this->assertNull($stats['duree_moyenne']);
        $this->assertNull($stats['pic']);
        $this->assertSame(0.0, $stats['par_jour'][0]['moyenne']);
    }

    public function testUneSortieClotureeAutomatiquementCompteUneHeure(): void
    {
        $this->db->prepare('INSERT INTO passages (id_adherent, entree, sortie, sortie_badgee) VALUES (?, ?, ?, ?)')
            ->execute([$this->members['a'], '2026-10-05 08:00:00+00', '2026-10-05 09:00:00+00', 0]);

        $stats = getAttendanceStatistics($this->db, $this->period('2026-10-05', '2026-10-05'), $this->now);

        $this->assertSame(1, $stats['venues']);
        $this->assertSame(60, $stats['duree_moyenne']);
    }

    public function testAdherentsParAbonnement(): void
    {
        $this->db->exec('UPDATE adherents SET id_abonnement = NULL WHERE id_adherent = ' . $this->members['b']);

        $this->assertSame([
            ['abonnement' => 'Basic', 'adherents' => 1],
            ['abonnement' => 'Plus', 'adherents' => 0],
            ['abonnement' => 'Premium', 'adherents' => 1],
            ['abonnement' => 'Sans abonnement', 'adherents' => 1],
        ], getMembersBySubscription($this->db));
    }
}
