<?php
// Ancienne cible du formulaire « Créer un journal » : la création (avec ses contrôles) est faite par java4.php.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $_POST['action'] = 'creer';
    require __DIR__ . '/java4.php';
    exit;
}
header('Location: java4.php', true, 303);
exit;
