<?php
// Espace admin : demandes d'arrêt d'abonnement des adhérents (US32), en attente ou traitées.
// Accepter retire l'abonnement (et donc ses avantages) ; refuser demande une réponse. La réponse est affichée
// sur le profil de l'adhérent, qui reçoit aussi la décision par mail
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/subscriptions.php';

$user = requireAdmin();

$pageTitle  = 'Arrêts d\'abonnement';
$activePage = 'demandes-arret';

$db        = getDatabaseConnection();
$showDone  = ($_GET['onglet'] ?? '') === 'traitees';
$pageError = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $requestId = filter_var($_POST['id_demande'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action    = $_POST['action'] ?? '';
    $response  = (string) ($_POST['reponse'] ?? '');
    $now       = new DateTimeImmutable();

    if (!isValidCsrf($_POST['csrf_token'] ?? null)) {
        $pageError = 'La session a expiré, recharge la page et réessaie.';
    } elseif ($requestId === false || !in_array($action, ['accepter', 'refuser'], true)) {
        $pageError = 'Demande ou action invalide.';
    } else {
        try {
            // Lu avant le traitement : nom de l'abonnement au moment de la demande
            $member    = getStopRequestMember($db, $requestId);
            $cancelled = 0;

            if ($action === 'accepter') {
                $result    = acceptStopRequest($db, $requestId, (int) $user['id_compte'], $response, $now);
                $status    = $result['status'];
                $cancelled = $result['cancelled'];
                $done      = 'La demande est acceptée : l\'adhérent n\'a plus d\'abonnement.'
                    . ($cancelled > 0 ? ' Il a été retiré de ' . $cancelled . ' séance(s) à venir.' : '');
            } else {
                $status = refuseStopRequest($db, $requestId, (int) $user['id_compte'], $response, $now);
                $done   = 'La demande est refusée : l\'adhérent verra ta réponse sur son profil.';
            }

            if (in_array($status, ['accepted', 'refused'], true)) {
                // Mail à l'adhérent avec la décision et la réponse de l'admin
                $mailSent = $member && sendSubscriptionStopDecisionMail(
                    $member['email'], $member['prenom'], $member['nom_abonnement'] ?? '',
                    $status === 'accepted', trim($response), $cancelled
                );
                setFlash($done . ($mailSent ? ' Un mail a été envoyé à l\'adhérent.' : ' Le mail à l\'adhérent n\'a pas pu être envoyé.'));
                header('Location: demandes-arret.php');
                exit;
            }

            $messages = [
                'not_found'         => 'Cette demande est introuvable.',
                'already_processed' => 'Cette demande a déjà été traitée.',
                'reason_required'   => 'Indique la raison du refus : elle est affichée sur le profil de l\'adhérent.',
                'too_long'          => 'La réponse est trop longue (' . SUBSCRIPTION_TEXT_MAX . ' caractères maximum).',
            ];
            $pageError = $messages[$status] ?? 'La demande n\'a pas pu être traitée.';
        } catch (PDOException $e) {
            error_log('Demandes d\'arrêt : ' . $e->getMessage());
            $pageError = 'Une erreur est survenue pendant le traitement de la demande.';
        }
    }
}

try {
    $pendingCount = countPendingStopRequests($db);
    $requests     = getStopRequests($db, $showDone ? null : 'en_attente');
} catch (PDOException $e) {
    error_log('Demandes d\'arrêt : ' . $e->getMessage());
    $pendingCount = 0;
    $requests     = [];
    $pageError    = 'Les demandes ne sont pas disponibles pour le moment.';
}

$formatDate = fn (?string $date) => $date ? toLocalTime($date)->format('d/m/Y à H:i') : '';

require __DIR__ . '/includes/header.php';
?>

<section class="form-section">
    <div class="container admin-page">
        <p class="tag">Espace sécurisé</p>
        <h1>Arrêts d'<span class="highlight">abonnement</span></h1>
        <p class="lead">Les adhérents ne peuvent pas se désabonner seuls. Accepter une demande retire l'abonnement et ses avantages.</p>

        <?php if ($pageError): ?>
            <p class="form-alert" role="alert"><?= htmlspecialchars($pageError) ?></p>
        <?php endif; ?>

        <nav class="request-tabs" aria-label="Filtrer les demandes">
            <a href="demandes-arret.php" class="<?= $showDone ? '' : 'is-active' ?>">
                En attente <span class="request-count"><?= $pendingCount ?></span>
            </a>
            <a href="demandes-arret.php?onglet=traitees" class="<?= $showDone ? 'is-active' : '' ?>">Traitées</a>
        </nav>

        <?php if ($requests === []): ?>
            <p class="sports-message" role="status">
                <?= $showDone ? 'Aucune demande traitée pour le moment.' : 'Aucune demande en attente.' ?>
            </p>
        <?php endif; ?>

        <?php foreach ($requests as $request): ?>
            <?php $id = (int) $request['id_demande']; ?>
            <article class="form-card request-card" id="demande-<?= $id ?>">
                <header class="request-head">
                    <div>
                        <h2><?= htmlspecialchars(trim($request['prenom'] . ' ' . $request['nom'])) ?></h2>
                        <p class="muted-text"><?= htmlspecialchars($request['email']) ?> · demande du <?= $formatDate($request['date_demande']) ?></p>
                    </div>
                    <?php if ($request['statut'] === 'acceptee'): ?>
                        <span class="course-badge is-accepted">Acceptée</span>
                    <?php elseif ($request['statut'] === 'refusee'): ?>
                        <span class="course-badge is-full">Refusée</span>
                    <?php else: ?>
                        <span class="course-badge">En attente</span>
                    <?php endif; ?>
                </header>

                <dl class="request-answers">
                    <dt>Abonnement</dt>
                    <dd><?= htmlspecialchars($request['nom_abonnement'] ?? 'Inconnu') ?></dd>

                    <dt>Message</dt>
                    <dd><?= $request['motif'] ? nl2br(htmlspecialchars($request['motif'])) : '<span class="muted-text">Aucun message</span>' ?></dd>

                    <?php if ($request['statut'] !== 'en_attente'): ?>
                        <dt>Traitée le</dt>
                        <dd><?= $formatDate($request['date_traitement']) ?></dd>
                        <?php if ($request['reponse']): ?>
                            <dt>Réponse</dt>
                            <dd><?= nl2br(htmlspecialchars($request['reponse'])) ?></dd>
                        <?php endif; ?>
                    <?php endif; ?>
                </dl>

                <?php if ($request['statut'] === 'en_attente'): ?>
                    <div class="request-actions">
                        <details class="request-refuse">
                            <summary class="btn">Accepter</summary>
                            <form method="post" action="demandes-arret.php"
                                  onsubmit="return confirm('Accepter l\'arrêt ? L\'adhérent perdra son abonnement et ses inscriptions aux séances à venir.');">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="id_demande" value="<?= $id ?>">
                                <input type="hidden" name="action" value="accepter">
                                <div class="field">
                                    <label for="reponse-ok-<?= $id ?>">Message <span class="optional">(facultatif, affiché sur son profil)</span></label>
                                    <textarea id="reponse-ok-<?= $id ?>" name="reponse" rows="3" maxlength="<?= SUBSCRIPTION_TEXT_MAX ?>"
                                              placeholder="Ex. C'est noté, à bientôt chez FitPass !"></textarea>
                                </div>
                                <button type="submit" class="btn">Confirmer l'arrêt</button>
                            </form>
                        </details>

                        <details class="request-refuse">
                            <summary class="btn btn-danger">Refuser</summary>
                            <form method="post" action="demandes-arret.php">
                                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                <input type="hidden" name="id_demande" value="<?= $id ?>">
                                <input type="hidden" name="action" value="refuser">
                                <div class="field">
                                    <label for="reponse-ko-<?= $id ?>">Raison du refus <span class="optional">(affichée sur son profil)</span></label>
                                    <textarea id="reponse-ko-<?= $id ?>" name="reponse" rows="3" required maxlength="<?= SUBSCRIPTION_TEXT_MAX ?>"
                                              placeholder="Ex. Ton abonnement est engagé jusqu'à la fin du mois."></textarea>
                                </div>
                                <button type="submit" class="btn btn-danger">Confirmer le refus</button>
                            </form>
                        </details>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
