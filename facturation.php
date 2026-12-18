<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/facturation_commun.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/cloture_journaux_commun.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

$vue = (string) ($_GET['vue'] ?? 'liste');
if (!in_array($vue, ['liste', 'document', 'nouveau', 'parametres'], true)) {
    $vue = 'liste';
}
$domaine = (string) ($_GET['domaine'] ?? 'vente');
if (!isset(FACT_DOMAINES[$domaine])) {
    $domaine = 'vente';
}
$typeFiltre = (string) ($_GET['type'] ?? '');
if ($typeFiltre !== '' && !factTypeValide($domaine, $typeFiltre)) {
    $typeFiltre = '';
}
$statutFiltre = (string) ($_GET['statut'] ?? '');
if ($statutFiltre !== '' && !isset(FACT_STATUTS[$statutFiltre])) {
    $statutFiltre = '';
}
$anneeSelection = (int) ($_GET['annee'] ?? anneeComptableParDefaut());
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = anneeComptableParDefaut();
}
$recherche = trim((string) ($_GET['q'] ?? ''));
$documentId = (int) ($_GET['doc'] ?? 0);

$erreur = '';
$success = '';
if (!empty($_SESSION['facturation_flash']) && is_array($_SESSION['facturation_flash'])) {
    $success = (string) ($_SESSION['facturation_flash']['success'] ?? '');
    $erreur = (string) ($_SESSION['facturation_flash']['erreur'] ?? '');
    unset($_SESSION['facturation_flash']);
}

function urlFacturation(array $parametres): string
{
    $parametres = array_filter($parametres, static function ($valeur) {
        return $valeur !== null && $valeur !== '' && $valeur !== 0;
    });
    return 'facturation.php' . ($parametres ? '?' . http_build_query($parametres) : '');
}

function redirigerFacturation(array $parametres, string $success = '', string $erreur = ''): void
{
    $_SESSION['facturation_flash'] = ['success' => $success, 'erreur' => $erreur];
    header('Location: ' . urlFacturation($parametres), true, 303);
    exit;
}

$parametres = [];
$documents = [];
$document = null;
$documentsIssus = [];
$documentOrigine = null;
$tiersListe = [];
$articles = [];
$comptesSuggeres = [];
$comptesGeneraux = [];
$ecritureAbsente = false;
$etatReglement = null;
$journauxTresorerie = [];

