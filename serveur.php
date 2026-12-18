<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php
header('Content-Type: text/html; charset=utf-8');

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);

	
	

	
	$requete = $mangue6->prepare('SELECT * FROM comptes_syscohada8 LIMIT 50');
	$requete->execute();
	$resultats = $requete->fetchall();

	

	
	foreach ($resultats as $ligne) {
		echo ($ligne['code']); 
		echo ($ligne['libelle']);
		
	}?>



