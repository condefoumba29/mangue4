<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php 

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

 
?>










<!-- Language: HTML & CSS -->
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Logiciel de gestion</title>
<link rel="stylesheet" href="chelsea2.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">
Journal des achats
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
                    <th>Type de Journal</th>
                    <th>Date</th>
                    <th>libelle</th>
                     <th>piece</th>
                </tr>
            </thead>
       
            <tbody>



 
 
 <?php 

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$mangue8= $mangue6->prepare ("SELECT * FROM comptes_syscohada8 WHERE id IN (SELECT MIN(id) FROM comptes_syscohada8 WHERE type_journal = :type_journal GROUP BY piece) ORDER BY id");

 $mangue8->execute([':type_journal'=>"Achats"]);




$goyave1=$mangue8->fetchall(PDO::FETCH_OBJ);
 foreach($goyave1 as $goyave2){
  
   ?> 


                <tr>
                
                    
                   <td><a href="mangue8.php?piece=<?php echo (int) $goyave2->piece; ?>"><?php echo htmlspecialchars((string) $goyave2->type_journal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a></td>
                   <td><a href="mangue8.php?piece=<?php echo (int) $goyave2->piece; ?>"><?php echo htmlspecialchars((string) $goyave2->date, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a></td>
                    <td><a href="mangue8.php?piece=<?php echo (int) $goyave2->piece; ?>"><?php echo htmlspecialchars((string) $goyave2->libelle_piece, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></a></td>
                  <td><a href="mangue8.php?piece=<?php echo (int) $goyave2->piece; ?>"><?php echo (int) $goyave2->piece; ?></a></td>
                </tr><?php }?>
                
                

               
               
            </tbody>
        </table>
    </div>






 

</div>






</div>














</div>
 







</div>
 
</body>
</html>








Ajax4.txt
Affichage de Ajax4.txt en cours.








<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Recherche de comptes</title>
<script src="js/jquery-3.7.1.min.js"></script>
<style>
	body { font-family: Arial, sans-serif; margin: 24px; }
	.recherche { display: flex; gap: 8px; max-width: 480px; }
	.recherche input { flex: 1; min-width: 0; padding: 9px; }
	.recherche button { padding: 9px 14px; cursor: pointer; }
	#resultat { margin-top: 12px; }
</style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<form id="form-recherche" class="recherche">
	<input type="search" id="recherche" name="nom_recherche" placeholder="Rechercher un compte..." autocomplete="off">
	<button type="submit" id="charger">Rechercher</button>
</form>
<div id="resultat" role="status" aria-live="polite"></div>
<script>
$(function () {
	$('#form-recherche').on('submit', function (evenement) {
		evenement.preventDefault();

		const valeurRecherche = $('#recherche').val().trim();
		if (!valeurRecherche) {
			$('#resultat').text('Saisissez un compte ou un libellé à rechercher.');
			return;
		}

		$('#resultat').text('Recherche en cours…');
		$.ajax({
			url: 'serveur.php',
			method: 'POST',
			data: { nom_recherche: valeurRecherche },
			success: function (reponse) {
				$('#resultat').html(reponse);
			},
			error: function () {
				$('#resultat').text('Erreur lors du traitement de la recherche.');
			}
		});
	});
});
</script>
</body>
</html>