<?php
/*
 * Gestion commerciale : fonctions et paramètres communs
 * (devis, bons de commande, bons de livraison / réception, factures, avoirs).
 */

const FACT_DOMAINES = [
    'vente' => 'Ventes',
    'achat' => 'Achats',
];

// Pour chaque domaine : type => [préfixe de numérotation, libellé]
const FACT_TYPES = [
    'vente' => [
        'devis' => ['DE', 'Devis'],
        'commande' => ['BC', 'Bon de commande'],
        'livraison' => ['BL', 'Bon de livraison'],
        'facture' => ['FA', 'Facture'],
        'avoir' => ['AV', 'Avoir'],
    ],
    'achat' => [
        'devis' => ['DA', 'Demande de prix'],
        'commande' => ['CF', 'Bon de commande fournisseur'],
        'livraison' => ['BR', 'Bon de réception'],
        'facture' => ['FF', 'Facture fournisseur'],
        'avoir' => ['AF', 'Avoir fournisseur'],
    ],
];

// Documents vers lesquels un document peut être transformé.
const FACT_TRANSFORMATIONS = [
    'devis' => ['commande', 'livraison', 'facture'],
    'commande' => ['livraison', 'facture'],
    'livraison' => ['facture'],
    'facture' => ['avoir'],
    'avoir' => [],
];

const FACT_STATUTS = [
    'brouillon' => 'Brouillon',
    'valide' => 'Validé',
    'transforme' => 'Transformé',
    'comptabilise' => 'Comptabilisé',
];

function factPdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $pdo->exec("CREATE TABLE IF NOT EXISTS facturation_parametres (
        id TINYINT UNSIGNED NOT NULL,
        raison_sociale VARCHAR(255) NOT NULL DEFAULT '',
        adresse VARCHAR(255) NOT NULL DEFAULT '',
        telephone VARCHAR(80) NOT NULL DEFAULT '',
        email VARCHAR(150) NOT NULL DEFAULT '',
        identifiant_fiscal VARCHAR(150) NOT NULL DEFAULT '',
        devise VARCHAR(20) NOT NULL DEFAULT 'GNF',
        taux_tva DECIMAL(5,2) NOT NULL DEFAULT 18.00,
        compte_vente VARCHAR(12) NOT NULL DEFAULT '7011',
        compte_achat VARCHAR(12) NOT NULL DEFAULT '6011',
        compte_tva_collectee VARCHAR(12) NOT NULL DEFAULT '4431',
        compte_tva_deductible VARCHAR(12) NOT NULL DEFAULT '4452',
        mentions TEXT NULL,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec('INSERT IGNORE INTO facturation_parametres (id) VALUES (1)');
    // Monnaie : franc guinéen (les anciens paramètres en FCFA sont convertis).
    $pdo->exec("UPDATE facturation_parametres SET devise = 'GNF' WHERE devise IN ('FCFA', 'F CFA', 'XOF')");

    $pdo->exec("CREATE TABLE IF NOT EXISTS documents_commerciaux (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        domaine VARCHAR(10) NOT NULL,
        type_document VARCHAR(20) NOT NULL,
        numero VARCHAR(30) NOT NULL,
        date_document DATE NOT NULL,
        date_echeance DATE NULL,
        tiers_id INT UNSIGNED NULL,
        tiers_compte VARCHAR(50) NOT NULL DEFAULT '',
        tiers_intitule VARCHAR(255) NOT NULL DEFAULT '',
        reference VARCHAR(100) NOT NULL DEFAULT '',
        statut VARCHAR(20) NOT NULL DEFAULT 'brouillon',
        document_origine_id INT UNSIGNED NULL,
        total_ht DECIMAL(15,2) NOT NULL DEFAULT 0,
        total_tva DECIMAL(15,2) NOT NULL DEFAULT 0,
        total_ttc DECIMAL(15,2) NOT NULL DEFAULT 0,
        piece_comptable INT NULL,
        stock_mouvemente TINYINT(1) NOT NULL DEFAULT 0,
        notes TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_documents_commerciaux_numero (numero),
        KEY idx_documents_commerciaux_domaine (domaine, type_document, date_document),
        KEY idx_documents_commerciaux_origine (document_origine_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS documents_commerciaux_lignes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        document_id INT UNSIGNED NOT NULL,
        position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        article_id INT UNSIGNED NULL,
        designation VARCHAR(255) NOT NULL DEFAULT '',
        quantite DECIMAL(12,2) NOT NULL DEFAULT 0,
        prix_unitaire DECIMAL(15,2) NOT NULL DEFAULT 0,
        remise DECIMAL(5,2) NOT NULL DEFAULT 0,
        taux_tva DECIMAL(5,2) NOT NULL DEFAULT 0,
        montant_ht DECIMAL(15,2) NOT NULL DEFAULT 0,
        compte VARCHAR(12) NOT NULL DEFAULT '',
        PRIMARY KEY (id),
        KEY idx_documents_lignes_document (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Case « Mettre à jour la gestion des stocks » : choisie document par document.
    $colonne = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents_commerciaux' AND COLUMN_NAME = 'lier_stock'")->fetchColumn();
    if ($colonne === 0) {
        $pdo->exec('ALTER TABLE documents_commerciaux ADD COLUMN lier_stock TINYINT(1) NOT NULL DEFAULT 1 AFTER stock_mouvemente');
        // Les avoirs existants ne touchaient pas au stock : on garde ce comportement pour eux.
        $pdo->exec("UPDATE documents_commerciaux SET lier_stock = 0 WHERE type_document = 'avoir'");
    }

    // Règlements des factures et avoirs (comme Sage) : chacun génère une pièce en journal de trésorerie.
    $pdo->exec("CREATE TABLE IF NOT EXISTS documents_reglements (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        document_id INT UNSIGNED NOT NULL,
        date_reglement DATE NOT NULL,
        montant DECIMAL(15,2) NOT NULL,
        compte_tresorerie VARCHAR(12) NOT NULL,
        journal VARCHAR(100) NOT NULL,
        piece INT NOT NULL,
        cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        cree_par VARCHAR(150) NOT NULL DEFAULT '',
        KEY idx_reglements_document (document_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    return $pdo;
}

function factParametres(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM facturation_parametres WHERE id = 1')->fetch() ?: [];
}

function factLibelleType(string $domaine, string $type): string
{
    return FACT_TYPES[$domaine][$type][1] ?? ucfirst($type);
}

function factTypeValide(string $domaine, string $type): bool
{
    return isset(FACT_TYPES[$domaine][$type]);
}

function factNombre($valeur): float
{
    $texte = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) $valeur));
    return is_numeric($texte) ? (float) $texte : 0.0;
}

function factMontant($valeur): string
{
    return montantFormate((float) $valeur);
}

function factQuantite($valeur): string
{
    $texte = number_format((float) $valeur, 2, ',', ' ');
    return preg_replace('/,00$/', '', $texte);
}

function factEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function factDate($date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $date, 0, 10));
    return $objet ? $objet->format('d/m/Y') : '';
}

