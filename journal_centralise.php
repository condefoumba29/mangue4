<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php 

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
  $anneeSelection = $anneeParDefaut;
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
<link rel="stylesheet" href="journal-ui.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">
Journal centralisé par mois — <?php echo (int) $anneeSelection; ?>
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


<div class="document1">
<form class="journal-year-filter" method="get" action="journal_centralise.php">
  <label for="annee_journal_centralise">Année à afficher</label>
  <input id="annee_journal_centralise" type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
  <button type="submit">Afficher</button>
</form>
<div class="tableau8">
        
        <table>
            <thead>
                <tr>
                  <th>Mois</th>
                    <th>Code du journal</th>
                    <th>Type de journal</th>
                    <th>Compte</th>
                  <th>Total débit</th>
                  <th>Total crédit</th>
                </tr>
            </thead>
       
            <tbody>









<?php 

$mangue6 = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
]);
$mangue8 = $mangue6->prepare("SELECT YEAR(date) AS annee_journal,
    MONTH(date) AS mois_journal,
    code_journal,
    type_journal,
    compte,
    SUM(COALESCE(debit, 0)) AS total_debit,
    SUM(COALESCE(credit, 0)) AS total_credit
  FROM comptes_syscohada8
  WHERE date IS NOT NULL
    AND compte IS NOT NULL
    AND TRIM(compte) <> ''
    AND YEAR(date) = :annee
    AND COALESCE(CAST(piece AS CHAR), '') <> ''
    AND TRIM(CAST(piece AS CHAR)) <> ''
  GROUP BY YEAR(date), MONTH(date), code_journal, type_journal, compte
  ORDER BY YEAR(date) DESC, MONTH(date) DESC,
    CASE
      WHEN LOWER(TRIM(type_journal)) = 'achats' THEN 0
      WHEN LOWER(TRIM(type_journal)) = 'ventes' THEN 1
      ELSE 2
    END ASC,
    code_journal ASC,
    CASE WHEN SUM(COALESCE(debit, 0)) >= SUM(COALESCE(credit, 0)) THEN 0 ELSE 1 END ASC, compte ASC");
$mangue8->execute([':annee' => $anneeSelection]);
$goyave1 = $mangue8->fetchAll();
$moisFrancais = [
  1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
  5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
  9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
];
$totalDebit = 0.0;
$totalCredit = 0.0;

if (empty($goyave1)) {
  ?>
    <tr>
      <td colspan="6" style="text-align:center; color:#666;">Aucune donnée avec numéro de pièce.</td>
    </tr>
  <?php
} else {
  foreach ($goyave1 as $goyave2) {
    $debit = (float) $goyave2->total_debit;
    $credit = (float) $goyave2->total_credit;
    if ($debit == 0 && $credit == 0) {
      continue;
    }
    $totalDebit += $debit;
    $totalCredit += $credit;
    $mois = (int) $goyave2->mois_journal;
    ?>


                <tr>
                
                    
                     <td><?php echo htmlspecialchars(($moisFrancais[$mois] ?? '') . ' ' . $goyave2->annee_journal, ENT_QUOTES, 'UTF-8'); ?></td>
                     <td><?php echo htmlspecialchars((string) $goyave2->code_journal, ENT_QUOTES, 'UTF-8'); ?></td>
                     <td><?php echo htmlspecialchars((string) $goyave2->type_journal, ENT_QUOTES, 'UTF-8'); ?></td>
                     <td><?php echo htmlspecialchars((string) $goyave2->compte, ENT_QUOTES, 'UTF-8'); ?></td>
                     <td><?php echo montantDebitCreditAffichage($debit); ?></td>
                     <td><?php echo montantDebitCreditAffichage($credit); ?></td>
                  </tr>
                  <?php
  }
  ?>
                  <tr class="total-compte">
                    <th colspan="4">Totaux de la période</th>
                    <th><?php echo montantFormate($totalDebit); ?></th>
                    <th><?php echo montantFormate($totalCredit); ?></th>
                  </tr>
                <?php
}
?>
            </tbody>
        </table>
    </div>






 

</div>






</div>














</div>
 







</div>
 
</body>
</html>
