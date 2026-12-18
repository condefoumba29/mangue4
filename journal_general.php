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
Journal général par mois — <?php echo (int) $anneeSelection; ?>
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
<form class="journal-year-filter" method="get" action="journal_general.php">
  <label for="annee_journal_general">Année à afficher</label>
  <input id="annee_journal_general" type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
  <button type="submit">Afficher</button>
</form>
<div class="tableau8">
        
        <table>
            <thead>
                <tr>
                  <th>Date</th>
                  <th>Code journal</th>
                    <th>Type de journal</th>
                  <th>N° pièce</th>
                    <th>Compte</th>
                  <th>Intitulé du compte</th>
                  <th>Libellé de l'écriture</th>
                  <th>Débit</th>
                  <th>Crédit</th>
                </tr>
            </thead>
       
            <tbody>









<?php 

$mangue6 = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
]);
$mangue8 = $mangue6->prepare("SELECT date, code_journal, type_journal, piece, compte, intitule_compte, libelle_piece,
    COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
  FROM comptes_syscohada8
  WHERE date IS NOT NULL
    AND date IS NOT NULL
    AND YEAR(date) BETWEEN 2000 AND 2100
    AND YEAR(date) = :annee
    AND MONTH(date) BETWEEN 1 AND 12
    AND compte IS NOT NULL
    AND TRIM(compte) <> ''
    AND COALESCE(CAST(piece AS CHAR), '') <> ''
    AND TRIM(CAST(piece AS CHAR)) <> ''
    AND TRIM(CAST(piece AS CHAR)) NOT IN ('0', '00')
  ORDER BY YEAR(date) ASC, MONTH(date) ASC,
    CASE
      WHEN LOWER(TRIM(type_journal)) = 'achats' THEN 0
      WHEN LOWER(TRIM(type_journal)) = 'ventes' THEN 1
      ELSE 2
    END ASC,
    date ASC, code_journal ASC, piece ASC, compte ASC");
$mangue8->execute([':annee' => $anneeSelection]);
$goyave1 = $mangue8->fetchAll();
$moisFrancais = [
  1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
  5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
  9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
];
$moisCourant = null;
$totalDebitMois = 0.0;
$totalCreditMois = 0.0;
$totalDebitGeneral = 0.0;
$totalCreditGeneral = 0.0;

if (empty($goyave1)) {
  ?>
    <tr>
      <td colspan="9" style="text-align:center; color:#666;">Aucune donnée avec numéro de pièce.</td>
    </tr>
  <?php
} else {
  foreach ($goyave1 as $goyave2) {
  $dateEcriture = new DateTime($goyave2->date);
  $cleMois = $dateEcriture->format('Y-m');
  if ($moisCourant !== $cleMois) {
    if ($moisCourant !== null) {
      ?>
        <tr class="total-compte">
          <td colspan="7">Total <?php echo htmlspecialchars($moisAffiche, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo number_format($totalDebitMois, 0, ',', ' '); ?></td>
          <td><?php echo number_format($totalCreditMois, 0, ',', ' '); ?></td>
        </tr>
      <?php
    }
    $moisCourant = $cleMois;
    $moisAffiche = ($moisFrancais[(int) $dateEcriture->format('n')] ?? '') . ' ' . $dateEcriture->format('Y');
    $totalDebitMois = 0.0;
    $totalCreditMois = 0.0;
    ?>
        <tr class="entete-compte">
          <td colspan="9"><?php echo htmlspecialchars($moisAffiche, ENT_QUOTES, 'UTF-8'); ?></td>
        </tr>
    <?php
  }

  $debit = (float) $goyave2->debit;
  $credit = (float) $goyave2->credit;
  $totalDebitMois += $debit;
  $totalCreditMois += $credit;
  $totalDebitGeneral += $debit;
  $totalCreditGeneral += $credit;
  ?>
        <tr>
          <td><?php echo htmlspecialchars($dateEcriture->format('d/m/Y'), ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->code_journal, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->type_journal, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->compte, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->intitule_compte, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo htmlspecialchars((string) $goyave2->libelle_piece, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo montantDebitCreditAffichage($debit); ?></td>
          <td><?php echo montantDebitCreditAffichage($credit); ?></td>
        </tr>
        <?php } ?>
        <?php if ($moisCourant !== null) { ?>
        <tr class="total-compte">
          <td colspan="7">Total <?php echo htmlspecialchars($moisAffiche, ENT_QUOTES, 'UTF-8'); ?></td>
          <td><?php echo number_format($totalDebitMois, 0, ',', ' '); ?></td>
          <td><?php echo number_format($totalCreditMois, 0, ',', ' '); ?></td>
        </tr>
        <?php } ?>
        <tr class="total-compte">
          <td colspan="7">Total général</td>
          <td><?php echo number_format($totalDebitGeneral, 0, ',', ' '); ?></td>
          <td><?php echo number_format($totalCreditGeneral, 0, ',', ' '); ?></td>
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
