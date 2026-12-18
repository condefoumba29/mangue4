<?php
// Journal d'audit : consultation de toutes les actions enregistrées (connexions, ajouts,
// modifications et suppressions de données avec valeurs avant/après, clôtures, exports).
// Le journal est en ajout seul (voir audit.php) : rien ne peut y être modifié ni supprimé.
require_once __DIR__ . '/auth_guard.php';

const AUDIT_PAR_PAGE = 100;

const AUDIT_CATEGORIES = [
    '' => 'Toutes les actions',
    'connexions' => 'Connexions et déconnexions',
    'ecritures' => 'Écritures comptables',
    'facturation' => 'Facturation et règlements',
    'plan' => 'Plan comptable et tiers',
    'exercices' => 'Exercices et clôtures',
    'utilisateurs' => 'Utilisateurs',
    'exports' => 'Exports',
    'autres' => 'Autres données (stock, immobilisations, analytique…)',
];

const AUDIT_LIBELLES_TABLES = [
    'comptes_syscohada8' => 'Écriture comptable',
    'comptes_syscohada' => 'Plan comptable',
    'plan_tiers' => 'Tiers',
    'documents_commerciaux' => 'Document commercial',
    'documents_commerciaux_lignes' => 'Ligne de document',
    'documents_reglements' => 'Règlement',
    'declarations_tva' => 'Déclaration de TVA',
    'exercices_comptables' => 'Clôture d’exercice',
    'exercices_periodes' => 'Exercice',
    'clotures_journaux' => 'Clôture de journal',
    'utilisateurs_application' => 'Utilisateur',
    'immobilisations' => 'Immobilisation',
    'amortissement_dotations' => 'Dotation aux amortissements',
    'lettrages' => 'Lettrage',
    'rapprochements_bancaires' => 'Rapprochement bancaire',
    'rapprochement_pointages' => 'Pointage bancaire',
    'regularisation_documents' => 'Régularisation',
    'regularisation_lignes' => 'Ligne de régularisation',
    'stock_articles' => 'Article',
    'stock_mouvements' => 'Mouvement de stock',
    'budget_compte' => 'Budget',
    'axes_analytiques' => 'Axe analytique',
    'sections_analytiques' => 'Section analytique',
    'ecritures_analytique' => 'Écriture analytique',
    'ventilations_analytiques' => 'Ventilation analytique',
    'gestion_analytique' => 'Analytique',
    'entite_identification' => 'Identification de l’entité',
    'facturation_parametres' => 'Paramètres de facturation',
];

const AUDIT_LIBELLES_COLONNES = [
    'date' => 'Date', 'compte' => 'Compte', 'intitule_compte' => 'Intitulé', 'libelle_piece' => 'Libellé',
    'piece' => 'Pièce', 'debit' => 'Débit', 'credit' => 'Crédit', 'type_journal' => 'Journal',
    'code_journal' => 'Code journal', 'annee' => 'Année', 'mois' => 'Mois', 'code' => 'Code', 'libelle' => 'Libellé',
    'numero_tiers' => 'N° tiers', 'intitule' => 'Intitulé', 'compte_collectif' => 'Compte collectif',
    'compte_collectif_tiers' => 'Compte collectif', 'type_tiers' => 'Type', 'statut' => 'Statut', 'numero' => 'Numéro',
    'nom' => 'Nom', 'email' => 'E-mail', 'mot_de_passe' => 'Mot de passe', 'exercice' => 'Exercice',
    'date_debut' => 'Début', 'date_fin' => 'Fin', 'montant' => 'Montant', 'total_ht' => 'Total HT',
    'total_tva' => 'TVA', 'total_ttc' => 'Total TTC', 'piece_comptable' => 'Pièce comptable', 'tiers_java' => 'Tiers',
];

// Colonnes techniques masquées dans le résumé (toujours visibles dans « tout voir »).
const AUDIT_COLONNES_TECHNIQUES = ['id', 'created_at', 'updated_at', 'exo_annee', 'exo_mois', 'exo_jour',
    'fichier_annee', 'fichier_mois', 'fichier_jour', 'exercice8', 'piece_java8', 'tiers_java4', 'sous_comptes'];

