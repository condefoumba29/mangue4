<?php require_once __DIR__ . '/auth_guard.php'; ?>
<?php
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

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
$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

function echapper($valeur)
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantBilan($valeur)
{
    return number_format((float) $valeur, 0, ',', ' ');
}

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

    $dateDebutSoldes = null;
    $exerciceBilan = $anneeSelection;
    $tableCloturesExiste = $pdo->query("SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = 'exercices_comptables'")->fetchColumn();
    if ((int) $tableCloturesExiste > 0) {
        $ouverturePrecedente = $pdo->prepare('SELECT date_ouverture FROM exercices_comptables WHERE exercice = :exercice LIMIT 1');
        $ouverturePrecedente->execute([':exercice' => $exerciceBilan - 1]);
        $dateDebutSoldes = $ouverturePrecedente->fetchColumn() ?: null;
    }
    $filtreDebutSoldes = $dateDebutSoldes !== null ? 'AND e.date >= :debut_soldes' : '';

    // Les comptespour le bilan sont filtrés sur l'année comptable enregistrée dans le champ "annee".
    // Si ce champ est vide, on retombe sur l'année de la date d'écriture pour rester compatible.
    $requete = $pdo->prepare("SELECT e.compte,
            COALESCE(NULLIF(MAX(e.intitule_compte), ''), NULLIF(MAX(e.libelle), ''), CONCAT('Compte ', e.compte)) AS intitule,
            COALESCE(NULLIF(MAX(e.classe), 0), MAX(p.classe), CAST(LEFT(TRIM(CAST(e.compte AS CHAR)), 1) AS UNSIGNED)) AS classe,
            COALESCE(NULLIF(MAX(e.categorie_compte), ''), MAX(p.categorie_compte), '') AS categorie,
            SUM(COALESCE(e.debit, 0)) AS debit_cumule,
            SUM(COALESCE(e.credit, 0)) AS credit_cumule,
            SUM(CASE WHEN (
                    (e.annee IS NOT NULL AND CAST(e.annee AS UNSIGNED) = :annee_exercice)
                    OR (e.annee IS NULL AND YEAR(e.date) = :annee_exercice)
                ) AND COALESCE(e.type_journal, '') <> 'Clôture'
                THEN COALESCE(e.debit, 0) ELSE 0 END) AS debit_exercice,
            SUM(CASE WHEN (
                    (e.annee IS NOT NULL AND CAST(e.annee AS UNSIGNED) = :annee_exercice_2)
                    OR (e.annee IS NULL AND YEAR(e.date) = :annee_exercice_2)
                ) AND COALESCE(e.type_journal, '') <> 'Clôture'
                THEN COALESCE(e.credit, 0) ELSE 0 END) AS credit_exercice
        FROM comptes_syscohada8 AS e
        LEFT JOIN (
            SELECT TRIM(CAST(code AS CHAR)) AS code,
                MAX(classe) AS classe,
                MAX(categorie_compte) AS categorie_compte
            FROM comptes_syscohada8
            WHERE code IS NOT NULL AND TRIM(CAST(code AS CHAR)) <> ''
            GROUP BY TRIM(CAST(code AS CHAR))
        ) AS p ON p.code = TRIM(CAST(e.compte AS CHAR))
        WHERE e.date IS NOT NULL
          AND (
                (e.annee IS NOT NULL AND CAST(e.annee AS UNSIGNED) = :annee_exercice_db)
                OR (e.annee IS NULL AND YEAR(e.date) = :annee_exercice_db)
          )
          $filtreDebutSoldes
          AND e.compte IS NOT NULL
          AND TRIM(e.compte) <> ''
          AND e.compte <> 0
        GROUP BY e.compte
        HAVING SUM(COALESCE(e.debit, 0)) <> 0 OR SUM(COALESCE(e.credit, 0)) <> 0
        ORDER BY e.compte ASC");
    $parametresRequete = [
        ':annee_exercice' => $anneeSelection,
        ':annee_exercice_2' => $anneeSelection,
        ':annee_exercice_db' => $anneeSelection,
    ];
    if ($dateDebutSoldes !== null) {
        $parametresRequete[':debut_soldes'] = $dateDebutSoldes;
    }
    $requete->execute($parametresRequete);

    foreach ($requete->fetchAll() as $ligne) {
        $compte = (string) $ligne['compte'];
        $intitule = (string) $ligne['intitule'];
        $classe = (int) $ligne['classe'];
        $categorie = strtoupper((string) $ligne['categorie']);
        $debitCumule = (float) $ligne['debit_cumule'];
        $creditCumule = (float) $ligne['credit_cumule'];
        $soldeDebiteur = max($debitCumule - $creditCumule, 0);
        $soldeCrediteur = max($creditCumule - $debitCumule, 0);

        // Le résultat courant est affiché séparément plus bas, et sera reporté au 121/129 à l’à-nouveau.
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
        if ($categorie === 'MIXTE' || ($categorie === '' && in_array($classe, [4, 5], true))) {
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
            $nonClasses[] = ['compte' => $compte, 'intitule' => $intitule, 'solde' => $soldeDebiteur - $soldeCrediteur];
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

    // Le résultat bénéficiaire augmente les capitaux propres; une perte les diminue.
    if (abs($resultatExercice) > 0.00001) {
        $passifs[] = [
            'compte' => 'Résultat',
            'intitule' => $resultatExercice > 0 ? 'Bénéfice de l’exercice' : 'Perte de l’exercice',
            'solde' => $resultatExercice,
        ];
        $totalPassif += $resultatExercice;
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
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        .java1 { min-height: 100vh; height: auto; }
        .java3 { min-height: calc(100vh - 38px); height: auto; }
        .java4 { flex: 0 0 46px; min-height: calc(100vh - 38px); height: auto; }
        .bilan-contenu { flex: 1; min-width: 0; padding: 24px; }
        .bilan-carte { padding: 20px; background: #fff; border: 1px solid #c9c9c9; box-shadow: 0 2px 8px rgba(0,0,0,.1); }
        .bilan-carte h1 { margin: 0 0 8px; color: #333; font-size: 24px; }
        .bilan-description { margin: 0 0 16px; color: #555; }
        .bilan-controles { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; margin: 0 0 16px; }
        .bilan-controles label { display: grid; gap: 5px; }
        .bilan-controles input, .bilan-controles button { min-height: 34px; padding: 6px 10px; border: 1px solid #a9a7a7; border-radius: 4px; }
        .bilan-controles button { background: #686868; color: #fff; cursor: pointer; }
        .bilan-table-conteneur { overflow-x: auto; }
        .bilan-table { width: 100%; border-collapse: collapse; background: #fff; }
        .bilan-table th { height: 36px; padding: 7px; border: 1px solid #c9c9c9; background: #b8b8b8; color: #111; text-align: center; text-transform: uppercase; letter-spacing: .03em; }
        .bilan-table td { height: 32px; padding: 6px 8px; border: 1px solid #d4d4d4; }
        .bilan-table tbody tr:nth-child(even) { background: #f1f1f1; }
        .bilan-table tbody tr:hover { background: #e4e4e4; }
        .bilan-table .num { text-align: right; white-space: nowrap; }
        .bilan-table .total td { background: #d8d8d8; font-weight: bold; }
        .bilan-table .vide { background: #fafafa; }
        .bilan-resume { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 10px; margin-top: 14px; padding: 12px; border: 1px solid #c9c9c9; background: #e1e1e1; font-weight: bold; }
        .bilan-ecart { margin: 12px 0; font-weight: bold; }
        .bilan-note { margin-top: 14px; padding: 12px; border: 1px solid #c9c9c9; background: #f1f1f1; }
        .bilan-erreur { padding: 12px; border: 1px solid #a66; background: #f8eaea; color: #702020; }
        .bilan-sous-titre { margin: 22px 0 8px; color: #333; }
        @media (max-width: 760px) { .bilan-contenu { padding: 12px; } .bilan-carte { padding: 12px; } .bilan-table { min-width: 760px; } }
        @media print {
            @page { size: A4 landscape; margin: 12mm; }
            body, .java1, .java3 { width: 100%; min-height: 0; margin: 0 !important; padding: 0 !important; background: #fff !important; }
            .java2, .java4, .bilan-controles { display: none !important; }
            .bilan-contenu { padding: 0; }
            .bilan-carte { padding: 0; border: 0; box-shadow: none; }
            .bilan-table { min-width: 0; font-size: 9pt; }
            .bilan-table tr { break-inside: avoid; }
        }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <div class="oiseau6">Bilan comptable</div>
    <div class="java3">
        <aside class="java4" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div><div class="oiseau1"></div><div class="oiseau2"></div><div class="oiseau3"></div><div class="oiseau4"></div>
        </aside>
        <main class="bilan-contenu">
            <section class="bilan-carte">
                <h1>Bilan</h1>
                <p class="bilan-description">Soldes cumulés des comptes de bilan pour l’année sélectionnée. Le résultat est calculé sur l’exercice courant à partir des classes 6, 7 et 8.</p>
                <form class="bilan-controles" method="get" action="roche1.php">
                    <label>Année
                        <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>" required>
                    </label>
                    <button type="submit">Calculer le bilan</button>
                    <button type="button" onclick="window.print()">Imprimer</button>
                </form>

                <?php if ($erreur !== ''): ?>
                    <div class="bilan-erreur"><?php echo echapper($erreur); ?></div>
                <?php else: ?>
                    <div class="bilan-table-conteneur">
                        <table class="bilan-table">
                            <thead>
                                <tr><th colspan="3">Actif</th><th colspan="3">Passif</th></tr>
                                <tr><th>Compte</th><th>Intitulé</th><th>Solde</th><th>Compte</th><th>Intitulé</th><th>Solde</th></tr>
                            </thead>
                            <tbody>
                                <?php if ($nombreLignes === 0): ?>
                                    <tr><td colspan="6">Aucun solde de bilan trouvé à cette date.</td></tr>
                                <?php else: ?>
                                    <?php for ($index = 0; $index < $nombreLignes; $index++): ?>
                                        <?php $actif = $actifs[$index] ?? null; $passif = $passifs[$index] ?? null; ?>
                                        <tr>
                                            <?php if ($actif): ?>
                                                <td><?php echo echapper($actif['compte']); ?></td><td><?php echo echapper($actif['intitule']); ?></td><td class="num"><?php echo montantBilan($actif['solde']); ?></td>
                                            <?php else: ?><td class="vide"></td><td class="vide"></td><td class="vide"></td><?php endif; ?>
                                            <?php if ($passif): ?>
                                                <td><?php echo echapper($passif['compte']); ?></td><td><?php echo echapper($passif['intitule']); ?></td><td class="num"><?php echo montantBilan($passif['solde']); ?></td>
                                            <?php else: ?><td class="vide"></td><td class="vide"></td><td class="vide"></td><?php endif; ?>
                                        </tr>
                                    <?php endfor; ?>
                                <?php endif; ?>
                                <tr class="total"><td colspan="2">Total actif</td><td class="num"><?php echo montantBilan($totalActif); ?></td><td colspan="2">Total passif</td><td class="num"><?php echo montantBilan($totalPassif); ?></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="bilan-resume"><span>Total actif : <?php echo montantBilan($totalActif); ?></span><span>Total passif : <?php echo montantBilan($totalPassif); ?></span></div>
                    <p class="bilan-ecart">Écart actif - passif : <?php echo montantBilan($ecart); ?><?php echo abs($ecart) < 0.01 ? ' — bilan équilibré' : ' — bilan à vérifier'; ?></p>

                    <?php if ($horsBilan): ?>
                        <h2 class="bilan-sous-titre">Comptes hors bilan — classe 9</h2>
                        <div class="bilan-table-conteneur"><table class="bilan-table">
                            <thead><tr><th>Compte</th><th>Intitulé</th><th>Solde débiteur</th><th>Solde créditeur</th></tr></thead>
                            <tbody><?php foreach ($horsBilan as $ligne): ?>
                                <tr><td><?php echo echapper($ligne['compte']); ?></td><td><?php echo echapper($ligne['intitule']); ?></td><td class="num"><?php echo montantDebitCreditAffichage($ligne['debit']); ?></td><td class="num"><?php echo montantDebitCreditAffichage($ligne['credit']); ?></td></tr>
                            <?php endforeach; ?></tbody>
                            <tfoot><tr class="total"><td colspan="2">Totaux hors bilan</td><td class="num"><?php echo montantBilan($totalHorsBilanDebiteur); ?></td><td class="num"><?php echo montantBilan($totalHorsBilanCrediteur); ?></td></tr></tfoot>
                        </table></div>
                    <?php endif; ?>

                    <?php if ($nonClasses): ?>
                        <aside class="bilan-note"><strong>Comptes sans catégorie :</strong> ils ne sont pas inclus dans le bilan. Renseignez leur catégorie dans le plan comptable SYSCOHADA.
                            <ul><?php foreach ($nonClasses as $ligne): ?><li><?php echo echapper($ligne['compte']); ?> — <?php echo echapper($ligne['intitule']); ?> (solde net <?php echo montantBilan($ligne['solde']); ?>)</li><?php endforeach; ?></ul>
                        </aside>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>
</body>
</html>