try {
    $pdo = factPdo();
    $parametres = factParametres($pdo);

    // =================== ACTIONS ===================
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'enregistrer_parametres') {
            $taux = factNombre($_POST['taux_tva'] ?? 0);
            if ($taux < 0 || $taux > 100) {
                redirigerFacturation(['vue' => 'parametres'], '', 'Le taux de TVA doit être compris entre 0 et 100.');
            }
            $comptes = [];
            foreach (['compte_vente', 'compte_achat', 'compte_tva_collectee', 'compte_tva_deductible'] as $champ) {
                $comptes[$champ] = preg_replace('/\D+/', '', (string) ($_POST[$champ] ?? ''));
                if ($comptes[$champ] === '') {
                    redirigerFacturation(['vue' => 'parametres'], '', 'Tous les comptes comptables doivent être renseignés.');
                }
            }
            $pdo->prepare(
                'UPDATE facturation_parametres SET raison_sociale = :raison_sociale, adresse = :adresse, telephone = :telephone,
                    email = :email, identifiant_fiscal = :identifiant_fiscal, devise = :devise, taux_tva = :taux_tva,
                    compte_vente = :compte_vente, compte_achat = :compte_achat,
                    compte_tva_collectee = :compte_tva_collectee, compte_tva_deductible = :compte_tva_deductible,
                    mentions = :mentions
                 WHERE id = 1'
            )->execute([
                ':raison_sociale' => trim((string) ($_POST['raison_sociale'] ?? '')),
                ':adresse' => trim((string) ($_POST['adresse'] ?? '')),
                ':telephone' => trim((string) ($_POST['telephone'] ?? '')),
                ':email' => trim((string) ($_POST['email'] ?? '')),
                ':identifiant_fiscal' => trim((string) ($_POST['identifiant_fiscal'] ?? '')),
                ':devise' => trim((string) ($_POST['devise'] ?? 'GNF')) ?: 'GNF',
                ':taux_tva' => number_format($taux, 2, '.', ''),
                ':compte_vente' => $comptes['compte_vente'],
                ':compte_achat' => $comptes['compte_achat'],
                ':compte_tva_collectee' => $comptes['compte_tva_collectee'],
                ':compte_tva_deductible' => $comptes['compte_tva_deductible'],
                ':mentions' => trim((string) ($_POST['mentions'] ?? '')),
            ]);
            redirigerFacturation(['vue' => 'parametres'], 'Les paramètres de facturation ont été enregistrés.');
        }

        if ($action === 'enregistrer_document') {
            $idPoste = (int) ($_POST['doc_id'] ?? 0);
            $domainePoste = (string) ($_POST['domaine'] ?? '');
            $typePoste = (string) ($_POST['type_document'] ?? '');
            $existant = null;
            if ($idPoste > 0) {
                $existant = factChargerDocument($pdo, $idPoste);
                if (!$existant) {
                    redirigerFacturation(['vue' => 'liste'], '', 'Document introuvable.');
                }
                if ($existant['statut'] !== 'brouillon') {
                    redirigerFacturation(['vue' => 'document', 'doc' => $idPoste], '', 'Seul un document en brouillon peut être modifié.');
                }
                $domainePoste = $existant['domaine'];
                $typePoste = $existant['type_document'];
            }
            if (!factTypeValide($domainePoste, $typePoste)) {
                redirigerFacturation(['vue' => 'liste'], '', 'Type de document invalide.');
            }
            $retourErreur = $idPoste > 0
                ? ['vue' => 'document', 'doc' => $idPoste]
                : ['vue' => 'nouveau', 'domaine' => $domainePoste, 'type' => $typePoste];

            $dateDocument = (string) ($_POST['date_document'] ?? '');
            if (!DateTimeImmutable::createFromFormat('!Y-m-d', $dateDocument)) {
                redirigerFacturation($retourErreur, '', 'La date du document est invalide.');
            }
            $erreurDate = controlerDateSaisie($pdo, $dateDocument);
            if ($erreurDate !== null) {
                redirigerFacturation($retourErreur, '', $erreurDate);
            }
            $dateEcheance = (string) ($_POST['date_echeance'] ?? '');
            if ($dateEcheance !== '' && !DateTimeImmutable::createFromFormat('!Y-m-d', $dateEcheance)) {
                redirigerFacturation($retourErreur, '', 'La date d’échéance est invalide.');
            }

            $tiersId = (int) ($_POST['tiers_id'] ?? 0);
            $tiersCompte = '';
            $tiersIntitule = '';
            if (($_POST['contrepartie'] ?? 'tiers') === 'compte') {
                // Contrepartie sur un compte général (vente au comptant en caisse, banque…) : pas de tiers.
                $tiersId = 0;
                $compteGeneral = preg_replace('/\D+/', '', (string) ($_POST['compte_general'] ?? ''));
                if ($compteGeneral !== '') {
                    $libelleGeneral = factLibelleCompteGeneral($pdo, $compteGeneral);
                    if ($libelleGeneral === null) {
                        redirigerFacturation($retourErreur, '', 'Le compte ' . $compteGeneral . ' n’existe pas dans le plan comptable ou n’est pas imputable.');
                    }
                    $tiersCompte = $compteGeneral;
                    $tiersIntitule = mb_substr(trim((string) ($_POST['nom_contrepartie'] ?? '')), 0, 255)
                        ?: ($domainePoste === 'vente' ? 'Client comptant' : 'Fournisseur divers');
                }
            } elseif ($tiersId > 0) {
                $requete = $pdo->prepare('SELECT numero_tiers, intitule, compte_collectif FROM plan_tiers WHERE id = :id');
                $requete->execute([':id' => $tiersId]);
                $tiers = $requete->fetch();
                if (!$tiers) {
                    redirigerFacturation($retourErreur, '', 'Le tiers choisi n’existe plus dans le plan tiers.');
                }
                $tiersCompte = trim((string) $tiers['compte_collectif']) . trim((string) $tiers['numero_tiers']);
                $tiersIntitule = trim((string) $tiers['intitule']);
            }

            $compteDefaut = $domainePoste === 'vente' ? (string) $parametres['compte_vente'] : (string) $parametres['compte_achat'];
            $lignes = [];
            $articlesPoste = (array) ($_POST['article_id'] ?? []);
            foreach ((array) ($_POST['designation'] ?? []) as $index => $designation) {
                $designation = trim((string) $designation);
                $articleId = (int) ($articlesPoste[$index] ?? 0);
                $quantite = factNombre($_POST['quantite'][$index] ?? 0);
                $prix = factNombre($_POST['prix_unitaire'][$index] ?? 0);
                $remise = factNombre($_POST['remise'][$index] ?? 0);
                $tauxTva = factNombre($_POST['taux_tva'][$index] ?? 0);
                $compte = preg_replace('/\D+/', '', (string) ($_POST['compte'][$index] ?? ''));

                if ($designation === '' && $articleId === 0 && $quantite == 0.0 && $prix == 0.0) {
                    continue;
                }
                if ($designation === '') {
                    redirigerFacturation($retourErreur, '', 'Chaque ligne doit avoir une désignation.');
                }
                if ($quantite <= 0 || $prix < 0 || $remise < 0 || $remise > 100 || $tauxTva < 0 || $tauxTva > 100) {
                    redirigerFacturation($retourErreur, '', 'Ligne « ' . $designation . ' » : quantité positive, prix positif, remise et TVA entre 0 et 100.');
                }
                $lignes[] = [
                    'article_id' => $articleId > 0 ? $articleId : null,
                    'designation' => mb_substr($designation, 0, 255),
                    'quantite' => round($quantite, 2),
                    'prix_unitaire' => round($prix, 2),
                    'remise' => round($remise, 2),
                    'taux_tva' => round($tauxTva, 2),
                    'montant_ht' => round($quantite * $prix * (1 - $remise / 100), 2),
                    'compte' => $compte !== '' ? $compte : $compteDefaut,
                ];
            }
            $totaux = factCalculerTotaux($lignes);

            $pdo->beginTransaction();
            $champs = [
                ':date_document' => $dateDocument,
                ':date_echeance' => $dateEcheance !== '' ? $dateEcheance : null,
                ':tiers_id' => $tiersId > 0 ? $tiersId : null,
                ':tiers_compte' => $tiersCompte,
                ':tiers_intitule' => $tiersIntitule,
                ':reference' => mb_substr(trim((string) ($_POST['reference'] ?? '')), 0, 100),
                ':notes' => trim((string) ($_POST['notes'] ?? '')),
                ':total_ht' => number_format($totaux['ht'], 2, '.', ''),
                ':total_tva' => number_format($totaux['tva'], 2, '.', ''),
                ':total_ttc' => number_format($totaux['ttc'], 2, '.', ''),
                ':lier_stock' => !empty($_POST['lier_stock']) ? 1 : 0,
            ];
            if ($idPoste > 0) {
                $pdo->prepare(
                    'UPDATE documents_commerciaux SET date_document = :date_document, date_echeance = :date_echeance,
                        tiers_id = :tiers_id, tiers_compte = :tiers_compte, tiers_intitule = :tiers_intitule,
                        reference = :reference, notes = :notes,
                        total_ht = :total_ht, total_tva = :total_tva, total_ttc = :total_ttc, lier_stock = :lier_stock
                     WHERE id = :id'
                )->execute($champs + [':id' => $idPoste]);
                $pdo->prepare('DELETE FROM documents_commerciaux_lignes WHERE document_id = :id')->execute([':id' => $idPoste]);
            } else {
                $pdo->prepare(
                    'INSERT INTO documents_commerciaux
                        (domaine, type_document, numero, date_document, date_echeance, tiers_id, tiers_compte, tiers_intitule,
                         reference, notes, total_ht, total_tva, total_ttc, lier_stock, statut)
                     VALUES
                        (:domaine, :type_document, :numero, :date_document, :date_echeance, :tiers_id, :tiers_compte, :tiers_intitule,
                         :reference, :notes, :total_ht, :total_tva, :total_ttc, :lier_stock, \'brouillon\')'
                )->execute($champs + [
                    ':domaine' => $domainePoste,
                    ':type_document' => $typePoste,
                    ':numero' => factNumeroSuivant($pdo, $domainePoste, $typePoste, $dateDocument),
                ]);
                $idPoste = (int) $pdo->lastInsertId();
            }

            $insertion = $pdo->prepare(
                'INSERT INTO documents_commerciaux_lignes
                    (document_id, position, article_id, designation, quantite, prix_unitaire, remise, taux_tva, montant_ht, compte)
                 VALUES (:document_id, :position, :article_id, :designation, :quantite, :prix_unitaire, :remise, :taux_tva, :montant_ht, :compte)'
            );
            foreach ($lignes as $position => $ligne) {
                $insertion->execute([
                    ':document_id' => $idPoste,
                    ':position' => $position + 1,
                    ':article_id' => $ligne['article_id'],
                    ':designation' => $ligne['designation'],
                    ':quantite' => $ligne['quantite'],
                    ':prix_unitaire' => $ligne['prix_unitaire'],
                    ':remise' => $ligne['remise'],
                    ':taux_tva' => $ligne['taux_tva'],
                    ':montant_ht' => $ligne['montant_ht'],
                    ':compte' => $ligne['compte'],
                ]);
            }
            $pdo->commit();
            redirigerFacturation(['vue' => 'document', 'doc' => $idPoste], 'Le document a été enregistré.');
        }

        // Les actions suivantes portent sur un document existant.
        $idPoste = (int) ($_POST['doc_id'] ?? 0);
        $doc = $idPoste > 0 ? factChargerDocument($pdo, $idPoste) : null;
        if (!$doc) {
            redirigerFacturation(['vue' => 'liste'], '', 'Document introuvable.');
        }
        $retour = ['vue' => 'document', 'doc' => $idPoste];
        $libelleDoc = factLibelleType($doc['domaine'], $doc['type_document']) . ' ' . $doc['numero'];
        $messageValidation = '';

        if ($action === 'supprimer_document') {
            if ($doc['statut'] !== 'brouillon') {
                redirigerFacturation($retour, '', 'Seul un brouillon peut être supprimé.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM documents_commerciaux_lignes WHERE document_id = :id')->execute([':id' => $idPoste]);
            $pdo->prepare('DELETE FROM documents_commerciaux WHERE id = :id')->execute([':id' => $idPoste]);
            // Le document d'origine transformé en ce brouillon redevient validé (s'il n'a pas donné d'autre document).
            $origine = (int) ($doc['document_origine_id'] ?? 0);
            if ($origine > 0) {
                $autres = $pdo->prepare('SELECT COUNT(*) FROM documents_commerciaux WHERE document_origine_id = :origine');
                $autres->execute([':origine' => $origine]);
                if ((int) $autres->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE documents_commerciaux SET statut = 'valide' WHERE id = :origine AND statut = 'transforme'")
                        ->execute([':origine' => $origine]);
                }
            }
            $pdo->commit();
            redirigerFacturation(['vue' => 'liste', 'domaine' => $doc['domaine'], 'annee' => (int) substr((string) $doc['date_document'], 0, 4)], 'Le brouillon ' . $libelleDoc . ' a été supprimé.');
        }

        if ($action === 'valider_document') {
            if ($doc['statut'] !== 'brouillon') {
                redirigerFacturation($retour, '', 'Ce document est déjà validé.');
            }
            if (empty($doc['tiers_id']) && !factContrepartieCompte($doc)) {
                redirigerFacturation($retour, '', 'Choisissez un tiers ou un autre compte avant de valider.');
            }
            if ($doc['lignes'] === []) {
                redirigerFacturation($retour, '', 'Ajoutez au moins une ligne avant de valider.');
            }

            // La case « Mettre à jour la gestion des stocks » est appliquée telle qu'elle est cochée
            // au moment du clic sur Valider, même si le document n'a pas été enregistré entre-temps.
            $choixStock = (string) ($_POST['lier_stock_valider'] ?? '');
            if (($choixStock === '0' || $choixStock === '1') && !factIssuDuneLivraison($pdo, $doc)) {
                $pdo->prepare('UPDATE documents_commerciaux SET lier_stock = :lier WHERE id = :id AND statut = \'brouillon\'')
                    ->execute([':lier' => (int) $choixStock, ':id' => (int) $doc['id']]);
                $doc['lier_stock'] = (int) $choixStock;
            }

            // Mouvement de stock : seulement si la case « Mettre à jour la gestion des stocks » est cochée.
            $sens = !empty($doc['lier_stock']) ? factSensStock($pdo, $doc) : '';

            // Quantités par article (les lignes sans article ne touchent pas au stock).
            $quantitesArticles = [];
            if ($sens !== '') {
                foreach ($doc['lignes'] as $ligne) {
                    if (empty($ligne['article_id'])) {
                        continue;
                    }
                    $quantite = (float) $ligne['quantite'];
                    if (abs($quantite - round($quantite)) > 0.00001) {
                        redirigerFacturation($retour, '', 'Ligne « ' . $ligne['designation'] . ' » : le stock se compte en unités entières. '
                            . 'Corrigez la quantité, ou décochez « Mettre à jour la gestion des stocks ».');
                    }
                    $quantitesArticles[(int) $ligne['article_id']] = ($quantitesArticles[(int) $ligne['article_id']] ?? 0) + (int) round($quantite);
                }
            }

            $pdo->beginTransaction();
            $nbMouvements = 0;
            if ($quantitesArticles !== []) {
                $verrou = $pdo->prepare('SELECT nom, quantite FROM stock_articles WHERE id = :id FOR UPDATE');
                $insertionMouvement = $pdo->prepare('INSERT INTO stock_mouvements (article_id, type, quantite, motif) VALUES (:article, :type, :quantite, :motif)');
                $miseAJour = $pdo->prepare('UPDATE stock_articles SET quantite = quantite ' . ($sens === 'sortie' ? '-' : '+') . ' :quantite WHERE id = :article');
                // Contrôle d'abord tous les articles (verrouillés) : le stock ne peut pas devenir négatif.
                $manquants = [];
                foreach ($quantitesArticles as $articleId => $quantite) {
                    $verrou->execute([':id' => $articleId]);
                    $article = $verrou->fetch();
                    if (!$article) {
                        $pdo->rollBack();
                        redirigerFacturation($retour, '', 'Un article de ce document n’existe plus dans la gestion des stocks. '
                            . 'Corrigez la ligne, ou décochez « Mettre à jour la gestion des stocks ».');
                    }
                    if ($sens === 'sortie' && (int) $article['quantite'] < $quantite) {
                        $manquants[] = $article['nom'] . ' (disponible ' . (int) $article['quantite'] . ', demandé ' . $quantite . ')';
                    }
                }
                if ($manquants !== []) {
                    $pdo->rollBack();
                    redirigerFacturation($retour, '', 'Stock insuffisant : ' . implode(' ; ', $manquants)
                        . '. Enregistrez d’abord une entrée de stock, ou décochez « Mettre à jour la gestion des stocks ».');
                }
                foreach ($quantitesArticles as $articleId => $quantite) {
                    if ($quantite <= 0) {
                        continue;
                    }
                    $miseAJour->execute([':quantite' => $quantite, ':article' => $articleId]);
                    $insertionMouvement->execute([
                        ':article' => $articleId,
                        ':type' => $sens,
                        ':quantite' => $quantite,
                        ':motif' => mb_substr($libelleDoc . ' - ' . $doc['tiers_intitule'], 0, 200),
                    ]);
                    $nbMouvements++;
                }
            }
            $pdo->prepare("UPDATE documents_commerciaux SET statut = 'valide', stock_mouvemente = :stock WHERE id = :id")
                ->execute([':stock' => $nbMouvements > 0 ? 1 : 0, ':id' => $idPoste]);
            $pdo->commit();

            $message = $libelleDoc . ' : validation effectuée.';
            if ($nbMouvements > 0) {
                $message .= ' Stock mis à jour (' . $nbMouvements . ' article' . ($nbMouvements > 1 ? 's' : '') . ', ' . ($sens === 'sortie' ? 'sortie' : 'entrée') . ').';
            } elseif (empty($doc['lier_stock']) && factSensStock($pdo, $doc) !== '') {
                $message .= ' Stock non modifié (document non lié à la gestion des stocks).';
            }
            // Case « Comptabiliser en même temps » (factures et avoirs) : on enchaîne sur la comptabilisation.
            if (!empty($_POST['comptabiliser']) && in_array($doc['type_document'], ['facture', 'avoir'], true)) {
                $messageValidation = $message;
                $doc = factChargerDocument($pdo, $idPoste);
                $action = 'comptabiliser_document';
            } else {
                redirigerFacturation($retour, $message);
            }
        }

        if ($action === 'transformer_document') {
            $cible = (string) ($_POST['cible'] ?? '');
            if (!in_array($cible, FACT_TRANSFORMATIONS[$doc['type_document']] ?? [], true)) {
                redirigerFacturation($retour, '', 'Cette transformation n’est pas possible.');
            }
            if ($doc['statut'] === 'transforme') {
                redirigerFacturation($retour, '', 'Ce document a déjà été transformé.');
            }
            if ($doc['statut'] === 'brouillon') {
                redirigerFacturation($retour, '', 'Validez ce document avant de le transformer.');
            }

            $aujourdhui = date('Y-m-d');
            $pdo->beginTransaction();
            $pdo->prepare(
                'INSERT INTO documents_commerciaux
                    (domaine, type_document, numero, date_document, date_echeance, tiers_id, tiers_compte, tiers_intitule,
                     reference, notes, total_ht, total_tva, total_ttc, lier_stock, statut, document_origine_id)
                 VALUES
                    (:domaine, :type_document, :numero, :date_document, NULL, :tiers_id, :tiers_compte, :tiers_intitule,
                     :reference, :notes, :total_ht, :total_tva, :total_ttc, :lier_stock, \'brouillon\', :origine)'
            )->execute([
                // Un avoir n'est un retour de marchandise que si on le décide : case décochée par défaut.
                ':lier_stock' => $cible === 'avoir' ? 0 : (int) ($doc['lier_stock'] ?? 1),
                ':domaine' => $doc['domaine'],
                ':type_document' => $cible,
                ':numero' => factNumeroSuivant($pdo, $doc['domaine'], $cible, $aujourdhui),
                ':date_document' => $aujourdhui,
                ':tiers_id' => $doc['tiers_id'],
                ':tiers_compte' => $doc['tiers_compte'],
                ':tiers_intitule' => $doc['tiers_intitule'],
                ':reference' => $doc['reference'],
                ':notes' => $doc['notes'],
                ':total_ht' => $doc['total_ht'],
                ':total_tva' => $doc['total_tva'],
                ':total_ttc' => $doc['total_ttc'],
                ':origine' => $idPoste,
            ]);
            $nouvelId = (int) $pdo->lastInsertId();
            $pdo->prepare(
                'INSERT INTO documents_commerciaux_lignes
                    (document_id, position, article_id, designation, quantite, prix_unitaire, remise, taux_tva, montant_ht, compte)
                 SELECT :nouveau, position, article_id, designation, quantite, prix_unitaire, remise, taux_tva, montant_ht, compte
                 FROM documents_commerciaux_lignes WHERE document_id = :origine'
            )->execute([':nouveau' => $nouvelId, ':origine' => $idPoste]);
            if ($cible !== 'avoir') {
                $pdo->prepare("UPDATE documents_commerciaux SET statut = 'transforme' WHERE id = :id")->execute([':id' => $idPoste]);
            }
            $pdo->commit();
            redirigerFacturation(
                ['vue' => 'document', 'doc' => $nouvelId],
                'Nouveau document créé à partir de ' . $libelleDoc . ' : ' . factLibelleType($doc['domaine'], $cible) . '. Vérifiez-le puis validez-le.'
            );
        }

        if ($action === 'comptabiliser_document') {
            if (!in_array($doc['type_document'], ['facture', 'avoir'], true)) {
                redirigerFacturation($retour, $messageValidation, 'Seules les factures et les avoirs se comptabilisent.');
            }
            // Comme dans Sage, l'écriture générée reste modifiable en comptabilité : si elle a été supprimée
            // dans la Saisie du journal, la facture peut être comptabilisée de nouveau.
            $aComptabiliser = ($doc['statut'] === 'valide' && empty($doc['piece_comptable']))
                || ($doc['statut'] === 'comptabilise' && factEcritureAbsente($pdo, $doc));
            if (!$aComptabiliser) {
                redirigerFacturation($retour, $messageValidation, 'Le document doit être validé et pas encore comptabilisé.');
            }
            $annee = (int) substr((string) $doc['date_document'], 0, 4);
            $cloture = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee');
            $cloture->execute([':annee' => $annee]);
            if ($cloture->fetchColumn()) {
                redirigerFacturation($retour, $messageValidation, 'L’exercice ' . $annee . ' est clôturé : impossible de comptabiliser à cette date.');
            }
            $erreurDate = controlerDateSaisie($pdo, (string) $doc['date_document']);
            if ($erreurDate !== null) {
                redirigerFacturation($retour, $messageValidation, 'Comptabilisation impossible. ' . $erreurDate);
            }

            $contrepartieCompte = factContrepartieCompte($doc);
            if ($contrepartieCompte) {
                // Compte général (caisse, banque…) à la place du compte tiers.
                $compteTiers = trim((string) $doc['tiers_compte']);
                $libelleGeneral = factLibelleCompteGeneral($pdo, $compteTiers);
                if ($libelleGeneral === null) {
                    redirigerFacturation($retour, $messageValidation, 'Le compte ' . $compteTiers . ' n’existe plus dans le plan comptable ou n’est pas imputable.');
                }
                $tiers = ['intitule' => trim((string) $doc['tiers_intitule']) ?: $libelleGeneral, 'abrege' => '', 'libelle_compte' => $libelleGeneral];
                $compteCollectif = '';
                $numeroTiers = '';
            } else {
                $requete = $pdo->prepare('SELECT numero_tiers, intitule, abrege, compte_collectif FROM plan_tiers WHERE id = :id');
                $requete->execute([':id' => (int) $doc['tiers_id']]);
                $tiers = $requete->fetch();
                if (!$tiers) {
                    redirigerFacturation($retour, $messageValidation, 'Le tiers de ce document n’existe plus dans le plan tiers.');
                }
                $compteCollectif = trim((string) $tiers['compte_collectif']);
                $numeroTiers = trim((string) $tiers['numero_tiers']);
                $compteTiers = $compteCollectif . $numeroTiers;
            }
            if (!preg_match('/^[0-9]{2,12}$/', $compteTiers)) {
                redirigerFacturation($retour, $messageValidation, 'Le compte du tiers (' . $compteTiers . ') doit être uniquement numérique pour être comptabilisé.');
            }

            // Montants arrondis à l'unité (les écritures sont en nombres entiers).
            $vente = $doc['domaine'] === 'vente';
            $comptesHt = [];
            foreach ($doc['lignes'] as $ligne) {
                $compte = trim((string) $ligne['compte']) ?: ($vente ? $parametres['compte_vente'] : $parametres['compte_achat']);
                $comptesHt[$compte] = ($comptesHt[$compte] ?? 0.0) + (float) $ligne['montant_ht'];
            }
            $totaux = factCalculerTotaux($doc['lignes']);
            $montantTva = montantArrondi($totaux['tva']);
            $lignesEcriture = [];
            $totalTtc = 0;
            foreach ($comptesHt as $compte => $montant) {
                $montant = montantArrondi($montant);
                if ($montant != 0) {
                    $lignesEcriture[] = ['compte' => (string) $compte, 'montant' => $montant, 'cote' => 'contrepartie'];
                    $totalTtc = montantArrondi($totalTtc + $montant);
                }
            }
            if ($montantTva != 0) {
                $lignesEcriture[] = [
                    'compte' => $vente ? $parametres['compte_tva_collectee'] : $parametres['compte_tva_deductible'],
                    'montant' => $montantTva,
                    'cote' => 'contrepartie',
                ];
                $totalTtc = montantArrondi($totalTtc + $montantTva);
            }
            if ($totalTtc <= 0) {
                redirigerFacturation($retour, $messageValidation, 'Le montant du document est nul : rien à comptabiliser.');
            }
            array_unshift($lignesEcriture, ['compte' => $compteTiers, 'montant' => $totalTtc, 'cote' => 'tiers']);

            // Facture de vente : tiers au débit. Facture d'achat : tiers au crédit. Un avoir inverse le sens.
            $tiersAuDebit = $vente !== ($doc['type_document'] === 'avoir');

            // Journal Vente / Achats clôturé totalement pour le mois du document : plus aucun ajout.
            $refusCloture = refusAjoutJournal($pdo, $vente ? 'Vente' : 'Achats', (string) $doc['date_document']);
            if ($refusCloture !== '') {
                redirigerFacturation($retour, $messageValidation, $refusCloture);
            }

            assurerCompteurPieces($pdo);

            $libelleCompte = $pdo->prepare('SELECT libelle FROM comptes_syscohada8 WHERE TRIM(code) = :code AND libelle IS NOT NULL LIMIT 1');
            $insertion = $pdo->prepare(
                'INSERT INTO comptes_syscohada8
                    (date, compte, intitule_compte, libelle_piece, piece, debit, credit, type_journal, code_journal, annee, mois,
                     compte_collectif_tiers, numero_tiers, tiers_java)
                 VALUES
                    (:date, :compte, :intitule_compte, :libelle_piece, :piece, :debit, :credit, :type_journal, :code_journal, :annee, :mois,
                     :compte_collectif_tiers, :numero_tiers, :tiers_java)'
            );
            $libellePiece = mb_substr($libelleDoc . ' - ' . $tiers['intitule'], 0, 255);
            $abrege = trim((string) $tiers['abrege']);

            $pdo->beginTransaction();
            $piece = prochainNumeroPiece($pdo);
            foreach ($lignesEcriture as $ligne) {
                $estTiers = $ligne['cote'] === 'tiers';
                $auDebit = $estTiers ? $tiersAuDebit : !$tiersAuDebit;
                if ($estTiers) {
                    $intitule = $contrepartieCompte ? $tiers['libelle_compte'] : trim((string) $tiers['intitule']);
                } else {
                    $libelleCompte->execute([':code' => $ligne['compte']]);
                    $intitule = (string) ($libelleCompte->fetchColumn() ?: '');
                }
                $insertion->execute([
                    ':date' => $doc['date_document'],
                    ':compte' => (int) $ligne['compte'],
                    ':intitule_compte' => $intitule,
                    ':libelle_piece' => $libellePiece,
                    ':piece' => $piece,
                    ':debit' => $auDebit ? $ligne['montant'] : 0,
                    ':credit' => $auDebit ? 0 : $ligne['montant'],
                    ':type_journal' => $vente ? 'Vente' : 'Achats',
                    ':code_journal' => $vente ? 'Vte' : 'Ach',
                    ':annee' => $annee,
                    ':mois' => (int) substr((string) $doc['date_document'], 5, 2),
                    ':compte_collectif_tiers' => $estTiers && !$contrepartieCompte ? $compteCollectif : null,
                    ':numero_tiers' => $estTiers && !$contrepartieCompte ? $numeroTiers : null,
                    ':tiers_java' => $estTiers && !$contrepartieCompte ? $compteTiers . ($abrege !== '' ? $abrege : trim((string) $tiers['intitule'])) : '',
                ]);
            }
            $pdo->prepare("UPDATE documents_commerciaux SET statut = 'comptabilise', piece_comptable = :piece WHERE id = :id")
                ->execute([':piece' => $piece, ':id' => $idPoste]);
            $pdo->commit();
            redirigerFacturation($retour, ($messageValidation !== '' ? $messageValidation . ' ' : '') . $libelleDoc . ' : écriture passée dans le journal ' . ($vente ? 'Vente' : 'Achats') . ' (pièce ' . $piece . ').');
        }

        if ($action === 'enregistrer_reglement') {
            // Règlement d'une facture (ou remboursement d'un avoir), comme dans Sage : pièce en journal de trésorerie,
            // compte de trésorerie contre compte du tiers, puis lettrage automatique quand le document est soldé.
            $etat = factEtatReglement($pdo, $doc);
            if ($doc['statut'] !== 'comptabilise' || $etat === null) {
                redirigerFacturation($retour, '', 'Seule une facture ou un avoir comptabilisé sur un tiers peut recevoir un règlement.');
            }
            $dateReglement = (string) ($_POST['date_reglement'] ?? '');
            if (!DateTimeImmutable::createFromFormat('!Y-m-d', $dateReglement)) {
                redirigerFacturation($retour, '', 'La date du règlement est invalide.');
            }
            $erreurDate = controlerDateSaisie($pdo, $dateReglement);
            if ($erreurDate !== null) {
                redirigerFacturation($retour, '', 'Règlement impossible. ' . $erreurDate);
            }
            $anneeReglement = (int) substr($dateReglement, 0, 4);
            $cloture = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee');
            $cloture->execute([':annee' => $anneeReglement]);
            if ($cloture->fetchColumn()) {
                redirigerFacturation($retour, '', 'L’exercice ' . $anneeReglement . ' est clôturé : impossible d’enregistrer un règlement à cette date.');
            }
            $compteTresorerie = preg_replace('/\D+/', '', (string) ($_POST['compte_tresorerie'] ?? ''));
            $libelleTresorerie = str_starts_with($compteTresorerie, '5') ? factLibelleCompteGeneral($pdo, $compteTresorerie) : null;
            if ($libelleTresorerie === null) {
                redirigerFacturation($retour, '', 'Choisissez un compte de trésorerie imputable (classe 5, ex. 5211 banque, 5711 caisse).');
            }
            require_once __DIR__ . '/journaux.php';
            $journauxDisponibles = journauxSaisie($pdo);
            $journalReglement = trim((string) ($_POST['journal_reglement'] ?? ''));
            if (!isset($journauxDisponibles[$journalReglement]) || in_array($journalReglement, ['Vente', 'Achats'], true)) {
                redirigerFacturation($retour, '', 'Choisissez un journal de trésorerie (Banque, Caisse…).');
            }
            $montantReglement = montantArrondi(factNombre($_POST['montant_reglement'] ?? 0));
            if ($montantReglement <= 0) {
                redirigerFacturation($retour, '', 'Le montant du règlement doit être supérieur à zéro.');
            }
            if ($montantReglement > montantArrondi($etat['reste'])) {
                redirigerFacturation($retour, '', 'Le montant dépasse le reste à régler (' . factMontant($etat['reste']) . ').');
            }
            $refusCloture = refusAjoutJournal($pdo, $journalReglement, $dateReglement);
            if ($refusCloture !== '') {
                redirigerFacturation($retour, '', $refusCloture);
            }

            // Tiers au débit pour la facture de vente → au crédit pour son règlement (et l'inverse pour les achats et les avoirs).
            $vente = $doc['domaine'] === 'vente';
            $tiersAuDebitReglement = !($vente !== ($doc['type_document'] === 'avoir'));
            $requete = $pdo->prepare('SELECT numero_tiers, intitule, abrege, compte_collectif FROM plan_tiers WHERE id = :id');
            $requete->execute([':id' => (int) $doc['tiers_id']]);
            $tiers = $requete->fetch() ?: ['numero_tiers' => '', 'intitule' => $doc['tiers_intitule'], 'abrege' => '', 'compte_collectif' => ''];
            $libelleReglement = mb_substr(($doc['type_document'] === 'avoir' ? 'Remboursement ' : 'Règlement ') . $libelleDoc . ' - ' . $tiers['intitule'], 0, 255);
            $utilisateur = mb_substr((string) ($_SESSION['utilisateur_nom'] ?? ''), 0, 150);

            assurerCompteurPieces($pdo);
            assurerLettrages($pdo); // DDL : hors transaction
            $insertion = $pdo->prepare(
                'INSERT INTO comptes_syscohada8
                    (date, compte, intitule_compte, libelle_piece, piece, debit, credit, type_journal, code_journal, annee, mois,
                     compte_collectif_tiers, numero_tiers, tiers_java)
                 VALUES
                    (:date, :compte, :intitule_compte, :libelle_piece, :piece, :debit, :credit, :type_journal, :code_journal, :annee, :mois,
                     :compte_collectif_tiers, :numero_tiers, :tiers_java)'
            );
            $pdo->beginTransaction();
            $piece = prochainNumeroPiece($pdo);
            $abrege = trim((string) $tiers['abrege']);
            foreach ([true, false] as $estTiers) {
                $auDebit = $estTiers ? $tiersAuDebitReglement : !$tiersAuDebitReglement;
                $insertion->execute([
                    ':date' => $dateReglement,
                    ':compte' => $estTiers ? $etat['compte_tiers'] : (int) $compteTresorerie,
                    ':intitule_compte' => $estTiers ? trim((string) $tiers['intitule']) : $libelleTresorerie,
                    ':libelle_piece' => $libelleReglement,
                    ':piece' => $piece,
                    ':debit' => $auDebit ? $montantReglement : 0,
                    ':credit' => $auDebit ? 0 : $montantReglement,
                    ':type_journal' => $journalReglement,
                    ':code_journal' => $journauxDisponibles[$journalReglement],
                    ':annee' => $anneeReglement,
                    ':mois' => (int) substr($dateReglement, 5, 2),
                    ':compte_collectif_tiers' => $estTiers ? trim((string) $tiers['compte_collectif']) : null,
                    ':numero_tiers' => $estTiers ? trim((string) $tiers['numero_tiers']) : null,
                    ':tiers_java' => $estTiers ? $etat['compte_tiers'] . ($abrege !== '' ? $abrege : trim((string) $tiers['intitule'])) : '',
                ]);
            }
            $pdo->prepare('INSERT INTO documents_reglements (document_id, date_reglement, montant, compte_tresorerie, journal, piece, cree_par)
                VALUES (:document, :date, :montant, :compte, :journal, :piece, :par)')
                ->execute([':document' => $idPoste, ':date' => $dateReglement, ':montant' => $montantReglement,
                    ':compte' => $compteTresorerie, ':journal' => $journalReglement, ':piece' => $piece, ':par' => $utilisateur]);
            $lettre = factLettrerSiSolde($pdo, $doc, $utilisateur);
            $pdo->commit();

            $reste = montantArrondi($etat['reste'] - $montantReglement);
            redirigerFacturation($retour, 'Règlement de ' . factMontant($montantReglement) . ' enregistré en journal ' . $journalReglement
                . ' (pièce ' . $piece . ').' . (abs($reste) < 0.0000001
                    ? ' Document soldé' . ($lettre !== null ? ' et lettré (code ' . $lettre . ').' : '.')
                    : ' Reste à régler : ' . factMontant($reste) . '.'));
        }

        if ($action === 'supprimer_reglement') {
            $idReglement = (int) ($_POST['reglement_id'] ?? 0);
            $requete = $pdo->prepare('SELECT * FROM documents_reglements WHERE id = :id AND document_id = :document');
            $requete->execute([':id' => $idReglement, ':document' => $idPoste]);
            $reglement = $requete->fetch();
            if (!$reglement) {
                redirigerFacturation($retour, '', 'Règlement introuvable.');
            }
            assurerLettrages($pdo); // DDL : hors transaction
            $pdo->beginTransaction();
            // Le lettrage de ce règlement est retiré (toutes les lignes du même code), comme un délettrage.
            $codes = $pdo->prepare('SELECT DISTINCT l.compte, l.lettre FROM lettrages l JOIN comptes_syscohada8 e ON e.id = l.ligne_id
                WHERE e.piece = :piece AND TRIM(e.type_journal) = :journal');
            $codes->execute([':piece' => (int) $reglement['piece'], ':journal' => $reglement['journal']]);
            $delettrage = $pdo->prepare('DELETE FROM lettrages WHERE compte = :compte AND lettre = :lettre');
            foreach ($codes->fetchAll() as $code) {
                $delettrage->execute([':compte' => (int) $code['compte'], ':lettre' => $code['lettre']]);
            }
            // Journal clôturé pour ce mois : l'écriture du règlement ne peut plus être supprimée.
            $refus = refusModificationPiece($pdo, (int) $reglement['piece'], (string) $reglement['journal']);
            if ($refus !== '') {
                $pdo->rollBack();
                redirigerFacturation($retour, '', $refus);
            }
            $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal')
                ->execute([':piece' => (int) $reglement['piece'], ':journal' => $reglement['journal']]);
            $pdo->prepare('DELETE FROM documents_reglements WHERE id = :id')->execute([':id' => $idReglement]);
            $pdo->commit();
            redirigerFacturation($retour, 'Règlement du ' . factDate($reglement['date_reglement']) . ' supprimé avec son écriture (pièce '
                . (int) $reglement['piece'] . ').' . ($codes->rowCount() > 0 ? ' Le lettrage correspondant a été retiré.' : ''));
        }

        redirigerFacturation($retour, '', 'Action inconnue.');
    }

    // =================== DONNÉES ===================
    $tiersListe = $pdo->query(
        'SELECT id, numero_tiers, intitule, type_tiers, compte_collectif FROM plan_tiers ORDER BY intitule, numero_tiers'
    )->fetchAll();
    $articles = $pdo->query('SELECT id, nom, reference, quantite, prix_unitaire FROM stock_articles ORDER BY nom')->fetchAll();

    if ($vue === 'document') {
        $document = factChargerDocument($pdo, $documentId);
        if (!$document) {
            $erreur = 'Document introuvable.';
            $vue = 'liste';
        } else {
            $domaine = $document['domaine'];
            if (!empty($document['document_origine_id'])) {
                $requete = $pdo->prepare('SELECT id, domaine, type_document, numero FROM documents_commerciaux WHERE id = :id');
                $requete->execute([':id' => (int) $document['document_origine_id']]);
                $documentOrigine = $requete->fetch() ?: null;
            }
            $requete = $pdo->prepare('SELECT id, domaine, type_document, numero, statut FROM documents_commerciaux WHERE document_origine_id = :id ORDER BY id');
            $requete->execute([':id' => $documentId]);
            $documentsIssus = $requete->fetchAll();
        }
    }

    $bornesFacture = bornesSaisieCourante($pdo);

    if ($vue === 'nouveau') {
        $typeNouveau = (string) ($_GET['type'] ?? '');
        if (!factTypeValide($domaine, $typeNouveau)) {
            $typeNouveau = 'devis';
        }
        $document = [
            'id' => 0,
            'domaine' => $domaine,
            'type_document' => $typeNouveau,
            'numero' => '(attribué à l’enregistrement)',
            'date_document' => date('Y-m-d'),
            'date_echeance' => '',
            'tiers_id' => 0,
            'reference' => '',
            'notes' => '',
            'statut' => 'brouillon',
            'piece_comptable' => null,
            'lier_stock' => $typeNouveau === 'avoir' ? 0 : 1,
            'lignes' => [],
        ];
    }

    if ($document !== null) {
        $prefixeComptes = $document['domaine'] === 'vente' ? '7' : '6';
        $requete = $pdo->prepare(
            "SELECT DISTINCT TRIM(code) AS code, libelle FROM comptes_syscohada8
             WHERE code LIKE :prefixe AND CHAR_LENGTH(TRIM(code)) >= 3 AND libelle IS NOT NULL
             ORDER BY TRIM(code) LIMIT 400"
        );
        $requete->execute([':prefixe' => $prefixeComptes . '%']);
        $comptesSuggeres = $requete->fetchAll();
        // Comptes généraux imputables, pour une contrepartie hors tiers (caisse, banque…).
        $comptesGeneraux = $pdo->query("SELECT TRIM(code) AS code, MAX(libelle) AS libelle FROM comptes_syscohada8
            WHERE TRIM(code) REGEXP '^[0-9]{2,12}$' AND compte_mouvement = 1 AND libelle IS NOT NULL
            GROUP BY TRIM(code) ORDER BY TRIM(code)")->fetchAll();
        $ecritureAbsente = factEcritureAbsente($pdo, $document);
        $etatReglement = ($document['statut'] ?? '') === 'comptabilise' && !$ecritureAbsente ? factEtatReglement($pdo, $document) : null;
        if ($etatReglement !== null) {
            require_once __DIR__ . '/journaux.php';
            $journauxTresorerie = array_diff_key(journauxSaisie($pdo), ['Vente' => 1, 'Achats' => 1, 'Opérations diverses' => 1, 'À nouveau' => 1]);
        }
    }

    if ($vue === 'liste') {
        $sql = 'SELECT d.*, o.numero AS numero_origine
                FROM documents_commerciaux d
                LEFT JOIN documents_commerciaux o ON o.id = d.document_origine_id
                WHERE d.domaine = :domaine AND YEAR(d.date_document) = :annee';
        $parametresSql = [':domaine' => $domaine, ':annee' => $anneeSelection];
        if ($typeFiltre !== '') {
            $sql .= ' AND d.type_document = :type';
            $parametresSql[':type'] = $typeFiltre;
        }
        if ($statutFiltre !== '') {
            $sql .= ' AND d.statut = :statut';
            $parametresSql[':statut'] = $statutFiltre;
        }
        if ($recherche !== '') {
            $sql .= ' AND (d.numero LIKE :q OR d.tiers_intitule LIKE :q2 OR d.reference LIKE :q3)';
            $parametresSql[':q'] = '%' . $recherche . '%';
            $parametresSql[':q2'] = '%' . $recherche . '%';
            $parametresSql[':q3'] = '%' . $recherche . '%';
        }
        $sql .= ' ORDER BY d.date_document DESC, d.id DESC';
        $requete = $pdo->prepare($sql);
        $requete->execute($parametresSql);
        $documents = $requete->fetchAll();
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Facturation : ' . $exception->getMessage());
    $erreur = messageClotureJournal($exception) ?? 'Une erreur est survenue avec la base de données (mangue4). Réessayez ou vérifiez les tables.';
}

$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
$devise = monnaieDevise(); // monnaie de l'exercice (page Paramètres → Monnaie et comptes)
$tauxTvaDefaut = (float) ($parametres['taux_tva'] ?? 18);

function champsCachesFacturation(string $jeton): string
{
    return '<input type="hidden" name="csrf_token" value="' . factEchapper($jeton) . '">';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Facturation</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f5f5f5; }
        .fac-zone { display: flex; min-height: calc(100vh - 38px); }
        .fac-sidebar { width: 60px; min-width: 60px; }
        .fac-contenu { flex: 1; min-width: 0; padding: 20px; }
        .fac-onglets { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 2px solid #d9690b; }
        .fac-onglets a { padding: 9px 16px; background: #eee; color: #444; text-decoration: none; font-size: 13px; border: 1px solid #d8d8d8; border-bottom: none; border-radius: 4px 4px 0 0; }
        .fac-onglets a.actif { background: #d9690b; color: #fff; border-color: #d9690b; }
        .fac-barre { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; padding: 12px; background: #fff6ec; border: 1px solid #f2d2a8; border-top: none; margin-bottom: 16px; }
        .fac-barre label, .fac-form label { display: grid; gap: 5px; font-size: 13px; color: #333; }
        .fac-barre input, .fac-barre select, .fac-form input, .fac-form select, .fac-form textarea, .fac-lignes input, .fac-lignes select {
            min-height: 32px; border: 1px solid #c7c7c7; border-radius: 4px; padding: 5px 8px; font-size: 13px; box-sizing: border-box; font-family: inherit;
        }
        .fac-carte { background: #fff; border: 1px solid #d8d8d8; padding: 16px; box-shadow: 0 3px 10px rgba(0,0,0,0.06); margin-bottom: 16px; }
        .fac-carte h2 { margin: 0 0 12px; font-size: 17px; color: #333; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .fac-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 14px; }
        .fac-contrepartie { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 18px; margin-bottom: 10px; font-size: 13px; color: #333; }
        .fac-contrepartie > span { font-weight: 700; }
        .fac-aide-compte { color: #666; font-size: 12px; min-height: 1.2em; }
        .fac-reglements { margin-top: 18px; padding-top: 14px; border-top: 1px solid #eee; }
        .fac-reglements h3 { margin: 0 0 8px; font-size: 15px; display: flex; gap: 10px; align-items: center; }
        .fac-stock { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin: -4px 0 14px; padding: 8px 10px; background: #fff8ef; border: 1px solid #f5dcbc; border-radius: 6px; }
        .fac-stock small { color: #555; font-size: 12px; }
        .fac-stock .fac-option-compta { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; flex-basis: 100%; padding-top: 6px; border-top: 1px dashed #f0cfa6; }
        label.case-inline { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: #333; cursor: pointer; white-space: nowrap; }
        label.case-inline input { width: auto; margin: 0; }
        .btn { min-height: 32px; padding: 6px 13px; border: none; border-radius: 4px; background: #f28c1b; color: #fff; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; }
        .btn.secondaire { background: #777; }
        .btn.succes { background: #f28c1b; }
        .btn.danger { background: #d9690b; }
        .btn:hover { filter: brightness(.93); }
        .btn.petit { min-height: 26px; padding: 3px 9px; font-size: 12px; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 14px; }
        .actions form { display: inline; }
        .fac-message { padding: 10px 12px; margin-bottom: 14px; border: 1px solid #d9d9d9; }
        .fac-message.success { background: #edf9ef; border-color: #b9dcbf; color: #1a6b30; }
        .fac-message.error { background: #fdecec; border-color: #e0b4b4; color: #8a1c1c; }
        .fac-message.info { background: #eaf3fb; border-color: #c5dced; color: #3c5267; }
        table.fac-table, table.fac-lignes { width: 100%; border-collapse: collapse; }
        .fac-table th, .fac-table td, .fac-lignes th, .fac-lignes td { border: 1px solid #d9d9d9; padding: 7px 9px; font-size: 14px; text-align: left; }
        .fac-table th, .fac-table td { padding: 11px 10px; }
        .fac-table th, .fac-lignes th { background: #fde6cc; text-align: center; }
        .fac-table td.nombre, .fac-lignes td.nombre { text-align: right; white-space: nowrap; }
        .fac-table tr.total td { background: #f0f0f0; font-weight: bold; }
        .fac-table tr.ligne-cliquable { cursor: pointer; }
        .fac-table tr.ligne-cliquable:hover td { background: #fff1e0; }
        .fac-lignes input { width: 100%; }
        .statut { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; white-space: nowrap; }
        .statut.brouillon { background: #eee; color: #555; }
        .statut.valide { background: #fff1e0; color: #b35600; }
        .statut.transforme { background: #fff3d6; color: #8a5a00; }
        .statut.comptabilise { background: #edf9ef; color: #1a6b30; }
        .totaux { margin-left: auto; min-width: 280px; max-width: 360px; }
        .totaux td { padding: 5px 8px; font-size: 13px; }
        .totaux tr.ttc td { font-weight: bold; font-size: 14px; border-top: 2px solid #d9690b; }
        .infos { display: flex; flex-wrap: wrap; gap: 6px 24px; font-size: 13px; color: #444; margin-bottom: 12px; }
        .nouveaux { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
        @media (max-width: 900px) {
            .fac-zone { display: block; }
            .fac-sidebar { display: none; }
            .fac-contenu { padding: 10px; }
            .fac-table, .fac-lignes { display: block; overflow-x: auto; }
        }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Facturation</div>

    <div class="java3 fac-zone">
        <aside class="java4 fac-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="fac-contenu">
            <nav class="fac-onglets">
                <?php foreach (FACT_DOMAINES as $cleDomaine => $libelleDomaine): ?>
                    <a class="<?php echo $vue !== 'parametres' && $domaine === $cleDomaine ? 'actif' : ''; ?>" href="<?php echo factEchapper(urlFacturation(['domaine' => $cleDomaine, 'annee' => $anneeSelection])); ?>"><?php echo factEchapper($libelleDomaine); ?></a>
                <?php endforeach; ?>
                <a class="<?php echo $vue === 'parametres' ? 'actif' : ''; ?>" href="<?php echo factEchapper(urlFacturation(['vue' => 'parametres'])); ?>">Paramètres</a>
            </nav>

            <?php if ($vue === 'liste'): ?>
                <form class="fac-barre" method="get" action="facturation.php">
                    <input type="hidden" name="domaine" value="<?php echo factEchapper($domaine); ?>">
                    <label>Année<input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>" style="width:90px;"></label>
                    <label>
                        Type de document
                        <select name="type">
                            <option value="">Tous</option>
                            <?php foreach (FACT_TYPES[$domaine] as $cleType => $infoType): ?>
                                <option value="<?php echo factEchapper($cleType); ?>" <?php echo $typeFiltre === $cleType ? 'selected' : ''; ?>><?php echo factEchapper($infoType[1]); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        Statut
                        <select name="statut">
                            <option value="">Tous</option>
                            <?php foreach (FACT_STATUTS as $cleStatut => $libelleStatut): ?>
                                <option value="<?php echo factEchapper($cleStatut); ?>" <?php echo $statutFiltre === $cleStatut ? 'selected' : ''; ?>><?php echo factEchapper($libelleStatut); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Recherche<input type="text" name="q" value="<?php echo factEchapper($recherche); ?>" placeholder="N°, tiers, référence"></label>
                    <button class="btn" type="submit">Afficher</button>
                </form>
            <?php else: ?>
                <div class="fac-barre" style="padding:6px 12px;"></div>
            <?php endif; ?>

            <?php if ($erreur !== ''): ?>
                <div class="fac-message error"><?php echo factEchapper($erreur); ?></div>
            <?php endif; ?>
            <?php if ($success !== ''): ?>
                <div class="fac-message success"><?php echo factEchapper($success); ?></div>
            <?php endif; ?>

            <?php /* ======================= LISTE ======================= */ ?>
            <?php if ($vue === 'liste'): ?>
                <section class="fac-carte">
                    <div class="nouveaux">
                        <?php foreach (FACT_TYPES[$domaine] as $cleType => $infoType): ?>
                            <a class="btn petit" href="<?php echo factEchapper(urlFacturation(['vue' => 'nouveau', 'domaine' => $domaine, 'type' => $cleType])); ?>">+ <?php echo factEchapper($infoType[1]); ?></a>
                        <?php endforeach; ?>
                    </div>
                    <table class="fac-table">
                        <thead>
                            <tr><th>N°</th><th>Date</th><th>Type</th><th>Tiers</th><th>Référence</th><th>Total HT</th><th>TVA</th><th>Total TTC</th><th>Statut</th><th>Origine</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php
                            $totalHt = 0.0;
                            $totalTtc = 0.0;
                            foreach ($documents as $ligne):
                                $signe = $ligne['type_document'] === 'avoir' ? -1 : 1;
                                if (in_array($ligne['type_document'], ['facture', 'avoir'], true)) {
                                    $totalHt += $signe * (float) $ligne['total_ht'];
                                    $totalTtc += $signe * (float) $ligne['total_ttc'];
                                }
                                $urlLigne = urlFacturation(['vue' => 'document', 'doc' => (int) $ligne['id']]);
                                ?>
                                <tr class="ligne-cliquable" data-href="<?php echo factEchapper($urlLigne); ?>" title="Ouvrir le document">
                                    <td><a href="<?php echo factEchapper($urlLigne); ?>"><?php echo factEchapper($ligne['numero']); ?></a></td>
                                    <td><?php echo factEchapper(factDate($ligne['date_document'])); ?></td>
                                    <td><?php echo factEchapper(factLibelleType($ligne['domaine'], $ligne['type_document'])); ?></td>
                                    <td><?php echo factEchapper(trim($ligne['tiers_compte'] . ' ' . $ligne['tiers_intitule'])); ?></td>
                                    <td><?php echo factEchapper($ligne['reference']); ?></td>
                                    <td class="nombre"><?php echo factMontant($ligne['total_ht']); ?></td>
                                    <td class="nombre"><?php echo factMontant($ligne['total_tva']); ?></td>
                                    <td class="nombre"><?php echo factMontant($ligne['total_ttc']); ?></td>
                                    <td><span class="statut <?php echo factEchapper($ligne['statut']); ?>"><?php echo factEchapper(FACT_STATUTS[$ligne['statut']] ?? $ligne['statut']); ?></span></td>
                                    <td><?php echo factEchapper((string) $ligne['numero_origine']); ?></td>
                                    <td>
                                        <?php if ($ligne['statut'] === 'brouillon'): ?>
                                            <form method="post" action="facturation.php" style="margin:0" onsubmit="return confirm('Supprimer le brouillon <?php echo factEchapper($ligne['numero']); ?> ?');">
                                                <?php echo champsCachesFacturation($jetonCsrf); ?>
                                                <input type="hidden" name="action" value="supprimer_document">
                                                <input type="hidden" name="doc_id" value="<?php echo (int) $ligne['id']; ?>">
                                                <button class="btn danger petit" type="submit" title="Supprimer ce brouillon">Supprimer</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($documents === []): ?>
                                <tr><td colspan="11" style="color:#777;">Aucun document pour ces critères.</td></tr>
                            <?php else: ?>
                                <tr class="total">
                                    <td colspan="5">Chiffre facturé (factures − avoirs)</td>
                                    <td class="nombre"><?php echo factMontant($totalHt); ?></td>
                                    <td></td>
                                    <td class="nombre"><?php echo factMontant($totalTtc); ?></td>
                                    <td colspan="3"><?php echo factEchapper($devise); ?></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <?php /* ======================= DOCUMENT ======================= */ ?>
            <?php if (($vue === 'document' || $vue === 'nouveau') && $document !== null): ?>
                <?php
                $modifiable = $document['statut'] === 'brouillon';
                $libelleType = factLibelleType($document['domaine'], $document['type_document']);
                $estVente = $document['domaine'] === 'vente';
                $totauxDoc = factCalculerTotaux($document['lignes']);
                ?>
                <section class="fac-carte">
                    <h2>
                        <?php echo factEchapper($libelleType); ?> <?php echo factEchapper($document['numero']); ?>
                        <span class="statut <?php echo factEchapper($document['statut']); ?>"><?php echo factEchapper(FACT_STATUTS[$document['statut']] ?? ''); ?></span>
                    </h2>

                    <?php if ((int) $document['id'] > 0): ?>
                        <div class="actions">
                            <a class="btn secondaire" href="<?php echo factEchapper(urlFacturation(['domaine' => $document['domaine']])); ?>">← Liste</a>
                            <button type="button" class="btn secondaire" id="btn-apercu">Aperçu</button>
                            <button type="button" class="btn secondaire" id="btn-imprimer">Imprimer</button>
                            <?php if ($modifiable): ?>
                                <form method="post" action="facturation.php" id="form-valider" onsubmit="return confirm('Valider ce document ? Il ne pourra plus être modifié.');">
                                    <?php echo champsCachesFacturation($jetonCsrf); ?>
                                    <input type="hidden" name="action" value="valider_document">
                                    <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                    <input type="hidden" name="lier_stock_valider" id="lier-stock-valider" value="">
                                    <button class="btn succes" type="submit">Valider</button>
                                </form>
                            <?php endif; ?>
                            <?php if (!$modifiable && $document['statut'] !== 'transforme'): ?>
                                <?php foreach (FACT_TRANSFORMATIONS[$document['type_document']] as $cible): ?>
                                    <form method="post" action="facturation.php" onsubmit="return confirm('Créer un(e) <?php echo factEchapper(mb_strtolower(factLibelleType($document['domaine'], $cible))); ?> à partir de ce document ?');">
                                        <?php echo champsCachesFacturation($jetonCsrf); ?>
                                        <input type="hidden" name="action" value="transformer_document">
                                        <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                        <input type="hidden" name="cible" value="<?php echo factEchapper($cible); ?>">
                                        <button class="btn" type="submit">→ <?php echo factEchapper(factLibelleType($document['domaine'], $cible)); ?></button>
                                    </form>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <?php if (in_array($document['type_document'], ['facture', 'avoir'], true) && ($document['statut'] === 'valide' || $ecritureAbsente)): ?>
                                <form method="post" action="facturation.php" onsubmit="return confirm('Passer l’écriture de ce document dans le journal <?php echo $estVente ? 'Vente' : 'Achats'; ?> ?');">
                                    <?php echo champsCachesFacturation($jetonCsrf); ?>
                                    <input type="hidden" name="action" value="comptabiliser_document">
                                    <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                    <button class="btn succes" type="submit">Comptabiliser</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($modifiable): ?>
                                <form method="post" action="facturation.php" onsubmit="return confirm('Supprimer ce brouillon ?');">
                                    <?php echo champsCachesFacturation($jetonCsrf); ?>
                                    <input type="hidden" name="action" value="supprimer_document">
                                    <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                    <button class="btn danger" type="submit">Supprimer</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <div class="infos">
                            <?php if ($documentOrigine): ?>
                                <span>Issu de : <a href="<?php echo factEchapper(urlFacturation(['vue' => 'document', 'doc' => (int) $documentOrigine['id']])); ?>"><?php echo factEchapper(factLibelleType($documentOrigine['domaine'], $documentOrigine['type_document']) . ' ' . $documentOrigine['numero']); ?></a></span>
                            <?php endif; ?>
                            <?php foreach ($documentsIssus as $issu): ?>
                                <span>A donné : <a href="<?php echo factEchapper(urlFacturation(['vue' => 'document', 'doc' => (int) $issu['id']])); ?>"><?php echo factEchapper(factLibelleType($issu['domaine'], $issu['type_document']) . ' ' . $issu['numero']); ?></a></span>
                            <?php endforeach; ?>
                            <?php if (!empty($document['piece_comptable'])): ?>
                                <span>Pièce comptable : <strong><?php echo (int) $document['piece_comptable']; ?></strong> (journal <?php echo $estVente ? 'Vente' : 'Achats'; ?>)<?php if ($ecritureAbsente): ?> — <strong style="color:#a8261c">écriture supprimée en comptabilité</strong> : vous pouvez comptabiliser de nouveau<?php endif; ?></span>
                            <?php endif; ?>
                            <?php if (!empty($document['stock_mouvemente'])): ?>
                                <span>Stock mis à jour</span>
                            <?php elseif (!$modifiable && factSensStock($pdo, $document) !== ''): ?>
                                <span>Stock : <?php echo !empty($document['lier_stock']) ? 'aucun article suivi' : 'non lié (stock non modifié)'; ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($modifiable): ?>
                        <?php
                        // Option de liaison au stock : placée avant l'aperçu pour rester visible ;
                        // ses champs appartiennent au formulaire du document (attribut form).
                        $typeDoc = $document['type_document'];
                        $stockDejaFait = $typeDoc === 'facture' && (int) $document['id'] > 0 && factIssuDuneLivraison($pdo, $document);
                        if ($stockDejaFait) {
                            $aideStock = 'Facture issue d’un bon de livraison : le stock a déjà été mis à jour par la livraison.';
                        } elseif (in_array($typeDoc, ['devis', 'commande'], true)) {
                            $aideStock = 'Aucun mouvement maintenant ; le choix sera repris par la livraison ou la facture créée à partir de ce document.';
                        } elseif ($typeDoc === 'avoir') {
                            $aideStock = 'À la validation, les articles ' . ($estVente ? 'reviennent en stock (retour client).' : 'sortent du stock (retour au fournisseur).');
                        } else {
                            $aideStock = 'À la validation, les articles ' . ($estVente ? 'sortent du stock (refusé si le stock est insuffisant).' : 'entrent en stock.');
                        }
                        ?>
                        <div class="fac-stock">
                            <?php if ($stockDejaFait): ?>
                                <input type="hidden" name="lier_stock" form="form-document" value="<?php echo !empty($document['lier_stock']) ? 1 : 0; ?>">
                            <?php else: ?>
                                <label class="case-inline">
                                    <input type="checkbox" name="lier_stock" form="form-document" value="1" <?php echo !empty($document['lier_stock']) ? 'checked' : ''; ?>>
                                    Mettre à jour la gestion des stocks
                                </label>
                            <?php endif; ?>
                            <small><?php echo factEchapper($aideStock); ?> Seules les lignes avec un article du stock sont concernées.</small>
                            <?php
                            $journalCompta = $estVente ? 'Vente' : 'Achats';
                            $peutComptabiliser = in_array($typeDoc, ['facture', 'avoir'], true);
                            if (!$peutComptabiliser) {
                                $aideCompta = ($libelleType === 'Demande de prix' ? 'Une ' : 'Un ') . mb_strtolower($libelleType) . ' ne passe pas d’écriture : la comptabilisation se fera sur la facture créée à partir de ce document.';
                            } elseif ((int) $document['id'] === 0) {
                                $aideCompta = 'Enregistrez d’abord le document : vous pourrez ensuite le valider et le comptabiliser en même temps (journal ' . $journalCompta . ').';
                            } else {
                                $aideCompta = 'À la validation, l’écriture est aussi passée dans le journal ' . $journalCompta . '.';
                            }
                            $comptaActive = $peutComptabiliser && (int) $document['id'] > 0;
                            ?>
                            <span class="fac-option-compta">
                                <label class="case-inline"<?php echo $comptaActive ? '' : ' style="opacity:.55; cursor:not-allowed"'; ?>>
                                    <input type="checkbox" name="comptabiliser" value="1"<?php echo $comptaActive ? ' form="form-valider" checked' : ' disabled' . ($peutComptabiliser ? ' checked' : ''); ?>>
                                    Comptabiliser en même temps
                                </label>
                                <small><?php echo factEchapper($aideCompta); ?></small>
                            </span>
                        </div>
                    <?php endif; ?>

                    <?php if ((int) $document['id'] > 0): ?>
                        <?php $urlImpression = 'facturation_imprimer.php?' . http_build_query(['doc' => (int) $document['id']]); ?>
                        <div id="zone-apercu" style="display:none; margin-bottom:16px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:8px; font-size:13px; color:#555;">
                                <span>
                                    Aperçu avant impression
                                    <?php if ($modifiable): ?>— enregistrez le document pour voir vos dernières modifications.<?php endif; ?>
                                </span>
                                <span style="display:flex; gap:8px;">
                                    <a class="btn secondaire petit" target="_blank" href="<?php echo factEchapper($urlImpression); ?>">Ouvrir dans un onglet</a>
                                    <button type="button" class="btn secondaire petit" id="btn-fermer-apercu">Fermer l’aperçu</button>
                                </span>
                            </div>
                            <iframe id="cadre-apercu" title="Aperçu avant impression" data-src="<?php echo factEchapper($urlImpression); ?>" style="width:100%; height:1150px; border:1px solid #ccc; background:#e9e9e9;"></iframe>
                        </div>
                    <?php endif; ?>

                    <?php if ($modifiable): ?>
                        <form method="post" action="facturation.php" id="form-document">
                            <?php echo champsCachesFacturation($jetonCsrf); ?>
                            <input type="hidden" name="action" value="enregistrer_document">
                            <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                            <input type="hidden" name="domaine" value="<?php echo factEchapper($document['domaine']); ?>">
                            <input type="hidden" name="type_document" value="<?php echo factEchapper($document['type_document']); ?>">

                            <?php $modeCompte = factContrepartieCompte($document); ?>
                            <div class="fac-contrepartie" role="radiogroup" aria-label="Contrepartie">
                                <span><?php echo $estVente ? 'Client' : 'Fournisseur'; ?> :</span>
                                <label class="case-inline"><input type="radio" name="contrepartie" value="tiers" <?php echo $modeCompte ? '' : 'checked'; ?>> Tiers (plan tiers)</label>
                                <label class="case-inline"><input type="radio" name="contrepartie" value="compte" <?php echo $modeCompte ? 'checked' : ''; ?>> Autre compte (caisse, banque, compte général…)</label>
                            </div>
                            <div class="fac-form">
                                <label class="mode-compte">
                                    Compte
                                    <input type="text" name="compte_general" id="compte_general" list="liste-comptes-generaux" inputmode="numeric" maxlength="12"
                                        value="<?php echo $modeCompte ? factEchapper($document['tiers_compte']) : ''; ?>" placeholder="Ex. 5711 (caisse), 5211 (banque)">
                                    <small id="libelle-compte-general" class="fac-aide-compte"></small>
                                </label>
                                <label class="mode-compte">
                                    Nom imprimé sur le document (facultatif)
                                    <input type="text" name="nom_contrepartie" maxlength="255" value="<?php echo $modeCompte ? factEchapper($document['tiers_intitule']) : ''; ?>" placeholder="<?php echo $estVente ? 'Ex. Client comptant' : 'Ex. Fournisseur divers'; ?>">
                                </label>
                                <label class="mode-tiers">
                                    <?php echo $estVente ? 'Client' : 'Fournisseur'; ?>
                                    <select name="tiers_id">
                                        <option value="0">— Choisir dans le plan tiers —</option>
                                        <?php
                                        $typeAttendu = $estVente ? 'client' : 'fournisseur';
                                        $groupes = ['attendus' => [], 'autres' => []];
                                        foreach ($tiersListe as $tiers) {
                                            $groupes[$tiers['type_tiers'] === $typeAttendu ? 'attendus' : 'autres'][] = $tiers;
                                        }
                                        foreach ($groupes as $cleGroupe => $listeGroupe):
                                            if ($listeGroupe === []) { continue; }
                                            ?>
                                            <optgroup label="<?php echo $cleGroupe === 'attendus' ? ($estVente ? 'Clients' : 'Fournisseurs') : 'Autres tiers'; ?>">
                                                <?php foreach ($listeGroupe as $tiers): ?>
                                                    <option value="<?php echo (int) $tiers['id']; ?>" <?php echo (int) $document['tiers_id'] === (int) $tiers['id'] ? 'selected' : ''; ?>><?php echo factEchapper(trim($tiers['compte_collectif']) . trim($tiers['numero_tiers']) . ' - ' . $tiers['intitule']); ?></option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Date<input type="date" name="date_document" required value="<?php echo factEchapper($document['date_document']); ?>"<?php if (isset($bornesFacture) && is_array($bornesFacture)): ?> min="<?php echo factEchapper($bornesFacture[0]); ?>" max="<?php echo factEchapper($bornesFacture[1]); ?>" title="Du <?php echo factEchapper(dateFrControle($bornesFacture[0])); ?> à aujourd’hui"<?php endif; ?>></label>
                                <label>Échéance<input type="date" name="date_echeance" value="<?php echo factEchapper((string) $document['date_echeance']); ?>"></label>
                                <label>Référence<input type="text" name="reference" maxlength="100" value="<?php echo factEchapper($document['reference']); ?>" placeholder="Réf. client, n° de commande..."></label>
                            </div>
                            <table class="fac-lignes" id="table-lignes">
                                <thead>
                                    <tr>
                                        <th style="width:15%;">Article</th>
                                        <th>Désignation</th>
                                        <th style="width:8%;">Quantité</th>
                                        <th style="width:11%;">Prix unitaire HT</th>
                                        <th style="width:7%;">Remise %</th>
                                        <th style="width:7%;">TVA %</th>
                                        <th style="width:9%;">Compte</th>
                                        <th style="width:11%;">Montant HT</th>
                                        <th style="width:3%;"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $lignesForm = $document['lignes'];
                                    if ($lignesForm === []) {
                                        $lignesForm[] = ['article_id' => null, 'designation' => '', 'quantite' => '1', 'prix_unitaire' => '', 'remise' => '0', 'taux_tva' => $tauxTvaDefaut, 'compte' => ''];
                                    }
                                    foreach ($lignesForm as $ligne):
                                        ?>
                                        <tr class="ligne-document">
                                            <td>
                                                <select name="article_id[]" class="champ-article" style="width:100%;">
                                                    <option value="0">—</option>
                                                    <?php foreach ($articles as $article): ?>
                                                        <option value="<?php echo (int) $article['id']; ?>" data-prix="<?php echo factEchapper($article['prix_unitaire']); ?>" data-nom="<?php echo factEchapper($article['nom']); ?>" <?php echo (int) $ligne['article_id'] === (int) $article['id'] ? 'selected' : ''; ?>><?php echo factEchapper($article['nom'] . ($article['reference'] !== '' ? ' (' . $article['reference'] . ')' : '') . ' — stock ' . $article['quantite']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td><input type="text" name="designation[]" class="champ-designation" maxlength="255" value="<?php echo factEchapper($ligne['designation']); ?>"></td>
                                            <td><input type="number" name="quantite[]" class="champ-calcul champ-quantite" step="0.01" min="0" value="<?php echo factEchapper((float) $ligne['quantite'] == 0.0 ? '' : (string) (float) $ligne['quantite']); ?>"></td>
                                            <td><input type="number" name="prix_unitaire[]" class="champ-calcul champ-prix" step="0.01" min="0" value="<?php echo factEchapper($ligne['prix_unitaire']); ?>"></td>
                                            <td><input type="number" name="remise[]" class="champ-calcul champ-remise" step="0.01" min="0" max="100" value="<?php echo factEchapper((float) $ligne['remise']); ?>"></td>
                                            <td><input type="number" name="taux_tva[]" class="champ-calcul champ-tva" step="0.01" min="0" max="100" value="<?php echo factEchapper((float) $ligne['taux_tva']); ?>"></td>
                                            <td><input type="text" name="compte[]" list="liste-comptes" value="<?php echo factEchapper($ligne['compte']); ?>" placeholder="<?php echo factEchapper($estVente ? $parametres['compte_vente'] : $parametres['compte_achat']); ?>" autocomplete="off"></td>
                                            <td class="nombre champ-montant">0,00</td>
                                            <td><button type="button" class="btn danger petit btn-supprimer-ligne" title="Supprimer la ligne">×</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <datalist id="liste-comptes-generaux">
                                <?php foreach ($comptesGeneraux as $compte): ?>
                                    <option value="<?php echo factEchapper($compte['code']); ?>" data-libelle="<?php echo factEchapper($compte['libelle']); ?>"><?php echo factEchapper($compte['code'] . ' - ' . $compte['libelle']); ?></option>
                                <?php endforeach; ?>
                            </datalist>
                            <datalist id="liste-comptes">
                                <?php foreach ($comptesSuggeres as $compte): ?>
                                    <option value="<?php echo factEchapper($compte['code']); ?>"><?php echo factEchapper($compte['code'] . ' - ' . $compte['libelle']); ?></option>
                                <?php endforeach; ?>
                            </datalist>
                            <div style="display:flex; gap:16px; align-items:flex-start; margin-top:10px; flex-wrap:wrap;">
                                <div style="flex:1; min-width:260px;">
                                    <button type="button" class="btn secondaire petit" id="btn-ajouter-ligne">+ Ajouter une ligne</button>
                                    <label style="display:grid; gap:5px; font-size:13px; margin-top:12px;">
                                        Notes (imprimées sur le document)
                                        <textarea name="notes" rows="3" style="border:1px solid #c7c7c7; border-radius:4px; padding:6px; font-family:inherit;"><?php echo factEchapper($document['notes']); ?></textarea>
                                    </label>
                                </div>
                                <table class="totaux">
                                    <tr><td>Total HT</td><td class="nombre" id="total-ht">0,00</td></tr>
                                    <tr><td>TVA</td><td class="nombre" id="total-tva">0,00</td></tr>
                                    <tr class="ttc"><td>Total TTC (<?php echo factEchapper($devise); ?>)</td><td class="nombre" id="total-ttc">0,00</td></tr>
                                </table>
                            </div>
                            <div style="margin-top:14px; display:flex; gap:8px;">
                                <button class="btn" type="submit">Enregistrer</button>
                                <?php if ((int) $document['id'] === 0): ?>
                                    <a class="btn secondaire" href="<?php echo factEchapper(urlFacturation(['domaine' => $document['domaine']])); ?>">Annuler</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    <?php else: ?>
                        <div class="infos">
                            <span><?php echo $estVente ? 'Client' : 'Fournisseur'; ?> : <strong><?php echo factEchapper(trim($document['tiers_compte'] . ' - ' . $document['tiers_intitule'], ' -')); ?></strong></span>
                            <span>Date : <?php echo factEchapper(factDate($document['date_document'])); ?></span>
                            <?php if (!empty($document['date_echeance'])): ?><span>Échéance : <?php echo factEchapper(factDate($document['date_echeance'])); ?></span><?php endif; ?>
                            <?php if ($document['reference'] !== ''): ?><span>Référence : <?php echo factEchapper($document['reference']); ?></span><?php endif; ?>
                        </div>
                        <table class="fac-table">
                            <thead>
                                <tr><th>Désignation</th><th>Quantité</th><th>Prix unitaire HT</th><th>Remise %</th><th>TVA %</th><th>Compte</th><th>Montant HT</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($document['lignes'] as $ligne): ?>
                                    <tr>
                                        <td><?php echo factEchapper($ligne['designation']); ?></td>
                                        <td class="nombre"><?php echo factQuantite($ligne['quantite']); ?></td>
                                        <td class="nombre"><?php echo factMontant($ligne['prix_unitaire']); ?></td>
                                        <td class="nombre"><?php echo (float) $ligne['remise'] > 0 ? factQuantite($ligne['remise']) : ''; ?></td>
                                        <td class="nombre"><?php echo factQuantite($ligne['taux_tva']); ?></td>
                                        <td><?php echo factEchapper($ligne['compte']); ?></td>
                                        <td class="nombre"><?php echo factMontant($ligne['montant_ht']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div style="display:flex; gap:16px; margin-top:10px; flex-wrap:wrap;">
                            <div style="flex:1; min-width:240px; font-size:13px; color:#444; white-space:pre-line;"><?php echo factEchapper($document['notes']); ?></div>
                            <table class="totaux">
                                <tr><td>Total HT</td><td class="nombre"><?php echo factMontant($totauxDoc['ht']); ?></td></tr>
                                <?php foreach ($totauxDoc['detail_tva'] as $taux => $detail): ?>
                                    <tr><td>TVA <?php echo factQuantite($taux); ?> % sur <?php echo factMontant($detail['base']); ?></td><td class="nombre"><?php echo factMontant($detail['tva']); ?></td></tr>
                                <?php endforeach; ?>
                                <tr class="ttc"><td>Total TTC (<?php echo factEchapper($devise); ?>)</td><td class="nombre"><?php echo factMontant($totauxDoc['ttc']); ?></td></tr>
                            </table>
                        </div>
                        <?php if ($etatReglement !== null): ?>
                            <?php
                            $estAvoir = $document['type_document'] === 'avoir';
                            $comptesTresorerie = array_values(array_filter($comptesGeneraux, static fn($c) => str_starts_with((string) $c['code'], '5')));
                            $compteDefaut = '';
                            foreach ($comptesTresorerie as $c) { if (str_starts_with((string) $c['code'], '52')) { $compteDefaut = $c['code']; break; } }
                            if ($compteDefaut === '' && $comptesTresorerie) { $compteDefaut = $comptesTresorerie[0]['code']; }
                            ?>
                            <div class="fac-reglements">
                                <h3><?php echo $estAvoir ? 'Remboursements' : 'Règlements'; ?>
                                    <span class="statut <?php echo $etatReglement['reste'] == 0 ? 'comptabilise' : 'valide'; ?>"><?php echo $etatReglement['reste'] === 0 ? ($estAvoir ? 'Remboursé' : 'Réglé') : ($etatReglement['regle'] > 0 ? 'Partiellement réglé' : 'Non réglé'); ?></span>
                                </h3>
                                <div class="infos">
                                    <span>Montant : <strong><?php echo factMontant($etatReglement['montant']); ?></strong></span>
                                    <span>Déjà <?php echo $estAvoir ? 'remboursé' : 'réglé'; ?> : <strong><?php echo factMontant($etatReglement['regle']); ?></strong></span>
                                    <span>Reste : <strong><?php echo factMontant($etatReglement['reste']); ?></strong></span>
                                    <span>Compte du tiers : <?php echo (int) $etatReglement['compte_tiers']; ?></span>
                                </div>
                                <?php if ($etatReglement['reglements'] !== []): ?>
                                    <table class="fac-table" style="margin-bottom:12px;">
                                        <thead><tr><th>Date</th><th>Journal</th><th>Compte</th><th>Pièce</th><th>Montant</th><th></th></tr></thead>
                                        <tbody>
                                            <?php foreach ($etatReglement['reglements'] as $reglement): ?>
                                                <tr>
                                                    <td><?php echo factEchapper(factDate($reglement['date_reglement'])); ?></td>
                                                    <td><?php echo factEchapper($reglement['journal']); ?></td>
                                                    <td><?php echo factEchapper($reglement['compte_tresorerie']); ?></td>
                                                    <td><?php echo (int) $reglement['piece']; ?><?php if (!$reglement['ecriture_presente']): ?> <em style="color:#a8261c">(écriture supprimée)</em><?php endif; ?></td>
                                                    <td class="nombre"><?php echo factMontant($reglement['montant_ecriture']); ?></td>
                                                    <td>
                                                        <form method="post" action="facturation.php" style="margin:0" onsubmit="return confirm('Supprimer ce règlement et son écriture (pièce <?php echo (int) $reglement['piece']; ?>) ?');">
                                                            <?php echo champsCachesFacturation($jetonCsrf); ?>
                                                            <input type="hidden" name="action" value="supprimer_reglement">
                                                            <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                                            <input type="hidden" name="reglement_id" value="<?php echo (int) $reglement['id']; ?>">
                                                            <button class="btn danger petit" type="submit">Supprimer</button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                <?php endif; ?>
                                <?php if ($etatReglement['reste'] > 0): ?>
                                    <form method="post" action="facturation.php" class="fac-form" style="align-items:end;" onsubmit="return confirm('Enregistrer ce <?php echo $estAvoir ? 'remboursement' : 'règlement'; ?> ? Une écriture sera passée dans le journal choisi.');">
                                        <?php echo champsCachesFacturation($jetonCsrf); ?>
                                        <input type="hidden" name="action" value="enregistrer_reglement">
                                        <input type="hidden" name="doc_id" value="<?php echo (int) $document['id']; ?>">
                                        <label>Date<input type="date" name="date_reglement" required value="<?php echo factEchapper(date('Y-m-d')); ?>"></label>
                                        <label>Compte de trésorerie
                                            <select name="compte_tresorerie" id="compte_tresorerie" required>
                                                <?php foreach ($comptesTresorerie as $c): ?>
                                                    <option value="<?php echo factEchapper($c['code']); ?>" <?php echo $c['code'] === $compteDefaut ? 'selected' : ''; ?>><?php echo factEchapper($c['code'] . ' - ' . $c['libelle']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label>Journal
                                            <select name="journal_reglement" id="journal_reglement" required>
                                                <?php foreach ($journauxTresorerie as $nomJournal => $codeJournal): ?>
                                                    <option value="<?php echo factEchapper($nomJournal); ?>" <?php echo $nomJournal === 'Banque' ? 'selected' : ''; ?>><?php echo factEchapper($nomJournal); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label>Montant<input type="text" name="montant_reglement" inputmode="decimal" required value="<?php echo (int) $etatReglement['reste']; ?>"></label>
                                        <div><button class="btn" type="submit">Enregistrer le <?php echo $estAvoir ? 'remboursement' : 'règlement'; ?></button></div>
                                    </form>
                                    <p class="fac-aide-compte" style="margin:6px 0 0;">L’écriture passe en journal de trésorerie : <?php echo $estVente !== $estAvoir ? 'débit trésorerie / crédit tiers' : 'débit tiers / crédit trésorerie'; ?>. Quand le document est soldé, il est lettré automatiquement avec ses règlements.</p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php /* ======================= PARAMÈTRES ======================= */ ?>
            <?php if ($vue === 'parametres'): ?>
                <section class="fac-carte">
                    <h2>Paramètres de facturation</h2>
                    <form method="post" action="facturation.php">
                        <?php echo champsCachesFacturation($jetonCsrf); ?>
                        <input type="hidden" name="action" value="enregistrer_parametres">
                        <h3 style="font-size:14px; margin:4px 0 10px;">Société (en-tête des documents imprimés)</h3>
                        <div class="fac-form">
                            <label>Raison sociale<input type="text" name="raison_sociale" value="<?php echo factEchapper($parametres['raison_sociale'] ?? ''); ?>"></label>
                            <label>Adresse<input type="text" name="adresse" value="<?php echo factEchapper($parametres['adresse'] ?? ''); ?>"></label>
                            <label>Téléphone<input type="text" name="telephone" value="<?php echo factEchapper($parametres['telephone'] ?? ''); ?>"></label>
                            <label>E-mail<input type="text" name="email" value="<?php echo factEchapper($parametres['email'] ?? ''); ?>"></label>
                            <label>N° contribuable / RCCM<input type="text" name="identifiant_fiscal" value="<?php echo factEchapper($parametres['identifiant_fiscal'] ?? ''); ?>"></label>
                            <label>Devise<input type="text" value="<?php echo factEchapper(monnaieDevise()); ?>" readonly title="Monnaie de l’exercice : modifiable dans Paramètres → Monnaie et comptes"><input type="hidden" name="devise" value="<?php echo factEchapper(monnaieDevise()); ?>"></label>
                        </div>
                        <h3 style="font-size:14px; margin:4px 0 10px;">TVA et comptes de comptabilisation</h3>
                        <div class="fac-form">
                            <label>Taux de TVA par défaut (%)<input type="number" name="taux_tva" step="0.01" min="0" max="100" value="<?php echo factEchapper((float) ($parametres['taux_tva'] ?? 18)); ?>"></label>
                            <label>Compte de ventes par défaut<input type="text" name="compte_vente" value="<?php echo factEchapper($parametres['compte_vente'] ?? '7011'); ?>"></label>
                            <label>Compte d’achats par défaut<input type="text" name="compte_achat" value="<?php echo factEchapper($parametres['compte_achat'] ?? '6011'); ?>"></label>
                            <label>TVA facturée (ventes)<input type="text" name="compte_tva_collectee" value="<?php echo factEchapper($parametres['compte_tva_collectee'] ?? '4431'); ?>"></label>
                            <label>TVA récupérable (achats)<input type="text" name="compte_tva_deductible" value="<?php echo factEchapper($parametres['compte_tva_deductible'] ?? '4452'); ?>"></label>
                        </div>
                        <label style="display:grid; gap:5px; font-size:13px; margin-bottom:14px;">
                            Mentions en bas des documents (conditions de paiement, coordonnées bancaires...)
                            <textarea name="mentions" rows="3" style="border:1px solid #c7c7c7; border-radius:4px; padding:6px; font-family:inherit;"><?php echo factEchapper($parametres['mentions'] ?? ''); ?></textarea>
                        </label>
                        <button class="btn" type="submit">Enregistrer les paramètres</button>
                    </form>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>

<script>
// « Valider » applique aussi la case du stock telle qu'elle est cochée à l'écran.
(function () {
    var formValider = document.getElementById('form-valider');
    var champ = document.getElementById('lier-stock-valider');
    var caseStock = document.querySelector('input[type=checkbox][name=lier_stock]');
    if (!formValider || !champ || !caseStock) {
        return;
    }
    formValider.addEventListener('submit', function () {
        champ.value = caseStock.checked ? '1' : '0';
    });
})();
</script>
<script>
(function () {
    var zone = document.getElementById('zone-apercu');
    var cadre = document.getElementById('cadre-apercu');
    if (!zone || !cadre) {
        return;
    }
    var charge = false;

    function charger(ensuite) {
        if (charge && cadre.src) {
            if (ensuite) { ensuite(); }
            return;
        }
        cadre.onload = function () {
            charge = true;
            if (ensuite) { ensuite(); ensuite = null; }
        };
        cadre.src = cadre.getAttribute('data-src');
    }

    document.getElementById('btn-apercu').addEventListener('click', function () {
        zone.style.display = 'block';
        charger();
        zone.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
    document.getElementById('btn-fermer-apercu').addEventListener('click', function () {
        zone.style.display = 'none';
    });
    document.getElementById('btn-imprimer').addEventListener('click', function () {
        charger(function () {
            cadre.contentWindow.focus();
            cadre.contentWindow.print();
        });
    });
})();
</script>
<script>
(function () {
    var table = document.getElementById('table-lignes');
    if (!table) {
        return;
    }
    var corps = table.querySelector('tbody');

    var DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
    function nombre(valeur) {
        var n = parseFloat(String(valeur).replace(',', '.'));
        return isNaN(n) ? 0 : n;
    }
    function format(n) {
        return n.toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES });
    }

    function recalculer() {
        var totalHt = 0;
        var totalTva = 0;
        var basesTva = {};
        corps.querySelectorAll('.ligne-document').forEach(function (ligne) {
            var montant = nombre(ligne.querySelector('.champ-quantite').value)
                * nombre(ligne.querySelector('.champ-prix').value)
                * (1 - nombre(ligne.querySelector('.champ-remise').value) / 100);
            montant = Math.round(montant * 100) / 100;
            ligne.querySelector('.champ-montant').textContent = format(montant);
            totalHt += montant;
            var taux = nombre(ligne.querySelector('.champ-tva').value);
            basesTva[taux] = (basesTva[taux] || 0) + montant;
        });
        Object.keys(basesTva).forEach(function (taux) {
            totalTva += Math.round(basesTva[taux] * taux) / 100;
        });
        document.getElementById('total-ht').textContent = format(totalHt);
        document.getElementById('total-tva').textContent = format(totalTva);
        document.getElementById('total-ttc').textContent = format(totalHt + totalTva);
    }

    function brancher(ligne) {
        ligne.querySelectorAll('.champ-calcul').forEach(function (champ) {
            champ.addEventListener('input', recalculer);
        });
        ligne.querySelector('.champ-article').addEventListener('change', function () {
            var option = this.options[this.selectedIndex];
            if (!option || this.value === '0') {
                return;
            }
            var designation = ligne.querySelector('.champ-designation');
            if (designation.value.trim() === '') {
                designation.value = option.getAttribute('data-nom') || '';
            }
            ligne.querySelector('.champ-prix').value = option.getAttribute('data-prix') || '';
            recalculer();
        });
        ligne.querySelector('.btn-supprimer-ligne').addEventListener('click', function () {
            if (corps.querySelectorAll('.ligne-document').length > 1) {
                ligne.remove();
            } else {
                ligne.querySelectorAll('input').forEach(function (champ) { champ.value = ''; });
                ligne.querySelector('.champ-article').value = '0';
            }
            recalculer();
        });
    }

    document.getElementById('btn-ajouter-ligne').addEventListener('click', function () {
        var modele = corps.querySelector('.ligne-document');
        var nouvelle = modele.cloneNode(true);
        nouvelle.querySelectorAll('input').forEach(function (champ) { champ.value = ''; });
        nouvelle.querySelector('.champ-article').value = '0';
        nouvelle.querySelector('.champ-quantite').value = '1';
        nouvelle.querySelector('.champ-remise').value = '0';
        nouvelle.querySelector('.champ-tva').value = '<?php echo (float) $tauxTvaDefaut; ?>';
        corps.appendChild(nouvelle);
        brancher(nouvelle);
        recalculer();
    });

    corps.querySelectorAll('.ligne-document').forEach(brancher);
    recalculer();
})();
</script>
<script>
// Contrepartie : tiers du plan tiers, ou autre compte (caisse, banque…).
(function () {
    var radios = document.querySelectorAll('input[name="contrepartie"]');
    if (!radios.length) return;
    var libelles = {};
    document.querySelectorAll('#liste-comptes-generaux option').forEach(function (o) { libelles[o.value] = o.dataset.libelle; });
    var champ = document.getElementById('compte_general');
    var aide = document.getElementById('libelle-compte-general');
    function majLibelle() {
        var v = champ.value.replace(/\D+/g, '');
        aide.textContent = v === '' ? '' : (libelles[v] || 'Compte inconnu ou non imputable');
    }
    function basculer() {
        var compte = document.querySelector('input[name="contrepartie"]:checked').value === 'compte';
        document.querySelectorAll('.mode-compte').forEach(function (e) { e.style.display = compte ? '' : 'none'; });
        document.querySelectorAll('.mode-tiers').forEach(function (e) { e.style.display = compte ? 'none' : ''; });
    }
    radios.forEach(function (r) { r.addEventListener('change', basculer); });
    champ.addEventListener('input', majLibelle);
    basculer();
    majLibelle();
})();
</script>
<script>
// Liste des documents : un clic n'importe où sur la ligne ouvre le document (Ctrl/Cmd + clic : nouvel onglet).
document.querySelectorAll('tr.ligne-cliquable').forEach(function (tr) {
    tr.addEventListener('click', function (e) {
        if (e.target.closest('a, button, input, select, label')) return;
        if (window.getSelection && String(window.getSelection()).length > 0) return;
        if (e.ctrlKey || e.metaKey) { window.open(tr.dataset.href, '_blank'); } else { window.location.href = tr.dataset.href; }
    });
});
</script>
<script>
(function () {
    var compte = document.getElementById('compte_tresorerie'), journal = document.getElementById('journal_reglement');
    if (!compte || !journal) return;
    compte.addEventListener('change', function () {
        var cible = compte.value.indexOf('57') === 0 ? 'Caisse' : (compte.value.indexOf('52') === 0 ? 'Banque' : '');
        if (cible && journal.querySelector('option[value="' + cible + '"]')) journal.value = cible;
    });
})();
</script>
</body>
</html>