/** Numéro suivant pour un type de document : préfixe + année + compteur (ex. FA2026-0001). */
function factNumeroSuivant(PDO $pdo, string $domaine, string $type, string $dateDocument): string
{
    $prefixe = FACT_TYPES[$domaine][$type][0] . substr($dateDocument, 0, 4) . '-';
    $requete = $pdo->prepare('SELECT numero FROM documents_commerciaux WHERE numero LIKE :prefixe ORDER BY numero DESC LIMIT 1');
    $requete->execute([':prefixe' => $prefixe . '%']);
    $dernier = (string) $requete->fetchColumn();
    $compteur = $dernier !== '' ? (int) substr($dernier, strlen($prefixe)) + 1 : 1;
    return $prefixe . str_pad((string) $compteur, 4, '0', STR_PAD_LEFT);
}

/** Calcule les totaux d'une liste de lignes : HT, TVA par taux, TTC. */
function factCalculerTotaux(array $lignes): array
{
    $totalHt = 0.0;
    $basesTva = [];
    foreach ($lignes as $ligne) {
        $montantHt = (float) $ligne['montant_ht'];
        $totalHt += $montantHt;
        $taux = number_format((float) $ligne['taux_tva'], 2, '.', '');
        $basesTva[$taux] = ($basesTva[$taux] ?? 0.0) + $montantHt;
    }
    ksort($basesTva);

    $detailTva = [];
    $totalTva = 0.0;
    foreach ($basesTva as $taux => $base) {
        $montantTva = round($base * (float) $taux / 100, 2);
        $detailTva[$taux] = ['base' => round($base, 2), 'tva' => $montantTva];
        $totalTva += $montantTva;
    }

    return [
        'ht' => round($totalHt, 2),
        'tva' => round($totalTva, 2),
        'ttc' => round($totalHt + $totalTva, 2),
        'detail_tva' => $detailTva,
    ];
}

