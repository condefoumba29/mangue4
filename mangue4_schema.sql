
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!50503 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `amortissement_dotations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `amortissement_dotations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `immobilisation_id` int unsigned NOT NULL,
  `exercice` smallint unsigned NOT NULL,
  `montant` bigint NOT NULL DEFAULT '0',
  `piece` int DEFAULT NULL,
  `statut` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'comptabilisee',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dotation_exercice` (`immobilisation_id`,`exercice`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `auth_login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `auth_login_attempts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope` enum('account','ip') COLLATE utf8mb4_unicode_ci NOT NULL,
  `scope_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auth_login_scope_time` (`scope`,`scope_hash`,`attempted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `axes_analytiques`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `axes_analytiques` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intitule` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_axes_analytiques_code` (`code`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `budget_compte`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `budget_compte` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `compte` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `annee` smallint unsigned NOT NULL,
  `mois` tinyint unsigned NOT NULL,
  `montant` decimal(15,2) NOT NULL DEFAULT '0.00',
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budget_compte` (`compte`,`annee`,`mois`)
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `comptes_syscohada`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `comptes_syscohada` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `classe` tinyint unsigned NOT NULL,
  `niveau` tinyint unsigned NOT NULL,
  `compte_mouvement` tinyint(1) NOT NULL DEFAULT '1',
  `categorie_compte` enum('ACTIF','PASSIF','MIXTE','CHARGE_EXPLOITATION','CHARGE_FINANCIERE','CHARGE_EXCEPTIONNELLE','PRODUIT_EXPLOITATION','PRODUIT_FINANCIER','PRODUIT_EXCEPTIONNEL') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `date` date NOT NULL,
  `compte` int NOT NULL,
  `intitule_compte` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `libelle_piece` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `piece` int NOT NULL,
  `debit` int NOT NULL,
  `credit` int NOT NULL,
  `type_journal` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `code_journal` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `java1` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2953 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `comptes_syscohada8`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `comptes_syscohada8` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `classe` tinyint unsigned NOT NULL DEFAULT '0',
  `niveau` tinyint unsigned NOT NULL DEFAULT '0',
  `parent_code` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `compte_mouvement` tinyint(1) NOT NULL DEFAULT '1',
  `categorie_compte` enum('ACTIF','PASSIF','MIXTE','CHARGE_EXPLOITATION','CHARGE_FINANCIERE','CHARGE_EXCEPTIONNELLE','PRODUIT_EXPLOITATION','PRODUIT_FINANCIER','PRODUIT_EXCEPTIONNEL') COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `date` date DEFAULT NULL,
  `compte` int NOT NULL DEFAULT '0',
  `intitule_compte` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `libelle_piece` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `piece` int NOT NULL DEFAULT '0',
  `debit` int NOT NULL DEFAULT '0',
  `credit` int NOT NULL DEFAULT '0',
  `type_journal` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `code_journal` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `annee` int NOT NULL DEFAULT '0',
  `mois` int NOT NULL DEFAULT '0',
  `exo_annee` int NOT NULL DEFAULT '0',
  `exo_mois` int NOT NULL DEFAULT '0',
  `exo_jour` int NOT NULL DEFAULT '0',
  `fichier_annee` int NOT NULL DEFAULT '0',
  `fichier_mois` int NOT NULL DEFAULT '0',
  `fichier_jour` int NOT NULL DEFAULT '0',
  `exercice8` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `conditions_reglement_tiers` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `telephone_tiers` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `adresse_tiers` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `compte_collectif_tiers` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `type_tiers` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `intitule_tiers` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_tiers` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tiers_java` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `tiers_java4` text COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT (_utf8mb4''),
  `sous_comptes` tinyint unsigned NOT NULL DEFAULT '0',
  `piece_java8` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3028 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = cp850 */ ;
/*!50003 SET character_set_results = cp850 */ ;
/*!50003 SET collation_connection  = cp850_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = '' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `synchroniser_annee_mois_insert` BEFORE INSERT ON `comptes_syscohada8` FOR EACH ROW BEGIN
    IF NEW.date IS NOT NULL AND NEW.date <> '0000-00-00' THEN
        SET NEW.annee = YEAR(NEW.date);
        SET NEW.mois = MONTH(NEW.date);
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = cp850 */ ;
/*!50003 SET character_set_results = cp850 */ ;
/*!50003 SET collation_connection  = cp850_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = '' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `synchroniser_annee_mois_update` BEFORE UPDATE ON `comptes_syscohada8` FOR EACH ROW BEGIN
    IF NEW.date IS NOT NULL AND NEW.date <> '0000-00-00' THEN
        SET NEW.annee = YEAR(NEW.date);
        SET NEW.mois = MONTH(NEW.date);
    END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = '' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `proteger_ecriture_cloture_update` BEFORE UPDATE ON `comptes_syscohada8` FOR EACH ROW BEGIN

            IF EXISTS (

                SELECT 1 FROM exercices_comptables

                WHERE piece_cloture = OLD.piece OR piece_ouverture = OLD.piece

            ) OR LOWER(TRIM(OLD.type_journal)) IN ('clôture', 'cloture', 'à nouveau', 'a nouveau') THEN

                INSERT INTO journal_audit (evenement, piece, ancien_type, ancien_compte, detail)

                VALUES ('TENTATIVE_MODIFICATION_ECRITURE_CLOTURE', OLD.piece, OLD.type_journal, OLD.compte, 'Modification directe bloquée par un déclencheur de protection');

                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les écritures de clôture et à-nouveau sont immuables.';

            END IF;

        END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = '' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `proteger_ecriture_cloture_delete` BEFORE DELETE ON `comptes_syscohada8` FOR EACH ROW BEGIN

            IF EXISTS (

                SELECT 1 FROM exercices_comptables

                WHERE piece_cloture = OLD.piece OR piece_ouverture = OLD.piece

            ) OR LOWER(TRIM(OLD.type_journal)) IN ('clôture', 'cloture', 'à nouveau', 'a nouveau') THEN

                INSERT INTO journal_audit (evenement, piece, ancien_type, ancien_compte, detail)

                VALUES ('TENTATIVE_SUPPRESSION_ECRITURE_CLOTURE', OLD.piece, OLD.type_journal, OLD.compte, 'Suppression directe bloquée par un déclencheur de protection');

                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les écritures de clôture et à-nouveau sont immuables.';

            END IF;

        END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
DROP TABLE IF EXISTS `compteur_pieces`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `compteur_pieces` (
  `id` tinyint unsigned NOT NULL,
  `dernier` int unsigned NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `declarations_tva`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `declarations_tva` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `periodicite` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL,
  `annee` smallint unsigned NOT NULL,
  `periode` tinyint unsigned NOT NULL,
  `date_debut` date NOT NULL,
  `date_fin` date NOT NULL,
  `chiffre_affaires` bigint NOT NULL DEFAULT '0',
  `tva_collectee` bigint NOT NULL DEFAULT '0',
  `tva_deductible` bigint NOT NULL DEFAULT '0',
  `credit_anterieur` bigint NOT NULL DEFAULT '0',
  `tva_due` bigint NOT NULL DEFAULT '0',
  `credit_a_reporter` bigint NOT NULL DEFAULT '0',
  `piece` int NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_declarations_tva_periode` (`date_debut`,`date_fin`),
  KEY `idx_declarations_tva_piece` (`piece`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `documents_commerciaux`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `documents_commerciaux` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `domaine` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `type_document` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `date_document` date NOT NULL,
  `date_echeance` date DEFAULT NULL,
  `tiers_id` int unsigned DEFAULT NULL,
  `tiers_compte` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `tiers_intitule` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `reference` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `statut` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'brouillon',
  `document_origine_id` int unsigned DEFAULT NULL,
  `total_ht` decimal(15,2) NOT NULL DEFAULT '0.00',
  `total_tva` decimal(15,2) NOT NULL DEFAULT '0.00',
  `total_ttc` decimal(15,2) NOT NULL DEFAULT '0.00',
  `piece_comptable` int DEFAULT NULL,
  `stock_mouvemente` tinyint(1) NOT NULL DEFAULT '0',
  `notes` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_documents_commerciaux_numero` (`numero`),
  KEY `idx_documents_commerciaux_domaine` (`domaine`,`type_document`,`date_document`),
  KEY `idx_documents_commerciaux_origine` (`document_origine_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `documents_commerciaux_lignes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `documents_commerciaux_lignes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `document_id` int unsigned NOT NULL,
  `position` smallint unsigned NOT NULL DEFAULT '0',
  `article_id` int unsigned DEFAULT NULL,
  `designation` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `quantite` decimal(12,2) NOT NULL DEFAULT '0.00',
  `prix_unitaire` decimal(15,2) NOT NULL DEFAULT '0.00',
  `remise` decimal(5,2) NOT NULL DEFAULT '0.00',
  `taux_tva` decimal(5,2) NOT NULL DEFAULT '0.00',
  `montant_ht` decimal(15,2) NOT NULL DEFAULT '0.00',
  `compte` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_documents_lignes_document` (`document_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ecritures_analytique`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ecritures_analytique` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `compte` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intitule_compte` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `centre_cout` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `date_ecriture` date NOT NULL,
  `piece` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `debit` decimal(15,2) NOT NULL DEFAULT '0.00',
  `credit` decimal(15,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `entite_identification`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `entite_identification` (
  `id` tinyint unsigned NOT NULL,
  `denomination` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `sigle` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `adresse` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `identifiant_fiscal` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `rccm` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `activite` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `devise` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'FCFA',
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `exercices_comptables`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `exercices_comptables` (
  `exercice` smallint unsigned NOT NULL,
  `date_cloture` date NOT NULL,
  `date_ouverture` date NOT NULL,
  `resultat_net` decimal(15,2) NOT NULL DEFAULT '0.00',
  `piece_cloture` int DEFAULT NULL,
  `piece_ouverture` int NOT NULL,
  `utilisateur_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`exercice`),
  UNIQUE KEY `uq_exercice_piece_ouverture` (`piece_ouverture`),
  UNIQUE KEY `uq_exercice_piece_cloture` (`piece_cloture`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = '' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `proteger_suppression_exercice_cloture` BEFORE DELETE ON `exercices_comptables` FOR EACH ROW BEGIN

            INSERT INTO journal_audit (evenement, exercice, piece, detail)

            VALUES ('TENTATIVE_SUPPRESSION_EXERCICE_CLOTURE', OLD.exercice, OLD.piece_cloture, 'Suppression de clôture bloquée par un déclencheur de protection');

            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les exercices clôturés ne peuvent pas être supprimés.';

        END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
DROP TABLE IF EXISTS `exercices_periodes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `exercices_periodes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `exercice` smallint unsigned NOT NULL,
  `libelle` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `date_debut` date NOT NULL,
  `date_fin` date NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_exercices_periodes_exercice` (`exercice`),
  UNIQUE KEY `uq_exercices_periodes_debut` (`date_debut`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `facturation_parametres`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `facturation_parametres` (
  `id` tinyint unsigned NOT NULL,
  `raison_sociale` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `adresse` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `telephone` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `email` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `identifiant_fiscal` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `devise` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'FCFA',
  `taux_tva` decimal(5,2) NOT NULL DEFAULT '18.00',
  `compte_vente` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '7011',
  `compte_achat` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '6011',
  `compte_tva_collectee` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '4431',
  `compte_tva_deductible` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '4452',
  `mentions` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `gestion_analytique`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `gestion_analytique` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `compte` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `centre_cout` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `annee` smallint unsigned NOT NULL,
  `mois` tinyint unsigned NOT NULL,
  `montant` decimal(15,2) NOT NULL DEFAULT '0.00',
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestion_analytique` (`compte`,`centre_cout`,`annee`,`mois`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `immobilisations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `immobilisations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `designation` varchar(180) COLLATE utf8mb4_unicode_ci NOT NULL,
  `compte_immobilisation` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `date_mise_service` date NOT NULL,
  `valeur_origine` decimal(15,2) NOT NULL,
  `valeur_residuelle` decimal(15,2) NOT NULL DEFAULT '0.00',
  `duree_annees` smallint unsigned NOT NULL,
  `compte_dotation` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '6813',
  `compte_amortissement` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '284',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `ix_immobilisations_date` (`date_mise_service`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `journal_audit`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `journal_audit` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `evenement` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `utilisateur_id` bigint unsigned DEFAULT NULL,
  `utilisateur_nom` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `exercice` int DEFAULT NULL,
  `piece` int DEFAULT NULL,
  `ancien_type` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ancien_compte` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `detail` text COLLATE utf8mb4_unicode_ci,
  `adresse_ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_evenement_date` (`evenement`,`created_at`),
  KEY `idx_audit_exercice` (`exercice`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `plan_tiers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `plan_tiers` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `numero_tiers` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intitule` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `abrege` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `type_tiers` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'client',
  `compte_collectif` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `adresse` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `telephone` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `conditions_reglement` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_plan_tiers_numero` (`numero_tiers`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rapprochement_pointages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rapprochement_pointages` (
  `ecriture_id` int unsigned NOT NULL,
  `rapprochement_id` int unsigned NOT NULL,
  `date_ecriture` date DEFAULT NULL,
  `piece` int DEFAULT NULL,
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `debit` bigint NOT NULL DEFAULT '0',
  `credit` bigint NOT NULL DEFAULT '0',
  `pointe_le` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`ecriture_id`),
  KEY `idx_pointage_rappro` (`rapprochement_id`),
  CONSTRAINT `fk_pointage_rappro` FOREIGN KEY (`rapprochement_id`) REFERENCES `rapprochements_bancaires` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rapprochements_bancaires`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `rapprochements_bancaires` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `compte` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `date_releve` date NOT NULL,
  `solde_releve` bigint NOT NULL,
  `statut` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'en_cours',
  `solde_comptable` bigint DEFAULT NULL,
  `debits_non_pointes` bigint DEFAULT NULL,
  `credits_non_pointes` bigint DEFAULT NULL,
  `utilisateur_id` int unsigned DEFAULT NULL,
  `valide_par` int unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `valide_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rappro_compte` (`compte`,`statut`,`date_releve`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `regularisation_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `regularisation_documents` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `date_ecriture` date NOT NULL,
  `date_extourne` date DEFAULT NULL,
  `libelle` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `categorie` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `extournable` tinyint(1) NOT NULL DEFAULT '0',
  `statut` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'comptabilisee',
  `document_origine_id` bigint unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `piece` int DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_regularisation_origine` (`document_origine_id`),
  KEY `ix_regularisation_date` (`date_ecriture`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `regularisation_lignes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `regularisation_lignes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `document_id` bigint unsigned NOT NULL,
  `compte` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intitule_compte` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `debit` decimal(15,2) NOT NULL DEFAULT '0.00',
  `credit` decimal(15,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `ix_regularisation_lignes_document` (`document_id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `sections_analytiques`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `sections_analytiques` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `axe_id` int unsigned NOT NULL,
  `code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `intitule` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sections_analytiques_axe_code` (`axe_id`,`code`),
  KEY `idx_sections_analytiques_axe` (`axe_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_articles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_articles` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `nom` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `categorie` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `quantite` int NOT NULL DEFAULT '0',
  `seuil_min` int NOT NULL DEFAULT '0',
  `prix_unitaire` decimal(12,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stock_reference` (`reference`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `stock_mouvements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_mouvements` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `article_id` int unsigned NOT NULL,
  `type` enum('entree','sortie') COLLATE utf8mb4_unicode_ci NOT NULL,
  `quantite` int NOT NULL,
  `motif` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `date_mouvement` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_stock_mouvement_article` (`article_id`),
  CONSTRAINT `fk_stock_mouvement_article` FOREIGN KEY (`article_id`) REFERENCES `stock_articles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `utilisateurs_application`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `utilisateurs_application` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `nom` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(190) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mot_de_passe` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `role` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'comptable',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_utilisateurs_application_email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ventilations_analytiques`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!50503 SET character_set_client = utf8mb4 */;
CREATE TABLE `ventilations_analytiques` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `ecriture_id` int unsigned NOT NULL,
  `axe_id` int unsigned NOT NULL,
  `section_id` int unsigned NOT NULL,
  `pourcentage` decimal(7,3) NOT NULL DEFAULT '0.000',
  `montant` decimal(15,2) NOT NULL DEFAULT '0.00',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ventilations_ecriture_axe` (`ecriture_id`,`axe_id`),
  KEY `idx_ventilations_section` (`section_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

