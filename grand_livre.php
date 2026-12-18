<?php require_once __DIR__ . '/auth_guard.php'; ?>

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
Grand-livre des comptes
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
<?php
$anneeParDefaut = anneeComptableParDefaut();
$anneeSelectionnee = isset($_GET['annee']) ? (int) $_GET['annee'] : $anneeParDefaut;
if ($anneeSelectionnee < 2000 || $anneeSelectionnee > 2100) {
    $anneeSelectionnee = $anneeParDefaut;
}

// Vue "collective" (SYSCOHADA) : les écritures des tiers sont regroupées sous leur
// compte collectif (411, 401...). Vue "detaillee" : chaque compte tiers reste distinct.
$vueGrandLivre = ($_GET['vue'] ?? 'collective') === 'detaillee' ? 'detaillee' : 'collective';
?>
<div class="document9" style="padding: 0 0 12px 0; width: 100%; display: flex; justify-content: center;">
    <form method="get" action="grand_livre.php" style="display: inline-flex; gap: 10px; align-items: center; flex-wrap: wrap; background: #f5f5f5; border: 1px solid #cfcfcf; border-radius: 4px; padding: 8px 12px; margin: 0 auto;">
        <label for="annee_grand_livre" style="font-weight: bold; color: #333;">Année :</label>
        <input id="annee_grand_livre" type="number" name="annee" value="<?php echo (int) $anneeSelectionnee; ?>" min="2000" max="2100" style="width: 100px; height: 28px; padding: 4px 8px; border: 1px solid #a9a7a7; border-radius: 4px; background: #fff;">
        <label for="vue_grand_livre" style="font-weight: bold; color: #333;">Vue :</label>
        <select id="vue_grand_livre" name="vue" style="height: 32px; padding: 4px 8px; border: 1px solid #a9a7a7; border-radius: 4px; background: #fff;">
            <option value="collective" <?php echo $vueGrandLivre === 'collective' ? 'selected' : ''; ?>>Collective (SYSCOHADA)</option>
            <option value="detaillee" <?php echo $vueGrandLivre === 'detaillee' ? 'selected' : ''; ?>>Détaillée (tous comptes)</option>
        </select>
        <button type="submit" style="height: 32px; padding: 0 12px; background: #686868; color: white; border: 1px solid #a9a7a7; border-radius: 4px; cursor: pointer;">Afficher</button>
    </form>
</div>

        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Journal</th>
                    <th>N° pièce</th>
                    <th>Libellé de l'écriture</th>
                    <th>Débit</th>
                    <th>Crédit</th>
                    <th>Solde progressif</th>
                </tr>
            </thead>
            <tbody>
             <?php 
             $anneeSelectionnee = isset($_GET['annee']) ? (int) $_GET['annee'] : $anneeParDefaut;
             if ($anneeSelectionnee < 2000) {
                 $anneeSelectionnee = $anneeParDefaut;
             }
             $date = $anneeSelectionnee;

