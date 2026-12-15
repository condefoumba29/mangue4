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


<div class="document1">
    <main class="journal-home">
        <header class="journal-home-header">
            <p class="journal-home-eyebrow">Consultation comptable</p>
            <h1>Journaux de l’année <?php echo (int) $anneeSelection; ?></h1>
            <p>Choisissez une vue pour consulter les écritures de cette année.</p>
        </header>

        <div class="journal-options">
            <a class="journal-option" href="journal4.php?annee=<?php echo (int) $anneeSelection; ?>">
                <span class="journal-option-number">01</span>
                <span class="journal-option-content">
                    <strong>Journaux par type</strong>
                    <span>Consulter les écritures d’un journal spécifique.</span>
                </span>
                <span class="journal-option-arrow" aria-hidden="true">&rarr;</span>
            </a>
            <a class="journal-option" href="journal_general.php?annee=<?php echo (int) $anneeSelection; ?>">
                <span class="journal-option-number">02</span>
                <span class="journal-option-content">
                    <strong>Journal général</strong>
                    <span>Afficher toutes les écritures, regroupées par mois.</span>
                </span>
                <span class="journal-option-arrow" aria-hidden="true">&rarr;</span>
            </a>
            <a class="journal-option" href="journal_centralise.php?annee=<?php echo (int) $anneeSelection; ?>">
                <span class="journal-option-number">03</span>
                <span class="journal-option-content">
                    <strong>Journal centralisé</strong>
                    <span>Comparer les totaux débit et crédit par journal et compte.</span>
                </span>
                <span class="journal-option-arrow" aria-hidden="true">&rarr;</span>
            </a>
        </div>
    </main>
</div>






</div>














</div>
 







</div>
 
</body>
</html>
