<?php
// Paramètres de connexion à la base de données.
//
// Ordre de priorité :
//   1. un fichier local config_bdd.local.php (NON versionné, idéal pour un hébergeur
//      comme Hostinger : voir config_bdd.local.php.example) ;
//   2. des variables d'environnement (BDD_HOTE, BDD_NOM, BDD_UTILISATEUR, BDD_MOT_DE_PASSE) ;
//   3. les valeurs par défaut ci-dessous (développement local WAMP).
//
// IMPORTANT : ne mettez JAMAIS de vrai mot de passe dans ce fichier-ci, il est public
// sur le dépôt. Mettez-le dans config_bdd.local.php, qui est ignoré par git.
$configLocale = __DIR__ . '/config_bdd.local.php';
if (is_file($configLocale)) {
    require $configLocale;
}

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

// Journal d’audit : identité transmise à la base et déclencheurs de traçabilité.
require_once __DIR__ . '/audit.php';

// Monnaie, décimales et longueur des comptes (réglages de l’exercice).
require_once __DIR__ . '/monnaie.php';
