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
    return number_format((float) $valeur, 0, ',', ' ');
}

function montantDebitCreditAffichage($valeur)
{
    if ($valeur === null || $valeur === '' || !is_numeric($valeur) || (float) $valeur == 0.0) {
        return '';
    }
    return number_format((float) $valeur, 0, ',', ' ');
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

    // Année affichée par défaut : la dernière année civile qui contient des écritures.
    if (!isset($_GET['annee'])) {
        $derniereAnnee = $pdo->query("SELECT MAX(YEAR(date)) FROM comptes_syscohada8
            WHERE date IS NOT NULL AND compte > 0 AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)")->fetchColumn();
        if ($derniereAnnee && (int) $derniereAnnee >= 2000 && (int) $derniereAnnee <= 2100) {
            $anneeSelection = (int) $derniereAnnee;
        }
    }

    // Période : l'année civile choisie (du 1er janvier au 31 décembre).
    $debutExercice = sprintf('%04d-01-01', $anneeSelection);
    $finExercice = sprintf('%04d-12-31', $anneeSelection);
    // Une année sans aucune écriture datée de cette année n'affiche rien, comme les autres pages.
    $compterAnnee = $pdo->prepare("SELECT COUNT(*) FROM comptes_syscohada8
        WHERE date BETWEEN :debut AND :fin AND compte > 0 AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)");
    $compterAnnee->execute([":debut" => $debutExercice, ":fin" => $finExercice]);
    $ecrituresAnnee = (int) $compterAnnee->fetchColumn();
    $tableExiste = static fn(string $table) => (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = " . $pdo->quote($table)
    )->fetchColumn() > 0;

    // Pièces d'à-nouveau et de clôture générées par « Fin d'exercice » : exclues, car elles ne font que reprendre
    // des soldes déjà comptés. Le bilan est ainsi cumulé depuis l'origine et reste juste, clôture faite ou non.
    $piecesExclues = [];
    if ($tableExiste('exercices_comptables')) {
        foreach ($pdo->query('SELECT piece_cloture, piece_ouverture FROM exercices_comptables') as $ligneExercice) {
            foreach (['piece_cloture', 'piece_ouverture'] as $colonne) {
                if (!empty($ligneExercice[$colonne])) {
                    $piecesExclues[] = (int) $ligneExercice[$colonne];
                }
            }
        }
    }
    $exclusion = $piecesExclues ? ' AND e.piece NOT IN (' . implode(',', $piecesExclues) . ')' : '';

    // Intitulés du plan comptable (compte exact, sinon ses 3 premiers chiffres).
    $plan = [];
    if ($tableExiste('comptes_syscohada')) {
        foreach ($pdo->query("SELECT TRIM(CAST(code AS CHAR)) AS code, MAX(libelle) AS libelle
                FROM comptes_syscohada WHERE code IS NOT NULL GROUP BY TRIM(CAST(code AS CHAR))") as $lignePlan) {
            $plan[(string) $lignePlan['code']] = (string) $lignePlan['libelle'];
        }
    }

    // Soldes par compte (sans regroupement : aucune compensation entre comptes), cumulés jusqu'à la fin de l'exercice.
    $requete = $pdo->prepare("SELECT CAST(e.compte AS CHAR) AS compte,
            MAX(TRIM(COALESCE(e.intitule_compte, ''))) AS intitule,
            SUM(CASE WHEN e.date >= :debut1 THEN COALESCE(e.debit, 0) ELSE 0 END) AS debit_exercice,
            SUM(CASE WHEN e.date >= :debut2 THEN COALESCE(e.credit, 0) ELSE 0 END) AS credit_exercice,
            SUM(COALESCE(e.debit, 0)) AS debit_cumule,
            SUM(COALESCE(e.credit, 0)) AS credit_cumule
        FROM comptes_syscohada8 AS e
        WHERE e.date IS NOT NULL AND e.date <= :fin AND e.compte > 0 $exclusion
        GROUP BY e.compte
        ORDER BY CAST(e.compte AS CHAR) ASC");
    $requete->execute([':debut1' => $debutExercice, ':debut2' => $debutExercice, ':fin' => $finExercice]);

    $resultatsAnterieurs = 0.0;
    $groupes = ["actif" => [], "passif" => []];
    foreach ($ecrituresAnnee > 0 ? $requete->fetchAll() : [] as $ligne) {
        $compte = trim((string) $ligne['compte']);
        $classe = (int) substr($compte, 0, 1);
        $intitule = (string) $ligne['intitule'];
        if ($intitule === '') {
            $intitule = $plan[$compte] ?? ($plan[substr($compte, 0, 3)] ?? ('Compte ' . $compte));
        }

        if (in_array($classe, [6, 7, 8], true)) {
            // Résultat de l'exercice ; les exercices antérieurs vont en report à nouveau.
            $resultatExercice += (float) $ligne['credit_exercice'] - (float) $ligne['debit_exercice'];
            $resultatsAnterieurs += ((float) $ligne['credit_cumule'] - (float) $ligne['debit_cumule'])
                - ((float) $ligne['credit_exercice'] - (float) $ligne['debit_exercice']);
            continue;
        }

        $solde = round((float) $ligne['debit_cumule'] - (float) $ligne['credit_cumule'], 2);
        if (abs($solde) < 0.005) {
            continue;
        }

        if ($classe === 9) {
            $horsBilan[] = [
                'compte' => $compte,
                'intitule' => $intitule,
                'debit' => max($solde, 0),
                'credit' => max(-$solde, 0),
            ];
            $totalHorsBilanDebiteur += max($solde, 0);
            $totalHorsBilanCrediteur += max(-$solde, 0);
            continue;
        }
        if (!in_array($classe, [1, 2, 3, 4, 5], true)) {
            $nonClasses[] = ['compte' => $compte, 'intitule' => $intitule, 'solde' => $solde];
            continue;
        }

        if ($classe === 1) {
            // Capitaux propres et dettes financières : toujours au passif (109 et 129 viennent en moins).
            $cote = 'passif';
            $montant = -$solde;
        } elseif ($classe === 2 || $classe === 3
            || str_starts_with($compte, '49') || str_starts_with($compte, '59')) {
            // Immobilisations, stocks, et leurs amortissements ou dépréciations (28, 29, 39, 49, 59) qui viennent
            // en déduction de l'actif.
            $cote = 'actif';
            $montant = $solde;
        } elseif ($solde > 0) {
            // Tiers et trésorerie : côté selon le sens du solde de chaque compte (client créditeur au passif, etc.).
            $cote = 'actif';
            $montant = $solde;
        } else {
            $cote = 'passif';
            $montant = -$solde;
        }

        // Regroupement par compte à 3 chiffres, séparément à l'actif et au passif : aucune compensation entre
        // un compte débiteur et un compte créditeur.
        $racine = substr($compte, 0, 3);
        if (!isset($groupes[$cote][$racine])) {
            $groupes[$cote][$racine] = [
                'compte' => $racine,
                'intitule' => $plan[$racine] ?? $intitule,
                'solde' => 0.0,
            ];
        }
        $groupes[$cote][$racine]['solde'] += $montant;
    }

    // Résultats des exercices antérieurs : présentés au compte 121 (bénéfice) ou 129 (perte), report à nouveau.
    if (abs($resultatsAnterieurs) > 0.005) {
        $compteReport = $resultatsAnterieurs > 0 ? '121' : '129';
        if (!isset($groupes['passif'][$compteReport])) {
            $groupes['passif'][$compteReport] = [
                'compte' => $compteReport,
                'intitule' => $compteReport === '121' ? 'Report à nouveau créditeur' : 'Report à nouveau débiteur',
                'solde' => 0.0,
            ];
        }
        $groupes['passif'][$compteReport]['solde'] += $resultatsAnterieurs;
    }

    foreach (['actif', 'passif'] as $cote) {
        $lignesCote = $groupes[$cote];
        ksort($lignesCote, SORT_STRING);
        foreach ($lignesCote as $element) {
            if (abs($element['solde']) < 0.005) {
                continue;
            }
            if ($cote === 'actif') {
                $actifs[] = $element;
                $totalActif += $element['solde'];
            } else {
                $passifs[] = $element;
                $totalPassif += $element['solde'];
            }
        }
    }


    if (abs($resultatExercice) > 0.005) {
        $passifs[] = [
            'compte' => 'Résultat',
            'intitule' => $resultatExercice > 0 ? 'Résultat — bénéfice de l’exercice' : 'Résultat — perte de l’exercice',
            'solde' => (float) $resultatExercice,
        ];
        $totalPassif += (float) $resultatExercice;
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
            <p class="description">Affichage du bilan par exercice.</p>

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
                                    <td colspan="6">Aucune écriture pour l’année <?php echo (int) $anneeSelection; ?>.</td>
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
