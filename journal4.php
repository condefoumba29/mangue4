<?php
require_once __DIR__ . '/auth_guard.php';
?>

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
  Tri par mois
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

<form class="journal-year-filter" action="journal4.php" method="get">
  <label for="annee_journal_type">Année à afficher</label>
  <input id="annee_journal_type" type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
  <button type="submit">Afficher</button>
</form>

<div class="tableau8">
        
        
        
        
        
        <table>
            <thead>
                <tr>
                    <th>Type de journal</th>
                </tr>
            </thead>
       
            <tbody>



 

 
 <?php 

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$mangue8= $mangue6->prepare (
    "SELECT DISTINCT type_journal
     FROM comptes_syscohada8
     WHERE type_journal IS NOT NULL
       AND TRIM(type_journal) <> ''
       AND date IS NOT NULL
       AND YEAR(date) = :annee
     ORDER BY type_journal"
);

 $mangue8->execute([':annee' => $anneeSelection]);




$goyave1=$mangue8->fetchAll(PDO::FETCH_ASSOC);


 foreach($goyave1 as $goyave2): 
  if(!empty($goyave2['type_journal'])):

 // Exemple de tableau d'éléments (remplacez par vos données de BDD)



    $typeJournal = (string) $goyave2['type_journal'];
    $expires = time() + 3600;
    $params = 'id=' . $typeJournal . '&annee=' . $anneeSelection . '&expires=' . $expires;
    $signature = hash_hmac('sha256', $params, 'MA_CLE_SECRETE');
    $urlDetail = 'journal_achat.php?id=' . rawurlencode($typeJournal)
        . '&annee=' . $anneeSelection
        . '&expires=' . $expires
        . '&sig=' . $signature;

 ?>
   
   


      
        <tr>
          <td><a href="<?php echo htmlspecialchars($urlDetail, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($typeJournal, ENT_QUOTES, 'UTF-8'); ?></a></td>
        </tr>
       
       
       
       <?php endif; 
     endforeach; ?>

               
               
            </tbody>
        </table>
    </div>






 

</div>






</div>














</div>
 







</div>
 
</body>
</html>
