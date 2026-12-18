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
<link rel="stylesheet" href="java6.css">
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


<div class="tableau8">
        
        <table>
            <thead>
                <tr>
                    
                    <th>Type de journal</th>
                     <th>Date</th>
                    <th>libelle</th>
                     <th>piece</th>
                      
                </tr>
            </thead>
       
            <tbody>



 <?php 

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$mangue8= $mangue6->prepare ("SELECT * FROM comptes_syscohada8 WHERE id IN (SELECT MIN(id) FROM comptes_syscohada8 WHERE type_journal = :type_journal GROUP BY piece) ORDER BY id");

 $mangue8->execute([':type_journal'=>"Operation_diverses"]);




$goyave1=$mangue8->fetchall(PDO::FETCH_OBJ);
 foreach($goyave1 as $goyave2){
  
   ?> 


                <tr>
                
                   
                   <td><a href="mangue8.php?piece=<?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?> "><?php echo htmlspecialchars((string) $goyave2->type_journal, ENT_QUOTES, 'UTF-8'); ?></a></td>
                   <td><a href="mangue8.php?piece=<?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?> "><?php echo htmlspecialchars((string) $goyave2->date, ENT_QUOTES, 'UTF-8'); ?></a></td>
                    <td><a href="mangue8.php?piece=<?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?> "><?php echo htmlspecialchars((string) $goyave2->libelle_piece, ENT_QUOTES, 'UTF-8'); ?></a></td>
                  <td><a href="mangue8.php?piece=<?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?> "><?php echo htmlspecialchars((string) $goyave2->piece, ENT_QUOTES, 'UTF-8'); ?></a></td>
                 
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



