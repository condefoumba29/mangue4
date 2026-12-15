<?php
require_once __DIR__ . '/auth_guard.php';

$nomFichier = basename((string) ($_GET['file'] ?? ''));
if (!preg_match('/^[A-Za-z0-9_-]+\.html$/i', $nomFichier)) {
    http_response_code(404);
    exit('Page introuvable.');
}

$chemin = realpath(__DIR__ . DIRECTORY_SEPARATOR . $nomFichier);
$racine = realpath(__DIR__);
if ($chemin === false || $racine === false || dirname($chemin) !== $racine || !is_file($chemin)) {
    http_response_code(404);
    exit('Page introuvable.');
}

header('Content-Type: text/html; charset=utf-8');
readfile($chemin);
