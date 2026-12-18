<?php
require_once __DIR__ . '/auth_guard.php';

header('Content-Type: application/json; charset=utf-8');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['utilisateur_id'])) {
    echo json_encode(['success' => false, 'message' => 'Connexion requise.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$terme = trim((string) ($_GET['q'] ?? ''));
if (strlen($terme) < 2) {
    echo json_encode(['success' => true, 'tiers' => []], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $motif = '%' . $terme . '%';
    $requete = $pdo->prepare(
        'SELECT numero_tiers, intitule, abrege, type_tiers, compte_collectif
         FROM plan_tiers
         WHERE numero_tiers LIKE :terme
            OR intitule LIKE :terme_2
            OR abrege LIKE :terme_3
            OR compte_collectif LIKE :terme_4
            OR CONCAT(compte_collectif, numero_tiers, COALESCE(abrege, \'\'), COALESCE(intitule, \'\')) LIKE :terme_5
         ORDER BY intitule, numero_tiers
         LIMIT 12'
    );
    $requete->execute([
        ':terme' => $motif,
        ':terme_2' => $motif,
        ':terme_3' => $motif,
        ':terme_4' => $motif,
        ':terme_5' => $motif,
    ]);

    $resultats = $requete->fetchAll();
    echo json_encode([
        'success' => true,
        'tiers' => array_map(static function ($tier) {
            $numero = trim((string) ($tier['numero_tiers'] ?? ''));
            $intitule = trim((string) ($tier['intitule'] ?? ''));
            $abrege = trim((string) ($tier['abrege'] ?? ''));
            $compteCollectif = trim((string) ($tier['compte_collectif'] ?? ''));
            $tiersJava = $compteCollectif . $numero . ($abrege !== '' ? $abrege : $intitule);
            return [
                'numero_tiers' => $numero,
                'intitule' => $intitule,
                'abrege' => $abrege,
                'type_tiers' => trim((string) ($tier['type_tiers'] ?? '')),
                'compte_collectif' => $compteCollectif,
                'tiers_java' => $tiersJava,
            ];
        }, $resultats),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    echo json_encode(['success' => false, 'message' => 'Recherche des tiers impossible.'], JSON_UNESCAPED_UNICODE);
}
