<?php
// Démarrage de la session de l'application : mêmes réglages partout (connexion,
// pages protégées, déconnexion). Si un fichier ouvrait la session avec un autre nom
// ou d'autres paramètres, il verrait une session vide (utilisateur « déconnecté »,
// « formulaire expiré »…).
if (!function_exists('demarrerSessionApplication')) {
    function demarrerSessionApplication(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        // Certains serveurs (VPS) n'ont pas de dossier de sessions configuré.
        if (ini_get('session.save_path') === '' && is_dir('/var/lib/php/session')) {
            ini_set('session.save_path', '/var/lib/php/session');
        }
        session_name('OPTIFLU_SESSION_V2');
        session_start();
    }
}

demarrerSessionApplication();
