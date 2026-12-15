<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false]);
    exit;
}
exigerCsrfPost();

$tiersJava = trim((string) ($_POST['tiers_java'] ?? ''));
$intituleCompte = trim((string) ($_POST['intitule_compte'] ?? ''));

if ($tiersJava === '' && $intituleCompte === '') {
    unset($_SESSION['tiers_java'], $_SESSION['intitule_compte']);
    echo json_encode(['success' => true, 'cleared' => true]);
    exit;
}

if ($tiersJava !== '') {
    $_SESSION['tiers_java'] = $tiersJava;
}
if ($intituleCompte !== '') {
    $_SESSION['intitule_compte'] = $intituleCompte;
}

echo json_encode(['success' => true, 'cleared' => false]);
