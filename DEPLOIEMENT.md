# Déploiement sur Hostinger

Guide pour mettre l'application **mangue4** en ligne sur un hébergement Hostinger (mutualisé).
Toutes les étapes se font dans votre **hPanel** (interface web de Hostinger).

---

## Prérequis

- Un plan d'hébergement Hostinger actif avec un **domaine** (ou sous-domaine) pointé dessus.
- **PHP 8.0 ou supérieur** (hPanel → *Avancé → Configuration PHP* : choisir 8.1 / 8.2 / 8.3).

---

## 1. Mettre le code en ligne

### Option A — Déploiement Git (recommandé, le dépôt est public)

1. hPanel → **Sites web → Avancé → Git**.
2. **Create a new repository** :
   - *Repository* : `https://github.com/voiture8/mangue4.git`
   - *Branch* : `main`
   - *Directory* : `public_html` (ou le dossier de votre domaine)
3. Cliquer **Create**, puis **Deploy** à chaque mise à jour.

### Option B — Upload manuel

1. Télécharger le dépôt en ZIP depuis GitHub, le décompresser.
2. hPanel → **Gestionnaire de fichiers** → ouvrir `public_html` → **Importer** le contenu.

---

## 2. Créer la base de données

1. hPanel → **Bases de données → MySQL**.
2. Créer une base + un utilisateur. Notez précieusement :
   - **Nom de la base** (ex. `u123456789_mangue4`)
   - **Utilisateur** (ex. `u123456789_admin`)
   - **Mot de passe**
   - **Hôte** : `localhost` (en général sur mutualisé)

---

## 3. Importer la structure des tables

1. hPanel → **Bases de données → phpMyAdmin** → ouvrir votre base.
2. Onglet **Importer** → choisir le fichier `mangue4_schema.sql` (fourni dans le dépôt) → **Exécuter**.
   Cela crée les 28 tables, **vides** (aucune donnée).

---

## 4. Configurer la connexion (sans exposer le mot de passe)

Ne modifiez **jamais** `config_bdd.php` (il est public sur GitHub). À la place :

1. Dans le **Gestionnaire de fichiers**, dans le dossier de l'application, copiez
   `config_bdd.local.php.example` en **`config_bdd.local.php`**.
2. Éditez `config_bdd.local.php` et renseignez les 4 valeurs de l'étape 2 :

   ```php
   <?php
   define('BDD_HOTE', 'localhost');
   define('BDD_NOM', 'u123456789_mangue4');
   define('BDD_UTILISATEUR', 'u123456789_admin');
   define('BDD_MOT_DE_PASSE', 'votre_mot_de_passe');
   ```

Ce fichier reste sur le serveur uniquement : il n'est jamais envoyé sur GitHub.

---

## 5. Créer la clé de chiffrement des URL

L'application chiffre les paramètres d'URL avec une clé de **32 octets** qui doit se trouver
**hors du dossier public** (c.-à-d. dans le dossier *parent* de celui qui contient les fichiers `.php`).

1. Créez temporairement un fichier `generer_cle.php` dans l'application, avec :

   ```php
   <?php
   file_put_contents(dirname(__DIR__) . '/url_encryption.key', random_bytes(32));
   echo 'Clé créée.';
   ```

2. Ouvrez-le une fois dans le navigateur (`https://votre-domaine/generer_cle.php`).
3. **Supprimez `generer_cle.php`** aussitôt après (ne le laissez pas en ligne).

> Si vous avez un accès **SSH** (Business et plus), vous pouvez aussi lancer, depuis le dossier de l'app :
> `php -r "file_put_contents(dirname(getcwd()).'/url_encryption.key', random_bytes(32));"`

---

## 6. Première connexion

1. Ouvrez `https://votre-domaine/` : la page de connexion s'affiche.
2. Créez le premier utilisateur (page d'inscription), puis connectez-vous.

---

## Vérifications si ça ne marche pas

| Symptôme | Cause probable | Solution |
|---|---|---|
| « Impossible d'accéder à la base » | Identifiants faux dans `config_bdd.local.php` | Vérifier nom/utilisateur/mot de passe (étape 2) |
| « URL invalide : les paramètres ne peuvent pas être déchiffrés » | Clé manquante ou mal placée | Refaire l'étape 5, clé **hors** de `public_html` |
| Page blanche / erreur 500 | Version de PHP trop ancienne | Passer PHP en 8.1+ (hPanel → Configuration PHP) |
| Tables manquantes | Schéma non importé | Refaire l'étape 3 |

---

## Sécurité — à ne jamais mettre en ligne publiquement

- `config_bdd.local.php` (vos identifiants) — ignoré par git, **reste sur le serveur**.
- `url_encryption.key` — **hors** du dossier public.
- Aucun dump de données réelles (`*.sql` autres que le schéma) ne doit être versionné.
