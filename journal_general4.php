<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php 

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

 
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
<div class="chelsea2">
<form action="" method="post">
  <label for ="date_journal">Trier par:</label>
<select name="date_journal" class="date_journal" >
    <option value="mois_journal">mois</option> 
<option value="annee_journal">Annees</option> 
<option value="jour_journal">jour</option> 

</select> 

<button class="ajouter" name="date_java1" >Ajouter</button>
</form>
  </div>
<div class="chelsea4">

        <a href="mois_achat.php">Trier par mois </br></a>
        <a href="annee_achat.php">Trier par annee </br></a>
        <a href="jour_achat.php">Trier par jour </br></a>
       
      </div>
<div class="tableau8">
        
        
        
        
        
        <table>
            <thead>
                <tr>
                    
                    <th>Date</th>
                    <th>Piece</th>
                    <th>Compte</th>
                    <th>libelle_piece</th>
                    <th>Debit</th>
                    <th>Credit</th>
                     
                </tr>
            </thead>
       
            <tbody>
<?php
$id = $_GET['id'] ?? '';
$expires = $_GET['expires'] ?? 0;
$signature = $_GET['sig'] ?? '';

$params = "id=" . $id . "&expires=" . $expires;
$signatureAttendue = hash_hmac('sha256', $params, 'MA_CLE_SECRETE');

if (
    !hash_equals($signatureAttendue, $signature) ||
    time() > (int) $expires
) {
    die('Accès refusé : lien modifié ou expiré !');
}

echo 'Accès autorisé pour le fichier ID : ' . htmlspecialchars($id);?>


 
 
 
 <?php 

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$mangue8= $mangue6->prepare ("SELECT *, SUM(debit) as journal_debit, SUM(credit) as journal_credit FROM comptes_syscohada8 WHERE (type_journal = :type_journal) AND COALESCE(CAST(piece AS CHAR), '') <> '' AND TRIM(CAST(piece AS CHAR)) <> '' GROUP BY compte");

 $mangue8->execute([':type_journal'=>$id]);




$goyave1=$mangue8->fetchall(PDO::FETCH_OBJ);

 foreach($goyave1 as $goyave2){
  if( $goyave2->piece || 0){
   ?>
  


                <tr>
                
                    
                   <td><a href=" "><?php echo htmlspecialchars((string) $goyave2->date, ENT_QUOTES, 'UTF-8'); ?></a></td>
                   <td><a href=" "> <?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?></a></td>
                    <td><a href=" "><?php echo htmlspecialchars((string) $goyave2->compte, ENT_QUOTES, 'UTF-8'); ?></a></td>
                    <td><a href=" "><?php echo htmlspecialchars((string) $goyave2->libelle_piece, ENT_QUOTES, 'UTF-8'); ?></a></td>
                  <td><a href=" "><?php echo montantDebitCreditAffichage($goyave2->debit, 0); ?></a></td>
                  <td><a href=" "><?php echo montantDebitCreditAffichage($goyave2->credit, 0); ?></a></td>
                </tr><?php }}?>

               
               
            </tbody>
        </table>
    </div>






 

</div>






</div>














</div>
 







</div>
 
</body>
</html>



