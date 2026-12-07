<?php
// Section « Fréquentation de la salle » de la page Statistiques (US37).
// Attend $attendance (getAttendanceStatistics) et $members (getMembersBySubscription)
$totalMembers = array_sum(array_column($members, 'adherents'));
?>
<h2 class="stat-part-title">Fréquentation de <span class="highlight">la salle</span></h2>
<p class="muted-text">
    Calculée sur les venues terminées (entrée et sortie scannées, ou sortie clôturée automatiquement).
    <?php if ($attendance['jours'] > 0): ?>
        Moyennes sur <?= $attendance['jours'] ?> jour<?= $attendance['jours'] > 1 ? 's' : '' ?>, jours sans venue compris.
    <?php endif; ?>
</p>

<div class="stat-cards">
    <div class="stat-card"><strong><?= $attendance['venues'] ?></strong><span>venues sur la période</span></div>
    <div class="stat-card">
        <strong><?= $attendance['duree_moyenne'] === null ? '—' : formatDuration($attendance['duree_moyenne']) ?></strong>
        <span>durée moyenne d'une venue</span>
    </div>
    <div class="stat-card">
        <strong><?= $attendance['pic'] ? $attendance['pic']['heure'] . ' h' : '—' ?></strong>
        <span>
            <?php if ($attendance['pic']): ?>
                pic d'affluence le <?= mb_strtolower($attendance['pic']['jour']) ?>
                (<?= str_replace('.', ',', (string) $attendance['pic']['moyenne']) ?> pers. en moyenne)
            <?php else: ?>
                pic d'affluence
            <?php endif; ?>
        </span>
    </div>
    <div class="stat-card"><strong><?= $totalMembers ?></strong><span>adhérents</span></div>
</div>

<?php if ($attendance['venues'] === 0): ?>
    <p class="sports-message" role="status">Aucune venue terminée sur cette période.</p>
<?php else: ?>
    <div class="stat-chart-grid">
        <div class="form-card stat-section">
            <h3>Personnes par jour</h3>
            <p class="muted-text">Nombre moyen d'adhérents venus, selon le jour de la semaine.</p>
            <div class="progression-chart">
                <canvas id="attendance-days-chart" aria-label="Nombre moyen de personnes par jour de la semaine"
                        data-days="<?= htmlspecialchars(json_encode($attendance['par_jour']), ENT_QUOTES) ?>"></canvas>
            </div>
        </div>

        <div class="form-card stat-section">
            <div class="progression-chart-head">
                <h3>Personnes par tranche horaire</h3>
                <div class="field">
                    <label for="attendance-day" class="visually-hidden">Jour</label>
                    <select id="attendance-day">
                        <option value="0">Tous les jours</option>
                        <?php foreach (ATTENDANCE_WEEKDAYS as $weekday => $label): ?>
                            <option value="<?= $weekday ?>"><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p class="muted-text">Nombre moyen de personnes présentes dans la salle pendant chaque heure.</p>
            <div class="progression-chart">
                <canvas id="attendance-hours-chart" aria-label="Nombre moyen de personnes présentes par tranche horaire"
                        data-hours="<?= htmlspecialchars(json_encode($attendance['par_heure']), ENT_QUOTES) ?>"></canvas>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="form-card stat-section">
    <h3>Adhérents par abonnement <span class="muted-text">(aujourd'hui)</span></h3>
    <div class="stat-chart-split">
        <div class="progression-chart stat-chart-small">
            <canvas id="subscription-chart" aria-label="Nombre d'adhérents par abonnement"
                    data-members="<?= htmlspecialchars(json_encode($members), ENT_QUOTES) ?>"></canvas>
        </div>
        <table class="admin-table">
            <thead><tr><th scope="col">Abonnement</th><th scope="col">Adhérents</th></tr></thead>
            <tbody>
                <?php foreach ($members as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars($row['abonnement']) ?></td>
                        <td class="stat-total"><strong><?= $row['adherents'] ?></strong><?= $bar($row['adherents'], max(1, ...array_column($members, 'adherents'))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
