# mangue4 — Application de comptabilité SYSCOHADA

Application web de comptabilité générale et auxiliaire conforme au référentiel **SYSCOHADA**, développée en **PHP / MySQL** (servie par WAMP/Apache).

## Fonctionnalités

- **Saisie comptable** : journaux, pièces équilibrées, contrôle des dates, gestion des tiers.
- **Plan comptable** SYSCOHADA et **plan tiers** (clients, fournisseurs, salariés).
- **États** : grand livre, balance des comptes (vue collective SYSCOHADA ou détaillée), bilan, compte de résultat, balance auxiliaire, livre des tiers, balance âgée.
- **Trésorerie** : position et flux, rapprochement bancaire.
- **Facturation** : devis, factures, avoirs, bons de livraison — avec mise à jour automatique du stock.
- **Gestion des stocks** : articles, entrées/sorties, seuils d'alerte.
- **Budget**, **comptabilité analytique**, **immobilisations et amortissements**, **régularisations**, **TVA**.
- **Clôture d'exercice** : reports à nouveau, journaux de clôture.
- **Sécurité** : authentification, jetons CSRF, requêtes préparées PDO, paramètres d'URL chiffrés (AES-256-GCM).

## Prérequis

- PHP 8.0 ou supérieur (testé sous PHP 8.3)
- MySQL 8.x
- Un serveur web (Apache via WAMP, ou équivalent)

## Installation

1. Cloner le dépôt dans le dossier servi par votre serveur web.
2. Créer la base de données et importer le schéma fourni (structure des tables, **sans données**) :
   ```bash
   mysql -u root -p mangue4 < mangue4_schema.sql
   ```
   Le plan comptable SYSCOHADA et les données de référence ne sont pas inclus (à saisir dans l'application).
   La plupart des tables sont aussi créées automatiquement au premier accès si elles manquent.
3. Configurer la connexion à la base, de préférence par **variables d'environnement** (sans modifier le code) :
   - `BDD_HOTE` (défaut : `localhost`)
   - `BDD_NOM` (défaut : `mangue4`)
   - `BDD_UTILISATEUR` (défaut : `root`)
   - `BDD_MOT_DE_PASSE` (défaut : vide)
4. Créer la **clé de chiffrement d'URL** `url_encryption.key` (32 octets) **hors du dossier public**
   (dans le dossier parent du site, ou `C:\wamp64\url_encryption.key`). Par exemple :
   ```php
   file_put_contents('url_encryption.key', random_bytes(32));
   ```
5. Ouvrir l'application dans le navigateur et se connecter.

## Sécurité — fichiers exclus du dépôt

Ne sont **jamais** versionnés (voir `.gitignore`) :

- `url_encryption.key` — la clé de chiffrement des URL ;
- les dumps SQL (`*.sql`) — ils contiennent des données réelles ;
- les journaux et fichiers de session.

Ne committez aucun mot de passe réel : utilisez les variables d'environnement.
