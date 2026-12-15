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

// Accès restreint : inscriptions fermées et connexion réservée aux adresses e-mail
// listées dans AUTH_EMAILS_AUTORISES (à définir dans config_bdd.local.php, non versionné).
// Si la liste n'est pas définie, plus personne ne peut se connecter.
if (!defined('INSCRIPTIONS_OUVERTES')) {
    define('INSCRIPTIONS_OUVERTES', false);
}

if (!function_exists('emailConnexionAutorisee')) {
    function emailConnexionAutorisee(string $email): bool
    {
        if (!defined('AUTH_EMAILS_AUTORISES') || !is_array(AUTH_EMAILS_AUTORISES)) {
            return false;
        }
        $email = strtolower(trim($email));
        foreach (AUTH_EMAILS_AUTORISES as $autorise) {
            if ($email !== '' && $email === strtolower(trim((string) $autorise))) {
                return true;
            }
        }
        return false;
    }
}
