<?php

use PHPUnit\Framework\TestCase;

// Abonnements Basic, Plus et Premium : avantages (US30), changement depuis le profil (US31),
// demande d'arrêt traitée par l'administrateur (US32)
class SubscriptionTest extends TestCase
{
    // 13 h à Paris (novembre : UTC+1)
    private const NOW = '2026-11-09 12:00:00+00';

    private PDO $db;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db  = createTestDatabase();
        $this->now = new DateTimeImmutable(self::NOW);

        $this->db->exec("INSERT INTO categories (id_categorie, nom_categorie) VALUES (1, 'Cardio')");
        $this->db->exec("INSERT INTO sports (id_sport, id_categorie, nom_sport) VALUES (1, 1, 'HIIT')");
        $this->db->exec("INSERT INTO comptes (id_compte, email, mot_de_passe_hash, role) VALUES (100, 'admin@example.com', 'x', 'admin')");
        $this->db->exec("INSERT INTO comptes (id_compte, email, mot_de_passe_hash, role) VALUES (101, 'marc@example.com', 'x', 'coach')");
        $this->db->exec("INSERT INTO coachs (id_coach, id_compte, nom, prenom) VALUES (1, 101, 'Martin', 'Marc')");
        $this->db->exec("INSERT INTO salles (id_salle, nom_salle, capacite) VALUES (1, 'Studio 1', 25)");

