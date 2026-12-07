// Actualise périodiquement la jauge d'occupation de la salle pour les adhérents.
(function () {
    const card = document.getElementById('gym-occupancy');
    if (!card) return;

    const count = document.getElementById('occupancy-count');
    const meter = document.getElementById('occupancy-meter');
    const capacity = document.getElementById('occupancy-capacity');
    let loading = false;

    async function refreshOccupancy() {
        if (loading) return;
        loading = true;

        try {
            const response = await fetch(card.dataset.endpoint, { cache: 'no-store' });
            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.error || 'Occupation indisponible.');
            }

            const present = Number(data.present);
            const total = Number(data.capacity);
            const percentage = total > 0 ? Math.min(100, Math.round(present / total * 100)) : 0;
            count.textContent = present + (present > 1 ? ' personnes présentes' : ' personne présente');
            meter.value = percentage;
            meter.setAttribute('aria-valuetext', percentage + ' % de la capacité');
            capacity.textContent = total > 0
                ? percentage + ' % de la capacité (' + total + ' places)'
                : 'Capacité non configurée';
        } catch (error) {
            count.textContent = error.message;
            capacity.textContent = '';
        } finally {
            loading = false;
        }
    }

    refreshOccupancy();
    window.setInterval(refreshOccupancy, 30000);
})();
