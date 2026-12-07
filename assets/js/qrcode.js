// QR code d'accès : affiché avec qrcode.js, puis remplacé par un nouveau code (api/qr-token.php)
// à la fin du compte à rebours, toutes les QR_VALIDITY secondes
(function () {
    const card = document.getElementById('qr-card');
    if (!card || typeof QRCode === 'undefined') return;

    const countdownEl = document.getElementById('qr-countdown');
    const progressBar = document.getElementById('qr-progress-bar');
    const validity = parseInt(card.dataset.validity, 10);

    const qr = new QRCode(document.getElementById('qr-code'), {
        text: card.dataset.token,
        width: 220,
        height: 220,
        colorDark: '#0a0a0a',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.M,
    });

    let remaining = validity;
    let refreshing = false;  // une seule demande à la fois, même si le serveur met plus d'une seconde à répondre

    function updateCountdown() {
        countdownEl.textContent = remaining;
        progressBar.style.width = (remaining / validity * 100) + '%';
    }

    async function refreshToken() {
        if (refreshing) return;
        refreshing = true;
        try {
            const response = await fetch('api/qr-token.php', { cache: 'no-store' });
            if (response.status === 401 || response.status === 404) {
                window.location.href = 'connexion.php'; // session expirée ou compte supprimé
                return;
            }
            if (response.status === 403) {
                window.location.reload(); // hors de la plage horaire de l'abonnement : la page l'explique
                return;
            }
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const data = await response.json();

            qr.makeCode(data.token);
            remaining = validity;
            updateCountdown();
        } catch (error) {
            console.error('Impossible de régénérer le QR code :', error);
            remaining = 5; // nouvel essai dans 5 s
        } finally {
            refreshing = false;
        }
    }

    setInterval(function () {
        remaining--;
        if (remaining <= 0) {
            refreshToken();
            return;
        }
        updateCountdown();
    }, 1000);
})();