        // Heures de Paris : 10 h, 11 h, 12 h, 14 h (dans la plage Basic 9 h – 17 h) et 19 h (hors plage)
        $this->insertCourse(1, '2026-11-10 09:00:00+00', '2026-11-10 10:00:00+00');
        $this->insertCourse(2, '2026-11-11 10:00:00+00', '2026-11-11 11:00:00+00');
        $this->insertCourse(3, '2026-11-12 11:00:00+00', '2026-11-12 12:00:00+00');
        $this->insertCourse(4, '2026-11-13 18:00:00+00', '2026-11-13 19:00:00+00');
        $this->insertCourse(5, '2026-12-02 13:00:00+00', '2026-12-02 14:00:00+00');
        // Séance d'une seule place, pour la liste d'attente
        $this->insertCourse(6, '2026-11-14 13:00:00+00', '2026-11-14 14:00:00+00', 1);
    }

    private function insertCourse(int $id, string $start, string $end, int $max = 10): void
    {
        $this->db->prepare(
            "INSERT INTO cours (id_cours, titre, id_sport, id_coach, id_salle, date_debut, date_fin, nb_places_max)
             VALUES (?, 'Séance $id', 1, 1, 1, ?, ?, ?)"
        )->execute([$id, $start, $end, $max]);
    }

    // Adhérent avec cet abonnement ('basic', 'plus', 'premium' ; null : celui d'un nouveau compte), renvoie id_adherent
    private function member(?string $code = 'basic', string $firstname = 'Alex'): int
    {
        [$accountId] = createTestAdherent($this->db, ['email' => uniqid('', true) . '@example.com', 'prenom' => $firstname], true, $code);

        return getAdherentIdByAccount($this->db, $accountId);
    }

    private function subscriptionId(string $code): int
    {
        $statement = $this->db->prepare('SELECT id_abonnement FROM abonnements WHERE code = ?');
        $statement->execute([$code]);

        return (int) $statement->fetchColumn();
    }

    private function register(int $adherentId, int $courseId): string
    {
        return registerForCourse($this->db, $adherentId, $courseId, $this->now)['status'];
    }

    private function statusOf(int $adherentId, int $courseId): string|false
    {
        return $this->db->query("SELECT statut FROM reservations WHERE id_adherent = $adherentId AND id_cours = $courseId")->fetchColumn();
    }

    private function requestStop(int $adherentId, string $reason = ''): int
    {
        $this->assertSame('requested', requestSubscriptionStop($this->db, $adherentId, $reason, $this->now));

        return (int) getPendingStopRequest($this->db, $adherentId)['id_demande'];
    }

    // ---------- US30 : les 3 abonnements et leurs avantages ----------

    public function testLesTroisAbonnementsSontEnBaseDuMoinsAuPlusAvantageux(): void
    {
        $this->assertSame(['Basic', 'Plus', 'Premium'], array_column(getSubscriptions($this->db), 'nom'));
    }

    public function testAffichageDesAvantages(): void
    {
        [$basic, $plus, $premium] = getSubscriptions($this->db);

        $this->assertSame('2 séances par mois', formatCoachSessions($basic));
        $this->assertSame('Illimitées', formatCoachSessions($premium));
        $this->assertSame('9 h – 17 h, 7 j/7', formatAccessHours($basic));
        $this->assertSame('24 h/24, 7 j/7', formatAccessHours($premium));
        $this->assertSame('Normale', formatWaitingListPriority($basic));
        $this->assertSame('Prioritaire', formatWaitingListPriority($plus));
        $this->assertStringStartsWith('Maximale', formatWaitingListPriority($premium));
    }

    public function testChoixDeLAbonnementALInscription(): void
    {
        $subscriptions = getSubscriptions($this->db);

        $this->assertSame([$this->subscriptionId('plus'), null], validateSubscriptionChoice(['abonnement' => (string) $this->subscriptionId('plus')], $subscriptions));
        $this->assertSame('Choisis ton abonnement.', validateSubscriptionChoice([], $subscriptions)[1]);
        $this->assertSame('Choisis ton abonnement.', validateSubscriptionChoice(['abonnement' => '999'], $subscriptions)[1]);
        $this->assertSame('Choisis ton abonnement.', validateSubscriptionChoice(['abonnement' => 'premium'], $subscriptions)[1]);
    }

    public function testLeCompteEstCreeAvecLAbonnementChoisi(): void
    {
        [$data] = validateRegistration(validRegistrationInput(['email' => 'choix@example.com']));
        $data['id_abonnement'] = $this->subscriptionId('premium');

        $adherentId = getAdherentIdByAccount($this->db, createAdherentAccount($this->db, $data, generateConfirmationToken()));

        $this->assertSame('premium', getMemberSubscription($this->db, $adherentId)['code']);
        $this->assertSame($this->subscriptionId('premium'), (int) $this->db->query(
            "SELECT nouvel_abonnement FROM changements_abonnement WHERE id_adherent = $adherentId AND type = 'souscription'"
        )->fetchColumn());
    }

    public function testUnNouvelAdherentSansChoixCommenceAvecBasic(): void
    {
        $adherentId = $this->member(null);

        $subscription = getMemberSubscription($this->db, $adherentId);
        $this->assertSame('basic', $subscription['code']);
        $this->assertNotNull($subscription['date_debut_abonnement']);
        $this->assertSame('souscription', $this->db->query("SELECT type FROM changements_abonnement WHERE id_adherent = $adherentId")->fetchColumn());
    }

    // ---------- US31 : changer d'abonnement ----------

    public function testChangementEnregistreAvecSaDate(): void
    {
        $adherentId = $this->member('basic');

        $this->assertSame('changed', changeSubscription($this->db, $adherentId, $this->subscriptionId('plus'), $this->now));

        $subscription = getMemberSubscription($this->db, $adherentId);
        $this->assertSame('plus', $subscription['code']);
        $this->assertSame(toUtcString($this->now), $subscription['date_debut_abonnement']);

        $change = $this->db->query("SELECT * FROM changements_abonnement WHERE id_adherent = $adherentId AND type = 'changement'")->fetch();
        $this->assertSame($this->subscriptionId('basic'), (int) $change['ancien_abonnement']);
        $this->assertSame($this->subscriptionId('plus'), (int) $change['nouvel_abonnement']);
        $this->assertSame(toUtcString($this->now), $change['date_changement']);
    }

    public function testChangementVersLeMemeAbonnementOuUnAbonnementInconnu(): void
    {
        $adherentId = $this->member('plus');

        $this->assertSame('same', changeSubscription($this->db, $adherentId, $this->subscriptionId('plus'), $this->now));
        $this->assertSame('not_found', changeSubscription($this->db, $adherentId, 999, $this->now));
        $this->assertSame('plus', getMemberSubscription($this->db, $adherentId)['code']);
    }

    public function testBasicLimiteADeuxSeancesParMois(): void
    {
        $adherentId = $this->member('basic');

        $this->assertSame('requested', $this->register($adherentId, 1));
        $this->assertSame('requested', $this->register($adherentId, 2));
        $this->assertSame('quota_reached', $this->register($adherentId, 3));
        $this->assertFalse($this->statusOf($adherentId, 3));

        // Le mois suivant a son propre compteur
        $this->assertSame('requested', $this->register($adherentId, 5));
    }

    public function testUneDesinscriptionRendUneSeanceDuMois(): void
    {
        $adherentId = $this->member('basic');
        $this->register($adherentId, 1);
        $this->register($adherentId, 2);

        unregisterFromCourse($this->db, $adherentId, 1, $this->now, 'Empêchement');

        $this->assertSame('requested', $this->register($adherentId, 3));
    }

    public function testBasicNePeutPasReserverHorsDeSaPlageHoraire(): void
    {
        $adherentId = $this->member('basic');

        $result = registerForCourse($this->db, $adherentId, 4, $this->now);

        $this->assertSame('outside_hours', $result['status']);
        $this->assertSame('basic', $result['subscription']['code']);
    }

    public function testLesNouveauxAvantagesSAppliquentTouteDeSuite(): void
    {
        $adherentId = $this->member('basic');
        $this->register($adherentId, 1);
        $this->register($adherentId, 2);
        $this->assertSame('quota_reached', $this->register($adherentId, 3));

        changeSubscription($this->db, $adherentId, $this->subscriptionId('plus'), $this->now);

        $this->assertSame('requested', $this->register($adherentId, 3));
        $this->assertSame('requested', $this->register($adherentId, 4)); // 19 h : dans la plage Plus 6 h – 22 h
    }

    // ---------- US33 : séances avec coach restantes sur le profil ----------

    public function testSeancesRestantesDuMoisEnCours(): void
    {
        $adherentId = $this->member('basic');

        $remaining = getRemainingCoachSessions($this->db, $adherentId, $this->now);
        $this->assertSame(['mois' => 'novembre', 'limite' => 2, 'prises' => 0, 'restantes' => 2], $remaining);
        $this->assertSame('2 sur 2', formatRemainingCoachSessions($remaining));

        $this->register($adherentId, 1);
        $this->register($adherentId, 5); // décembre : compté sur le mois suivant

        $remaining = getRemainingCoachSessions($this->db, $adherentId, $this->now);
        $this->assertSame(1, $remaining['restantes']);
        $this->assertSame('1 sur 2', formatRemainingCoachSessions($remaining));
    }

    public function testUnRefusRendLaSeance(): void
    {
        $adherentId = $this->member('basic');
        $this->register($adherentId, 1);
        $this->register($adherentId, 2);
        $this->assertSame(0, getRemainingCoachSessions($this->db, $adherentId, $this->now)['restantes']);

        $reservationId = (int) $this->db->query("SELECT id_reservation FROM reservations WHERE id_adherent = $adherentId AND id_cours = 1")->fetchColumn();
        refuseBooking($this->db, $reservationId, 1, 'Séance complète');

        $this->assertSame(1, getRemainingCoachSessions($this->db, $adherentId, $this->now)['restantes']);
        $this->assertSame('requested', $this->register($adherentId, 3));
    }

    public function testLesSeancesRestantesSuiventLAbonnement(): void
    {
        $adherentId = $this->member('basic');
        $this->register($adherentId, 1);

        changeSubscription($this->db, $adherentId, $this->subscriptionId('plus'), $this->now);
        $this->assertSame(['mois' => 'novembre', 'limite' => 6, 'prises' => 1, 'restantes' => 5],
            getRemainingCoachSessions($this->db, $adherentId, $this->now));

        changeSubscription($this->db, $adherentId, $this->subscriptionId('premium'), $this->now);
        $remaining = getRemainingCoachSessions($this->db, $adherentId, $this->now);
        $this->assertNull($remaining['restantes']);
        $this->assertSame('Illimitées', formatRemainingCoachSessions($remaining));
    }

    public function testSansAbonnementIlNeResteAucuneSeance(): void
    {
        $adherentId = $this->member();
        $this->db->exec("UPDATE adherents SET id_abonnement = NULL WHERE id_adherent = $adherentId");

        $remaining = getRemainingCoachSessions($this->db, $adherentId, $this->now);
        $this->assertSame(0, $remaining['limite']);
        $this->assertSame(0, $remaining['restantes']);
        $this->assertSame('no_subscription', $this->register($adherentId, 1));
    }

    public function testUnPassageAUnAbonnementPlusPetitNeDonnePasDeSoldeNegatif(): void
    {
        $adherentId = $this->member('plus');
        $this->register($adherentId, 1);
        $this->register($adherentId, 2);
        $this->register($adherentId, 3);

        changeSubscription($this->db, $adherentId, $this->subscriptionId('basic'), $this->now);

        $this->assertSame(0, getRemainingCoachSessions($this->db, $adherentId, $this->now)['restantes']);
        $this->assertSame('quota_reached', $this->register($adherentId, 6));
    }

    public function testPremiumSansLimite(): void
    {
        $adherentId = $this->member('premium');

        foreach ([1, 2, 3, 4] as $courseId) {
            $this->assertSame('requested', $this->register($adherentId, $courseId));
        }
    }

    public function testListeDAttenteParPrioriteDAbonnement(): void
    {
        $holder = $this->member('premium', 'Titulaire');
        $this->register($holder, 6);
        $this->db->exec("UPDATE reservations SET statut = 'confirmee' WHERE id_adherent = $holder AND id_cours = 6");

        $basic   = $this->member('basic', 'Basic');
        $plus    = $this->member('plus', 'Plus');
        $premium = $this->member('premium', 'Premium');
        $this->db->exec("UPDATE reservations SET date_reservation = '2026-11-01 10:00:00' WHERE id_cours = 6");
        foreach ([$basic, $plus, $premium] as $member) {
            $this->assertSame('waitlisted', $this->register($member, 6));
        }

        // Premium passe devant, même s'il s'est inscrit en dernier
        $this->assertSame(1, waitingListPosition($this->db, 6, $premium));
        $this->assertSame(2, waitingListPosition($this->db, 6, $plus));
        $this->assertSame(3, waitingListPosition($this->db, 6, $basic));

        // Une place se libère : c'est Premium qui est proposé au coach
        $this->assertSame('Premium', unregisterFromCourse($this->db, $holder, 6, $this->now, 'Empêchement')['promoted']['prenom']);
    }

    public function testChangerDAbonnementChangeLaPlaceEnListeDAttente(): void
    {
        $holder = $this->member('premium');
        $this->register($holder, 6);
        $this->db->exec("UPDATE reservations SET statut = 'confirmee' WHERE id_cours = 6");
        $first  = $this->member('basic', 'Premier');
        $second = $this->member('basic', 'Second');
        $this->register($first, 6);
        $this->register($second, 6);
        $this->assertSame(2, waitingListPosition($this->db, 6, $second));

        changeSubscription($this->db, $second, $this->subscriptionId('plus'), $this->now);

        $this->assertSame(1, waitingListPosition($this->db, 6, $second));
    }

    // ---------- Accès à la salle (QR code) selon la plage horaire ----------

    public function testAccesALaSalleSelonLaPlageHoraire(): void
    {
        $basic = getSubscriptions($this->db)[0];

        $this->assertTrue(canEnterGymAt($basic, new DateTimeImmutable('2026-11-09 08:00:00+00')));   // 9 h à Paris
        $this->assertFalse(canEnterGymAt($basic, new DateTimeImmutable('2026-11-09 07:59:00+00')));  // 8 h 59
        $this->assertFalse(canEnterGymAt($basic, new DateTimeImmutable('2026-11-09 16:00:00+00')));  // 17 h
        $this->assertTrue(canEnterGymAt(getSubscriptions($this->db)[2], new DateTimeImmutable('2026-11-09 02:00:00+00')));
    }

    public function testQrCodeRefuseHorsPlageOuSansAbonnement(): void
    {
        [$accountId] = createTestAdherent($this->db, ['email' => 'qr@example.com'], true, 'basic');
        $evening     = new DateTimeImmutable('2026-11-09 19:00:00+00');

        $this->assertNull(gymAccessDenial($this->db, $accountId, $this->now));
        $this->assertStringContainsString('9 h – 17 h', gymAccessDenial($this->db, $accountId, $evening));

        $this->db->exec("UPDATE adherents SET id_abonnement = NULL WHERE id_compte = $accountId");
        $this->assertStringContainsString('plus d\'abonnement', gymAccessDenial($this->db, $accountId, $this->now));

        // Un coach n'a pas d'abonnement : il entre toujours
        $this->assertNull(gymAccessDenial($this->db, 101, $evening));
    }

    // US34 : le scan d'entrée hors de la plage de l'abonnement est refusé, sans enregistrer de passage
    public function testScanDEntreeRefuseHorsPlage(): void
    {
        [$accountId] = createTestAdherent($this->db, ['email' => 'scan@example.com'], true, 'basic');
        $token       = generateAccessToken($this->db, $accountId);
        $adherentId  = getAdherentIdByAccount($this->db, $accountId);
        $passages    = fn () => (int) $this->db->query("SELECT COUNT(*) FROM passages WHERE id_adherent = $adherentId")->fetchColumn();

        $this->assertSame('access_denied', recordQrScan($this->db, $token, new DateTimeImmutable('2026-11-09 19:00:00+00'))); // 20 h
        $this->assertSame(0, $passages());

        $this->assertSame('entry', recordQrScan($this->db, $token, $this->now)); // 13 h
        $this->assertSame(1, $passages());
    }

    public function testLaBorneRefuseLEntreeHorsPlageMaisPasLaSortie(): void
    {
        [$accountId] = createTestAdherent($this->db, ['email' => 'borne@example.com'], true, 'basic');
        $token       = generateAccessToken($this->db, $accountId);

        // 16 h 30 à Paris : entrée acceptée ; 17 h 30 : la sortie est toujours enregistrée
        $this->assertSame('entry', recordQrScan($this->db, $token, new DateTimeImmutable('2026-11-09 15:30:00+00')));
        $this->assertSame('exit', recordQrScan($this->db, $token, new DateTimeImmutable('2026-11-09 16:30:00+00')));
        // Nouvelle entrée à 17 h 30 : hors de la plage Basic
        $this->assertSame('access_denied', recordQrScan($this->db, $token, new DateTimeImmutable('2026-11-09 16:30:30+00')));

        $this->db->exec("UPDATE adherents SET id_abonnement = NULL WHERE id_compte = $accountId");
        $this->assertSame('access_denied', recordQrScan($this->db, $token, new DateTimeImmutable('2026-11-10 10:00:00+00')));
    }

    // ---------- US32 : demande d'arrêt à l'administrateur ----------

    public function testDemandeDArretEnAttente(): void
    {
        $adherentId = $this->member('plus');

        $requestId = $this->requestStop($adherentId, '  Je déménage  ');

        $request = getStopRequest($this->db, $requestId);
        $this->assertSame('en_attente', $request['statut']);
        $this->assertSame('Je déménage', $request['motif']);
        $this->assertSame($this->subscriptionId('plus'), (int) $request['id_abonnement']);
        // L'abonnement reste actif tant que l'admin n'a pas répondu
        $this->assertSame('plus', getMemberSubscription($this->db, $adherentId)['code']);
        $this->assertSame(1, countPendingStopRequests($this->db));
    }

    public function testUneSeuleDemandeEnAttente(): void
    {
        $adherentId = $this->member();
        $this->requestStop($adherentId);

        $this->assertSame('already_pending', requestSubscriptionStop($this->db, $adherentId, '', $this->now));
    }

    public function testDemandeSansAbonnementOuMessageTropLong(): void
    {
        $adherentId = $this->member();

        $this->assertSame('too_long', requestSubscriptionStop($this->db, $adherentId, str_repeat('a', SUBSCRIPTION_TEXT_MAX + 1), $this->now));

        $this->db->exec("UPDATE adherents SET id_abonnement = NULL WHERE id_adherent = $adherentId");
        $this->assertSame('no_subscription', requestSubscriptionStop($this->db, $adherentId, '', $this->now));
    }

    public function testLAdminVoitLesDemandes(): void
    {
        $first  = $this->member('basic', 'Premier');
        $second = $this->member('premium', 'Second');
        $this->requestStop($first);
        $done = $this->requestStop($second);
        refuseStopRequest($this->db, $done, 100, 'Engagement en cours', $this->now);

        $pending = getStopRequests($this->db);
        $this->assertSame(['Premier'], array_column($pending, 'prenom'));
        $this->assertSame('Basic', $pending[0]['nom_abonnement']);
        $this->assertSame(['Second'], array_column(getStopRequests($this->db, null), 'prenom'));
    }

    public function testArretAccepteRetireLAbonnementEtSesAvantages(): void
    {
        $adherentId = $this->member('plus');
        $this->register($adherentId, 1);
        $requestId = $this->requestStop($adherentId);

        $result = acceptStopRequest($this->db, $requestId, 100, 'À bientôt !', $this->now);

        $this->assertSame('accepted', $result['status']);
        $this->assertSame(1, $result['cancelled']);
        $this->assertNull(getMemberSubscription($this->db, $adherentId));
        $this->assertSame('absent', $this->statusOf($adherentId, 1));
        $this->assertSame('no_subscription', $this->register($adherentId, 2));
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM changements_abonnement WHERE id_adherent = $adherentId AND type = 'arret'")->fetchColumn());

        // Réponse visible sur le profil
        $latest = getLatestStopRequest($this->db, $adherentId);
        $this->assertSame('acceptee', $latest['statut']);
        $this->assertSame('À bientôt !', $latest['reponse']);
        $this->assertSame('Plus', $latest['nom_abonnement']);
    }

    public function testArretAccepteLibereLaPlaceAuProchainDeLaListe(): void
    {
        $leaving = $this->member('premium', 'Partant');
        $this->register($leaving, 6);
        $this->db->exec("UPDATE reservations SET statut = 'confirmee' WHERE id_cours = 6");
        $waiting = $this->member('basic', 'Suivant');
        $this->register($waiting, 6);

        acceptStopRequest($this->db, $this->requestStop($leaving), 100, '', $this->now);

        $this->assertSame('en_attente', $this->statusOf($waiting, 6));
    }

    public function testArretRefuseAvecUneReponse(): void
    {
        $adherentId = $this->member('premium');
        $requestId  = $this->requestStop($adherentId);

        $this->assertSame('reason_required', refuseStopRequest($this->db, $requestId, 100, '   ', $this->now));
        $this->assertSame('refused', refuseStopRequest($this->db, $requestId, 100, 'Engagement jusqu\'au 31/12', $this->now));

        $this->assertSame('premium', getMemberSubscription($this->db, $adherentId)['code']);
        $latest = getLatestStopRequest($this->db, $adherentId);
        $this->assertSame('refusee', $latest['statut']);
        $this->assertSame('Engagement jusqu\'au 31/12', $latest['reponse']);
        // Une nouvelle demande est possible ensuite
        $this->assertSame('requested', requestSubscriptionStop($this->db, $adherentId, '', $this->now));
    }

    public function testAdherentAPrevenirParMail(): void
    {
        [$accountId] = createTestAdherent($this->db, ['email' => 'mail@example.com', 'prenom' => 'Sam'], true, 'plus');
        $requestId   = $this->requestStop(getAdherentIdByAccount($this->db, $accountId));

        $this->assertSame(['prenom' => 'Sam', 'email' => 'mail@example.com', 'nom_abonnement' => 'Plus'], getStopRequestMember($this->db, $requestId));
        $this->assertNull(getStopRequestMember($this->db, 999));
    }

    public function testDemandeDejaTraiteeOuIntrouvable(): void
    {
        $requestId = $this->requestStop($this->member());
        acceptStopRequest($this->db, $requestId, 100, '', $this->now);

        $this->assertSame('already_processed', acceptStopRequest($this->db, $requestId, 100, '', $this->now)['status']);
        $this->assertSame('already_processed', refuseStopRequest($this->db, $requestId, 100, 'Non', $this->now));
        $this->assertSame('not_found', acceptStopRequest($this->db, 999, 100, '', $this->now)['status']);
        $this->assertSame('not_found', refuseStopRequest($this->db, 999, 100, 'Non', $this->now));
    }

    public function testSansAbonnementOnPeutEnReprendreUn(): void
    {
        $adherentId = $this->member('basic');
        acceptStopRequest($this->db, $this->requestStop($adherentId), 100, '', $this->now);

        $this->assertSame('subscribed', changeSubscription($this->db, $adherentId, $this->subscriptionId('premium'), $this->now));
        $this->assertSame('requested', $this->register($adherentId, 4));
    }
}
