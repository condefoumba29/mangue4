<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php
$anneeParDefaut = anneeComptableParDefaut();
$anneeSelectionnee = isset($_GET['annee']) ? (int) $_GET['annee'] : $anneeParDefaut;
if ($anneeSelectionnee < 2000 || $anneeSelectionnee > 2100) {
    $anneeSelectionnee = $anneeParDefaut;
}

// Vue "collective" (modèle SYSCOHADA) : les comptes de tiers sont regroupés sous leur
// compte collectif (411, 401...). Vue "detaillee" : chaque compte apparaît tel quel.
$vue = ($_GET['vue'] ?? 'collective') === 'detaillee' ? 'detaillee' : 'collective';

$mangue6 = new PdoAudite(
    'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8',
    BDD_UTILISATEUR,
    BDD_MOT_DE_PASSE,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
    ]
);

$dateOuvertureBalance = sprintf('%04d-01-01', $anneeSelectionnee);
$tableExercicesExiste = (int) $mangue6->query(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = 'exercices_comptables'"
)->fetchColumn();
if ($tableExercicesExiste > 0) {
    $requeteOuverture = $mangue6->prepare(
        "SELECT date_ouverture FROM exercices_comptables
         WHERE exercice < :exercice
           AND date_ouverture >= :debut_annee
           AND date_ouverture < :debut_annee_suivante
         ORDER BY exercice DESC LIMIT 1"
    );
    $requeteOuverture->execute([
        ':exercice' => $anneeSelectionnee,
        ':debut_annee' => sprintf('%04d-01-01', $anneeSelectionnee),
        ':debut_annee_suivante' => sprintf('%04d-01-01', $anneeSelectionnee + 1),
    ]);
    $dateTrouvee = $requeteOuverture->fetchColumn();
    if ($dateTrouvee) {
        $dateOuvertureBalance = (string) $dateTrouvee;
    }
}

