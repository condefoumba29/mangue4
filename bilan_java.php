<?php
require_once __DIR__ . '/auth_guard.php';?>

<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Logiciel de gestion</title>
<link rel="stylesheet" href="mangue8.css">


    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">
    Bilan
</div>





<?php




if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$actifs = [];
$passifs = [];
$nonClasses = [];
$horsBilan = [];
$totalActif = 0.0;
$totalPassif = 0.0;
$totalHorsBilanDebiteur = 0.0;
$totalHorsBilanCrediteur = 0.0;
$resultatExercice = 0.0;
$erreur = '';

function echapper($valeur)
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantBilan($valeur)
{
    return number_format((float) $valeur, 2, ',', ' ');
}

function montantDebitCreditAffichage($valeur)
{
    if ($valeur === null || $valeur === '' || !is_numeric($valeur) || (float) $valeur == 0.0) {
        return '';
    }
    return number_format((float) $valeur, 2, ',', ' ');
}

try {
    $pdo = new PDO(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $dateOuvertureBilan = sprintf('%04d-01-01', $anneeSelection);
    $tableExercicesExiste = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'exercices_comptables'"
    )->fetchColumn();
    if ($tableExercicesExiste > 0) {
        $requeteOuverture = $pdo->prepare(
            "SELECT date_ouverture FROM exercices_comptables
             WHERE exercice < :exercice
               AND date_ouverture >= :debut_annee
               AND date_ouverture < :debut_annee_suivante
             ORDER BY exercice DESC LIMIT 1"
        );
        $requeteOuverture->execute([
            ':exercice' => $anneeSelection,
            ':debut_annee' => sprintf('%04d-01-01', $anneeSelection),
            ':debut_annee_suivante' => sprintf('%04d-01-01', $anneeSelection + 1),
        ]);
        $dateTrouvee = $requeteOuverture->fetchColumn();
        if ($dateTrouvee) {
            $dateOuvertureBilan = (string) $dateTrouvee;
        }
    }

    $requete = $pdo->prepare("SELECT mouvements.compte,
            COALESCE(
                NULLIF(MAX(p.libelle), ''),
                NULLIF(MAX(p.intitule_compte), ''),
                CONCAT('Compte ', mouvements.compte)
            ) AS intitule,
            COALESCE(MAX(p.classe), CAST(LEFT(mouvements.compte, 1) AS UNSIGNED)) AS classe,
            COALESCE(MAX(p.categorie_compte), '') AS categorie,
            SUM(mouvements.debit) AS debit_cumule,
            SUM(mouvements.credit) AS credit_cumule,
            SUM(mouvements.debit) AS debit_exercice,
            SUM(mouvements.credit) AS credit_exercice
        FROM (
            SELECT LEFT(TRIM(CAST(e.compte AS CHAR)), 3) AS compte,
                   COALESCE(e.debit, 0) AS debit,
                   COALESCE(e.credit, 0) AS credit
            FROM comptes_syscohada8 AS e
            WHERE e.date IS NOT NULL
              AND e.date >= :date_ouverture
              AND CAST(e.annee AS UNSIGNED) = :annee_filter
              AND e.compte IS NOT NULL
              AND TRIM(e.compte) <> ''
              AND e.compte <> 0
        ) AS mouvements
        LEFT JOIN (
            SELECT TRIM(CAST(code AS CHAR)) AS code,
                MAX(libelle) AS libelle,
                MAX(libelle) AS intitule_compte,
                MAX(classe) AS classe,
                MAX(categorie_compte) AS categorie_compte
            FROM comptes_syscohada
            WHERE code IS NOT NULL AND TRIM(CAST(code AS CHAR)) <> ''
            GROUP BY TRIM(CAST(code AS CHAR))
        ) AS p ON p.code = mouvements.compte
        GROUP BY mouvements.compte
        HAVING SUM(mouvements.debit) <> 0 OR SUM(mouvements.credit) <> 0
        ORDER BY mouvements.compte ASC");

    $parametres = [
        ':annee_filter' => $anneeSelection,
        ':date_ouverture' => $dateOuvertureBilan,
    ];

    $requete->execute($parametres);

    foreach ($requete->fetchAll() as $ligne) {
        $compte = (string) $ligne['compte'];
        $intitule = (string) $ligne['intitule'];
        $classe = (int) $ligne['classe'];
        $categorie = strtoupper((string) $ligne['categorie']);
        $debitCumule = (float) $ligne['debit_cumule'];
        $creditCumule = (float) $ligne['credit_cumule'];
        $soldeDebiteur = max($debitCumule - $creditCumule, 0);
        $soldeCrediteur = max($creditCumule - $debitCumule, 0);

        if (str_starts_with(trim($compte), '13')) {
            continue;
        }

        if (in_array($classe, [6, 7, 8], true)) {
            $resultatExercice += (float) $ligne['credit_exercice'] - (float) $ligne['debit_exercice'];
            continue;
        }

        if ($classe === 9) {
            $horsBilan[] = [
                'compte' => $compte,
                'intitule' => $intitule,
                'debit' => $soldeDebiteur,
                'credit' => $soldeCrediteur,
            ];
            $totalHorsBilanDebiteur += $soldeDebiteur;
            $totalHorsBilanCrediteur += $soldeCrediteur;
            continue;
        }

        if (!in_array($classe, [1, 2, 3, 4, 5], true)) {
            continue;
        }

        $cote = '';
        $solde = 0.0;

        if (str_starts_with(trim($compte), '41') && !str_starts_with(trim($compte), '419')) {
            // Clients : toujours à l'actif (solde débiteur moins créditeur), sauf 419 avances reçues.
            $cote = 'actif';
            $solde = $soldeDebiteur - $soldeCrediteur;
        } elseif ($categorie === 'MIXTE' || ($categorie === '' && in_array($classe, [4, 5], true))) {
            if ($soldeDebiteur > 0) {
                $cote = 'actif';
                $solde = $soldeDebiteur;
            } elseif ($soldeCrediteur > 0) {
                $cote = 'passif';
                $solde = $soldeCrediteur;
            } else {
                continue;
            }
        } elseif ($categorie === 'ACTIF' || ($categorie === '' && in_array($classe, [2, 3], true))) {
            $cote = 'actif';
            $solde = $soldeDebiteur - $soldeCrediteur;
        } elseif ($categorie === 'PASSIF' || ($categorie === '' && $classe === 1)) {
            $cote = 'passif';
            $solde = $soldeCrediteur - $soldeDebiteur;
        } else {
            $nonClasses[] = [
                'compte' => $compte,
                'intitule' => $intitule,
                'solde' => $soldeDebiteur - $soldeCrediteur,
            ];
            continue;
        }

        if (abs($solde) < 0.00001) {
            continue;
        }

        $element = ['compte' => $compte, 'intitule' => $intitule, 'solde' => $solde];
        if ($cote === 'actif') {
            $actifs[] = $element;
            $totalActif += $solde;
        } elseif ($cote === 'passif') {
            $passifs[] = $element;
            $totalPassif += $solde;
        }
    }

    if (abs($resultatExercice) > 0.00001) {
        $intituleResultat = $resultatExercice > 0
            ? 'Résultat — bénéfice de l’exercice'
            : 'Résultat — perte de l’exercice';
        $soldeResultat = (float) $resultatExercice;
        $passifs[] = [
            'compte' => 'Résultat',
            'intitule' => $intituleResultat,
            'solde' => $soldeResultat,
        ];
        $totalPassif += $soldeResultat;
    }

} catch (Throwable $exception) {
    $erreur = 'Impossible de calculer le bilan. Vérifiez la connexion à la base mangue4 et la présence du plan comptable SYSCOHADA.';
}

$ecart = $totalActif - $totalPassif;
$nombreLignes = max(count($actifs), count($passifs));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bilan comptable</title>
    <style>
        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f3f3f3;
            color: #222;
        }
        .page {
            max-width: 1200px;
            margin: 30px auto;
            padding: 20px;
        }
        .carte {
            background: #fff;
            border: 1px solid #cfcfcf;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
            padding: 22px;
        }
        h1 {
            margin: 0 0 12px;
            font-size: 30px;
        }
        .description {
            color: #555;
            margin-bottom: 18px;
        }
        .controles {
            display: flex;
            align-items: end;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }
        .controles label {
            display: grid;
            gap: 6px;
            font-weight: bold;
        }
        .controles input,
        .controles button {
            min-height: 38px;
            padding: 8px 12px;
            border: 1px solid #b8b8b8;
            border-radius: 6px;
            font-size: 14px;
        }
        .controles button {
            background: #686868;
            color: #fff;
            cursor: pointer;
        }
        .table-wrap {
            overflow-x: auto;
            margin-top: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 800px;
        }
        th, td {
            border: 1px solid #d8d8d8;
            padding: 8px 10px;
            text-align: left;
        }
        th {
            background: #b9b9b9;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            font-size: 12px;
        }
        td.num {
            text-align: right;
            white-space: nowrap;
        }
        tr.total td {
            background: #e0e0e0;
            font-weight: bold;
        }
        .vide {
            background: #fafafa;
        }
        .resume {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            margin-top: 16px;
            padding: 12px 14px;
            background: #ececec;
            border: 1px solid #cfcfcf;
            font-weight: bold;
        }
        .ecart {
            margin-top: 14px;
            font-weight: bold;
        }
        .note {
            margin-top: 20px;
            padding: 12px 14px;
            background: #f4f4f4;
            border: 1px solid #d2d2d2;
        }
        .erreur {
            padding: 12px 14px;
            background: #fbeaea;
            border: 1px solid #cf8f8f;
            color: #7b2a2a;
            margin-bottom: 16px;
        }
        @media (max-width: 760px) {
            .page { padding: 12px; }
            .carte { padding: 14px; }
            table { min-width: 760px; }
        }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
    <div class="page">
        <div class="carte">
            <h1>Bilan comptable</h1>
            <p class="description">Affichage du bilan par exercice. Les comptes sont filtrés selon l’année comptable enregistrée dans la colonne <strong>annee</strong>, avec repli sur la date d’écriture si cette colonne est vide.</p>

            <form class="controles" method="get" action="bilan_java.php">
                <label>
                    Année
                    <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>" required>
                </label>
                <button type="submit">Afficher</button>
            </form>

            <?php if ($erreur !== ''): ?>
                <div class="erreur"><?php echo echapper($erreur); ?></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th colspan="3">Actif</th>
                                <th colspan="3">Passif</th>
                            </tr>
                            <tr>
                                <th>Compte</th>
                                <th>Intitulé</th>
                                <th>Solde</th>
                                <th>Compte</th>
                                <th>Intitulé</th>
                                <th>Solde</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($nombreLignes === 0): ?>
                                <tr>
                                    <td colspan="6">Aucun solde de bilan trouvé pour l’année <?php echo (int) $anneeSelection; ?>.</td>
                                </tr>
                            <?php else: ?>
                                <?php for ($index = 0; $index < $nombreLignes; $index++): ?>
                                    <?php $actif = $actifs[$index] ?? null; $passif = $passifs[$index] ?? null; ?>
                                    <tr>
                                        <?php if ($actif): ?>
                                            <td><?php echo echapper($actif['compte']); ?></td>
                                            <td><?php echo echapper($actif['intitule']); ?></td>
                                            <td class="num"><?php echo montantBilan($actif['solde']); ?></td>
                                        <?php else: ?>
                                            <td class="vide"></td>
                                            <td class="vide"></td>
                                            <td class="vide"></td>
                                        <?php endif; ?>

                                        <?php if ($passif): ?>
                                            <td><?php echo echapper($passif['compte']); ?></td>
                                            <td><?php echo echapper($passif['intitule']); ?></td>
                                            <td class="num"><?php echo (float) $passif['solde'] < 0 ? '- ' . montantBilan(abs((float) $passif['solde'])) : montantBilan($passif['solde']); ?></td>
                                        <?php else: ?>
                                            <td class="vide"></td>
                                            <td class="vide"></td>
                                            <td class="vide"></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endfor; ?>
                            <?php endif; ?>
                            <tr class="total">
                                <td colspan="2">Total actif</td>
                                <td class="num"><?php echo montantBilan($totalActif); ?></td>
                                <td colspan="2">Total passif</td>
                                <td class="num"><?php echo montantBilan($totalPassif); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="resume">
                    <span>Total actif : <?php echo montantBilan($totalActif); ?></span>
                    <span>Total passif : <?php echo montantBilan($totalPassif); ?></span>
                </div>

                <p class="ecart">
                    Écart actif - passif : <?php echo montantBilan($ecart); ?>
                    <?php echo abs($ecart) < 0.01 ? ' — bilan équilibré' : ' — bilan à vérifier'; ?>
                </p>

                <?php if ($horsBilan): ?>
                    <h2>Comptes hors bilan — classe 9</h2>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Compte</th>
                                    <th>Intitulé</th>
                                    <th>Solde débiteur</th>
                                    <th>Solde créditeur</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($horsBilan as $ligne): ?>
                                    <tr>
                                        <td><?php echo echapper($ligne['compte']); ?></td>
                                        <td><?php echo echapper($ligne['intitule']); ?></td>
                                        <td class="num"><?php echo montantDebitCreditAffichage($ligne['debit']); ?></td>
                                        <td class="num"><?php echo montantDebitCreditAffichage($ligne['credit']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr class="total">
                                    <td colspan="2">Totaux hors bilan</td>
                                    <td class="num"><?php echo montantBilan($totalHorsBilanDebiteur); ?></td>
                                    <td class="num"><?php echo montantBilan($totalHorsBilanCrediteur); ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if ($nonClasses): ?>
                    <div class="note">
                        <strong>Comptes sans catégorie :</strong>
                        <ul>
                            <?php foreach ($nonClasses as $ligne): ?>
                                <li><?php echo echapper($ligne['compte']); ?> — <?php echo echapper($ligne['intitule']); ?> (solde net <?php echo montantBilan($ligne['solde']); ?>)</li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>


</div>
</div>
</div>

</body>
</html>