function factChargerDocument(PDO $pdo, int $id): ?array
{
    $requete = $pdo->prepare('SELECT * FROM documents_commerciaux WHERE id = :id');
    $requete->execute([':id' => $id]);
    $document = $requete->fetch();
    if (!$document) {
        return null;
    }
    $requete = $pdo->prepare('SELECT * FROM documents_commerciaux_lignes WHERE document_id = :id ORDER BY position, id');
    $requete->execute([':id' => $id]);
    $document['lignes'] = $requete->fetchAll();
    return $document;
}

/**
 * Effet d'un document sur le stock à sa validation : 'sortie', 'entree' ou '' (aucun).
 * - bon de livraison / réception : toujours concerné ;
 * - facture : concernée si elle n'est pas issue d'un bon de livraison / réception (déjà mouvementé) ;
 * - avoir : retour de marchandise (vente → entrée, achat → sortie) ;
 * - devis, commande : jamais.
 * Le mouvement n'a lieu que si la case « lier au stock » du document est cochée.
 */
function factSensStock(PDO $pdo, array $document): string
{
    $vente = $document['domaine'] === 'vente';
    switch ($document['type_document']) {
        case 'livraison':
            return $vente ? 'sortie' : 'entree';
        case 'facture':
            return factIssuDuneLivraison($pdo, $document) ? '' : ($vente ? 'sortie' : 'entree');
        case 'avoir':
            return $vente ? 'entree' : 'sortie';
    }
    return '';
}