function echapperAudit($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function libelleEvenementAudit(string $evenement, ?string $table, ?string $operation): string
{
    if ($table !== null && $table !== '' && $operation !== null && $operation !== '') {
        $objet = AUDIT_LIBELLES_TABLES[$table] ?? $table;
        return $objet . ' — ' . (['AJOUT' => 'ajout', 'MODIFICATION' => 'modification', 'SUPPRESSION' => 'suppression'][$operation] ?? strtolower($operation));
    }
    return match ($evenement) {
        'CONNEXION' => 'Connexion',
        'CONNEXION_ECHEC' => 'Échec de connexion',
        'CONNEXION_BLOQUEE' => 'Connexion bloquée',
        'DECONNEXION' => 'Déconnexion',
        'INSCRIPTION' => 'Inscription',
        'EXPORT_CSV' => 'Export CSV',
        'EXPORT_ECRITURES' => 'Export des écritures',
        'CLOTURE_EXERCICE' => 'Clôture d’exercice',
        'TENTATIVE_SUPPRESSION_EXERCICE_CLOTURE' => 'Suppression de clôture bloquée',
        'TENTATIVE_MODIFICATION_ECRITURE_CLOTURE' => 'Modification bloquée (exercice clos)',
        'TENTATIVE_SUPPRESSION_ECRITURE_CLOTURE' => 'Suppression bloquée (exercice clos)',
        default => ucfirst(strtolower(str_replace('_', ' ', $evenement))),
    };
}

function classeEvenementAudit(string $evenement, ?string $operation): string
{
    if ($operation === 'AJOUT') return 'ajout';
    if ($operation === 'MODIFICATION') return 'modif';
    if ($operation === 'SUPPRESSION') return 'suppr';
    if (str_starts_with($evenement, 'TENTATIVE') || $evenement === 'CONNEXION_ECHEC' || $evenement === 'CONNEXION_BLOQUEE') return 'alerte';
    if ($evenement === 'CONNEXION' || $evenement === 'DECONNEXION' || $evenement === 'INSCRIPTION') return 'connexion';
    return '';
}

function libelleColonneAudit(string $colonne): string
{
    return AUDIT_LIBELLES_COLONNES[$colonne] ?? ucfirst(str_replace('_', ' ', $colonne));
}

function valeurAudit(string $colonne, $valeur): string
{
    if ($valeur === null || $valeur === '') {
        return '—';
    }
    if (is_bool($valeur)) {
        return $valeur ? 'oui' : 'non';
    }
    if (is_array($valeur)) {
        return json_encode($valeur, JSON_UNESCAPED_UNICODE);
    }
    $texte = (string) $valeur;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}(:\d{2})?)?(\.0+)?$/', $texte, $m)) {
        return $m[3] . '/' . $m[2] . '/' . $m[1] . ($m[4] ?? '');
    }
    if (preg_match('/(debit|credit|montant|total|solde|prix|valeur)/', $colonne) && is_numeric($texte)) {
        return montantDebitCreditAffichage((float) $texte);
    }
    return mb_strlen($texte) > 120 ? mb_substr($texte, 0, 117) . '…' : $texte;
}

/** Résumé lisible d'une ligne de données : champs utiles non vides. */
function resumeLigneAudit(array $ligne, int $max = 8): array
{
    $resume = [];
    foreach ($ligne as $colonne => $valeur) {
        if (in_array($colonne, AUDIT_COLONNES_TECHNIQUES, true) || $valeur === null || $valeur === '' || $valeur === 0 || $valeur === '0') {
            continue;
        }
        $resume[$colonne] = $valeur;
        if (count($resume) >= $max) {
            break;
        }
    }
    return $resume;
}

function ordonnerColonnesAudit(array $ligne): array
{
    $ordre = array_flip(array_keys(AUDIT_LIBELLES_COLONNES));
    uksort($ligne, static fn($a, $b) => ($ordre[$a] ?? 999) <=> ($ordre[$b] ?? 999) ?: strcmp($a, $b));
    return $ligne;
}

function dateAudit(?string $valeur): ?string
{
    if ($valeur === null || $valeur === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $valeur);
    return $date && $date->format('Y-m-d') === $valeur ? $valeur : null;
}

