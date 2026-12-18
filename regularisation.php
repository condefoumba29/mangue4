<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/cloture_journaux_commun.php';

// Régularisations d'inventaire (journal OD) et extournes.
// Une régularisation « à extourner » reçoit sa contre-écriture complète dès l'enregistrement,
// datée dans l'exercice suivant : elle n'affecte donc pas l'exercice régularisé.

$pdo = null;
$erreur = '';
$succes = '';
$comptes = [];
$documents = [];
$lignesParDocument = [];
$extournesParOrigine = [];
$piecesPresentes = [];
$anneeCourante = anneeComptableParDefaut();
$exerciceDemande = trim((string) ($_POST['exercice'] ?? $_GET['exercice'] ?? ''));
if (preg_match('/^\d{4}$/', $exerciceDemande) && (int) $exerciceDemande >= 1900 && (int) $exerciceDemande <= 2200) {
    $anneeCourante = (int) $exerciceDemande;
}
$exerciceCloture = false;
$saisie = [
    'categorie' => 'fnp',
    'date_ecriture' => $anneeCourante . '-12-31',
    'libelle' => '',
    'extournable' => true,
    'date_extourne' => ($anneeCourante + 1) . '-01-01',
    'lignes' => [],
];

$modeles = [
    'fnp' => ['Facture non parvenue (FNP)', '6011', '4081', true],
    'fae' => ['Facture à établir (FAE)', '4181', '7011', true],
    'cca' => ['Charge constatée d’avance (CCA)', '476', '6011', true],
    'pca' => ['Produit constaté d’avance (PCA)', '7011', '477', true],
    'amortissement' => ['Dotation aux amortissements', '6813', '2841', false],
    'provision' => ['Dotation aux provisions', '6911', '1988', false],
    'stock' => ['Variation / régularisation de stock', '3111', '6031', false],
    'autre' => ['Autre régularisation', '', '', false],
];

function echapperRegularisation($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function dateValideRegularisation(string $date): bool
{
    $dateObjet = DateTime::createFromFormat('!Y-m-d', $date);
    return $dateObjet && $dateObjet->format('Y-m-d') === $date;
}

function dateAfficheeRegularisation($date): string
{
    $objet = DateTime::createFromFormat('!Y-m-d', (string) $date);
    return $objet ? $objet->format('d/m/Y') : (string) $date;
}

function montantRegularisation($montant): string
{
    return montantFormate((float) $montant);
}

function exerciceEstCloture(PDO $pdo, int $annee): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee LIMIT 1');
    $stmt->execute([':annee' => $annee]);
    return (bool) $stmt->fetchColumn();
}

// N° de pièce d'un document (les anciens documents utilisaient 1 000 000 000 + id).
function pieceDocument(array $document): int
{
    return !empty($document['piece']) ? (int) $document['piece'] : 1000000000 + (int) $document['id'];
}

