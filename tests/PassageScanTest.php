<?php

use PHPUnit\Framework\TestCase;

class PassageScanTest extends TestCase
{
    private PDO $db;
    private int $accountId;
    private int $adherentId;
    private string $token;

    protected function setUp(): void
    {
        $this->db = createTestDatabase();
        [$this->accountId] = createTestAdherent($this->db);
        $this->adherentId = getAdherentIdByAccount($this->db, $this->accountId);
        $this->token = generateAccessToken($this->db, $this->accountId);
    }

    private function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new DateTimeZone('UTC'));
    }

    public function testQrInconnuRefuse(): void
    {
        $this->assertSame('invalid_token', recordQrScan($this->db, 'unknown'));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM passages')->fetchColumn());
    }

    public function testCompteSansRoleAdherentRefuse(): void
    {
        $this->db->prepare("UPDATE comptes SET role = 'coach' WHERE id_compte = ?")
            ->execute([$this->accountId]);

        $this->assertSame('not_eligible', recordQrScan($this->db, $this->token, $this->at('2026-12-07 10:00:00')));
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM passages')->fetchColumn());
    }

    public function testDeuxScansEnregistrentEntreePuisSortie(): void
    {
        $this->assertSame('entry', recordQrScan($this->db, $this->token, $this->at('2026-12-07 10:00:00')));
        $this->assertSame('exit', recordQrScan($this->db, $this->token, $this->at('2026-12-07 11:15:00')));

        $passages = getMemberPassages($this->db, $this->adherentId, parsePeriod([]));

        $this->assertCount(1, $passages);
        $this->assertSame(75, $passages[0]['minutes']);
        $this->assertTrue($passages[0]['sortie_badgee']);
    }

    public function testEntreeSuivanteApres24HeuresClotureLaPrecedenteApresUneHeure(): void
    {
        $this->assertSame('entry', recordQrScan($this->db, $this->token, $this->at('2026-12-06 10:00:00')));
        $this->assertSame(
            'recovered_entry',
            recordQrScan($this->db, $this->token, $this->at('2026-12-07 10:00:00'))
        );

        $passages = getMemberPassages($this->db, $this->adherentId, parsePeriod([]));

        $this->assertCount(2, $passages);
        $this->assertSame(60, $passages[1]['minutes']);
        $this->assertFalse($passages[1]['sortie_badgee']);
        $this->assertSame('1 h', $passages[1]['duree']);
        $this->assertNull($passages[0]['sortie']);
        $this->assertNull($passages[0]['minutes']);
    }
}
