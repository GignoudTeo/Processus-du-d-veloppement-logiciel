<?php
// Les 3 abonnements (Basic, Plus, Premium) et leurs avantages, lus en base (US30). Aucun paiement n'est géré.
// Un adhérent connecté voit son abonnement actuel et change d'abonnement depuis son profil (compte.php)
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/subscriptions.php';

$pageTitle  = 'Abonnements';
$activePage = 'abonnements';

$user          = currentUser();
$subscriptions = [];
$currentId     = null;
$isAdherent    = false;
$pageError     = null;

try {
    $db            = getDatabaseConnection();
    $subscriptions = getSubscriptions($db);

    $adherentId = $user ? getAdherentIdByAccount($db, $user['id_compte']) : null;
    $isAdherent = $adherentId !== null;
    if ($isAdherent) {
        $current   = getMemberSubscription($db, $adherentId);
        $currentId = $current ? (int) $current['id_abonnement'] : null;
    }
} catch (PDOException $e) {
    error_log('Abonnements : ' . $e->getMessage());
    $pageError = 'Les abonnements ne sont pas disponibles pour le moment.';
}

require __DIR__ . '/includes/header.php';
?>

<section class="form-section">
    <div class="container">
        <p class="tag">Nos formules</p>
        <h1>Choisis ton <span class="highlight">abonnement</span></h1>
        <p class="lead">Trois formules, sans engagement de paiement sur le site : compare leurs avantages et choisis celle qui te convient.</p>

        <?php if ($pageError): ?>
            <p class="form-alert" role="alert"><?= htmlspecialchars($pageError) ?></p>
        <?php endif; ?>

        <div class="subscription-grid">
            <?php foreach ($subscriptions as $plan): ?>
                <?php $isCurrent = (int) $plan['id_abonnement'] === $currentId; ?>
                <article class="subscription-plan<?= $plan['code'] === 'premium' ? ' is-featured' : '' ?><?= $isCurrent ? ' is-current' : '' ?>">
                    <header>
                        <h2><?= htmlspecialchars($plan['nom']) ?></h2>
                        <?php if ($isCurrent): ?>
                            <span class="course-badge is-accepted">Mon abonnement</span>
                        <?php endif; ?>
                    </header>
                    <?php if ($plan['description']): ?>
                        <p class="muted-text"><?= htmlspecialchars($plan['description']) ?></p>
                    <?php endif; ?>

                    <dl class="subscription-perks">
                        <dt>Séances avec coach</dt>
                        <dd><?= formatCoachSessions($plan) ?></dd>
                        <dt>Accès à la salle</dt>
                        <dd><?= formatAccessHours($plan) ?></dd>
                        <dt>Priorité en liste d'attente</dt>
                        <dd><?= formatWaitingListPriority($plan) ?></dd>
                    </dl>

                    <?php if (!$user): ?>
                        <a href="inscription.php?abonnement=<?= urlencode($plan['code']) ?>" class="btn btn-block">Choisir <?= htmlspecialchars($plan['nom']) ?></a>
                    <?php elseif ($isAdherent && !$isCurrent): ?>
                        <a href="compte.php#abonnement" class="btn btn-outline btn-block">Choisir depuis mon profil</a>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>

        <?php if (!$user): ?>
            <p class="muted-text subscription-note">Tu choisis ton abonnement en créant ton compte, et tu pourras en changer à tout moment depuis ton profil.</p>
        <?php endif; ?>
    </div>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
