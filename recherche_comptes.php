<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php
header('Content-Type: application/json; charset=utf-8');

try {
    $terme = trim((string) ($_GET['q'] ?? ''));
    if (mb_strlen($terme) < 2 || mb_strlen($terme) > 80) {
        echo json_encode(['success' => true, 'comptes' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $pdo = new PDO(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
        $requete = $pdo->prepare("SELECT code, MAX(libelle) AS libelle, MAX(compte_mouvement) AS imputable
        FROM comptes_syscohada8
                WHERE (CAST(code AS CHAR) LIKE :code OR libelle LIKE :libelle)
                GROUP BY code
                ORDER BY CASE WHEN CAST(code AS CHAR) LIKE :code_debut THEN 0 ELSE 1 END, code ASC
        LIMIT 20");
    $motif = '%' . $terme . '%';
    $requete->execute([
                ':code' => $motif,
        ':libelle' => $motif,
                ':code_debut' => $terme . '%',
    ]);
    echo json_encode([
        'success' => true,
        'comptes' => array_map(static function (array $compte): array {
            return [
                'code' => (string) $compte['code'],
                'libelle' => (string) $compte['libelle'],
                'imputable' => (bool) $compte['imputable'],
            ];
        }, $requete->fetchAll()),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Impossible de récupérer la liste des comptes.'], JSON_UNESCAPED_UNICODE);
}
