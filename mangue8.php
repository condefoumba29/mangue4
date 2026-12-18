<?php require_once __DIR__ . '/auth_guard.php'; ?>

<?php 

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
echo htmlspecialchars((string) ($_SESSION['java8'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
 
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
                    <th>Date</th>
                    <th>Piece</th>
                    <th>Compte</th>
                     <th>Intitule du compte</th>
                     <th>Libelle</th>
                    <th>Debit</th>
                    <th>Credit</th>
                     
                </tr>
            </thead>
       
            <tbody>



 <?php 

$mangue6= new PdoAudite( 'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$course1= $mangue6->prepare ("SELECT * from comptes_syscohada8 where (piece= :piece)  ");

 $course1->execute([':piece'=>(int) ($_GET['piece'] ?? 0)]);

$course2=$course1->fetchall(PDO::FETCH_OBJ);
 foreach($course2 as $course4){
  
   ?> 


                <tr>
                    <td><?php echo htmlspecialchars((string) $course4->date, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $course4->piece, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $course4->compte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>

                     <td><?php echo htmlspecialchars((string) $course4->intitule_compte, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                   
                     <td><?php echo htmlspecialchars((string) $course4->libelle_piece, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></td>
                    
                    <td><?php echo montantDebitCreditAffichage($course4->debit, 0); ?></td>
                    <td><?php echo montantDebitCreditAffichage($course4->credit, 0); ?></td>
                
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
