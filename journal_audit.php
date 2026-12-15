<?php
require_once __DIR__ . '/auth_guard.php';

$pdo = null;
$evenements = [];
$erreur = '';
$filtreEvenement = trim((string) ($_GET['evenement'] ?? ''));
$filtreExercice = (int) ($_GET['exercice'] ?? 0);

try {
    $pdo = new PDO('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $tableExiste = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = 'mangue4' AND table_name = 'journal_audit'"
    )->fetchColumn();

    if ($tableExiste === 0) {
        $erreur = 'Le journal d’audit n’existe pas encore. Ouvrez une fois la page Fin d’exercice pour l’initialiser.';
    } else {
        $conditions = [];
        $params = [];

        if ($filtreEvenement !== '') {
            $conditions[] = 'evenement = :evenement';
            $params[':evenement'] = $filtreEvenement;
        }
        if ($filtreExercice > 0) {
            $conditions[] = 'exercice = :exercice';
            $params[':exercice'] = $filtreExercice;
        }

        $sql = 'SELECT id, evenement, utilisateur_id, utilisateur_nom, exercice, piece,
                       ancien_type, ancien_compte, detail, adresse_ip, created_at
                FROM journal_audit';
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 500';

        $requete = $pdo->prepare($sql);
        $requete->execute($params);
        $evenements = $requete->fetchAll();
    }

    $typesEvenements = $pdo->query(
        'SELECT DISTINCT evenement FROM journal_audit ORDER BY evenement ASC'
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $exception) {
    $erreur = 'Impossible de charger le journal d’audit.';
    $typesEvenements = [];
}

function echapperAudit($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function libelleEvenementAudit(string $evenement): string
{
    return match ($evenement) {
        'CLOTURE_EXERCICE' => 'Clôture réussie',
        'TENTATIVE_SUPPRESSION_EXERCICE_CLOTURE' => 'Suppression de clôture bloquée',
        'TENTATIVE_MODIFICATION_ECRITURE_CLOTURE' => 'Modification bloquée',
        'TENTATIVE_SUPPRESSION_ECRITURE_CLOTURE' => 'Suppression bloquée',
        default => $evenement,
    };
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Journal d’audit</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
        .audit-layout { width: min(1250px, calc(100% - 32px)); margin: 28px auto 56px; }
        .audit-panel { padding: 22px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
        .audit-panel h1 { margin: 0 0 18px; }
        .audit-filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; margin-bottom: 16px; }
        .audit-filters label { display: grid; gap: 5px; font-weight: 600; }
        .audit-filters select, .audit-filters input { min-width: 180px; min-height: 36px; padding: 5px 8px; border: 1px solid #aaa; border-radius: 4px; background: #fff; }
        .audit-filters button { min-height: 38px; padding: 6px 14px; border: 0; border-radius: 4px; background: #686868; color: #fff; font-weight: 600; cursor: pointer; }
        .audit-alert { padding: 10px 12px; border: 1px solid #d8b1b1; background: #f8eaea; color: #702020; }
        .audit-table-wrap { overflow-x: auto; }
        .audit-table { width: 100%; border-collapse: collapse; background: #fff; }
        .audit-table th, .audit-table td { padding: 8px 10px; border: 1px solid #d4d4d4; text-align: left; vertical-align: top; }
        .audit-table th { background: #d8d8d8; white-space: nowrap; }
        .audit-table td { min-width: 95px; }
        .audit-detail { max-width: 390px; white-space: normal; }
        .audit-badge { display: inline-block; padding: 4px 7px; border: 1px solid #bbb; border-radius: 12px; background: #efefef; white-space: nowrap; }
        @media (max-width: 700px) {
            .audit-layout { width: calc(100% - 20px); margin-top: 16px; }
            .audit-panel { padding: 15px; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <main class="audit-layout">
        <section class="audit-panel">
            <h1>Journal d’audit</h1>

            <form class="audit-filters" method="get" action="journal_audit.php">
                <label>Événement
                    <select name="evenement">
                        <option value="">Tous les événements</option>
                        <?php foreach ($typesEvenements as $typeEvenement): ?>
                            <option value="<?php echo echapperAudit($typeEvenement); ?>" <?php echo $filtreEvenement === $typeEvenement ? 'selected' : ''; ?>>
                                <?php echo echapperAudit(libelleEvenementAudit((string) $typeEvenement)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Exercice
                    <input type="number" name="exercice" min="1900" max="2200" value="<?php echo $filtreExercice > 0 ? $filtreExercice : ''; ?>" placeholder="Tous">
                </label>
                <button type="submit">Filtrer</button>
            </form>

            <?php if ($erreur !== ''): ?>
                <div class="audit-alert"><?php echo echapperAudit($erreur); ?></div>
            <?php elseif (empty($evenements)): ?>
                <p>Aucun événement enregistré.</p>
            <?php else: ?>
                <div class="audit-table-wrap">
                    <table class="audit-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Événement</th>
                                <th>Utilisateur</th>
                                <th>Exercice</th>
                                <th>Pièce</th>
                                <th>Compte</th>
                                <th>Détail</th>
                                <th>Adresse IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($evenements as $evenement): ?>
                                <tr>
                                    <td><?php echo echapperAudit($evenement['created_at']); ?></td>
                                    <td><span class="audit-badge"><?php echo echapperAudit(libelleEvenementAudit((string) $evenement['evenement'])); ?></span></td>
                                    <td><?php echo echapperAudit($evenement['utilisateur_nom'] ?: ($evenement['utilisateur_id'] ?: 'Système')); ?></td>
                                    <td><?php echo $evenement['exercice'] !== null ? (int) $evenement['exercice'] : '-'; ?></td>
                                    <td><?php echo $evenement['piece'] !== null ? (int) $evenement['piece'] : '-'; ?></td>
                                    <td><?php echo echapperAudit($evenement['ancien_compte'] ?: '-'); ?></td>
                                    <td class="audit-detail"><?php echo echapperAudit($evenement['detail']); ?></td>
                                    <td><?php echo echapperAudit($evenement['adresse_ip'] ?: '-'); ?></td>
                                </tr>
                            <?php endforeach;
                            ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
