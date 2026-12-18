<?php
require_once __DIR__ . '/session_app.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

// Pas de blocage si le jeton CSRF est périmé (page restée ouverte ou mise en cache) :
// se déconnecter ne présente pas de risque, et le cookie de session SameSite=Lax
// n'est de toute façon pas envoyé par un formulaire venant d'un autre site.
header('Cache-Control: no-store, private');

// Traçabilité : la déconnexion est enregistrée avant d'effacer la session (qui porte l'identité).
if (!empty($_SESSION['utilisateur_id'])) {
    require_once __DIR__ . '/config_bdd.php';
    try {
        auditerEvenement(auditConnexionBase(), 'DECONNEXION', 'Déconnexion');
    } catch (Throwable $exception) {
        error_log('Audit (déconnexion) : ' . $exception->getMessage());
    }
}

$_SESSION = [];
$params = session_get_cookie_params();
if (ini_get('session.use_cookies')) {
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}
session_destroy();
header('Location: index.php?deconnecte=1');
exit;