function ecrireLignesJournal(PDO $pdo, array $lignes, string $date, string $libelle, int $piece, string $journal): void
{
    $refusCloture = refusAjoutJournal($pdo, $journal, $date);
    if ($refusCloture !== '') {
        throw new RuntimeException($refusCloture);
    }
    $insertion = $pdo->prepare("INSERT INTO comptes_syscohada8
        (date, compte, libelle_piece, piece, intitule_compte, debit, credit, type_journal, code_journal, annee, mois)
        VALUES (:date, :compte, :libelle_piece, :piece, :intitule_compte, :debit, :credit, :journal, 'OD', :annee, :mois)");
    foreach ($lignes as $ligne) {
        $insertion->execute([
            ':date' => $date,
            ':compte' => (int) $ligne['compte'],
            ':libelle_piece' => mb_substr($libelle, 0, 255),
            ':piece' => $piece,
            ':intitule_compte' => mb_substr((string) $ligne['intitule_compte'], 0, 255),
            ':debit' => montantArrondi((float) $ligne['debit']),
            ':credit' => montantArrondi((float) $ligne['credit']),
            ':journal' => $journal,
            ':annee' => (int) substr($date, 0, 4),
            ':mois' => (int) substr($date, 5, 2),
        ]);
    }
}

// Contre-passation complète (toutes les lignes, débit et crédit inversés) : l'extourne reste équilibrée.
// À appeler dans une transaction ouverte.
function creerExtourne(PDO $pdo, array $document): int
{
    $annee = (int) substr((string) $document['date_extourne'], 0, 4);
    if (exerciceEstCloture($pdo, $annee)) {
        throw new RuntimeException('L’exercice ' . $annee . ' est clôturé : l’extourne ne peut pas y être enregistrée.');
    }
    $stmt = $pdo->prepare('SELECT compte, intitule_compte, debit, credit FROM regularisation_lignes WHERE document_id = :id ORDER BY id');
    $stmt->execute([':id' => (int) $document['id']]);
    $lignes = $stmt->fetchAll();
    if (count($lignes) < 2) {
        throw new RuntimeException('Les lignes de la régularisation d’origine sont introuvables.');
    }
    $inversees = array_map(static fn($l) => [
        'compte' => $l['compte'],
        'intitule_compte' => $l['intitule_compte'],
        'debit' => $l['credit'],
        'credit' => $l['debit'],
    ], $lignes);

    $piece = prochainNumeroPiece($pdo);
    $libelle = mb_substr('Extourne ' . $document['libelle'], 0, 255);
    $pdo->prepare("INSERT INTO regularisation_documents
        (date_ecriture, date_extourne, libelle, categorie, extournable, statut, document_origine_id, piece)
        VALUES (:date, NULL, :libelle, :categorie, 0, 'extourne', :origine, :piece)")
        ->execute([
            ':date' => $document['date_extourne'],
            ':libelle' => $libelle,
            ':categorie' => $document['categorie'],
            ':origine' => (int) $document['id'],
            ':piece' => $piece,
        ]);
    $extourneId = (int) $pdo->lastInsertId();
    $insertLigne = $pdo->prepare('INSERT INTO regularisation_lignes (document_id, compte, intitule_compte, debit, credit)
        VALUES (:document, :compte, :intitule, :debit, :credit)');
    foreach ($inversees as $ligne) {
        $insertLigne->execute([
            ':document' => $extourneId,
            ':compte' => $ligne['compte'],
            ':intitule' => $ligne['intitule_compte'],
            ':debit' => $ligne['debit'],
            ':credit' => $ligne['credit'],
        ]);
    }
    ecrireLignesJournal($pdo, $inversees, (string) $document['date_extourne'], $libelle, $piece, 'Extourne');
    $pdo->prepare("UPDATE regularisation_documents SET statut = 'extournee' WHERE id = :id")->execute([':id' => (int) $document['id']]);
    return $piece;
}

// Supprime un document de suivi et ses écritures du journal.
function supprimerDocument(PDO $pdo, array $document, string $journal): void
{
    $refusCloture = refusModificationPiece($pdo, pieceDocument($document), $journal);
    if ($refusCloture !== '') {
        throw new RuntimeException($refusCloture);
    }
    $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece AND type_journal = :journal')
        ->execute([':piece' => pieceDocument($document), ':journal' => $journal]);
    $pdo->prepare('DELETE FROM regularisation_lignes WHERE document_id = :id')->execute([':id' => (int) $document['id']]);
    $pdo->prepare('DELETE FROM regularisation_documents WHERE id = :id')->execute([':id' => (int) $document['id']]);
}

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    // Tables de suivi (les écritures elles-mêmes sont dans comptes_syscohada8).
    $pdo->exec("CREATE TABLE IF NOT EXISTS regularisation_documents (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        date_ecriture DATE NOT NULL,
        date_extourne DATE NULL,
        libelle VARCHAR(255) NOT NULL,
        categorie VARCHAR(40) NOT NULL,
        extournable TINYINT(1) NOT NULL DEFAULT 0,
        statut VARCHAR(20) NOT NULL DEFAULT 'comptabilisee',
        document_origine_id BIGINT UNSIGNED NULL,
        piece INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_regularisation_origine (document_origine_id),
        KEY ix_regularisation_date (date_ecriture)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS regularisation_lignes (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        document_id BIGINT UNSIGNED NOT NULL,
        compte VARCHAR(12) NOT NULL,
        intitule_compte VARCHAR(255) NOT NULL,
        debit DECIMAL(15,2) NOT NULL DEFAULT 0,
        credit DECIMAL(15,2) NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        KEY ix_regularisation_lignes_document (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $colonnes = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'regularisation_documents'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('piece', $colonnes, true)) {
        $pdo->exec('ALTER TABLE regularisation_documents ADD COLUMN piece INT NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS exercices_comptables (
        exercice SMALLINT UNSIGNED NOT NULL, date_cloture DATE NOT NULL, date_ouverture DATE NOT NULL,
        resultat_net DECIMAL(15,2) NOT NULL DEFAULT 0, piece_cloture INT NULL, piece_ouverture INT NOT NULL,
        utilisateur_id BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (exercice)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (!isset($_SESSION['csrf_regularisation'])) {
        $_SESSION['csrf_regularisation'] = bin2hex(random_bytes(32));
    }
    $exerciceCloture = exerciceEstCloture($pdo, $anneeCourante);

    // Comptes du plan sur lesquels on peut passer une écriture.
    $comptes = $pdo->query("SELECT TRIM(code) AS code, MAX(TRIM(libelle)) AS libelle
        FROM comptes_syscohada8
        WHERE TRIM(code) REGEXP '^[0-9]{2,12}$' AND compte_mouvement = 1
        GROUP BY TRIM(code)
        ORDER BY TRIM(code)")->fetchAll();
    $libellesComptes = array_column($comptes, 'libelle', 'code');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf_regularisation'], $csrf)) {
            throw new RuntimeException('La session du formulaire a expiré. Rechargez la page puis réessayez.');
        }
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'creer') {
            $saisie = [
                'categorie' => trim((string) ($_POST['categorie'] ?? 'autre')),
                'date_ecriture' => trim((string) ($_POST['date_ecriture'] ?? '')),
                'libelle' => trim((string) ($_POST['libelle'] ?? '')),
                'extournable' => ($_POST['extournable'] ?? '0') === '1',
                'date_extourne' => trim((string) ($_POST['date_extourne'] ?? '')),
                'lignes' => [],
            ];
            foreach ((array) ($_POST['compte'] ?? []) as $i => $compte) {
                $saisie['lignes'][] = [
                    'compte' => trim((string) $compte),
                    'debit' => trim((string) (($_POST['debit'] ?? [])[$i] ?? '')),
                    'credit' => trim((string) (($_POST['credit'] ?? [])[$i] ?? '')),
                ];
            }

            if (!isset($modeles[$saisie['categorie']])) {
                throw new RuntimeException('Type de régularisation inconnu.');
            }
            if (!dateValideRegularisation($saisie['date_ecriture']) || (int) substr($saisie['date_ecriture'], 0, 4) !== $anneeCourante) {
                throw new RuntimeException('La date de comptabilisation doit être une date valide de l’exercice ' . $anneeCourante . '.');
            }
            if ($exerciceCloture) {
                throw new RuntimeException('L’exercice ' . $anneeCourante . ' est clôturé : aucune régularisation ne peut y être ajoutée.');
            }
            // Pas de régularisation dans un exercice antérieur déjà dépassé, ni au-delà de l'exercice en cours.
            $erreurDate = controlerDateInventaire($pdo, $saisie['date_ecriture']);
            if ($erreurDate !== null) {
                throw new RuntimeException($erreurDate);
            }
            if ($saisie['libelle'] === '' || mb_strlen($saisie['libelle']) > 255) {
                throw new RuntimeException('Le libellé est obligatoire (255 caractères au plus).');
            }
            if ($saisie['extournable']) {
                if (!dateValideRegularisation($saisie['date_extourne']) || (int) substr($saisie['date_extourne'], 0, 4) !== $anneeCourante + 1) {
                    throw new RuntimeException('La date d’extourne doit être une date valide de l’exercice ' . ($anneeCourante + 1) . '.');
                }
                if (exerciceEstCloture($pdo, $anneeCourante + 1)) {
                    throw new RuntimeException('L’exercice ' . ($anneeCourante + 1) . ' est clôturé : l’extourne ne peut pas y être enregistrée.');
                }
            }

            $lignes = [];
            $totalDebit = 0;
            $totalCredit = 0;
            foreach ($saisie['lignes'] as $numero => $ligne) {
                if ($ligne['compte'] === '' && $ligne['debit'] === '' && $ligne['credit'] === '') {
                    continue;
                }
                $position = 'Ligne ' . ($numero + 1) . ' : ';
                if (!isset($libellesComptes[$ligne['compte']])) {
                    throw new RuntimeException($position . 'le compte « ' . $ligne['compte'] . ' » n’existe pas dans le plan ou n’accepte pas d’écriture (compte de regroupement).');
                }
                $montants = [];
                foreach (['debit', 'credit'] as $sens) {
                    $brut = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $ligne[$sens]);
                    if ($brut !== '' && (!is_numeric($brut) || (float) $brut < 0 || (float) $brut > 9999999999999999)) {
                        throw new RuntimeException($position . 'les montants doivent être des nombres positifs.');
                    }
                    $montants[$sens] = $brut === '' ? 0.0 : montantArrondi($brut);
                }
                if (($montants['debit'] > 0) === ($montants['credit'] > 0)) {
                    throw new RuntimeException($position . 'saisissez un débit OU un crédit.');
                }
                $lignes[] = [
                    'compte' => $ligne['compte'],
                    'intitule_compte' => (string) $libellesComptes[$ligne['compte']],
                    'debit' => $montants['debit'],
                    'credit' => $montants['credit'],
                ];
                $totalDebit = montantArrondi($totalDebit + $montants['debit']);
                $totalCredit = montantArrondi($totalCredit + $montants['credit']);
            }
            if (count($lignes) < 2 || !montantsEgaux($totalDebit, $totalCredit)) {
                throw new RuntimeException('L’écriture doit contenir au moins deux lignes et être équilibrée (débit '
                    . montantRegularisation($totalDebit) . ' / crédit ' . montantRegularisation($totalCredit) . ').');
            }

            assurerCompteurPieces($pdo);
            $pdo->beginTransaction();
            try {
                $piece = prochainNumeroPiece($pdo);
                $pdo->prepare("INSERT INTO regularisation_documents
                    (date_ecriture, date_extourne, libelle, categorie, extournable, statut, piece)
                    VALUES (:date, :date_extourne, :libelle, :categorie, :extournable, 'comptabilisee', :piece)")
                    ->execute([
                        ':date' => $saisie['date_ecriture'],
                        ':date_extourne' => $saisie['extournable'] ? $saisie['date_extourne'] : null,
                        ':libelle' => $saisie['libelle'],
                        ':categorie' => $saisie['categorie'],
                        ':extournable' => $saisie['extournable'] ? 1 : 0,
                        ':piece' => $piece,
                    ]);
                $documentId = (int) $pdo->lastInsertId();
                $insertLigne = $pdo->prepare('INSERT INTO regularisation_lignes (document_id, compte, intitule_compte, debit, credit)
                    VALUES (:document, :compte, :intitule, :debit, :credit)');
                foreach ($lignes as $ligne) {
                    $insertLigne->execute([
                        ':document' => $documentId,
                        ':compte' => $ligne['compte'],
                        ':intitule' => $ligne['intitule_compte'],
                        ':debit' => $ligne['debit'],
                        ':credit' => $ligne['credit'],
                    ]);
                }
                ecrireLignesJournal($pdo, $lignes, $saisie['date_ecriture'], $saisie['libelle'], $piece, 'Régularisation');
                $message = 'Régularisation enregistrée dans le journal OD (pièce ' . $piece . ').';
                if ($saisie['extournable']) {
                    $pieceExtourne = creerExtourne($pdo, [
                        'id' => $documentId,
                        'libelle' => $saisie['libelle'],
                        'categorie' => $saisie['categorie'],
                        'date_extourne' => $saisie['date_extourne'],
                    ]);
                    $message .= ' Extourne passée au ' . dateAfficheeRegularisation($saisie['date_extourne']) . ' (pièce ' . $pieceExtourne . ').';
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            $_SESSION['flash_regularisation'] = $message;
            header('Location: regularisation.php?exercice=' . $anneeCourante, true, 303);
            exit;
        }

        if (in_array($action, ['extourner', 'supprimer', 'supprimer_extourne'], true)) {
            $documentId = (int) ($_POST['document_id'] ?? 0);
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT * FROM regularisation_documents WHERE id = :id FOR UPDATE');
                $stmt->execute([':id' => $documentId]);
                $document = $stmt->fetch();
                if (!$document) {
                    throw new RuntimeException('Pièce introuvable : elle a peut-être déjà été supprimée.');
                }
                $stmt = $pdo->prepare('SELECT * FROM regularisation_documents WHERE document_origine_id = :id FOR UPDATE');
                $stmt->execute([':id' => $documentId]);
                $extourne = $stmt->fetch() ?: null;

                if ($action === 'extourner') {
                    if ($document['statut'] !== 'comptabilisee' || (int) $document['extournable'] !== 1 || $extourne) {
                        throw new RuntimeException('Cette régularisation n’est pas à extourner, ou son extourne existe déjà.');
                    }
                    $pieceExtourne = creerExtourne($pdo, $document);
                    $message = 'Extourne passée au ' . dateAfficheeRegularisation($document['date_extourne']) . ' (pièce ' . $pieceExtourne . ').';
                } elseif ($action === 'supprimer_extourne') {
                    if ($document['statut'] !== 'extourne' || empty($document['document_origine_id'])) {
                        throw new RuntimeException('Cette pièce n’est pas une extourne.');
                    }
                    if (exerciceEstCloture($pdo, (int) substr((string) $document['date_ecriture'], 0, 4))) {
                        throw new RuntimeException('L’exercice de cette extourne est clôturé : elle ne peut plus être supprimée.');
                    }
                    supprimerDocument($pdo, $document, 'Extourne');
                    // L'origine n'est plus à extourner : l'extourne ne sera pas recréée.
                    $pdo->prepare("UPDATE regularisation_documents SET statut = 'comptabilisee', extournable = 0, date_extourne = NULL WHERE id = :id")
                        ->execute([':id' => (int) $document['document_origine_id']]);
                    $message = 'L’extourne a été supprimée avec ses écritures. La régularisation d’origine est conservée, sans extourne.';
                } else {
                    if ($document['statut'] === 'extourne') {
                        throw new RuntimeException('Pour retirer une extourne seule, utilisez « Supprimer l’extourne ».');
                    }
                    foreach (array_filter([$document, $extourne]) as $piece) {
                        $anneePiece = (int) substr((string) $piece['date_ecriture'], 0, 4);
                        if (exerciceEstCloture($pdo, $anneePiece)) {
                            throw new RuntimeException('L’exercice ' . $anneePiece . ' est clôturé : cette régularisation ne peut plus être supprimée.');
                        }
                    }
                    if ($extourne) {
                        supprimerDocument($pdo, $extourne, 'Extourne');
                    }
                    supprimerDocument($pdo, $document, 'Régularisation');
                    $message = 'La régularisation' . ($extourne ? ' et son extourne ont été supprimées' : ' a été supprimée') . ', écritures comprises.';
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            $_SESSION['flash_regularisation'] = $message;
            header('Location: regularisation.php?exercice=' . $anneeCourante, true, 303);
            exit;
        }

        throw new RuntimeException('Action non reconnue.');
    }
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // PDOException hérite de RuntimeException : jamais de message SQL brut à l'écran.
    $messageMetier = $exception instanceof RuntimeException && !($exception instanceof PDOException);
    if (!$messageMetier) {
        error_log('Régularisation : ' . $exception->getMessage());
    }
    $erreur = $messageMetier ? $exception->getMessage() : 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}

if (!empty($_SESSION['flash_regularisation'])) {
    $succes = (string) $_SESSION['flash_regularisation'];
    unset($_SESSION['flash_regularisation']);
}

// Pièces de l'exercice affiché (régularisations et extournes datées dans l'exercice) et leurs extournes.
if ($pdo instanceof PDO) {
    try {
        $stmt = $pdo->prepare('SELECT * FROM regularisation_documents WHERE YEAR(date_ecriture) = :annee ORDER BY date_ecriture DESC, id DESC');
        $stmt->execute([':annee' => $anneeCourante]);
        $documents = $stmt->fetchAll();
        $ids = array_map(static fn($d) => (int) $d['id'], $documents);
        if ($ids) {
            $liste = implode(',', $ids);
            foreach ($pdo->query("SELECT * FROM regularisation_documents WHERE document_origine_id IN ($liste)")->fetchAll() as $extourne) {
                $extournesParOrigine[(int) $extourne['document_origine_id']] = $extourne;
                $ids[] = (int) $extourne['id'];
            }
            $liste = implode(',', $ids);
            foreach ($pdo->query("SELECT * FROM regularisation_lignes WHERE document_id IN ($liste) ORDER BY id")->fetchAll() as $ligne) {
                $lignesParDocument[(int) $ligne['document_id']][] = $ligne;
            }
            // Contrôle : les écritures de chaque pièce sont-elles bien dans le journal ?
            $pieces = array_map('pieceDocument', $documents);
            $liste = implode(',', array_map('intval', $pieces));
            $piecesPresentes = array_map('intval', $pdo->query("SELECT DISTINCT piece FROM comptes_syscohada8
                WHERE piece IN ($liste) AND type_journal IN ('Régularisation', 'Extourne')")->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (Throwable $exception) {
        error_log('Régularisation (liste) : ' . $exception->getMessage());
        $erreur = $erreur ?: 'Impossible de lire les régularisations enregistrées.';
    }
}

$libellesStatut = ['comptabilisee' => 'Comptabilisée', 'extournee' => 'Extournée', 'extourne' => 'Extourne'];
if (!$saisie['lignes']) {
    $saisie['lignes'] = [
        ['compte' => $modeles[$saisie['categorie']][1] ?? '', 'debit' => '', 'credit' => ''],
        ['compte' => $modeles[$saisie['categorie']][2] ?? '', 'debit' => '', 'credit' => ''],
    ];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Régularisations et extournes de fin d’exercice</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
        .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
        .reg-wrap { width: min(1250px, calc(100% - 32px)); margin: 28px auto 60px; }
        .reg-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
        .reg-card h1, .reg-card h2 { margin: 0 0 10px; color: #333; }
        .reg-card p { color: #555; line-height: 1.55; }
        .reg-form { display: grid; grid-template-columns: repeat(3, minmax(180px, 1fr)); gap: 14px; margin-top: 18px; }
        .reg-form label { display: flex; flex-direction: column; gap: 6px; color: #444; font-weight: 600; }
        .reg-form input, .reg-form select { box-sizing: border-box; width: 100%; min-height: 40px; padding: 9px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
        .reg-form .wide { grid-column: 1 / -1; }
        .reg-form .checkbox { flex-direction: row; align-items: center; align-self: end; min-height: 40px; }
        .reg-form .checkbox input { width: 18px; min-height: 18px; }
        .reg-form button[type=submit], .reg-button { align-self: end; min-height: 40px; padding: 9px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .reg-form button[type=submit]:hover, .reg-button:hover { background: #d9690b; }
        .reg-filtre { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-top: 14px; }
        .reg-filtre label { display: grid; gap: 6px; font-weight: 600; color: #444; }
        .reg-filtre input { min-height: 38px; padding: 6px 10px; border: 1px solid #aaa; border-radius: 4px; }
        .reg-filtre button { min-height: 40px; padding: 8px 16px; border: 1px solid #555; border-radius: 4px; background: #686868; color: #fff; font-weight: 700; cursor: pointer; }
        .reg-outline { min-height: 32px; padding: 5px 11px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font-weight: 600; cursor: pointer; }
        .reg-outline:hover { background: #fdf0e3; }
        .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
        .notice.error { background: #f6e5e5; color: #832d2d; }
        .notice.warn { background: #fdf5e4; color: #6b4b07; }
        .reg-table-wrap { overflow-x: auto; }
        .reg-table { width: 100%; border-collapse: collapse; background: #fff; }
        .reg-table th, .reg-table td { padding: 9px 10px; border: 1px solid #d2d2d2; text-align: left; vertical-align: top; }
        .reg-table th { background: #686868; color: #fff; }
        .reg-table td.num { text-align: right; white-space: nowrap; }
        .reg-table .actions { white-space: nowrap; }
        .reg-table .actions form { display: inline-block; margin: 0 4px 4px 0; }
        .reg-table .sous-ligne td { background: #f6f6fb; font-size: 14px; }
        .line-table input { width: 100%; min-width: 90px; box-sizing: border-box; padding: 8px; border: 1px solid #aaa; border-radius: 4px; }
        .line-table .account-input { min-width: 120px; }
        .line-table tfoot td { font-weight: 700; background: #eee; }
        .line-table tfoot .ecart { color: #9b2c2c; }
        .line-actions { display: flex; gap: 8px; margin-top: 10px; }
        .secondary-button { padding: 8px 12px; border: 1px solid #888; border-radius: 4px; background: #eee; cursor: pointer; }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 12px; }
        .info-item { padding: 13px; border: 1px solid #ddd; background: #fff; line-height: 1.5; }
        .status { display: inline-block; padding: 4px 7px; border-radius: 3px; background: #e7eee7; color: #315631; font-size: 12px; font-weight: 700; }
        .status.extournee, .status.extourne { background: #e9e9f3; color: #45456c; }
        .status.absente { background: #f6e5e5; color: #832d2d; }
        .empty { padding: 20px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
        @media (max-width: 760px) { .reg-wrap { width: min(100% - 20px, 1250px); margin-top: 16px; } .reg-card { padding: 17px; } .reg-form { grid-template-columns: 1fr; } .reg-form .wide { grid-column: auto; } }
        @media print { .java2, nav, .reg-form, .reg-filtre, .line-actions, .actions, .no-print { display: none !important; } .reg-wrap { width: 100%; margin: 0; } .reg-card { padding: 8px; box-shadow: none; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <div class="oiseau6">Régularisations et extournes de fin d’exercice</div>
    <main class="reg-wrap">
        <section class="reg-card">
            <h1>Régularisations de clôture</h1>
            <p>Enregistrez une écriture d’inventaire (journal OD). Si vous cochez « Extourner », la contre-écriture complète (débits et crédits inversés) est passée tout de suite, datée dans l’exercice suivant (par défaut le 1er janvier) : l’exercice régularisé n’est pas touché, et l’exercice suivant démarre déjà corrigé.</p>
            <form method="get" class="reg-filtre no-print">
                <label>Exercice affiché<input type="number" name="exercice" min="1900" max="2200" value="<?php echo (int) $anneeCourante; ?>" required></label>
                <button type="submit">Afficher</button>
            </form>
            <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapperRegularisation($succes); ?></div><?php endif; ?>
            <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapperRegularisation($erreur); ?></div><?php endif; ?>
        </section>

        <section class="reg-card">
            <h2>Nouvelle écriture d’inventaire — exercice <?php echo (int) $anneeCourante; ?></h2>
            <?php if ($exerciceCloture): ?>
                <div class="notice warn">L’exercice <?php echo (int) $anneeCourante; ?> est clôturé : aucune régularisation ne peut plus y être ajoutée.</div>
            <?php elseif (!$pdo || !$comptes): ?>
                <div class="notice error">Le plan de comptes est indisponible ou vide.</div>
            <?php else: ?>
            <form method="post" class="reg-form" id="form-regularisation" action="regularisation.php?exercice=<?php echo (int) $anneeCourante; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo echapperRegularisation($_SESSION['csrf_regularisation']); ?>"><input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
                <input type="hidden" name="action" value="creer">
                <label>Type de régularisation
                    <select name="categorie" id="categorie">
                        <?php foreach ($modeles as $cle => $modele): ?><option value="<?php echo echapperRegularisation($cle); ?>" <?php echo $saisie['categorie'] === $cle ? 'selected' : ''; ?>><?php echo echapperRegularisation($modele[0]); ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label>Date de comptabilisation
                    <input type="date" name="date_ecriture" value="<?php echo echapperRegularisation($saisie['date_ecriture']); ?>" min="<?php echo (int) $anneeCourante; ?>-01-01" max="<?php echo (int) $anneeCourante; ?>-12-31" required>
                </label>
                <label>Libellé
                    <input type="text" name="libelle" maxlength="255" value="<?php echo echapperRegularisation($saisie['libelle']); ?>" placeholder="Ex. Facture électricité de décembre non reçue" required>
                </label>
                <label class="checkbox"><input type="checkbox" name="extournable" value="1" id="extournable" <?php echo $saisie['extournable'] ? 'checked' : ''; ?>> Extourner dans l’exercice <?php echo (int) $anneeCourante + 1; ?></label>
                <label id="date-extourne-label">Date de l’extourne
                    <input type="date" name="date_extourne" value="<?php echo echapperRegularisation($saisie['date_extourne'] ?: ($anneeCourante + 1) . '-01-01'); ?>" min="<?php echo (int) $anneeCourante + 1; ?>-01-01" max="<?php echo (int) $anneeCourante + 1; ?>-12-31">
                </label>
                <div class="wide">
                    <strong>Lignes comptables</strong>
                    <div class="reg-table-wrap">
                        <table class="reg-table line-table" id="table-lignes">
                            <thead><tr><th>Compte SYSCOHADA</th><th>Intitulé</th><th>Débit</th><th>Crédit</th><th class="no-print">Action</th></tr></thead>
                            <tbody>
                            <?php foreach ($saisie['lignes'] as $ligne): ?>
                                <tr>
                                    <td><input class="account-input" name="compte[]" list="comptes-disponibles" inputmode="numeric" pattern="[0-9]{2,12}" placeholder="Ex. 4081" value="<?php echo echapperRegularisation($ligne['compte']); ?>"></td>
                                    <td class="reg-intitule"></td>
                                    <td><input class="montant" name="debit[]" type="number" min="0" step="<?php echo montantPas(); ?>" placeholder="0" value="<?php echo echapperRegularisation($ligne['debit']); ?>"></td>
                                    <td><input class="montant" name="credit[]" type="number" min="0" step="<?php echo montantPas(); ?>" placeholder="0" value="<?php echo echapperRegularisation($ligne['credit']); ?>"></td>
                                    <td class="no-print"><button type="button" class="secondary-button supprimer-ligne">Supprimer</button></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                            <tfoot><tr><td colspan="2">Totaux <span id="ecart" class="ecart"></span></td><td class="num" id="total-debit">0</td><td class="num" id="total-credit">0</td><td class="no-print"></td></tr></tfoot>
                        </table>
                    </div>
                    <datalist id="comptes-disponibles"><?php foreach ($comptes as $compte): ?><option value="<?php echo echapperRegularisation($compte['code']); ?>"><?php echo echapperRegularisation($compte['libelle']); ?></option><?php endforeach; ?></datalist>
                    <div class="line-actions no-print"><button type="button" class="secondary-button" id="ajouter-ligne">+ Ajouter une ligne</button></div>
                </div>
                <button type="submit">Enregistrer la régularisation</button>
            </form>
            <?php endif; ?>
        </section>

        <section class="reg-card">
            <h2>Pièces de l’exercice <?php echo (int) $anneeCourante; ?></h2>
            <?php if (!$documents): ?><div class="empty">Aucune régularisation ni extourne datée dans l’exercice <?php echo (int) $anneeCourante; ?>.</div>
            <?php else: ?>
            <div class="reg-table-wrap"><table class="reg-table">
                <thead><tr><th>Pièce</th><th>Date</th><th>Type / libellé</th><th>Écritures</th><th class="num">Débit</th><th class="num">Crédit</th><th>État</th><th class="actions no-print">Action</th></tr></thead>
                <tbody>
                <?php foreach ($documents as $document):
                    $id = (int) $document['id'];
                    $lignes = $lignesParDocument[$id] ?? [];
                    $extourne = $extournesParOrigine[$id] ?? null;
                    $piece = pieceDocument($document);
                    $absente = !in_array($piece, $piecesPresentes, true);
                    $estExtourne = $document['statut'] === 'extourne';
                ?>
                    <tr>
                        <td><?php echo $piece; ?></td>
                        <td><?php echo echapperRegularisation(dateAfficheeRegularisation($document['date_ecriture'])); ?></td>
                        <td><small><?php echo echapperRegularisation($modeles[$document['categorie']][0] ?? $document['categorie']); ?></small><br><?php echo echapperRegularisation($document['libelle']); ?></td>
                        <td><?php foreach ($lignes as $ligne): ?><div><?php echo echapperRegularisation($ligne['compte']); ?> <?php echo echapperRegularisation($ligne['intitule_compte']); ?><?php if (abs((float) $ligne['debit']) > 0.0000001): ?> — D <?php echo montantRegularisation($ligne['debit']); ?><?php endif; ?><?php if (abs((float) $ligne['credit']) > 0.0000001): ?> — C <?php echo montantRegularisation($ligne['credit']); ?><?php endif; ?></div><?php endforeach; ?></td>
                        <td class="num"><?php echo montantRegularisation(array_sum(array_column($lignes, 'debit'))); ?></td>
                        <td class="num"><?php echo montantRegularisation(array_sum(array_column($lignes, 'credit'))); ?></td>
                        <td>
                            <span class="status <?php echo echapperRegularisation($document['statut']); ?>"><?php echo echapperRegularisation($libellesStatut[$document['statut']] ?? $document['statut']); ?></span>
                            <?php if ($absente): ?><br><span class="status absente">Écritures absentes du journal</span><?php endif; ?>
                            <?php if ($estExtourne): ?><br><small>Contre-passe la régularisation de l’exercice <?php echo (int) $anneeCourante - 1; ?></small>
                            <?php elseif ($extourne): ?><br><small>Extournée le <?php echo echapperRegularisation(dateAfficheeRegularisation($extourne['date_ecriture'])); ?> (pièce <?php echo pieceDocument($extourne); ?>)</small>
                            <?php elseif ((int) $document['extournable'] === 1): ?><br><small>Extourne prévue le <?php echo echapperRegularisation(dateAfficheeRegularisation($document['date_extourne'])); ?></small>
                            <?php else: ?><br><small>Sans extourne</small><?php endif; ?>
                        </td>
                        <td class="actions no-print">
                            <?php if (!$estExtourne && !$extourne && (int) $document['extournable'] === 1): ?>
                                <form method="post" action="regularisation.php?exercice=<?php echo (int) $anneeCourante; ?>">
                                    <input type="hidden" name="csrf_token" value="<?php echo echapperRegularisation($_SESSION['csrf_regularisation']); ?>"><input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
                                    <input type="hidden" name="action" value="extourner">
                                    <input type="hidden" name="document_id" value="<?php echo $id; ?>">
                                    <button class="reg-button" type="submit">Passer l’extourne</button>
                                </form>
                            <?php endif; ?>
                            <?php if (!$exerciceCloture): ?>
                                <form method="post" action="regularisation.php?exercice=<?php echo (int) $anneeCourante; ?>" onsubmit="return confirm('<?php echo $estExtourne ? 'Supprimer cette extourne et ses écritures ? La régularisation d’origine sera conservée sans extourne.' : ($extourne ? 'Supprimer cette régularisation, son extourne et leurs écritures ?' : 'Supprimer cette régularisation et ses écritures ?'); ?>');">
                                    <input type="hidden" name="csrf_token" value="<?php echo echapperRegularisation($_SESSION['csrf_regularisation']); ?>"><input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
                                    <input type="hidden" name="action" value="<?php echo $estExtourne ? 'supprimer_extourne' : 'supprimer'; ?>">
                                    <input type="hidden" name="document_id" value="<?php echo $id; ?>">
                                    <button class="reg-outline" type="submit"><?php echo $estExtourne ? 'Supprimer l’extourne' : 'Supprimer'; ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if ($extourne): $lignesExtourne = $lignesParDocument[(int) $extourne['id']] ?? []; ?>
                    <tr class="sous-ligne">
                        <td><?php echo pieceDocument($extourne); ?></td>
                        <td><?php echo echapperRegularisation(dateAfficheeRegularisation($extourne['date_ecriture'])); ?></td>
                        <td><small>Contre-passation</small><br><?php echo echapperRegularisation($extourne['libelle']); ?></td>
                        <td><?php foreach ($lignesExtourne as $ligne): ?><div><?php echo echapperRegularisation($ligne['compte']); ?> <?php echo echapperRegularisation($ligne['intitule_compte']); ?><?php if (abs((float) $ligne['debit']) > 0.0000001): ?> — D <?php echo montantRegularisation($ligne['debit']); ?><?php endif; ?><?php if (abs((float) $ligne['credit']) > 0.0000001): ?> — C <?php echo montantRegularisation($ligne['credit']); ?><?php endif; ?></div><?php endforeach; ?></td>
                        <td class="num"><?php echo montantRegularisation(array_sum(array_column($lignesExtourne, 'debit'))); ?></td>
                        <td class="num"><?php echo montantRegularisation(array_sum(array_column($lignesExtourne, 'credit'))); ?></td>
                        <td colspan="2"><small>Visible dans l’exercice <?php echo (int) substr((string) $extourne['date_ecriture'], 0, 4); ?></small></td>
                    </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </section>

        <section class="reg-card">
            <h2>Régularisations courantes — exemples de comptes</h2>
            <p>Le type choisi préremplit des comptes indicatifs et coche l’extourne quand elle est d’usage. Adaptez les comptes et saisissez le montant avant d’enregistrer.</p>
            <div class="info-grid">
                <div class="info-item"><strong>FNP — facture non parvenue</strong><br>Débit charge de classe 6 / crédit 4081. Extournée au début de l’exercice suivant.</div>
                <div class="info-item"><strong>FAE — facture à établir</strong><br>Débit 4181 / crédit produit de classe 7. Extournée au début de l’exercice suivant.</div>
                <div class="info-item"><strong>CCA — charge constatée d’avance</strong><br>Débit 476 / crédit charge de classe 6, pour la part de l’exercice suivant. Extournée.</div>
                <div class="info-item"><strong>PCA — produit constaté d’avance</strong><br>Débit produit de classe 7 / crédit 477, pour la part de l’exercice suivant. Extourné.</div>
                <div class="info-item"><strong>Amortissements</strong><br>Débit 681x / crédit 28xx. Pas d’extourne.</div>
                <div class="info-item"><strong>Provisions / stocks</strong><br>Selon l’inventaire. Pas d’extourne en général.</div>
            </div>
        </section>
    </main>
</div>
<script>
(function () {
    const modeles = <?php echo json_encode($modeles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
    const formulaire = document.getElementById('form-regularisation');
    if (!formulaire) return;
    const libelles = {};
    document.querySelectorAll('#comptes-disponibles option').forEach(function (o) { libelles[o.value] = o.textContent; });
    const corps = document.querySelector('#table-lignes tbody');
    const selectCategorie = document.getElementById('categorie');
    const caseExtourne = document.getElementById('extournable');
    const blocDate = document.getElementById('date-extourne-label');
    const ligneModele = corps.rows[0].cloneNode(true);
    const DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
    const arrondi = function (n) { const f = Math.pow(10, DECIMALES); return Math.round(n * f) / f; };
    const format = function (n) { return arrondi(n).toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES }); };

    function recalculer() {
        let debit = 0, credit = 0;
        Array.from(corps.rows).forEach(function (tr) {
            const compte = tr.querySelector('.account-input').value.trim();
            tr.querySelector('.reg-intitule').textContent = compte === '' ? '' : (libelles[compte] || 'Compte inconnu ou non imputable');
            debit = arrondi(debit + (parseFloat(String(tr.querySelector('[name="debit[]"]').value).replace(',', '.')) || 0));
            credit = arrondi(credit + (parseFloat(String(tr.querySelector('[name="credit[]"]').value).replace(',', '.')) || 0));
        });
        document.getElementById('total-debit').textContent = format(debit);
        document.getElementById('total-credit').textContent = format(credit);
        document.getElementById('ecart').textContent = arrondi(debit - credit) === 0 ? '' : '(écart ' + format(Math.abs(debit - credit)) + ')';
    }
    function appliquerModele() {
        const modele = modeles[selectCategorie.value] || modeles.autre;
        const champs = corps.querySelectorAll('.account-input');
        if (modele[1] && champs[0]) champs[0].value = modele[1];
        if (modele[2] && champs[1]) champs[1].value = modele[2];
        caseExtourne.checked = !!modele[3];
        majExtourne();
        recalculer();
    }
    function majExtourne() {
        blocDate.hidden = !caseExtourne.checked;
        blocDate.querySelector('input').required = caseExtourne.checked;
    }
    selectCategorie.addEventListener('change', appliquerModele);
    caseExtourne.addEventListener('change', majExtourne);
    corps.addEventListener('input', recalculer);
    document.getElementById('ajouter-ligne').addEventListener('click', function () {
        const ligne = ligneModele.cloneNode(true);
        ligne.querySelectorAll('input').forEach(function (input) { input.value = ''; });
        corps.appendChild(ligne);
        recalculer();
    });
    corps.addEventListener('click', function (event) {
        if (event.target.classList.contains('supprimer-ligne') && corps.rows.length > 2) {
            event.target.closest('tr').remove();
            recalculer();
        }
    });
    majExtourne();
    recalculer();
})();
</script>
</body>
</html>
