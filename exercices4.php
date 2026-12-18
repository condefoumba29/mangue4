<?php
require_once __DIR__ . '/auth_guard.php';
exigerCsrfPost();

$pdo = null;
$message = '';
$typeMessage = '';

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $message = 'La suppression et la modification des exercices clôturés sont interdites.';
        $typeMessage = 'error';
    }

    $clotures = $pdo->query(
        'SELECT exercice, date_cloture, date_ouverture, resultat_net FROM exercices_comptables ORDER BY exercice ASC'
    )->fetchAll();

    $premierExercice = $clotures ? (int) $clotures[0]['exercice'] : null;
} catch (Throwable $e) {
    $message = 'Impossible de gérer les exercices clôturés. Vérifiez la base mangue4 et la table exercices_comptables.';
    $typeMessage = 'error';
    $clotures = [];
    $premierExercice = null;
}

function echapperExercice($valeur) {
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Exercices comptables</title>
    <style>
        body { font-family: Arial, sans-serif; background: #f2f2f2; margin: 0; }
        .wrap { max-width: 900px; margin: 40px auto; background: #fff; border: 1px solid #d8d8d8; padding: 24px; box-shadow: 0 3px 12px rgba(0,0,0,0.06); }
        h1 { margin-top: 0; }
        .form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin: 18px 0; }
        .form label { display: grid; gap: 6px; font-weight: bold; }
        .form input, .form button { min-height: 38px; border-radius: 4px; border: 1px solid #bcbcbc; padding: 6px 10px; }
        .form button { background: #7c1f1f; color: #fff; border: none; cursor: pointer; }
        .message { padding: 10px 12px; margin-bottom: 14px; border: 1px solid #d4d4d4; }
        .message.success { background: #edf8ee; border-color: #afd5b5; color: #1f5f32; }
        .message.error { background: #fbeaea; border-color: #d8a7a7; color: #7a1f1f; }
        table { width: 100%; border-collapse: collapse; margin-top: 18px; }
        th, td { border: 1px solid #d7d7d7; padding: 8px; text-align: left; }
        th { background: #ebebeb; }
        .muted { color: #666; }
    </style>
</head>
<body>
    <div class="wrap">
        <h1>Exercices clôturés</h1>

        <?php if ($message !== ''): ?>
            <div class="message <?php echo $typeMessage; ?>"><?php echo echapperExercice($message); ?></div>
        <?php endif; ?>

        <?php if ($premierExercice !== null): ?>
            <p class="muted">Premier exercice enregistré : <strong><?php echo (int) $premierExercice; ?></strong></p>
            <p class="muted">Cet exercice clôturé est définitivement protégé contre toute modification ou suppression.</p>
        <?php else: ?>
            <p class="muted">Aucune clôture enregistrée pour le moment.</p>
        <?php endif; ?>

        <?php if (!empty($clotures)): ?>
            <table>
                <thead>
                    <tr>
                        <th>Exercice</th>
                        <th>Date clôture</th>
                        <th>Date ouverture</th>
                        <th>Résultat net</th>
                        <th>État</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($clotures as $cloture): ?>
                        <tr>
                            <td><?php echo (int) $cloture['exercice']; ?></td>
                            <td><?php echo echapperExercice($cloture['date_cloture']); ?></td>
                            <td><?php echo echapperExercice($cloture['date_ouverture']); ?></td>
                            <td><?php echo echapperExercice(number_format((float) $cloture['resultat_net'], 0, ',', ' ')); ?></td>
                            <td><span class="muted">Définitif</span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</body>
</html>

 