<?php
// Enregistre dans le journal d'audit les exports CSV faits depuis le navigateur (export_tableaux.js).
require_once __DIR__ . '/auth_guard.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
exigerCsrfPost();

$fichier = mb_substr(trim((string) ($_POST['fichier'] ?? '')), 0, 150);
$page = basename((string) ($_POST['page'] ?? ''));
$lignes = max(0, (int) ($_POST['lignes'] ?? 0));
if ($fichier === '' || !preg_match('/^[A-Za-z0-9_.-]+\.php$/', $page)) {
    http_response_code(400);
    exit;
}

auditerEvenement(auditConnexionBase(), 'EXPORT_CSV', 'Export CSV « ' . $fichier . ' » (' . $lignes . ' ligne(s))', ['page' => $page]);
http_response_code(204);
