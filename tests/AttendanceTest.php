<?php

use PHPUnit\Framework\TestCase;

class AttendanceTest extends TestCase
{
    private PDO $db;
    private int $adherentId;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
        [$accountId] = createTestAdherent($this->db);
        $this->adherentId = getAdherentIdByAccount($this->db, $accountId);
        $this->db->exec("INSERT INTO salles (nom_salle, capacite) VALUES ('Studio 1', 20), ('Studio 2', 10)");
    }

    private function addPassage(string $entry, ?string $exit): void
    {
        $this->db->prepare('INSERT INTO passages (id_adherent, entree, sortie) VALUES (?, ?, ?)')
            ->execute([$this->adherentId, $entry, $exit]);
    }

    public function testOccupationCompteLesPassagesOuvertsEtAdditionneLesCapacites(): void
    {
        $this->addPassage('2026-12-07 09:00:00+00', null);
        $this->addPassage('2026-12-07 09:15:00+00', null);
        $this->addPassage('2026-12-07 08:00:00+00', '2026-12-07 08:45:00+00');

        $this->assertSame(
            ['present' => 2, 'capacity' => 30],
            getGymOccupancy($this->db, new DateTimeImmutable('2026-12-07 10:00:00+00'))
        );
    }

    public function testPassageOuvertDepuis24HeuresEstClotureEtExcluDeLaJauge(): void
    {
        $this->addPassage('2026-12-06 09:00:00+00', null);
        $this->addPassage('2026-12-07 08:30:00+00', null);

        $occupancy = getGymOccupancy($this->db, new DateTimeImmutable('2026-12-07 09:00:00+00'));
        $passage = $this->db->query(
            'SELECT sortie, sortie_badgee FROM passages ORDER BY id_passage LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(['present' => 1, 'capacity' => 30], $occupancy);
        $this->assertSame('2026-12-06 10:00:00+00', $passage['sortie']);
        $this->assertFalse((bool) $passage['sortie_badgee']);
    }
}
