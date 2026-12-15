<?php require_once __DIR__ . '/auth_guard.php'; ?>

<!-- Language: HTML & CSS -->
<!DOCTYPE html>
<html lang="fr">
<head>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta charset="UTF-8">
<title>Logiciel de gestion</title>
<link rel="stylesheet" href="java2.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">
Journal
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
<div class="java6">

<div class="goyave2">

<div class="mangue8">

<div class="oiseau8">
 <input type="text" class="date" name="nom" placeholder="Date:">

</div>

<div class="oiseau9">

 <input type="text" class="compte" name="nom" placeholder="Compte:">
</div>
</div>
<div class="mangue1">

 <input type="text" class="libelle" name="piece" placeholder="libelle:">
</div>

<div class="mangue9">
<div class="mangue2">

 <input type="text" class="piece" name="nom" placeholder="piece:">
</div>


<div class="mangue3">
 <input type="text" class="montant" name="nom" placeholder="Intitule du compte:">

</div>

</div>
 
<div class="goyave1">
<div class="mangue4">

  <input type="text" class="debit" name="nom" placeholder="Debit:">
</div>

<div class="mangue6">

 <input type="text" class="credit" name="nom" placeholder="Credit:">
</div>



</div>
</div>

<div class="goyave3">
<div class="goyave8">
<button class="ajouter" >Ajouter</button>
</div>
<div class="goyave4">
<button class="supprimer" >Supprimer</button>
</div>
<div class="goyave6">
<button class="enregistrer" >Enregistrer</button>
</div>

</div>

<div class="table-container">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Compte</th>
                    <th>Libelle</th>
                      <th>Piece</th>
                    <th>Montant</th>
                    <th>Debit</th>
                    <th>Credit</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>04/09/2019</td>
                    <td>201</td>
                    <td>Immo</td>
                    <td>236</td>
                       <td>100.000</td>
                    <td>debit</td>
                    <td></td>
                </tr>
                <tr>
                     <td>04/09/2019</td>
                    <td>406</td>
                    <td>Tva</td>
                    <td>236</td>
                       <td>18.000</td>
                    <td>debit</td>
                    <td></td>
                </tr>
                <tr>
                     <td>04/09/2019</td>
                    <td>401</td>
                    <td>Fournisseur</td>
                    <td>236</td>
                       <td>118.000</td>
                    <td></td>
                    <td>credit</td>
                </tr>
               
<tr>
                     <td>04/09/2019</td>
                    <td>401</td>
                    <td>Fournisseur</td>
                    <td>236</td>
                       <td>118.000</td>
                    <td></td>
                    <td>credit</td>
                </tr>

<tr>
                     <td>04/09/2019</td>
                    <td>401</td>
                    <td>Fournisseur</td>
                    <td>236</td>
                       <td>118.000</td>
                    <td></td>
                    <td>credit</td>
                </tr>
                </tr>
            </tbody>
        </table>
    </div>



</div>



















</div>

</div>


</div>


       

  





















</div>
</body>
</html>


