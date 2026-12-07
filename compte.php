<?php
// Espace adhérent « Mon profil » : abonnement (changer d'abonnement, demander son arrêt à l'admin),
// modifier ses informations, changer de mot de passe, supprimer son compte
require_once __DIR__ . '/includes/accounts.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/form.php';
require_once __DIR__ . '/includes/subscriptions.php';

$user = requireLogin();

$pageTitle  = 'Mon compte';
$activePage = 'compte';

$accountId = $user['id_compte'];
$db        = getDatabaseConnection();
$profile   = getAdherentProfile($db, $accountId);

$data           = $profile ?? [];
$profileErrors  = [];
$passwordErrors = [];
$deleteErrors   = [];
$globalError    = null;
$now            = new DateTimeImmutable();
$adherentId     = $profile ? getAdherentIdByAccount($db, $accountId) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $profile) {
    $action = $_POST['action'] ?? '';

    try {
        if (!isValidCsrf($_POST['csrf_token'] ?? null)) {
            $globalError = 'La session a expiré, recharge la page et réessaie.';
        } elseif ($action === 'profil') {
            [$data, $profileErrors] = validateProfile($_POST);

            if ($profileErrors === [] && emailExists($db, $data['email'], $accountId)) {
                $profileErrors['email'] = 'Un compte existe déjà avec cette adresse mail.';
            }

            if ($profileErrors === []) {
                updateAdherentProfile($db, $accountId, $data);
                $_SESSION['user']['prenom'] = $data['prenom'];
                $_SESSION['user']['email']  = $data['email'];

                setFlash('Tes informations ont été mises à jour.');
                header('Location: compte.php');
                exit;
            }
        } elseif ($action === 'abonnement' && $adherentId !== null) {
            // Changement immédiat, sans paiement (US31)
            $subscriptionId = filter_var($_POST['id_abonnement'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $result         = $subscriptionId === false ? 'not_found' : changeSubscription($db, $adherentId, $subscriptionId, $now);
            $messages       = [
                'changed'    => 'Ton abonnement est changé : ses avantages s\'appliquent dès maintenant.',
                'subscribed' => 'Ton nouvel abonnement est actif : ses avantages s\'appliquent dès maintenant.',
                'same'       => 'C\'est déjà ton abonnement.',
                'not_found'  => 'Cet abonnement n\'existe pas.',
            ];
            setFlash($messages[$result]);
            header('Location: compte.php#abonnement');
            exit;
        } elseif ($action === 'arret_abonnement' && $adherentId !== null) {
            // Pas de désabonnement direct : la demande part à l'administrateur (US32)
            $result   = requestSubscriptionStop($db, $adherentId, (string) ($_POST['motif_arret'] ?? ''), $now);
            $messages = [
                'requested'       => 'Ta demande d\'arrêt est envoyée à l\'administrateur. Sa réponse s\'affichera ici.',
                'already_pending' => 'Tu as déjà une demande d\'arrêt en attente.',
                'no_subscription' => 'Tu n\'as pas d\'abonnement à arrêter.',
                'too_long'        => 'Ton message est trop long (' . SUBSCRIPTION_TEXT_MAX . ' caractères maximum).',
            ];
            setFlash($messages[$result]);
            header('Location: compte.php#abonnement');
            exit;
        } elseif ($action === 'mot_de_passe') {
            if (!checkPassword($db, $accountId, $_POST['actuel'] ?? '')) {
                $passwordErrors['actuel'] = 'Mot de passe actuel incorrect.';
            } else {
                $passwordErrors = validateNewPassword($_POST['mot_de_passe'] ?? '', $_POST['confirmation'] ?? '');
            }

            if ($passwordErrors === []) {
                updatePassword($db, $accountId, $_POST['mot_de_passe']);

                setFlash('Ton mot de passe a été modifié.');
                header('Location: compte.php');
                exit;
            }
        } elseif ($action === 'suppression') {
            if (!checkPassword($db, $accountId, $_POST['mot_de_passe_suppression'] ?? '')) {
                $deleteErrors['mot_de_passe_suppression'] = 'Mot de passe incorrect.';
            } else {
                deleteAccount($db, $accountId);
                logout();

                startSession();
                session_regenerate_id(true);
                setFlash('Ton compte a bien été supprimé.');
                header('Location: index.php');
                exit;
            }
        }
    } catch (PDOException $e) {
        // 23505 : adresse mail prise entre la vérification et l'enregistrement
        if ($e->getCode() === '23505') {
            $profileErrors['email'] = 'Un compte existe déjà avec cette adresse mail.';
        } else {
            error_log('Mon compte : ' . $e->getMessage());
            $globalError = 'Une erreur est survenue, réessaie plus tard.';
        }
    }
}

// Abonnement actuel, les autres abonnements possibles et la dernière demande d'arrêt
$subscription  = null;
$subscriptions = [];
$stopRequest   = null;
$remaining     = null;
if ($adherentId !== null) {
    try {
        $subscription  = getMemberSubscription($db, $adherentId);
        $subscriptions = getSubscriptions($db);
        $stopRequest   = getLatestStopRequest($db, $adherentId);
        $remaining     = getRemainingCoachSessions($db, $adherentId, $now);
    } catch (PDOException $e) {
        error_log('Mon compte (abonnement) : ' . $e->getMessage());
    }
}
$otherSubscriptions = array_filter(
    $subscriptions,
    fn (array $s) => $subscription === null || (int) $s['id_abonnement'] !== (int) $subscription['id_abonnement']
);
$stopPending = $stopRequest !== null && $stopRequest['statut'] === 'en_attente';

require __DIR__ . '/includes/header.php';
?>

<section class="form-section">
    <div class="container form-page">
        <p class="tag">Espace adhérent</p>
        <h1>Mon <span class="highlight">compte</span></h1>

        <?php if ($profile): ?>
            <?php $accountTab = 'compte'; require __DIR__ . '/includes/account_tabs.php'; ?>
        <?php endif; ?>

        <?php if (!$profile): ?>
            <p class="lead">La gestion du compte est réservée aux adhérents.</p>
        <?php else: ?>
            <?php if ($globalError): ?>
                <p class="form-alert" role="alert"><?= htmlspecialchars($globalError) ?></p>
            <?php endif; ?>

            <?php if ($adherentId !== null && $subscriptions !== []): ?>
                <div class="form-card subscription-card" id="abonnement">
                    <h2>Mon abonnement</h2>

                    <?php if ($subscription): ?>
                        <p class="subscription-current">
                            <span class="course-badge is-accepted"><?= htmlspecialchars($subscription['nom']) ?></span>
                            <?php if ($subscription['date_debut_abonnement']): ?>
                                depuis le <?= toLocalTime($subscription['date_debut_abonnement'])->format('d/m/Y') ?>
                            <?php endif; ?>
                        </p>
                        <dl class="subscription-perks">
                            <dt>Séances avec coach</dt>
                            <dd><?= formatCoachSessions($subscription) ?></dd>
                            <?php if ($remaining): ?>
                                <dt>Restantes en <?= $remaining['mois'] ?></dt>
                                <dd class="<?= $remaining['restantes'] === 0 ? 'is-empty' : '' ?>">
                                    <?= formatRemainingCoachSessions($remaining) ?>
                                </dd>
                            <?php endif; ?>
                            <dt>Accès à la salle</dt>
                            <dd><?= formatAccessHours($subscription) ?></dd>
                            <dt>Liste d'attente</dt>
                            <dd>Priorité <?= mb_strtolower(formatWaitingListPriority($subscription)) ?></dd>
                        </dl>
                    <?php else: ?>
                        <p class="muted-text">
                            Tu n'as plus d'abonnement : il te reste 0 séance avec coach, tu ne peux plus en réserver ni entrer dans la salle.
                            Choisis un abonnement pour en profiter à nouveau.
                        </p>
                    <?php endif; ?>

                    <?php if ($stopRequest): ?>
                        <div class="subscription-request is-<?= htmlspecialchars($stopRequest['statut']) ?>" role="status">
                            <?php if ($stopRequest['statut'] === 'en_attente'): ?>
                                <strong>Demande d'arrêt envoyée</strong> le <?= toLocalTime($stopRequest['date_demande'])->format('d/m/Y') ?> :
                                en attente de la réponse de l'administrateur.
                            <?php elseif ($stopRequest['statut'] === 'acceptee'): ?>
                                <strong>Demande d'arrêt acceptée</strong> le <?= toLocalTime($stopRequest['date_traitement'])->format('d/m/Y') ?>
                                (abonnement <?= htmlspecialchars($stopRequest['nom_abonnement'] ?? '') ?>).
                            <?php else: ?>
                                <strong>Demande d'arrêt refusée</strong> le <?= toLocalTime($stopRequest['date_traitement'])->format('d/m/Y') ?>.
                            <?php endif; ?>
                            <?php if ($stopRequest['reponse']): ?>
                                <p class="subscription-answer">Réponse de l'administrateur : « <?= nl2br(htmlspecialchars($stopRequest['reponse'])) ?> »</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <h3 class="subscription-subtitle"><?= $subscription ? 'Changer d\'abonnement' : 'Choisir un abonnement' ?></h3>
                    <p class="muted-text">
                        Le changement est immédiat et sans paiement.
                        <a href="abonnements.php">Comparer les abonnements</a>
                    </p>
                    <div class="subscription-choices">
                        <?php foreach ($otherSubscriptions as $other): ?>
                            <form method="post" action="compte.php"
                                  onsubmit="return confirm('Passer à l\'abonnement <?= htmlspecialchars($other['nom'], ENT_QUOTES) ?> ?');">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="abonnement">
                                <input type="hidden" name="id_abonnement" value="<?= (int) $other['id_abonnement'] ?>">
                                <button type="submit" class="btn btn-outline btn-block">
                                    Passer à <?= htmlspecialchars($other['nom']) ?>
                                    <small><?= formatCoachSessions($other) ?> · <?= formatAccessHours($other) ?></small>
                                </button>
                            </form>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($subscription && !$stopPending): ?>
                        <details class="subscription-stop">
                            <summary>Demander l'arrêt de mon abonnement</summary>
                            <form method="post" action="compte.php"
                                  onsubmit="return confirm('Envoyer la demande d\'arrêt à l\'administrateur ?');">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="action" value="arret_abonnement">
                                <p class="muted-text">
                                    Tu ne peux pas te désabonner toi-même : ta demande est envoyée à l'administrateur.
                                    S'il l'accepte, tu perds les avantages de ton abonnement et tes inscriptions aux séances à venir.
                                </p>
                                <div class="field">
                                    <label for="motif_arret">Message <span class="optional">(facultatif)</span></label>
                                    <textarea id="motif_arret" name="motif_arret" rows="3" maxlength="<?= SUBSCRIPTION_TEXT_MAX ?>"
                                              placeholder="Ex. Je déménage à la fin du mois."></textarea>
                                </div>
                                <button type="submit" class="btn btn-danger">Envoyer la demande d'arrêt</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <form class="form-card" method="post" action="compte.php" novalidate>
                <h2>Mes informations</h2>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="profil">

                <div class="form-grid">
                    <div class="field">
                        <label for="nom">Nom</label>
                        <input type="text" id="nom" name="nom" value="<?= old($data, 'nom') ?>"
                               autocomplete="family-name" maxlength="100" required>
                        <?= fieldError($profileErrors, 'nom') ?>
                    </div>

                    <div class="field">
                        <label for="prenom">Prénom</label>
                        <input type="text" id="prenom" name="prenom" value="<?= old($data, 'prenom') ?>"
                               autocomplete="given-name" maxlength="100" required>
                        <?= fieldError($profileErrors, 'prenom') ?>
                    </div>

                    <div class="field">
                        <label for="email">Adresse mail</label>
                        <input type="email" id="email" name="email" value="<?= old($data, 'email') ?>"
                               autocomplete="email" maxlength="191" required>
                        <?= fieldError($profileErrors, 'email') ?>
                    </div>

                    <div class="field">
                        <label for="telephone">Téléphone</label>
                        <input type="tel" id="telephone" name="telephone" value="<?= old($data, 'telephone') ?>"
                               autocomplete="tel" required>
                        <?= fieldError($profileErrors, 'telephone') ?>
                    </div>

                    <div class="field field-full">
                        <label for="date_naissance">Date de naissance</label>
                        <input type="date" id="date_naissance" name="date_naissance"
                               value="<?= old($data, 'date_naissance') ?>" max="<?= date('Y-m-d') ?>"
                               autocomplete="bday" required>
                        <?= fieldError($profileErrors, 'date_naissance') ?>
                    </div>
                </div>

                <button type="submit" class="btn btn-block">Enregistrer</button>
            </form>

            <form class="form-card" method="post" action="compte.php" novalidate>
                <h2>Changer mon mot de passe</h2>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="mot_de_passe">

                <div class="form-grid">
                    <div class="field field-full">
                        <label for="actuel">Mot de passe actuel</label>
                        <input type="password" id="actuel" name="actuel" autocomplete="current-password" required>
                        <?= fieldError($passwordErrors, 'actuel') ?>
                    </div>

                    <div class="field">
                        <label for="mot_de_passe">Nouveau mot de passe</label>
                        <input type="password" id="mot_de_passe" name="mot_de_passe"
                               autocomplete="new-password" minlength="8" required>
                        <?= fieldError($passwordErrors, 'mot_de_passe') ?>
                    </div>

                    <div class="field">
                        <label for="confirmation">Confirmer</label>
                        <input type="password" id="confirmation" name="confirmation"
                               autocomplete="new-password" minlength="8" required>
                        <?= fieldError($passwordErrors, 'confirmation') ?>
                    </div>
                </div>

                <button type="submit" class="btn btn-outline btn-block">Changer le mot de passe</button>
            </form>

            <div class="form-card">
                <h2>Devenir coach</h2>
                <p class="muted-text">Tu as envie d'animer des cours ? Remplis le questionnaire, un administrateur étudiera ta demande.</p>
                <a href="devenir-coach.php" class="btn btn-outline btn-block">Faire une demande</a>
            </div>

            <form class="form-card danger-card" method="post" action="compte.php" novalidate
                  onsubmit="return confirm('Supprimer définitivement ton compte ? Cette action est irréversible.');">
                <h2>Supprimer mon compte</h2>
                <p class="muted-text">Ton compte, tes informations et tes réservations seront supprimés définitivement.</p>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                <input type="hidden" name="action" value="suppression">

                <div class="form-grid form-grid-single">
                    <div class="field">
                        <label for="mot_de_passe_suppression">Confirme avec ton mot de passe</label>
                        <input type="password" id="mot_de_passe_suppression" name="mot_de_passe_suppression"
                               autocomplete="current-password" required>
                        <?= fieldError($deleteErrors, 'mot_de_passe_suppression') ?>
                    </div>
                </div>

                <button type="submit" class="btn btn-danger btn-block">Supprimer mon compte</button>
            </form>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