$mangue8 = $mangue6->prepare(
    "SELECT mouvements.compte,
            COALESCE(NULLIF(MAX(plan.libelle), ''), NULLIF(MAX(mouvements.intitule_compte), ''), '') AS libelle,
            SUM(mouvements.debit) AS balance_debit,
            SUM(mouvements.credit) AS balance_credit,
            ABS(SUM(mouvements.debit) - SUM(mouvements.credit)) AS balance_solde
     FROM (
         SELECT CAST(ecriture.compte AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS compte,
                ecriture.intitule_compte,
                ecriture.debit,
                ecriture.credit
         FROM comptes_syscohada8 AS ecriture
         WHERE ecriture.annee = :annee
           AND ecriture.date >= :date_ouverture
           AND ecriture.compte IS NOT NULL
           AND ecriture.compte <> 0
     ) AS mouvements
     LEFT JOIN (
         SELECT TRIM(code) AS code, MAX(libelle) AS libelle
         FROM comptes_syscohada
         GROUP BY TRIM(code)
     ) AS plan
         ON plan.code = mouvements.compte
     GROUP BY mouvements.compte
     ORDER BY mouvements.compte"
);
$mangue8->execute([
    ':annee' => $anneeSelectionnee,
    ':date_ouverture' => $dateOuvertureBalance,
]);
$goyave1 = $mangue8->fetchAll();

// Libellés de sous-comptes du plan qui ne sont qu'une suite (« dans la Région », « hors Région »…) :
// on les complète avec le libellé du compte à 3 chiffres (« Achats de marchandises dans la Région »)
// et on retire les renvois de notes « (1) ».
$nettoyerLibelle = static function (string $libelle): string {
    return trim((string) preg_replace('/\s*\(\d+\)\s*$/u', '', $libelle));
};
$libellesParents = [];
$requeteDuPlan = $mangue6->prepare("SELECT COUNT(*) FROM comptes_syscohada WHERE TRIM(code) = :code");
$estDuPlan = static function (string $code) use ($requeteDuPlan): bool {
    $requeteDuPlan->execute([':code' => $code]);
    return (int) $requeteDuPlan->fetchColumn() > 0;
};
foreach ($goyave1 as $ligneBalance) {
    $libelleBalance = $nettoyerLibelle((string) $ligneBalance->libelle);
    $premiereLettre = mb_substr($libelleBalance, 0, 1, 'UTF-8');
    if ($premiereLettre !== '' && $premiereLettre === mb_strtolower($premiereLettre, 'UTF-8')
        && $premiereLettre !== mb_strtoupper($premiereLettre, 'UTF-8') && strlen((string) $ligneBalance->compte) > 3 && $estDuPlan((string) $ligneBalance->compte)) {
        $racine = substr((string) $ligneBalance->compte, 0, 3);
        if (!array_key_exists($racine, $libellesParents)) {
            $requeteParent = $mangue6->prepare("SELECT libelle FROM comptes_syscohada
                WHERE TRIM(code) = :code AND libelle IS NOT NULL AND TRIM(libelle) <> '' LIMIT 1");
            $requeteParent->execute([':code' => $racine]);
            $parent = $nettoyerLibelle((string) ($requeteParent->fetchColumn() ?: ''));
            $libellesParents[$racine] = $parent === '' ? '' : mb_strtoupper(mb_substr($parent, 0, 1, 'UTF-8'), 'UTF-8')
                . mb_strtolower(mb_substr($parent, 1, null, 'UTF-8'), 'UTF-8');
        }
        if ($libellesParents[$racine] !== '') {
            $libelleBalance = $libellesParents[$racine] . ' ' . $libelleBalance;
        }
    }
    $ligneBalance->libelle = $libelleBalance;
}

// Lignes réellement affichées : identiques au détail, sauf en vue collective où les
// comptes de tiers sont agrégés sous leur compte collectif (une ligne "411 Clients"...).
$lignesAffichees = $goyave1;

if ($vue === 'collective') {
    // Préfixes de tiers (compte collectif + numéro) issus du plan tiers → compte collectif.
    $tiersPrefixes = [];
    try {
        $requeteTiers = $mangue6->query(
            "SELECT TRIM(compte_collectif) AS collectif, TRIM(numero_tiers) AS numero
             FROM plan_tiers
             WHERE TRIM(compte_collectif) <> '' AND TRIM(numero_tiers) <> ''"
        );
        foreach ($requeteTiers->fetchAll() as $tier) {
            $collectif = (string) $tier->collectif;
            $prefixe = $collectif . preg_replace('/\D+/', '', (string) $tier->numero);
            if ($prefixe !== '' && $collectif !== '') {
                $tiersPrefixes[$prefixe] = $collectif;
            }
        }
    } catch (Throwable $exceptionTiers) {
        $tiersPrefixes = [];
    }
    // Les préfixes les plus longs d'abord : un tiers plus spécifique l'emporte.
    uksort($tiersPrefixes, static function ($a, $b) {
        return strlen((string) $b) <=> strlen((string) $a);
    });

    if ($tiersPrefixes !== []) {
        // Libellé de chaque compte collectif, repris du plan comptable.
        $libelleCollectif = [];
        foreach (array_unique(array_values($tiersPrefixes)) as $collectif) {
            $requeteLibelle = $mangue6->prepare(
                "SELECT libelle FROM comptes_syscohada
                 WHERE TRIM(code) = :code AND libelle IS NOT NULL AND TRIM(libelle) <> '' LIMIT 1"
            );
            $requeteLibelle->execute([':code' => $collectif]);
            $libelle = $requeteLibelle->fetchColumn();
            $libelleCollectif[$collectif] = ($libelle !== false && $libelle !== null && trim((string) $libelle) !== '')
                ? (string) $libelle
                : ('Compte collectif ' . $collectif);
        }

        $regroupe = [];
        foreach ($goyave1 as $ligne) {
            $compte = (string) $ligne->compte;
            $cle = $compte;
            $libelle = (string) $ligne->libelle;
            foreach ($tiersPrefixes as $prefixe => $collectif) {
                if ($prefixe !== '' && strpos($compte, (string) $prefixe) === 0) {
                    $cle = $collectif;
                    $libelle = $libelleCollectif[$collectif] ?? ('Compte collectif ' . $collectif);
                    break;
                }
            }
            if (!isset($regroupe[$cle])) {
                $regroupe[$cle] = (object) [
                    'compte' => $cle,
                    'libelle' => $libelle,
                    'balance_debit' => 0.0,
                    'balance_credit' => 0.0,
                    'balance_solde' => 0.0,
                ];
            }
            $regroupe[$cle]->balance_debit += (float) $ligne->balance_debit;
            $regroupe[$cle]->balance_credit += (float) $ligne->balance_credit;
        }
        foreach ($regroupe as $ligne) {
            $ligne->balance_solde = abs($ligne->balance_debit - $ligne->balance_credit);
        }

        $lignesAffichees = array_values($regroupe);
        // Ordre du plan comptable : comparaison lexicographique du code (101 < 1012 < 401 < 411 < 4612...).
        usort($lignesAffichees, static function ($a, $b) {
            return strcmp((string) $a->compte, (string) $b->compte);
        });
    }
}

$totauxBalance = (object) [
    'total_debit' => 0.0,
    'total_credit' => 0.0,
    'total_solde_debiteur' => 0.0,
    'total_solde_crediteur' => 0.0,
];
foreach ($lignesAffichees as $ligneBalance) {
    $debit = (float) $ligneBalance->balance_debit;
    $credit = (float) $ligneBalance->balance_credit;
    $totauxBalance->total_debit += $debit;
    $totauxBalance->total_credit += $credit;
    $totauxBalance->total_solde_debiteur += max(0, $debit - $credit);
    $totauxBalance->total_solde_crediteur += max(0, $credit - $debit);
}
?>

<!-- Language: HTML & CSS -->
<!DOCTYPE html>
<html lang="fr">
<head>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta charset="UTF-8">
<title>Logiciel de gestion</title>
<link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">
Balance des comptes
</div>

<div class="java3">
<div class="java4">
<a href="java1.html">
<div class="java8">

</div></a>

<div class="java9">

</div>
<div class="oiseau1">

</div>
<div class="oiseau2">

</div>
<div class="oiseau3">

</div>
<div class="oiseau4">

</div>


</div>

<div class="tableau2" style="margin-top: 16px;">
<div class="document9" style="padding: 0 0 12px 0; width: 100%; display: flex; justify-content: center;">
    <form method="get" action="goyave4.php" style="display: inline-flex; gap: 10px; align-items: center; flex-wrap: wrap; background: #f5f5f5; border: 1px solid #cfcfcf; border-radius: 4px; padding: 8px 12px; margin: 0 auto;">
        <label for="annee_balance" style="font-weight: bold; color: #333;">Année :</label>
        <input id="annee_balance" type="number" name="annee" value="<?php echo (int) $anneeSelectionnee; ?>" min="2000" max="2100" style="width: 100px; height: 28px; padding: 4px 8px; border: 1px solid #a9a7a7; border-radius: 4px; background: #fff;">
        <label for="vue_balance" style="font-weight: bold; color: #333;">Vue :</label>
        <select id="vue_balance" name="vue" style="height: 32px; padding: 4px 8px; border: 1px solid #a9a7a7; border-radius: 4px; background: #fff;">
            <option value="collective" <?php echo $vue === 'collective' ? 'selected' : ''; ?>>Collective (SYSCOHADA)</option>
            <option value="detaillee" <?php echo $vue === 'detaillee' ? 'selected' : ''; ?>>Détaillée (tous comptes)</option>
        </select>
        <button type="submit" style="height: 32px; padding: 0 12px; background: #686868; color: white; border: 1px solid #a9a7a7; border-radius: 4px; cursor: pointer;">Afficher</button>
    </form>
</div>

        <table>
            <thead>
                <tr>
                     <th><a href="">Comptes</a></th>
                    <th><a href="">Libelle</a></th>
                   <th><a href="">Debit</a></th>
                    <th><a href="">Credit</a></th>
                    <th><a href="">Solde debiteur</a></th>
                    <th><a href="">Solde crediteur</a></th>
                    
                </tr>
            </thead>
            <tbody>
               <?php foreach ($lignesAffichees as $goyave2): ?>
                <?php
                $soldeDebiteur = (float) $goyave2->balance_debit > (float) $goyave2->balance_credit
                    ? (float) $goyave2->balance_solde
                    : 0;
                $soldeCrediteur = (float) $goyave2->balance_credit > (float) $goyave2->balance_debit
                    ? (float) $goyave2->balance_solde
                    : 0;
                ?>
                <tr>
                   <td><?php echo htmlspecialchars((string) $goyave2->compte, ENT_QUOTES, 'UTF-8'); ?></td>
                   <td><?php echo htmlspecialchars((string) $goyave2->libelle, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo number_format((float) $goyave2->balance_debit, 0, ',', ' '); ?></td>
                  <td><?php echo number_format((float) $goyave2->balance_credit, 0, ',', ' '); ?></td>
                   <td><?php echo $soldeDebiteur > 0 ? number_format($soldeDebiteur, 0, ',', ' ') : ''; ?></td>
                   <td><?php echo $soldeCrediteur > 0 ? number_format($soldeCrediteur, 0, ',', ' ') : ''; ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="2">Totaux</th>
                    <th><?php echo number_format((float) $totauxBalance->total_debit, 0, ',', ' '); ?></th>
                    <th><?php echo number_format((float) $totauxBalance->total_credit, 0, ',', ' '); ?></th>
                    <th><?php echo number_format((float) $totauxBalance->total_solde_debiteur, 0, ',', ' '); ?></th>
                    <th><?php echo number_format((float) $totauxBalance->total_solde_crediteur, 0, ',', ' '); ?></th>
                </tr>
            </tfoot>
        </table>
    </div>




</div>
 





</div>

</body>
</html>





</body>
</html>
