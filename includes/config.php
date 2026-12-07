<?php
// Configuration générale du site : constantes, identifiants SMTP et connexion à la base Supabase (PostgreSQL).
// Chaque valeur peut être remplacée par une variable d'environnement ou par includes/config.local.php (non versionné).

define('APP_NAME', 'FitPass');

// Toutes les dates sont stockées en UTC dans la base et affichées à l'heure de Paris
const PLANNING_TIMEZONE = 'Europe/Paris';

// Clé qui signe les QR codes d'accès, et durée de validité d'un code (en secondes)
define('QR_SECRET', getenv('QR_SECRET') ?: '419f670236d1302ff394668dec85b78ee915dc59893bf04be3125efbe19fca31');
define('QR_VALIDITY', 60);

// Identifiants SMTP (Gmail) dans config.local.php, non versionné
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}
// Adresse du site, pour les liens envoyés par mail
defined('APP_URL') || define('APP_URL', 'http://localhost:8082');
defined('SMTP_HOST') || define('SMTP_HOST', 'smtp.gmail.com');
defined('SMTP_PORT') || define('SMTP_PORT', 587);
defined('SMTP_USER') || define('SMTP_USER', '');
defined('SMTP_PASSWORD') || define('SMTP_PASSWORD', '');

// Connexion à la base, ouverte une seule fois par requête : le header, la page et le footer la partagent
// (chaque nouvelle connexion vers Supabase prend du temps).
function getDatabaseConnection(): PDO
{
    static $connection = null;
    if ($connection !== null) {
        return $connection;
    }

    // Pooler de connexions Supabase (région eu-west-1), port 6543.
    // Connexion directe possible : hôte db.rncillqcjbzxbebcuvfh.supabase.co, port 5432, utilisateur « postgres »
    $host     = getenv('DB_HOST') ?: 'aws-0-eu-west-1.pooler.supabase.com';
    $port     = getenv('DB_PORT') ?: '6543';
    $database = getenv('DB_NAME') ?: 'postgres';
    // Avec le pooler, l'utilisateur prend la forme postgres.<id du projet>
    $username = getenv('DB_USER') ?: 'postgres.rncillqcjbzxbebcuvfh';
    $password = getenv('DB_PASSWORD') ?: 'ProcesDev84';

    try {
        $connection = new PDO(
            "pgsql:host=$host;port=$port;dbname=$database",
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Le pooler Supabase (port 6543, mode transaction) peut changer de connexion entre deux requêtes :
                // une requête préparée côté serveur n'y existe plus (« prepared statement does not exist »).
                // PDO prépare donc les requêtes lui-même, avec le même échappement des paramètres
                PDO::ATTR_EMULATE_PREPARES   => true,
            ]
        );

        return $connection;
    } catch (PDOException $e) {
        // Le détail (hôte, utilisateur...) va dans le journal, jamais à l'écran
        error_log('Connexion à la base impossible : ' . $e->getMessage());
        http_response_code(503);
        die('Le site est momentanément indisponible, réessaie dans quelques instants.');
    }
}