/** Vrai si le document, ou un document dont il est issu, est un bon de livraison / réception. */
// Intitulé d'un compte général imputable du plan comptable (null s'il n'existe pas ou n'est pas imputable).
function factLibelleCompteGeneral(PDO $pdo, string $code): ?string
{
    if (!preg_match('/^[0-9]{2,12}$/', $code)) {
        return null;
    }
    $requete = $pdo->prepare('SELECT libelle FROM comptes_syscohada8
        WHERE TRIM(code) = :code AND compte_mouvement = 1 AND libelle IS NOT NULL LIMIT 1');
    $requete->execute([':code' => $code]);
    $libelle = $requete->fetchColumn();
    return $libelle === false ? null : trim((string) $libelle);
}

/**
 * État des règlements d'une facture ou d'un avoir comptabilisé sur un tiers, calculé sur les écritures réelles
 * (une écriture modifiée ou supprimée dans la Saisie du journal est prise en compte).
 * Renvoie null si le document n'est pas réglable (pas de tiers, pas comptabilisé, écriture introuvable).
 */
function factEtatReglement(PDO $pdo, array $document): ?array
{
    if (!in_array($document['type_document'], ['facture', 'avoir'], true) || empty($document['tiers_id'])
        || empty($document['piece_comptable'])) {
        return null;
    }
    $journalDocument = $document['domaine'] === 'vente' ? 'Vente' : 'Achats';
    $requete = $pdo->prepare("SELECT id, compte, COALESCE(debit, 0) + COALESCE(credit, 0) AS montant FROM comptes_syscohada8
        WHERE piece = :piece AND TRIM(type_journal) = :journal AND date IS NOT NULL AND compte_collectif_tiers IS NOT NULL
        ORDER BY id LIMIT 1");
    $requete->execute([':piece' => (int) $document['piece_comptable'], ':journal' => $journalDocument]);
    $ligneTiers = $requete->fetch(PDO::FETCH_ASSOC);
    if (!$ligneTiers) {
        return null;
    }
    $compteTiers = (int) $ligneTiers['compte'];

    $requete = $pdo->prepare('SELECT * FROM documents_reglements WHERE document_id = :id ORDER BY date_reglement, id');
    $requete->execute([':id' => (int) $document['id']]);
    $reglements = $requete->fetchAll(PDO::FETCH_ASSOC);
    $montantEcriture = $pdo->prepare('SELECT COUNT(*) AS nb, COALESCE(SUM(COALESCE(debit, 0) + COALESCE(credit, 0)), 0) AS montant
        FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal AND compte = :compte AND date IS NOT NULL');
    $regle = 0;
    foreach ($reglements as &$reglement) {
        $montantEcriture->execute([':piece' => (int) $reglement['piece'], ':journal' => $reglement['journal'], ':compte' => $compteTiers]);
        $ecriture = $montantEcriture->fetch(PDO::FETCH_ASSOC);
        $reglement['ecriture_presente'] = (int) $ecriture['nb'] > 0;
        $reglement['montant_ecriture'] = (float) $ecriture['montant'];
        $regle = montantArrondi($regle + $reglement['montant_ecriture']);
    }
    unset($reglement);

    return [
        'compte_tiers' => $compteTiers,
        'ligne_facture' => (int) $ligneTiers['id'],
        'montant' => (float) $ligneTiers['montant'],
        'regle' => montantArrondi($regle),
        'reste' => montantArrondi((float) $ligneTiers['montant'] - $regle),
        'reglements' => $reglements,
    ];
}

/** Vrai si le document est noté comptabilisé mais que son écriture n'existe plus (supprimée en comptabilité). */
function factEcritureAbsente(PDO $pdo, array $document): bool
{
    if (empty($document['piece_comptable'])) {
        return false;
    }
    $requete = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal AND date IS NOT NULL');
    $requete->execute([':piece' => (int) $document['piece_comptable'], ':journal' => $document['domaine'] === 'vente' ? 'Vente' : 'Achats']);
    return (int) $requete->fetchColumn() === 0;
}

/** Lettre la facture et ses règlements quand elle est entièrement réglée (lignes non encore lettrées). */
function factLettrerSiSolde(PDO $pdo, array $document, string $utilisateur): ?string
{
    $etat = factEtatReglement($pdo, $document);
    if ($etat === null || $etat['reste'] !== 0 || $etat['reglements'] === []) {
        return null;
    }
    if (!lettrageTableExiste($pdo)) {
        return null; // la table est créée hors transaction par l'appelant (assurerLettrages)
    }
    $ids = [$etat['ligne_facture']];
    $lignes = $pdo->prepare('SELECT id FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal AND compte = :compte');
    foreach ($etat['reglements'] as $reglement) {
        $lignes->execute([':piece' => (int) $reglement['piece'], ':journal' => $reglement['journal'], ':compte' => $etat['compte_tiers']]);
        foreach ($lignes->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[] = (int) $id;
        }
    }
    $marqueurs = implode(',', array_fill(0, count($ids), '?'));
    $dejaLettrees = $pdo->prepare("SELECT COUNT(*) FROM lettrages WHERE ligne_id IN ($marqueurs)");
    $dejaLettrees->execute($ids);
    if ((int) $dejaLettrees->fetchColumn() > 0) {
        return null; // déjà lettré (à la main ou automatiquement) : on n'y touche pas
    }
    $lettre = prochaineLettre($pdo, $etat['compte_tiers']);
    $insertion = $pdo->prepare("INSERT INTO lettrages (ligne_id, compte, lettre, mode, lettre_le, lettre_par)
        VALUES (:id, :compte, :lettre, 'automatique', NOW(), :par)");
    foreach ($ids as $id) {
        $insertion->execute([':id' => $id, ':compte' => $etat['compte_tiers'], ':lettre' => $lettre, ':par' => $utilisateur]);
    }
    return $lettre;
}

// Document dont la contrepartie est un compte général (caisse, banque…) au lieu d'un tiers.
function factContrepartieCompte(array $document): bool
{
    return empty($document['tiers_id']) && trim((string) ($document['tiers_compte'] ?? '')) !== '';
}

function factIssuDuneLivraison(PDO $pdo, array $document): bool
{
    $origine = (int) ($document['document_origine_id'] ?? 0);
    $garde = 0;
    while ($origine > 0 && $garde++ < 20) {
        $requete = $pdo->prepare('SELECT type_document, document_origine_id FROM documents_commerciaux WHERE id = :id');
        $requete->execute([':id' => $origine]);
        $parent = $requete->fetch();
        if (!$parent) {
            return false;
        }
        if ($parent['type_document'] === 'livraison') {
            return true;
        }
        $origine = (int) $parent['document_origine_id'];
    }
    return false;
}