$filtres = [
    'du' => dateAudit($_GET['du'] ?? null),
    'au' => dateAudit($_GET['au'] ?? null),
    'categorie' => array_key_exists((string) ($_GET['categorie'] ?? ''), AUDIT_CATEGORIES) ? (string) ($_GET['categorie'] ?? '') : '',
    'operation' => in_array($_GET['operation'] ?? '', ['AJOUT', 'MODIFICATION', 'SUPPRESSION'], true) ? (string) $_GET['operation'] : '',
    'utilisateur' => trim((string) ($_GET['utilisateur'] ?? '')),
    'piece' => (int) ($_GET['piece'] ?? 0),
    'recherche' => mb_substr(trim((string) ($_GET['recherche'] ?? '')), 0, 100),
];
$pageCourante = max(1, (int) ($_GET['page'] ?? 1));

$declencheursAudit = -1;
$pdo = null;
$evenements = [];
$utilisateurs = [];
$total = 0;
$erreur = '';

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    auditCreerTable($pdo);
    $declencheursAudit = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers
        WHERE trigger_schema = DATABASE() AND trigger_name LIKE 'audit\\_%'")->fetchColumn();

    $conditions = [];
    $params = [];
    if ($filtres['du'] !== null) {
        $conditions[] = 'created_at >= :du';
        $params[':du'] = $filtres['du'] . ' 00:00:00';
    }
    if ($filtres['au'] !== null) {
        $conditions[] = 'created_at <= :au';
        $params[':au'] = $filtres['au'] . ' 23:59:59';
    }
    $categories = [
        'connexions' => "evenement IN ('CONNEXION', 'CONNEXION_ECHEC', 'CONNEXION_BLOQUEE', 'DECONNEXION', 'INSCRIPTION')",
        'ecritures' => "(table_cible = 'comptes_syscohada8' OR evenement LIKE 'TENTATIVE_%ECRITURE%')",
        'facturation' => "table_cible IN ('documents_commerciaux', 'documents_commerciaux_lignes', 'documents_reglements', 'facturation_parametres')",
        'plan' => "table_cible IN ('comptes_syscohada', 'plan_tiers')",
        'exercices' => "(table_cible IN ('exercices_comptables', 'exercices_periodes', 'clotures_journaux', 'declarations_tva')
                         OR evenement IN ('CLOTURE_EXERCICE', 'TENTATIVE_SUPPRESSION_EXERCICE_CLOTURE') OR evenement LIKE '%CLOTURE_JOURNAL%')",
        'utilisateurs' => "table_cible = 'utilisateurs_application'",
        'exports' => "evenement LIKE 'EXPORT%'",
        'autres' => "table_cible IN ('immobilisations', 'amortissement_dotations', 'lettrages', 'rapprochements_bancaires',
                     'rapprochement_pointages', 'regularisation_documents', 'regularisation_lignes', 'stock_articles',
                     'stock_mouvements', 'budget_compte', 'axes_analytiques', 'sections_analytiques', 'ecritures_analytique',
                     'ventilations_analytiques', 'gestion_analytique', 'entite_identification')",
    ];
    if ($filtres['categorie'] !== '') {
        $conditions[] = $categories[$filtres['categorie']];
    }
    if ($filtres['operation'] !== '') {
        $conditions[] = 'operation = :operation';
        $params[':operation'] = $filtres['operation'];
    }
    if ($filtres['utilisateur'] !== '') {
        $conditions[] = 'utilisateur_nom = :utilisateur';
        $params[':utilisateur'] = $filtres['utilisateur'];
    }
    if ($filtres['piece'] > 0) {
        $conditions[] = 'piece = :piece';
        $params[':piece'] = $filtres['piece'];
    }
    if ($filtres['recherche'] !== '') {
        $conditions[] = '(detail LIKE :r1 OR avant LIKE :r2 OR apres LIKE :r3 OR utilisateur_nom LIKE :r4 OR adresse_ip LIKE :r5)';
        $motif = '%' . addcslashes($filtres['recherche'], '%_\\') . '%';
        foreach (['r1', 'r2', 'r3', 'r4', 'r5'] as $nom) {
            $params[':' . $nom] = $motif;
        }
    }
    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';

    $compter = $pdo->prepare('SELECT COUNT(*) FROM journal_audit' . $where);
    $compter->execute($params);
    $total = (int) $compter->fetchColumn();
    $pages = max(1, (int) ceil($total / AUDIT_PAR_PAGE));
    $pageCourante = min($pageCourante, $pages);

    $requete = $pdo->prepare('SELECT id, evenement, utilisateur_id, utilisateur_nom, exercice, piece, ancien_type, ancien_compte,
            detail, adresse_ip, page, table_cible, operation, cle_ligne, avant, apres, created_at
        FROM journal_audit' . $where . ' ORDER BY created_at DESC, id DESC LIMIT ' . AUDIT_PAR_PAGE . ' OFFSET ' . (($pageCourante - 1) * AUDIT_PAR_PAGE));
    $requete->execute($params);
    $evenements = $requete->fetchAll();

    $utilisateurs = $pdo->query("SELECT DISTINCT utilisateur_nom FROM journal_audit
        WHERE utilisateur_nom IS NOT NULL AND utilisateur_nom <> '' ORDER BY utilisateur_nom")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $exception) {
    error_log('Journal d’audit : ' . $exception->getMessage());
    $erreur = 'Impossible de charger le journal d’audit.';
    $pages = 1;
}

$lienPage = static function (int $numero) use ($filtres): string {
    return 'journal_audit.php?' . http_build_query(array_filter($filtres + ['page' => $numero], static fn($v) => $v !== null && $v !== '' && $v !== 0));
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Journal d’audit</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
        .audit-layout { width: min(1400px, calc(100% - 32px)); margin: 28px auto 56px; }
        .audit-panel { padding: 22px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
        .audit-panel h1 { margin: 0 0 6px; font-size: 26px; }
        .audit-intro { margin: 0 0 18px; color: #555; line-height: 1.5; font-size: 14px; }
        .audit-filters { display: flex; flex-wrap: wrap; gap: 10px 12px; align-items: end; margin-bottom: 14px; padding: 12px; background: #fff; border: 1px solid #ddd; border-radius: 5px; }
        .audit-filters label { display: grid; gap: 5px; font-weight: 600; font-size: 13px; }
        .audit-filters select, .audit-filters input { min-height: 36px; padding: 5px 8px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font-size: 14px; }
        .audit-filters input[name="piece"] { width: 90px; }
        .audit-filters button, .audit-filters a.bouton { min-height: 38px; padding: 7px 14px; border: 0; border-radius: 4px; background: #686868; color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
        .audit-filters a.bouton { background: #fff; color: #444; border: 1px solid #bbb; }
        .audit-alert { padding: 10px 12px; border: 1px solid #d8b1b1; background: #f8eaea; color: #702020; }
        .audit-compte { margin: 0 0 8px; font-size: 14px; color: #444; }
        .audit-table-wrap { overflow-x: auto; }
        .audit-table { width: 100%; border-collapse: collapse; background: #fff; }
        .audit-table th, .audit-table td { padding: 9px 10px; border: 1px solid #d4d4d4; text-align: left; vertical-align: top; font-size: 14px; }
        .audit-table th { background: #d8d8d8; white-space: nowrap; }
        .audit-quand { white-space: nowrap; }
        .audit-qui small, .audit-objet small { display: block; color: #777; font-size: 12px; margin-top: 3px; }
        .audit-badge { display: inline-block; padding: 4px 8px; border: 1px solid #bbb; border-radius: 12px; background: #efefef; font-size: 13px; }
        .audit-badge.ajout { background: #e7f5ea; border-color: #9fd1aa; color: #1d5e2b; }
        .audit-badge.modif { background: #fdf0e3; border-color: #f2b77a; color: #8a4300; }
        .audit-badge.suppr { background: #f8e3e3; border-color: #e0a2a2; color: #8a1c1c; }
        .audit-badge.alerte { background: #8a1c1c; border-color: #8a1c1c; color: #fff; }
        .audit-badge.connexion { background: #e6eef8; border-color: #a7bfdf; color: #1f4470; }
        .audit-detail { min-width: 320px; }
        .audit-detail ul { margin: 0; padding: 0; list-style: none; }
        .audit-detail li { margin: 0 0 3px; }
        .audit-detail .champ { color: #666; }
        .audit-detail .ancien { color: #8a1c1c; text-decoration: line-through; }
        .audit-detail .nouveau { color: #1d5e2b; font-weight: 600; }
        .audit-detail details { margin-top: 5px; font-size: 12px; color: #555; }
        .audit-detail summary { cursor: pointer; color: #a14d00; }
        .audit-detail pre { margin: 5px 0 0; white-space: pre-wrap; word-break: break-word; font-size: 12px; }
        .audit-pages { display: flex; gap: 6px; align-items: center; margin-top: 12px; font-size: 14px; flex-wrap: wrap; }
        .audit-pages a, .audit-pages span { padding: 6px 11px; border: 1px solid #bbb; border-radius: 4px; background: #fff; color: #333; text-decoration: none; }
        .audit-pages span.actuelle { background: #686868; color: #fff; border-color: #686868; }
        @media (max-width: 700px) {
            .audit-layout { width: calc(100% - 20px); margin-top: 16px; }
            .audit-panel { padding: 15px; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <main class="audit-layout">
        <section class="audit-panel">
            <h1>Journal d’audit</h1>
            <p class="audit-intro">
                Toutes les actions sont enregistrées automatiquement : connexions, ajouts, modifications et suppressions
                (écritures, factures, tiers, plan comptable, exercices, utilisateurs…) avec les valeurs avant et après,
                clôtures et exports. Le journal est en ajout seul : aucune ligne ne peut être modifiée ni supprimée.
            </p>

            <form class="audit-filters" method="get" action="journal_audit.php">
                <label>Du <input type="date" name="du" value="<?php echo echapperAudit($filtres['du'] ?? ''); ?>"></label>
                <label>Au <input type="date" name="au" value="<?php echo echapperAudit($filtres['au'] ?? ''); ?>"></label>
                <label>Catégorie
                    <select name="categorie">
                        <?php foreach (AUDIT_CATEGORIES as $cle => $libelle): ?>
                            <option value="<?php echo echapperAudit($cle); ?>" <?php echo $filtres['categorie'] === $cle ? 'selected' : ''; ?>><?php echo echapperAudit($libelle); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Opération
                    <select name="operation">
                        <option value="">Toutes</option>
                        <?php foreach (['AJOUT' => 'Ajout', 'MODIFICATION' => 'Modification', 'SUPPRESSION' => 'Suppression'] as $cle => $libelle): ?>
                            <option value="<?php echo $cle; ?>" <?php echo $filtres['operation'] === $cle ? 'selected' : ''; ?>><?php echo $libelle; ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Utilisateur
                    <select name="utilisateur">
                        <option value="">Tous</option>
                        <?php foreach ($utilisateurs as $nom): ?>
                            <option value="<?php echo echapperAudit($nom); ?>" <?php echo $filtres['utilisateur'] === $nom ? 'selected' : ''; ?>><?php echo echapperAudit($nom); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>N° pièce <input type="number" name="piece" min="1" value="<?php echo $filtres['piece'] > 0 ? (int) $filtres['piece'] : ''; ?>"></label>
                <label>Rechercher <input type="search" name="recherche" value="<?php echo echapperAudit($filtres['recherche']); ?>" placeholder="compte, libellé, e-mail…"></label>
                <button type="submit">Filtrer</button>
                <a class="bouton" href="journal_audit.php">Réinitialiser</a>
            </form>

            <?php if ($erreur === '' && $declencheursAudit === 0): ?>
                <div class="audit-alert" style="margin-bottom:12px">L’enregistrement automatique des modifications n’est pas actif sur ce serveur (déclencheurs d’audit absents) : vérifiez les droits de l’utilisateur de la base (privilège TRIGGER).</div>
            <?php endif; ?>
            <?php if ($erreur !== ''): ?>
                <div class="audit-alert"><?php echo echapperAudit($erreur); ?></div>
            <?php elseif ($evenements === []): ?>
                <p>Aucune action enregistrée pour ces critères.</p>
            <?php else: ?>
                <p class="audit-compte"><?php echo $total; ?> action(s) — page <?php echo $pageCourante; ?> sur <?php echo $pages; ?></p>
                <div class="audit-table-wrap">
                    <table class="audit-table">
                        <thead>
                            <tr>
                                <th>Date et heure</th>
                                <th>Utilisateur</th>
                                <th>Action</th>
                                <th>Objet</th>
                                <th>Détail</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($evenements as $evenement):
                                $operation = $evenement['operation'] ?? null;
                                $avant = $evenement['avant'] !== null ? (json_decode((string) $evenement['avant'], true) ?: []) : [];
                                $apres = $evenement['apres'] !== null ? (json_decode((string) $evenement['apres'], true) ?: []) : [];
                                $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) $evenement['created_at']);
                                ?>
                                <tr>
                                    <td class="audit-quand"><?php echo echapperAudit($date ? $date->format('d/m/Y H:i:s') : $evenement['created_at']); ?></td>
                                    <td class="audit-qui">
                                        <?php echo echapperAudit($evenement['utilisateur_nom'] ?: ($evenement['utilisateur_id'] ? 'Utilisateur ' . $evenement['utilisateur_id'] : 'Système')); ?>
                                        <small><?php echo echapperAudit(trim(($evenement['adresse_ip'] ?: '') . ($evenement['page'] ? ' · ' . $evenement['page'] : ''), ' ·')); ?></small>
                                    </td>
                                    <td><span class="audit-badge <?php echo classeEvenementAudit((string) $evenement['evenement'], $operation); ?>"><?php echo echapperAudit(libelleEvenementAudit((string) $evenement['evenement'], $evenement['table_cible'], $operation)); ?></span></td>
                                    <td class="audit-objet">
                                        <?php
                                        $objet = [];
                                        if ($evenement['piece'] !== null) $objet[] = 'Pièce ' . (int) $evenement['piece'];
                                        if ($evenement['exercice'] !== null) $objet[] = 'Exercice ' . (int) $evenement['exercice'];
                                        if (!empty($evenement['ancien_compte'])) $objet[] = 'Compte ' . $evenement['ancien_compte'];
                                        echo echapperAudit($objet ? implode(' · ', $objet) : '—');
                                        if (!empty($evenement['table_cible'])): ?>
                                            <small><?php echo echapperAudit($evenement['table_cible'] . ($evenement['cle_ligne'] !== null ? ' #' . $evenement['cle_ligne'] : '')); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="audit-detail">
                                        <?php if ($operation === 'MODIFICATION'): ?>
                                            <ul>
                                                <?php foreach (ordonnerColonnesAudit($apres) as $colonne => $nouveau):
                                                    $ancien = $avant[$colonne] ?? null;
                                                    if ($ancien === $nouveau || (string) json_encode($ancien) === (string) json_encode($nouveau)) continue; ?>
                                                    <li><span class="champ"><?php echo echapperAudit(libelleColonneAudit($colonne)); ?> :</span>
                                                        <span class="ancien"><?php echo echapperAudit(valeurAudit($colonne, $ancien)); ?></span> →
                                                        <span class="nouveau"><?php echo echapperAudit(valeurAudit($colonne, $nouveau)); ?></span></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php elseif ($operation === 'AJOUT' || $operation === 'SUPPRESSION'):
                                            $ligne = ordonnerColonnesAudit($operation === 'AJOUT' ? $apres : $avant); ?>
                                            <ul>
                                                <?php foreach (resumeLigneAudit($ligne) as $colonne => $valeur): ?>
                                                    <li><span class="champ"><?php echo echapperAudit(libelleColonneAudit($colonne)); ?> :</span> <?php echo echapperAudit(valeurAudit($colonne, $valeur)); ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                            <details class="pas-export"><summary>Tout voir</summary><pre><?php
                                                foreach ($ligne as $colonne => $valeur) {
                                                    echo echapperAudit(libelleColonneAudit($colonne) . ' : ' . valeurAudit($colonne, $valeur)) . "\n";
                                                } ?></pre></details>
                                        <?php else: ?>
                                            <?php echo echapperAudit($evenement['detail'] ?? ''); ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pages > 1): ?>
                    <nav class="audit-pages" aria-label="Pages">
                        <?php if ($pageCourante > 1): ?><a href="<?php echo echapperAudit($lienPage($pageCourante - 1)); ?>">‹ Précédente</a><?php endif; ?>
                        <?php for ($p = max(1, $pageCourante - 3); $p <= min($pages, $pageCourante + 3); $p++): ?>
                            <?php if ($p === $pageCourante): ?><span class="actuelle"><?php echo $p; ?></span>
                            <?php else: ?><a href="<?php echo echapperAudit($lienPage($p)); ?>"><?php echo $p; ?></a><?php endif; ?>
                        <?php endfor; ?>
                        <?php if ($pageCourante < $pages): ?><a href="<?php echo echapperAudit($lienPage($pageCourante + 1)); ?>">Suivante ›</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>
</div>
</body>
</html>
