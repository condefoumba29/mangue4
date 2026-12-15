<?php
// Paramètres de connexion à la base de données : le seul endroit à modifier pour la mise en ligne.
// Sur le serveur, ils peuvent aussi être fournis par des variables d'environnement
// (BDD_HOTE, BDD_NOM, BDD_UTILISATEUR, BDD_MOT_DE_PASSE) sans toucher à ce fichier.
if (!defined('BDD_HOTE')) {
    $bddVariable = static function (string $nom, string $defaut): string {
        $valeur = getenv($nom);
        return is_string($valeur) && $valeur !== '' ? $valeur : $defaut;
    };
    define('BDD_HOTE', $bddVariable('BDD_HOTE', 'localhost'));
    define('BDD_NOM', $bddVariable('BDD_NOM', 'mangue4'));
    define('BDD_UTILISATEUR', $bddVariable('BDD_UTILISATEUR', 'root'));
    $bddMotDePasse = getenv('BDD_MOT_DE_PASSE');
    define('BDD_MOT_DE_PASSE', is_string($bddMotDePasse) ? $bddMotDePasse : '');
    unset($bddVariable, $bddMotDePasse);
}
