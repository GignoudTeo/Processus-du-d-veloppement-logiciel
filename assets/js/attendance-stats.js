// Page Statistiques : graphiques de fréquentation de la salle (US37)
(function () {
    if (typeof Chart === 'undefined') return;

    const yellow = '#ffd100';
    const axes = {
        x: { ticks: { color: '#a3a3a3' }, grid: { color: '#2a2a2a' } },
        y: { beginAtZero: true, ticks: { color: '#a3a3a3' }, grid: { color: '#2a2a2a' } },
    };
    const tooltip = function (context) {
        return ' ' + String(context.parsed.y).replace('.', ',') + ' personne(s) en moyenne';
    };

    function barChart(canvas, labels, values) {
        return new Chart(canvas, {
            type: 'bar',
            data: { labels: labels, datasets: [{ data: values, backgroundColor: yellow, borderRadius: 4 }] },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: tooltip } } },
                scales: axes,
            },
        });
    }

    // Personnes par jour de la semaine
    const daysCanvas = document.getElementById('attendance-days-chart');
    if (daysCanvas) {
        const days = JSON.parse(daysCanvas.dataset.days);
        barChart(daysCanvas, days.map(function (d) { return d.jour; }), days.map(function (d) { return d.moyenne; }));
    }

    // Personnes par tranche horaire, pour tous les jours ou un jour choisi
    const hoursCanvas = document.getElementById('attendance-hours-chart');
    if (hoursCanvas) {
        const hours = JSON.parse(hoursCanvas.dataset.hours);
        const labels = hours[0].map(function (_, hour) { return hour + ' h'; });
        const chart = barChart(hoursCanvas, labels, hours[0]);

        const select = document.getElementById('attendance-day');
        select.addEventListener('change', function () {
            chart.data.datasets[0].data = hours[select.value];
            chart.update();
        });
    }

    // Adhérents par abonnement
    const membersCanvas = document.getElementById('subscription-chart');
    if (membersCanvas) {
        const members = JSON.parse(membersCanvas.dataset.members);
        new Chart(membersCanvas, {
            type: 'doughnut',
            data: {
                labels: members.map(function (m) { return m.abonnement; }),
                datasets: [{
                    data: members.map(function (m) { return m.adherents; }),
                    backgroundColor: ['#a3a3a3', '#e6bc00', '#ffd100', '#ff6b6b'],
                    borderColor: '#161616',
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'bottom', labels: { color: '#ffffff' } } },
            },
        });
    }
})();