$mangue6 = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$mangue8 = $mangue6->prepare("SELECT date, annee, compte, intitule_compte, type_journal, piece, libelle_piece,
        COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
    FROM comptes_syscohada8
    WHERE compte IS NOT NULL
      AND TRIM(CAST(compte AS CHAR)) <> ''
      AND (
            (annee IS NOT NULL AND CAST(annee AS UNSIGNED) = :annee)
            OR (annee IS NULL AND YEAR(date) = :annee_2)
            OR (TRIM(CAST(annee AS CHAR)) = '' AND YEAR(date) = :annee_3)
      )
    ORDER BY compte ASC, date ASC, piece ASC");

 $mangue8->execute([':annee' => $date, ':annee_2' => $date, ':annee_3' => $date]);




$goyave1=$mangue8->fetchall(PDO::FETCH_OBJ);

// Clé et libellé de regroupement par ligne : le compte lui-même, ou son compte collectif en vue collective.
$prefixesTiers = [];
if ($vueGrandLivre === 'collective') {
    try {
        foreach ($mangue6->query("SELECT TRIM(compte_collectif) AS collectif, TRIM(numero_tiers) AS numero
                                   FROM plan_tiers
                                   WHERE TRIM(compte_collectif) <> '' AND TRIM(numero_tiers) <> ''")->fetchAll(PDO::FETCH_ASSOC) as $tier) {
            $collectif = (string) $tier['collectif'];
            $prefixe = $collectif . preg_replace('/\D+/', '', (string) $tier['numero']);
            if ($prefixe !== '' && $collectif !== '') {
                $prefixesTiers[$prefixe] = $collectif;
            }
        }
    } catch (Throwable $exceptionTiers) {
        $prefixesTiers = [];
    }
    uksort($prefixesTiers, static function ($a, $b) {
        return strlen((string) $b) <=> strlen((string) $a);
    });
}

$libelleCollectifGL = [];
foreach (array_unique(array_values($prefixesTiers)) as $collectif) {
    $requeteLibelleGL = $mangue6->prepare("SELECT libelle FROM comptes_syscohada
        WHERE TRIM(code) = :code AND libelle IS NOT NULL AND TRIM(libelle) <> '' LIMIT 1");
    $requeteLibelleGL->execute([':code' => $collectif]);
    $libelleGL = $requeteLibelleGL->fetchColumn();
    $libelleCollectifGL[$collectif] = ($libelleGL !== false && $libelleGL !== null && trim((string) $libelleGL) !== '')
        ? (string) $libelleGL
        : ('Compte collectif ' . $collectif);
}

foreach ($goyave1 as $ligneGL) {
    $compteGL = (string) $ligneGL->compte;
    $ligneGL->cle_groupe = $compteGL;
    $ligneGL->libelle_groupe = (string) $ligneGL->intitule_compte;
    foreach ($prefixesTiers as $prefixe => $collectif) {
        if ($prefixe !== '' && strpos($compteGL, (string) $prefixe) === 0) {
            $ligneGL->cle_groupe = $collectif;
            $ligneGL->libelle_groupe = $libelleCollectifGL[$collectif] ?? ('Compte collectif ' . $collectif);
            break;
        }
    }
}

if ($prefixesTiers !== []) {
    // Regrouper les écritures par clé : chaque collectif devient une section unique, triée par date.
    usort($goyave1, static function ($a, $b) {
        // Ordre du plan comptable : comparaison lexicographique du code via strcmp (101 < 1012 < 401 < 411 < 4612...).
        // strcmp est indispensable : l'opérateur <=> compare deux chaînes numériques comme des nombres.
        $comparaison = strcmp((string) $a->cle_groupe, (string) $b->cle_groupe);
        if ($comparaison !== 0) {
            return $comparaison;
        }
        // Dans une même section collective, les écritures restent triées par date puis par pièce.
        return [(string) $a->date, (string) $a->piece] <=> [(string) $b->date, (string) $b->piece];
    });
}

$compte_courant = null;
$solde_progressif = 0.0;
$total_debit_compte = 0.0;
$total_credit_compte = 0.0;

foreach($goyave1 as $goyave2){
    if ($compte_courant !== $goyave2->cle_groupe) {
        if ($compte_courant !== null) {
            ?>
                <tr class="total-compte">
                    <td colspan="4">Totaux et solde du compte <?php echo htmlspecialchars((string) $compte_courant, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo number_format($total_debit_compte, 0, ',', ' '); ?></td>
                    <td><?php echo number_format($total_credit_compte, 0, ',', ' '); ?></td>
                    <td><?php echo number_format($solde_progressif, 0, ',', ' '); ?></td>
                </tr>
            <?php
        }

        $compte_courant = $goyave2->cle_groupe;
        $solde_progressif = 0.0;
        $total_debit_compte = 0.0;
        $total_credit_compte = 0.0;
        ?>
                <tr class="entete-compte">
                    <td colspan="7">Compte <?php echo htmlspecialchars((string) $goyave2->cle_groupe, ENT_QUOTES, 'UTF-8'); ?> — <?php echo htmlspecialchars((string) $goyave2->libelle_groupe, ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
        <?php
    }

    $debit = (float) $goyave2->debit;
    $credit = (float) $goyave2->credit;
    $total_debit_compte += $debit;
    $total_credit_compte += $credit;
    $solde_progressif += $debit - $credit;
    ?>


                <tr>
                
                    
                   <td><?php echo htmlspecialchars((string) $goyave2->date, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $goyave2->type_journal, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $goyave2->libelle_piece, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo montantDebitCreditAffichage($debit); ?></td>
                    <td><?php echo montantDebitCreditAffichage($credit); ?></td>
                    <td><?php echo number_format($solde_progressif, 0, ',', ' '); ?></td>


                    






                  



                </tr>
                <?php } ?>
                <?php if ($compte_courant !== null) {
                ?>
                <tr class="total-compte">
                    <td colspan="4">Totaux et solde du compte <?php echo htmlspecialchars((string) $compte_courant, ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo number_format($total_debit_compte, 0, ',', ' '); ?></td>
                    <td><?php echo number_format($total_credit_compte, 0, ',', ' '); ?></td>
                    <td><?php echo number_format($solde_progressif, 0, ',', ' '); ?></td>
                </tr>
                <?php } ?>
                
               
                
               
               
            </tbody>
        </table>
    </div>




</div>
 






</div>

</body>
</html>





</body>
</html>
