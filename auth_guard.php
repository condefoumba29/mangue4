<?php
require_once __DIR__ . '/config_bdd.php';
require_once __DIR__ . '/securite_http.php';
require_once __DIR__ . '/url_crypto.php';

if (!function_exists('montantDebitCreditAffichage')) {
    function montantDebitCreditAffichage($valeur, int $decimales = 2): string
    {
        if ($valeur === null || $valeur === '' || !is_numeric($valeur) || (float) $valeur == 0.0) {
            return '';
        }

        return number_format((float) $valeur, $decimales, ',', ' ');
    }
}

if (!function_exists('anneeComptableParDefaut')) {
    function anneeComptableParDefaut(): int
    {
        static $annee = null;
        if ($annee !== null) {
            return $annee;
        }

        try {
            $pdo = new PDO(
                'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
                BDD_UTILISATEUR,
                BDD_MOT_DE_PASSE,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            // 1. L'exercice défini (page « Créer un exercice ») qui contient la date du jour.
            $tablePeriodes = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_periodes'")->fetchColumn();
            if ($tablePeriodes > 0) {
                $enCours = $pdo->query('SELECT exercice FROM exercices_periodes WHERE CURDATE() BETWEEN date_debut AND date_fin LIMIT 1')->fetchColumn();
                if ($enCours !== false && $enCours !== null) {
                    return $annee = (int) $enCours;
                }
            }
            // 2. À défaut : la dernière année qui contient des écritures.
            $derniereAnnee = $pdo->query(
                "SELECT MAX(CAST(annee AS UNSIGNED))
                 FROM comptes_syscohada8
                 WHERE TRIM(CAST(annee AS CHAR)) REGEXP '^[0-9]{4}$'
                   AND CAST(annee AS UNSIGNED) BETWEEN 2000 AND 2100"
            )->fetchColumn();
            $annee = $derniereAnnee === false || $derniereAnnee === null ? (int) date('Y') : (int) $derniereAnnee;
        } catch (Throwable $exception) {
            error_log('Année comptable par défaut : ' . $exception->getMessage());
            $annee = (int) date('Y');
        }

        return $annee;
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Pages réservées aux utilisateurs connectés : jamais mises en cache (navigateur, serveur
// ou CDN), sinon on peut voir une ancienne copie avec un jeton de formulaire périmé.
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');

if (empty($_SESSION['utilisateur_id'])) {
    if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'recherche_comptes.php') {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Connexion requise.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: index.php?connexion=requise');
    exit;
}

if (empty($_SESSION['csrf_auth']) || !is_string($_SESSION['csrf_auth'])) {
    $_SESSION['csrf_auth'] = bin2hex(random_bytes(32));
}

if (!function_exists('exigerCsrfPost')) {
    function exigerCsrfPost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }

        $jeton = $_POST['csrf_token'] ?? '';
        if (!is_string($jeton) || !hash_equals((string) ($_SESSION['csrf_auth'] ?? ''), $jeton)) {
            http_response_code(403);
            exit('Le formulaire a expiré. Rechargez la page et réessayez.');
        }
    }
}

normaliserParametresGetChiffres();
