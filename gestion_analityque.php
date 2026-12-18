<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

/*
 * Comptabilité analytique
 *  - Plan analytique : axes et sections analytiques
 *  - Ventilation : répartition des écritures générales (classes 6 et 7) sur les sections d'un axe
 *  - Grand-livre analytique : détail des mouvements par section
 *  - Balance analytique : charges, produits et résultat par section
 */

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $_POST['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$vues = [
    'plan' => 'Plan analytique',
    'ventilation' => 'Ventilation des écritures',
    'grand_livre' => 'Grand-livre analytique',
    'balance' => 'Balance analytique',
];
$vue = (string) ($_GET['vue'] ?? '');
$axeSelection = (int) ($_GET['axe'] ?? 0);
$sectionFiltre = (int) ($_GET['section'] ?? 0);
$ecritureSelection = (int) ($_GET['ecriture'] ?? 0);
$statutFiltre = (string) ($_GET['statut'] ?? 'tous');
if (!in_array($statutFiltre, ['tous', 'a_ventiler', 'partiel', 'ventile'], true)) {
    $statutFiltre = 'tous';
}

$erreur = '';
$success = '';
if (!empty($_SESSION['analytique_flash']) && is_array($_SESSION['analytique_flash'])) {
    $success = (string) ($_SESSION['analytique_flash']['success'] ?? '');
    $erreur = (string) ($_SESSION['analytique_flash']['erreur'] ?? '');
    unset($_SESSION['analytique_flash']);
}

$axes = [];
$axesParId = [];
$sections = [];
$sectionsAxe = [];
$ecritures = [];
$ecritureDetail = null;
$ventilationsEcriture = [];
$grandLivre = [];
$balance = [];
$nonVentile = ['charges' => 0.0, 'produits' => 0.0];

function urlAnalytique(array $parametres): string
{
    $parametres = array_filter($parametres, static function ($valeur) {
        return $valeur !== null && $valeur !== '' && $valeur !== 0;
    });
    return 'gestion_analityque.php' . ($parametres ? '?' . http_build_query($parametres) : '');
}

function redirigerAnalytique(array $parametres, string $success = '', string $erreur = ''): void
{
    $_SESSION['analytique_flash'] = ['success' => $success, 'erreur' => $erreur];
    header('Location: ' . urlAnalytique($parametres));
    exit;
}

function montantDecimal($valeur): float
{
    $texte = str_replace([' ', ','], ['', '.'], trim((string) $valeur));
    return is_numeric($texte) ? round((float) $texte, 2) : 0.0;
}

function classeCompteAnalytique($compte): string
{
    $code = trim((string) $compte);
    if ($code !== '' && $code[0] === '6') {
        return 'charge';
    }
    if ($code !== '' && $code[0] === '7') {
        return 'produit';
    }
    return 'autre';
}

function formatMonetaire($valeur): string
{
    return montantFormate((float) $valeur);
}

function echapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

// Condition SQL commune : lignes de l'année, sur un compte de charges ou de produits, avec un montant.
const CONDITION_ECRITURES_ANALYTIQUES = "
    e.compte IS NOT NULL
    AND (TRIM(CAST(e.compte AS CHAR)) LIKE '6%' OR TRIM(CAST(e.compte AS CHAR)) LIKE '7%')
    AND (COALESCE(e.debit, 0) <> 0 OR COALESCE(e.credit, 0) <> 0)
    AND e.date IS NOT NULL
    AND (
        (e.annee IS NOT NULL AND CAST(e.annee AS UNSIGNED) = :annee)
        OR ((e.annee IS NULL OR e.annee = 0) AND YEAR(e.date) = :annee_date)
    )";

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    $pdo->exec("CREATE TABLE IF NOT EXISTS axes_analytiques (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        code VARCHAR(20) NOT NULL,
        intitule VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_axes_analytiques_code (code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sections_analytiques (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        axe_id INT UNSIGNED NOT NULL,
        code VARCHAR(20) NOT NULL,
        intitule VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_sections_analytiques_axe_code (axe_id, code),
        KEY idx_sections_analytiques_axe (axe_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS ventilations_analytiques (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        ecriture_id INT UNSIGNED NOT NULL,
        axe_id INT UNSIGNED NOT NULL,
        section_id INT UNSIGNED NOT NULL,
        pourcentage DECIMAL(7,3) NOT NULL DEFAULT 0,
        montant DECIMAL(15,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_ventilations_ecriture_axe (ecriture_id, axe_id),
        KEY idx_ventilations_section (section_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // ---------- Actions ----------
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        $retour = [
            'vue' => (string) ($_POST['vue'] ?? 'plan'),
            'annee' => $anneeSelection,
            'axe' => (int) ($_POST['axe_id'] ?? 0),
        ];

        if ($action === 'ajouter_axe') {
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            $intitule = trim((string) ($_POST['intitule'] ?? ''));
            if ($code === '' || $intitule === '') {
                redirigerAnalytique($retour, '', 'Le code et l’intitulé de l’axe sont obligatoires.');
            }
            $existe = $pdo->prepare('SELECT 1 FROM axes_analytiques WHERE code = :code');
            $existe->execute([':code' => $code]);
            if ($existe->fetchColumn()) {
                redirigerAnalytique($retour, '', 'Un axe avec le code ' . $code . ' existe déjà.');
            }
            $pdo->prepare('INSERT INTO axes_analytiques (code, intitule) VALUES (:code, :intitule)')
                ->execute([':code' => $code, ':intitule' => $intitule]);
            $retour['axe'] = (int) $pdo->lastInsertId();
            redirigerAnalytique($retour, 'L’axe ' . $code . ' a été créé.');
        }

        if ($action === 'supprimer_axe') {
            $axeId = (int) ($_POST['axe_id'] ?? 0);
            $nb = $pdo->prepare('SELECT COUNT(*) FROM sections_analytiques WHERE axe_id = :axe');
            $nb->execute([':axe' => $axeId]);
            if ((int) $nb->fetchColumn() > 0) {
                redirigerAnalytique($retour, '', 'Supprimez d’abord les sections de cet axe.');
            }
            $pdo->prepare('DELETE FROM axes_analytiques WHERE id = :id')->execute([':id' => $axeId]);
            $retour['axe'] = 0;
            redirigerAnalytique($retour, 'L’axe a été supprimé.');
        }

        if ($action === 'ajouter_section') {
            $axeId = (int) ($_POST['axe_id'] ?? 0);
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            $intitule = trim((string) ($_POST['intitule'] ?? ''));
            $axeExiste = $pdo->prepare('SELECT 1 FROM axes_analytiques WHERE id = :id');
            $axeExiste->execute([':id' => $axeId]);
            if (!$axeExiste->fetchColumn()) {
                redirigerAnalytique($retour, '', 'Choisissez un axe analytique valide.');
            }
            if ($code === '' || $intitule === '') {
                redirigerAnalytique($retour, '', 'Le code et l’intitulé de la section sont obligatoires.');
            }
            $existe = $pdo->prepare('SELECT 1 FROM sections_analytiques WHERE axe_id = :axe AND code = :code');
            $existe->execute([':axe' => $axeId, ':code' => $code]);
            if ($existe->fetchColumn()) {
                redirigerAnalytique($retour, '', 'La section ' . $code . ' existe déjà sur cet axe.');
            }
            $pdo->prepare('INSERT INTO sections_analytiques (axe_id, code, intitule) VALUES (:axe, :code, :intitule)')
                ->execute([':axe' => $axeId, ':code' => $code, ':intitule' => $intitule]);
            redirigerAnalytique($retour, 'La section ' . $code . ' a été créée.');
        }

        if ($action === 'supprimer_section') {
            $sectionId = (int) ($_POST['section_id'] ?? 0);
            $nb = $pdo->prepare('SELECT COUNT(*) FROM ventilations_analytiques WHERE section_id = :section');
            $nb->execute([':section' => $sectionId]);
            if ((int) $nb->fetchColumn() > 0) {
                redirigerAnalytique($retour, '', 'Cette section est utilisée dans des ventilations : supprimez-les d’abord.');
            }
            $pdo->prepare('DELETE FROM sections_analytiques WHERE id = :id')->execute([':id' => $sectionId]);
            redirigerAnalytique($retour, 'La section a été supprimée.');
        }

        if ($action === 'enregistrer_ventilation' || $action === 'supprimer_ventilation') {
            $ecritureId = (int) ($_POST['ecriture_id'] ?? 0);
            $axeId = (int) ($_POST['axe_id'] ?? 0);
            $retour['vue'] = 'ventilation';
            $retour['statut'] = (string) ($_POST['statut'] ?? '');

            if ($action === 'supprimer_ventilation') {
                $pdo->prepare('DELETE FROM ventilations_analytiques WHERE ecriture_id = :ecriture AND axe_id = :axe')
                    ->execute([':ecriture' => $ecritureId, ':axe' => $axeId]);
                redirigerAnalytique($retour, 'La ventilation de l’écriture a été supprimée.');
            }

            $retour['ecriture'] = $ecritureId;
            $requete = $pdo->prepare(
                'SELECT id, TRIM(CAST(compte AS CHAR)) AS compte, COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
                 FROM comptes_syscohada8 WHERE id = :id'
            );
            $requete->execute([':id' => $ecritureId]);
            $ecriture = $requete->fetch();
            if (!$ecriture || classeCompteAnalytique($ecriture['compte']) === 'autre') {
                redirigerAnalytique($retour, '', 'Seules les écritures sur des comptes de charges (6) ou de produits (7) se ventilent.');
            }
            $montantEcriture = abs((float) $ecriture['debit'] - (float) $ecriture['credit']);

            $sectionsValides = $pdo->prepare('SELECT id FROM sections_analytiques WHERE axe_id = :axe');
            $sectionsValides->execute([':axe' => $axeId]);
            $sectionsValides = array_map('intval', $sectionsValides->fetchAll(PDO::FETCH_COLUMN));

            $lignesSection = (array) ($_POST['section_id'] ?? []);
            $lignesPourcentage = (array) ($_POST['pourcentage'] ?? []);
            $lignesMontant = (array) ($_POST['montant'] ?? []);
            $repartition = [];
            $total = 0.0;
            foreach ($lignesSection as $index => $sectionId) {
                $sectionId = (int) $sectionId;
                $montant = montantDecimal($lignesMontant[$index] ?? '');
                $pourcentage = montantDecimal($lignesPourcentage[$index] ?? '');
                if ($sectionId === 0 && $montant == 0.0 && $pourcentage == 0.0) {
                    continue;
                }
                if (!in_array($sectionId, $sectionsValides, true)) {
                    redirigerAnalytique($retour, '', 'Chaque ligne doit avoir une section de l’axe choisi.');
                }
                if ($montant == 0.0 && $pourcentage > 0) {
                    $montant = round($montantEcriture * $pourcentage / 100, 2);
                }
                if ($montant <= 0) {
                    redirigerAnalytique($retour, '', 'Chaque ligne doit avoir un montant ou un pourcentage positif.');
                }
                $pourcentage = $montantEcriture > 0 ? round($montant / $montantEcriture * 100, 3) : 0.0;
                $total += $montant;
                $repartition[] = ['section' => $sectionId, 'montant' => $montant, 'pourcentage' => $pourcentage];
            }

            if ($repartition === []) {
                redirigerAnalytique($retour, '', 'Saisissez au moins une ligne de ventilation.');
            }
            if ($total - $montantEcriture > 0.005) {
                redirigerAnalytique($retour, '', 'Le total ventilé (' . formatMonetaire($total) . ') dépasse le montant de l’écriture (' . formatMonetaire($montantEcriture) . ').');
            }

            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM ventilations_analytiques WHERE ecriture_id = :ecriture AND axe_id = :axe')
                ->execute([':ecriture' => $ecritureId, ':axe' => $axeId]);
            $insertion = $pdo->prepare(
                'INSERT INTO ventilations_analytiques (ecriture_id, axe_id, section_id, pourcentage, montant)
                 VALUES (:ecriture, :axe, :section, :pourcentage, :montant)'
            );
            foreach ($repartition as $ligne) {
                $insertion->execute([
                    ':ecriture' => $ecritureId,
                    ':axe' => $axeId,
                    ':section' => $ligne['section'],
                    ':pourcentage' => number_format($ligne['pourcentage'], 3, '.', ''),
                    ':montant' => number_format($ligne['montant'], 2, '.', ''),
                ]);
            }
            $pdo->commit();

            $reste = $montantEcriture - $total;
            unset($retour['ecriture']);
            redirigerAnalytique(
                $retour,
                $reste > 0.005
                    ? 'Ventilation enregistrée. Il reste ' . formatMonetaire($reste) . ' à ventiler sur cette écriture.'
                    : 'Ventilation enregistrée : l’écriture est entièrement ventilée.'
            );
        }

        redirigerAnalytique($retour, '', 'Action inconnue.');
    }

    // ---------- Données ----------
    $axes = $pdo->query('SELECT id, code, intitule FROM axes_analytiques ORDER BY code')->fetchAll();
    $axesParId = [];
    foreach ($axes as $axe) {
        $axesParId[(int) $axe['id']] = $axe;
    }
    if (!isset($axesParId[$axeSelection])) {
        $axeSelection = $axes ? (int) $axes[0]['id'] : 0;
    }
    if (!isset($vues[$vue])) {
        $vue = $axes ? 'ventilation' : 'plan';
    }

    $sections = $pdo->query(
        'SELECT s.id, s.axe_id, s.code, s.intitule,
                (SELECT COUNT(*) FROM ventilations_analytiques v WHERE v.section_id = s.id) AS utilisations
         FROM sections_analytiques s
         ORDER BY s.code'
    )->fetchAll();
    foreach ($sections as $section) {
        if ((int) $section['axe_id'] === $axeSelection) {
            $sectionsAxe[(int) $section['id']] = $section;
        }
    }
    if (!isset($sectionsAxe[$sectionFiltre])) {
        $sectionFiltre = 0;
    }

    $parametresAnnee = [':annee' => $anneeSelection, ':annee_date' => $anneeSelection];

    if ($vue === 'ventilation' && $axeSelection > 0) {
        $requete = $pdo->prepare(
            'SELECT e.id, e.date, e.piece, e.type_journal, TRIM(CAST(e.compte AS CHAR)) AS compte,
                    e.intitule_compte, e.libelle_piece,
                    COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit,
                    COALESCE(v.ventile, 0) AS ventile, COALESCE(v.nb_sections, 0) AS nb_sections
             FROM comptes_syscohada8 e
             LEFT JOIN (
                 SELECT ecriture_id, SUM(montant) AS ventile, COUNT(*) AS nb_sections
                 FROM ventilations_analytiques
                 WHERE axe_id = :axe
                 GROUP BY ecriture_id
             ) v ON v.ecriture_id = e.id
             WHERE ' . CONDITION_ECRITURES_ANALYTIQUES . '
             ORDER BY e.date ASC, e.piece ASC, e.id ASC'
        );
        $requete->execute($parametresAnnee + [':axe' => $axeSelection]);

        foreach ($requete->fetchAll() as $ligne) {
            $montant = abs((float) $ligne['debit'] - (float) $ligne['credit']);
            $ventile = (float) $ligne['ventile'];
            $reste = round($montant - $ventile, 2);
            if ($ventile < 0.005) {
                $statut = 'a_ventiler';
            } elseif ($reste > 0.005) {
                $statut = 'partiel';
            } else {
                $statut = 'ventile';
            }
            $ligne['montant'] = $montant;
            $ligne['reste'] = $reste;
            $ligne['statut'] = $statut;
            if ((int) $ligne['id'] === $ecritureSelection) {
                $ecritureDetail = $ligne;
            }
            if ($statutFiltre === 'tous' || $statutFiltre === $statut) {
                $ecritures[] = $ligne;
            }
        }

        if ($ecritureDetail !== null) {
            $requete = $pdo->prepare(
                'SELECT section_id, pourcentage, montant FROM ventilations_analytiques
                 WHERE ecriture_id = :ecriture AND axe_id = :axe ORDER BY id'
            );
            $requete->execute([':ecriture' => $ecritureSelection, ':axe' => $axeSelection]);
            $ventilationsEcriture = $requete->fetchAll();
        }
    }

    if ($vue === 'grand_livre' && $axeSelection > 0) {
        $sql = 'SELECT s.id AS section_id, e.id, e.date, e.piece, e.type_journal,
                       TRIM(CAST(e.compte AS CHAR)) AS compte, e.intitule_compte, e.libelle_piece,
                       COALESCE(e.debit, 0) AS debit_ecriture, v.montant, v.pourcentage
                FROM ventilations_analytiques v
                INNER JOIN sections_analytiques s ON s.id = v.section_id
                INNER JOIN comptes_syscohada8 e ON e.id = v.ecriture_id
                WHERE v.axe_id = :axe AND ' . CONDITION_ECRITURES_ANALYTIQUES;
        $parametres = $parametresAnnee + [':axe' => $axeSelection];
        if ($sectionFiltre > 0) {
            $sql .= ' AND s.id = :section';
            $parametres[':section'] = $sectionFiltre;
        }
        $sql .= ' ORDER BY s.code ASC, e.date ASC, e.piece ASC, e.id ASC';
        $requete = $pdo->prepare($sql);
        $requete->execute($parametres);
        foreach ($requete->fetchAll() as $ligne) {
            $estDebit = (float) $ligne['debit_ecriture'] > 0;
            $ligne['debit'] = $estDebit ? (float) $ligne['montant'] : 0.0;
            $ligne['credit'] = $estDebit ? 0.0 : (float) $ligne['montant'];
            $grandLivre[(int) $ligne['section_id']][] = $ligne;
        }
    }

    if ($vue === 'balance' && $axeSelection > 0) {
        foreach ($sectionsAxe as $id => $section) {
            $balance[$id] = ['charges' => 0.0, 'produits' => 0.0];
        }
        // Montant signé : une charge au débit augmente les charges, un avoir (crédit) les diminue ; l'inverse pour les produits.
        $requete = $pdo->prepare(
            'SELECT v.section_id, TRIM(CAST(e.compte AS CHAR)) AS compte,
                    SUM(CASE WHEN COALESCE(e.debit, 0) > 0 THEN v.montant ELSE -v.montant END) AS montant_debiteur
             FROM ventilations_analytiques v
             INNER JOIN comptes_syscohada8 e ON e.id = v.ecriture_id
             WHERE v.axe_id = :axe AND ' . CONDITION_ECRITURES_ANALYTIQUES . '
             GROUP BY v.section_id, TRIM(CAST(e.compte AS CHAR))'
        );
        $requete->execute($parametresAnnee + [':axe' => $axeSelection]);
        $ventileParClasse = ['charge' => 0.0, 'produit' => 0.0];
        foreach ($requete->fetchAll() as $ligne) {
            $id = (int) $ligne['section_id'];
            if (!isset($balance[$id])) {
                continue;
            }
            $classe = classeCompteAnalytique($ligne['compte']);
            $montantDebiteur = (float) $ligne['montant_debiteur'];
            if ($classe === 'charge') {
                $balance[$id]['charges'] += $montantDebiteur;
                $ventileParClasse['charge'] += $montantDebiteur;
            } elseif ($classe === 'produit') {
                $balance[$id]['produits'] -= $montantDebiteur;
                $ventileParClasse['produit'] -= $montantDebiteur;
            }
        }

        // Totaux généraux des classes 6 et 7, pour faire apparaître la part non ventilée.
        $requete = $pdo->prepare(
            'SELECT TRIM(CAST(e.compte AS CHAR)) AS compte,
                    SUM(COALESCE(e.debit, 0) - COALESCE(e.credit, 0)) AS solde_debiteur
             FROM comptes_syscohada8 e
             WHERE ' . CONDITION_ECRITURES_ANALYTIQUES . '
             GROUP BY TRIM(CAST(e.compte AS CHAR))'
        );
        $requete->execute($parametresAnnee);
        $totalGeneral = ['charge' => 0.0, 'produit' => 0.0];
        foreach ($requete->fetchAll() as $ligne) {
            $classe = classeCompteAnalytique($ligne['compte']);
            if ($classe === 'charge') {
                $totalGeneral['charge'] += (float) $ligne['solde_debiteur'];
            } elseif ($classe === 'produit') {
                $totalGeneral['produit'] -= (float) $ligne['solde_debiteur'];
            }
        }
        $nonVentile = [
            'charges' => $totalGeneral['charge'] - $ventileParClasse['charge'],
            'produits' => $totalGeneral['produit'] - $ventileParClasse['produit'],
        ];
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $erreur = 'Impossible d’accéder à la comptabilité analytique. Vérifiez la base mangue4 et la table comptes_syscohada8.';
    if (!isset($vues[$vue])) {
        $vue = 'plan';
    }
}

$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
$axeCourant = $axesParId[$axeSelection] ?? null;
$libellesStatut = [
    'a_ventiler' => 'À ventiler',
    'partiel' => 'Partielle',
    'ventile' => 'Ventilée',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comptabilité analytique</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f5f5f5; }
        .ana-page { min-height: 100vh; }
        .ana-zone { display: flex; min-height: calc(100vh - 38px); }
        .ana-sidebar { width: 60px; min-width: 60px; }
        .ana-contenu { flex: 1; min-width: 0; padding: 20px; }
        .ana-carte { background: #fff; border: 1px solid #d8d8d8; padding: 18px; box-shadow: 0 3px 10px rgba(0,0,0,0.07); margin-bottom: 18px; }
        .ana-carte h2 { margin: 0 0 6px; font-size: 17px; color: #333; }
        .ana-carte p.aide { margin: 0 0 14px; color: #666; font-size: 13px; }
        .ana-onglets { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 0; border-bottom: 2px solid #b55d00; }
        .ana-onglets a { padding: 9px 16px; background: #eee; color: #444; text-decoration: none; font-size: 13px; border: 1px solid #d8d8d8; border-bottom: none; border-radius: 4px 4px 0 0; }
        .ana-onglets a.actif { background: #b55d00; color: #fff; border-color: #b55d00; }
        .ana-barre { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; padding: 12px; background: #fbf4ea; border: 1px solid #ead7bd; border-top: none; margin-bottom: 18px; }
        .ana-barre label, .ana-form label { display: grid; gap: 5px; font-size: 13px; color: #333; }
        .ana-barre input, .ana-barre select, .ana-form input, .ana-form select, .ana-table input, .ana-table select {
            min-height: 34px; border: 1px solid #c7c7c7; border-radius: 4px; padding: 5px 9px; font-size: 13px; box-sizing: border-box;
        }
        .ana-form { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-bottom: 14px; }
        .btn { min-height: 34px; padding: 6px 14px; border: none; border-radius: 4px; background: #b55d00; color: #fff; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; }
        .btn.secondaire { background: #777; }
        .btn.danger { background: #8b2d2d; }
        .btn.petit { min-height: 26px; padding: 3px 9px; font-size: 12px; }
        .ana-message { padding: 10px 12px; margin-bottom: 14px; border: 1px solid #d9d9d9; }
        .ana-message.success { background: #edf9ef; border-color: #b9dcbf; color: #1a6b30; }
        .ana-message.error { background: #fdecec; border-color: #e0b4b4; color: #8a1c1c; }
        .ana-message.info { background: #eaf3fb; border-color: #c5dced; color: #3c5267; }
        .ana-table { width: 100%; border-collapse: collapse; }
        .ana-table th, .ana-table td { border: 1px solid #d9d9d9; padding: 7px 9px; font-size: 12px; text-align: left; }
        .ana-table th { background: #f7e4c4; text-align: center; }
        .ana-table td.nombre { text-align: right; white-space: nowrap; }
        .ana-table tr.total td { background: #f0f0f0; font-weight: bold; }
        .ana-table tr.entete-section td { background: #fbf4ea; font-weight: bold; }
        .ana-table tr.selection td { background: #fff3d6; }
        .statut { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 11px; white-space: nowrap; }
        .statut.a_ventiler { background: #fdecec; color: #8a1c1c; }
        .statut.partiel { background: #fff3d6; color: #8a5a00; }
        .statut.ventile { background: #edf9ef; color: #1a6b30; }
        .positif { color: #0a6d29; font-weight: bold; }
        .negatif { color: #8d1b1b; font-weight: bold; }
        .grille-plan { display: grid; grid-template-columns: minmax(260px, 1fr) minmax(320px, 2fr); gap: 18px; }
        .axe-lien { display: block; padding: 8px 10px; border: 1px solid #e3e3e3; margin-bottom: 6px; color: #333; text-decoration: none; border-radius: 4px; }
        .axe-lien.actif { border-color: #b55d00; background: #fbf4ea; font-weight: bold; }
        .inline { display: inline; }
        @media (max-width: 900px) {
            .ana-zone { display: block; }
            .ana-sidebar { display: none; }
            .ana-contenu { padding: 10px; }
            .grille-plan { grid-template-columns: 1fr; }
            .ana-table { display: block; overflow-x: auto; }
        }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1 ana-page">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Comptabilité analytique</div>

    <div class="java3 ana-zone">
        <aside class="java4 ana-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="ana-contenu">
            <nav class="ana-onglets">
                <?php foreach ($vues as $cleVue => $libelleVue): ?>
                    <a class="<?php echo $vue === $cleVue ? 'actif' : ''; ?>" href="<?php echo echapper(urlAnalytique(['vue' => $cleVue, 'annee' => $anneeSelection, 'axe' => $axeSelection])); ?>"><?php echo echapper($libelleVue); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($vue !== 'plan'): ?>
                <form class="ana-barre" method="get" action="gestion_analityque.php">
                    <input type="hidden" name="vue" value="<?php echo echapper($vue); ?>">
                    <label>
                        Année
                        <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
                    </label>
                    <label>
                        Axe analytique
                        <select name="axe">
                            <?php foreach ($axes as $axe): ?>
                                <option value="<?php echo (int) $axe['id']; ?>" <?php echo (int) $axe['id'] === $axeSelection ? 'selected' : ''; ?>><?php echo echapper($axe['code'] . ' - ' . $axe['intitule']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if ($vue === 'ventilation'): ?>
                        <label>
                            Statut
                            <select name="statut">
                                <option value="tous" <?php echo $statutFiltre === 'tous' ? 'selected' : ''; ?>>Toutes les écritures</option>
                                <option value="a_ventiler" <?php echo $statutFiltre === 'a_ventiler' ? 'selected' : ''; ?>>À ventiler</option>
                                <option value="partiel" <?php echo $statutFiltre === 'partiel' ? 'selected' : ''; ?>>Ventilation partielle</option>
                                <option value="ventile" <?php echo $statutFiltre === 'ventile' ? 'selected' : ''; ?>>Ventilées</option>
                            </select>
                        </label>
                    <?php endif; ?>
                    <?php if ($vue === 'grand_livre'): ?>
                        <label>
                            Section
                            <select name="section">
                                <option value="0">Toutes les sections</option>
                                <?php foreach ($sectionsAxe as $section): ?>
                                    <option value="<?php echo (int) $section['id']; ?>" <?php echo (int) $section['id'] === $sectionFiltre ? 'selected' : ''; ?>><?php echo echapper($section['code'] . ' - ' . $section['intitule']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                    <button class="btn" type="submit">Afficher</button>
                </form>
            <?php else: ?>
                <div class="ana-barre"><span style="font-size:13px; color:#555;">Définissez les axes analytiques (par exemple : activités, sites, projets) puis les sections de chaque axe.</span></div>
            <?php endif; ?>

            <?php if ($erreur !== ''): ?>
                <div class="ana-message error"><?php echo echapper($erreur); ?></div>
            <?php endif; ?>
            <?php if ($success !== ''): ?>
                <div class="ana-message success"><?php echo echapper($success); ?></div>
            <?php endif; ?>

            <?php if ($vue !== 'plan' && $axes === []): ?>
                <div class="ana-message info">
                    Aucun axe analytique n’est défini.
                    <a href="<?php echo echapper(urlAnalytique(['vue' => 'plan', 'annee' => $anneeSelection])); ?>">Créez le plan analytique</a> pour commencer.
                </div>
            <?php elseif ($vue !== 'plan' && $sectionsAxe === []): ?>
                <div class="ana-message info">
                    L’axe <?php echo echapper($axeCourant['code'] ?? ''); ?> n’a pas encore de section.
                    <a href="<?php echo echapper(urlAnalytique(['vue' => 'plan', 'annee' => $anneeSelection, 'axe' => $axeSelection])); ?>">Ajoutez des sections</a>.
                </div>
            <?php endif; ?>

            <?php /* ================= PLAN ANALYTIQUE ================= */ ?>
            <?php if ($vue === 'plan'): ?>
                <div class="grille-plan">
                    <section class="ana-carte">
                        <h2>Axes analytiques</h2>
                        <p class="aide">Un axe est une façon d’analyser les charges et produits.</p>
                        <?php foreach ($axes as $axe): ?>
                            <a class="axe-lien <?php echo (int) $axe['id'] === $axeSelection ? 'actif' : ''; ?>" href="<?php echo echapper(urlAnalytique(['vue' => 'plan', 'annee' => $anneeSelection, 'axe' => (int) $axe['id']])); ?>">
                                <?php echo echapper($axe['code'] . ' - ' . $axe['intitule']); ?>
                            </a>
                        <?php endforeach; ?>
                        <?php if ($axes === []): ?>
                            <p class="aide">Aucun axe pour l’instant.</p>
                        <?php endif; ?>

                        <form class="ana-form" method="post" action="gestion_analityque.php" style="margin-top:14px;">
                            <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                            <input type="hidden" name="action" value="ajouter_axe">
                            <input type="hidden" name="vue" value="plan">
                            <label>Code<input type="text" name="code" maxlength="20" required placeholder="Ex. ACT" style="width:90px;"></label>
                            <label>Intitulé<input type="text" name="intitule" maxlength="255" required placeholder="Ex. Activités"></label>
                            <button class="btn" type="submit">Ajouter l’axe</button>
                        </form>
                    </section>

                    <section class="ana-carte">
                        <?php if ($axeCourant === null): ?>
                            <h2>Sections analytiques</h2>
                            <p class="aide">Créez d’abord un axe.</p>
                        <?php else: ?>
                            <h2>Sections de l’axe <?php echo echapper($axeCourant['code'] . ' - ' . $axeCourant['intitule']); ?></h2>
                            <p class="aide">Les sections reçoivent la ventilation des écritures (ex. : Atelier, Commercial, Administration).</p>

                            <form class="ana-form" method="post" action="gestion_analityque.php">
                                <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                                <input type="hidden" name="action" value="ajouter_section">
                                <input type="hidden" name="vue" value="plan">
                                <input type="hidden" name="axe_id" value="<?php echo (int) $axeSelection; ?>">
                                <label>Code<input type="text" name="code" maxlength="20" required placeholder="Ex. ATE" style="width:90px;"></label>
                                <label>Intitulé<input type="text" name="intitule" maxlength="255" required placeholder="Ex. Atelier"></label>
                                <button class="btn" type="submit">Ajouter la section</button>
                            </form>

                            <table class="ana-table">
                                <thead>
                                    <tr><th>Code</th><th>Intitulé</th><th>Lignes ventilées</th><th>Action</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($sectionsAxe as $section): ?>
                                        <tr>
                                            <td><?php echo echapper($section['code']); ?></td>
                                            <td><?php echo echapper($section['intitule']); ?></td>
                                            <td class="nombre"><?php echo (int) $section['utilisations']; ?></td>
                                            <td>
                                                <form class="inline" method="post" action="gestion_analityque.php" onsubmit="return confirm('Supprimer cette section ?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                                                    <input type="hidden" name="action" value="supprimer_section">
                                                    <input type="hidden" name="vue" value="plan">
                                                    <input type="hidden" name="axe_id" value="<?php echo (int) $axeSelection; ?>">
                                                    <input type="hidden" name="section_id" value="<?php echo (int) $section['id']; ?>">
                                                    <button class="btn danger petit" type="submit">Supprimer</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if ($sectionsAxe === []): ?>
                                        <tr><td colspan="4" style="color:#777;">Aucune section sur cet axe.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>

                            <?php if ($sectionsAxe === []): ?>
                                <form method="post" action="gestion_analityque.php" style="margin-top:14px;" onsubmit="return confirm('Supprimer cet axe ?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                                    <input type="hidden" name="action" value="supprimer_axe">
                                    <input type="hidden" name="vue" value="plan">
                                    <input type="hidden" name="axe_id" value="<?php echo (int) $axeSelection; ?>">
                                    <button class="btn danger petit" type="submit">Supprimer l’axe</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>
                </div>
            <?php endif; ?>

            <?php /* ================= VENTILATION ================= */ ?>
            <?php if ($vue === 'ventilation' && $axeCourant !== null && $sectionsAxe !== []): ?>
                <?php if ($ecritureDetail !== null): ?>
                    <section class="ana-carte">
                        <h2>Ventiler l’écriture — pièce <?php echo echapper($ecritureDetail['piece']); ?></h2>
                        <p class="aide">
                            <?php echo echapper(date('d/m/Y', strtotime($ecritureDetail['date']))); ?> ·
                            <?php echo echapper($ecritureDetail['type_journal']); ?> ·
                            Compte <?php echo echapper($ecritureDetail['compte'] . ' ' . $ecritureDetail['intitule_compte']); ?> ·
                            <?php echo echapper($ecritureDetail['libelle_piece']); ?> ·
                            <strong>Montant : <?php echo formatMonetaire($ecritureDetail['montant']); ?></strong>
                            (<?php echo (float) $ecritureDetail['debit'] > 0 ? 'débit' : 'crédit'; ?>)
                        </p>
                        <form method="post" action="gestion_analityque.php" id="form-ventilation" data-montant="<?php echo echapper(number_format((float) $ecritureDetail['montant'], 2, '.', '')); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                            <input type="hidden" name="action" value="enregistrer_ventilation">
                            <input type="hidden" name="vue" value="ventilation">
                            <input type="hidden" name="statut" value="<?php echo echapper($statutFiltre); ?>">
                            <input type="hidden" name="axe_id" value="<?php echo (int) $axeSelection; ?>">
                            <input type="hidden" name="ecriture_id" value="<?php echo (int) $ecritureDetail['id']; ?>">
                            <table class="ana-table" style="max-width:720px;">
                                <thead>
                                    <tr><th>Section (axe <?php echo echapper($axeCourant['code']); ?>)</th><th>Pourcentage</th><th>Montant</th></tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $lignesForm = $ventilationsEcriture;
                                    $nbLignes = max(4, count($lignesForm) + 2);
                                    for ($i = 0; $i < $nbLignes; $i++):
                                        $ligneForm = $lignesForm[$i] ?? null;
                                        ?>
                                        <tr class="ligne-ventilation">
                                            <td>
                                                <select name="section_id[]" style="width:100%;">
                                                    <option value="0">—</option>
                                                    <?php foreach ($sectionsAxe as $section): ?>
                                                        <option value="<?php echo (int) $section['id']; ?>" <?php echo $ligneForm && (int) $ligneForm['section_id'] === (int) $section['id'] ? 'selected' : ''; ?>><?php echo echapper($section['code'] . ' - ' . $section['intitule']); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                            <td><input class="champ-pourcentage" type="number" name="pourcentage[]" step="0.001" min="0" max="100" value="<?php echo $ligneForm ? echapper(rtrim(rtrim((string) $ligneForm['pourcentage'], '0'), '.')) : ''; ?>" style="width:110px;"> %</td>
                                            <td><input class="champ-montant" type="number" name="montant[]" step="0.01" min="0" value="<?php echo $ligneForm ? echapper($ligneForm['montant']) : ''; ?>" style="width:150px;"></td>
                                        </tr>
                                    <?php endfor; ?>
                                    <tr class="total">
                                        <td>Total ventilé / reste</td>
                                        <td class="nombre" id="total-pourcentage">0 %</td>
                                        <td class="nombre"><span id="total-montant">0,00</span> — reste <span id="reste-montant">0,00</span></td>
                                    </tr>
                                </tbody>
                            </table>
                            <div style="display:flex; gap:10px; margin-top:12px; flex-wrap:wrap;">
                                <button class="btn" type="submit">Enregistrer la ventilation</button>
                                <button class="btn secondaire" type="button" id="btn-reste">Mettre le reste sur la dernière ligne</button>
                                <a class="btn secondaire" href="<?php echo echapper(urlAnalytique(['vue' => 'ventilation', 'annee' => $anneeSelection, 'axe' => $axeSelection, 'statut' => $statutFiltre])); ?>">Fermer</a>
                            </div>
                        </form>
                        <?php if ($ventilationsEcriture !== []): ?>
                            <form method="post" action="gestion_analityque.php" style="margin-top:10px;" onsubmit="return confirm('Supprimer la ventilation de cette écriture ?');">
                                <input type="hidden" name="csrf_token" value="<?php echo echapper($jetonCsrf); ?>"><input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
                                <input type="hidden" name="action" value="supprimer_ventilation">
                                <input type="hidden" name="vue" value="ventilation">
                                <input type="hidden" name="statut" value="<?php echo echapper($statutFiltre); ?>">
                                <input type="hidden" name="axe_id" value="<?php echo (int) $axeSelection; ?>">
                                <input type="hidden" name="ecriture_id" value="<?php echo (int) $ecritureDetail['id']; ?>">
                                <button class="btn danger petit" type="submit">Supprimer la ventilation</button>
                            </form>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <section class="ana-carte">
                    <h2>Écritures de charges et de produits — <?php echo (int) $anneeSelection; ?></h2>
                    <p class="aide">Écritures générales des comptes 6 et 7. Cliquez sur « Ventiler » pour les répartir sur les sections de l’axe <?php echo echapper($axeCourant['code']); ?>.</p>
                    <table class="ana-table">
                        <thead>
                            <tr>
                                <th>Date</th><th>Journal</th><th>Pièce</th><th>Compte</th><th>Intitulé</th><th>Libellé</th>
                                <th>Débit</th><th>Crédit</th><th>Ventilé</th><th>Reste</th><th>Statut</th><th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $totaux = ['debit' => 0.0, 'credit' => 0.0, 'ventile' => 0.0, 'reste' => 0.0];
                            foreach ($ecritures as $ligne):
                                $totaux['debit'] += (float) $ligne['debit'];
                                $totaux['credit'] += (float) $ligne['credit'];
                                $totaux['ventile'] += (float) $ligne['ventile'];
                                $totaux['reste'] += (float) $ligne['reste'];
                                ?>
                                <tr class="<?php echo (int) $ligne['id'] === $ecritureSelection ? 'selection' : ''; ?>">
                                    <td><?php echo echapper(date('d/m/Y', strtotime($ligne['date']))); ?></td>
                                    <td><?php echo echapper($ligne['type_journal']); ?></td>
                                    <td><?php echo echapper($ligne['piece']); ?></td>
                                    <td><?php echo echapper($ligne['compte']); ?></td>
                                    <td><?php echo echapper($ligne['intitule_compte']); ?></td>
                                    <td><?php echo echapper($ligne['libelle_piece']); ?></td>
                                    <td class="nombre"><?php echo montantDebitCreditAffichage($ligne['debit']); ?></td>
                                    <td class="nombre"><?php echo montantDebitCreditAffichage($ligne['credit']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($ligne['ventile']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($ligne['reste']); ?></td>
                                    <td><span class="statut <?php echo echapper($ligne['statut']); ?>"><?php echo echapper($libellesStatut[$ligne['statut']]); ?></span></td>
                                    <td><a class="btn petit" href="<?php echo echapper(urlAnalytique(['vue' => 'ventilation', 'annee' => $anneeSelection, 'axe' => $axeSelection, 'statut' => $statutFiltre, 'ecriture' => (int) $ligne['id']])); ?>">Ventiler</a></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if ($ecritures === []): ?>
                                <tr><td colspan="12" style="color:#777;">Aucune écriture de charges ou de produits pour ces critères.</td></tr>
                            <?php else: ?>
                                <tr class="total">
                                    <td colspan="6">Total</td>
                                    <td class="nombre"><?php echo formatMonetaire($totaux['debit']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totaux['credit']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totaux['ventile']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totaux['reste']); ?></td>
                                    <td colspan="2"></td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <?php /* ================= GRAND-LIVRE ANALYTIQUE ================= */ ?>
            <?php if ($vue === 'grand_livre' && $axeCourant !== null && $sectionsAxe !== []): ?>
                <section class="ana-carte">
                    <h2>Grand-livre analytique — axe <?php echo echapper($axeCourant['code'] . ' - ' . $axeCourant['intitule']); ?> — <?php echo (int) $anneeSelection; ?></h2>
                    <table class="ana-table">
                        <thead>
                            <tr><th>Date</th><th>Journal</th><th>Pièce</th><th>Compte général</th><th>Libellé</th><th>%</th><th>Débit</th><th>Crédit</th><th>Solde progressif</th></tr>
                        </thead>
                        <tbody>
                            <?php
                            $totalDebitGeneral = 0.0;
                            $totalCreditGeneral = 0.0;
                            foreach ($sectionsAxe as $idSection => $section):
                                if ($sectionFiltre > 0 && $idSection !== $sectionFiltre) {
                                    continue;
                                }
                                $lignesSection = $grandLivre[$idSection] ?? [];
                                $solde = 0.0;
                                $totalDebit = 0.0;
                                $totalCredit = 0.0;
                                ?>
                                <tr class="entete-section"><td colspan="9">Section <?php echo echapper($section['code'] . ' - ' . $section['intitule']); ?></td></tr>
                                <?php if ($lignesSection === []): ?>
                                    <tr><td colspan="9" style="color:#777;">Aucun mouvement ventilé sur cette section.</td></tr>
                                <?php endif; ?>
                                <?php foreach ($lignesSection as $ligne):
                                    $solde += $ligne['debit'] - $ligne['credit'];
                                    $totalDebit += $ligne['debit'];
                                    $totalCredit += $ligne['credit'];
                                    ?>
                                    <tr>
                                        <td><?php echo echapper(date('d/m/Y', strtotime($ligne['date']))); ?></td>
                                        <td><?php echo echapper($ligne['type_journal']); ?></td>
                                        <td><?php echo echapper($ligne['piece']); ?></td>
                                        <td><?php echo echapper($ligne['compte'] . ' ' . $ligne['intitule_compte']); ?></td>
                                        <td><?php echo echapper($ligne['libelle_piece']); ?></td>
                                        <td class="nombre"><?php echo echapper(rtrim(rtrim(number_format((float) $ligne['pourcentage'], 3, ',', ''), '0'), ',')); ?></td>
                                        <td class="nombre"><?php echo montantDebitCreditAffichage($ligne['debit']); ?></td>
                                        <td class="nombre"><?php echo montantDebitCreditAffichage($ligne['credit']); ?></td>
                                        <td class="nombre"><?php echo formatMonetaire($solde); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php
                                $totalDebitGeneral += $totalDebit;
                                $totalCreditGeneral += $totalCredit;
                                ?>
                                <tr class="total">
                                    <td colspan="6">Total section <?php echo echapper($section['code']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totalDebit); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totalCredit); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($totalDebit - $totalCredit); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="total">
                                <td colspan="6">Total général</td>
                                <td class="nombre"><?php echo formatMonetaire($totalDebitGeneral); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($totalCreditGeneral); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($totalDebitGeneral - $totalCreditGeneral); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <?php /* ================= BALANCE ANALYTIQUE ================= */ ?>
            <?php if ($vue === 'balance' && $axeCourant !== null && $sectionsAxe !== []): ?>
                <section class="ana-carte">
                    <h2>Balance analytique — axe <?php echo echapper($axeCourant['code'] . ' - ' . $axeCourant['intitule']); ?> — <?php echo (int) $anneeSelection; ?></h2>
                    <p class="aide">Charges (comptes 6) et produits (comptes 7) ventilés par section. La ligne « Non ventilé » montre ce qui reste à répartir.</p>
                    <table class="ana-table">
                        <thead>
                            <tr><th>Section</th><th>Intitulé</th><th>Charges</th><th>Produits</th><th>Résultat</th></tr>
                        </thead>
                        <tbody>
                            <?php
                            $totalCharges = 0.0;
                            $totalProduits = 0.0;
                            foreach ($sectionsAxe as $idSection => $section):
                                $charges = $balance[$idSection]['charges'] ?? 0.0;
                                $produits = $balance[$idSection]['produits'] ?? 0.0;
                                $resultat = $produits - $charges;
                                $totalCharges += $charges;
                                $totalProduits += $produits;
                                ?>
                                <tr>
                                    <td><?php echo echapper($section['code']); ?></td>
                                    <td><?php echo echapper($section['intitule']); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($charges); ?></td>
                                    <td class="nombre"><?php echo formatMonetaire($produits); ?></td>
                                    <td class="nombre <?php echo $resultat >= 0 ? 'positif' : 'negatif'; ?>"><?php echo formatMonetaire($resultat); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="total">
                                <td colspan="2">Total ventilé</td>
                                <td class="nombre"><?php echo formatMonetaire($totalCharges); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($totalProduits); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($totalProduits - $totalCharges); ?></td>
                            </tr>
                            <tr>
                                <td colspan="2"><em>Non ventilé</em></td>
                                <td class="nombre"><?php echo formatMonetaire($nonVentile['charges']); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($nonVentile['produits']); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($nonVentile['produits'] - $nonVentile['charges']); ?></td>
                            </tr>
                            <tr class="total">
                                <td colspan="2">Total comptabilité générale</td>
                                <td class="nombre"><?php echo formatMonetaire($totalCharges + $nonVentile['charges']); ?></td>
                                <td class="nombre"><?php echo formatMonetaire($totalProduits + $nonVentile['produits']); ?></td>
                                <td class="nombre"><?php echo formatMonetaire(($totalProduits + $nonVentile['produits']) - ($totalCharges + $nonVentile['charges'])); ?></td>
                            </tr>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('form-ventilation');
    if (!form) {
        return;
    }
    var montantTotal = parseFloat(form.getAttribute('data-montant')) || 0;
    var lignes = Array.prototype.slice.call(form.querySelectorAll('.ligne-ventilation'));

    var DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
    function format(nombre) {
        return nombre.toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES });
    }

    function recalculer() {
        var total = 0;
        lignes.forEach(function (ligne) {
            total += parseFloat(ligne.querySelector('.champ-montant').value) || 0;
        });
        document.getElementById('total-montant').textContent = format(total);
        document.getElementById('reste-montant').textContent = format(montantTotal - total);
        document.getElementById('total-pourcentage').textContent =
            (montantTotal > 0 ? (total / montantTotal * 100) : 0).toLocaleString('fr-FR', { maximumFractionDigits: 3 }) + ' %';
    }

    lignes.forEach(function (ligne) {
        var pourcentage = ligne.querySelector('.champ-pourcentage');
        var montant = ligne.querySelector('.champ-montant');
        pourcentage.addEventListener('input', function () {
            var p = parseFloat(pourcentage.value);
            montant.value = isNaN(p) ? '' : (Math.round(montantTotal * p) / 100).toFixed(2);
            recalculer();
        });
        montant.addEventListener('input', function () {
            var m = parseFloat(montant.value);
            pourcentage.value = isNaN(m) || montantTotal === 0 ? '' : (Math.round(m / montantTotal * 100000) / 1000);
            recalculer();
        });
    });

    document.getElementById('btn-reste').addEventListener('click', function () {
        var total = 0;
        var derniere = null;
        lignes.forEach(function (ligne) {
            if (ligne.querySelector('select').value !== '0') {
                derniere = ligne;
            }
        });
        if (!derniere) {
            alert('Choisissez d’abord une section.');
            return;
        }
        lignes.forEach(function (ligne) {
            if (ligne !== derniere) {
                total += parseFloat(ligne.querySelector('.champ-montant').value) || 0;
            }
        });
        var reste = Math.max(0, Math.round((montantTotal - total) * 100) / 100);
        var montant = derniere.querySelector('.champ-montant');
        montant.value = reste.toFixed(2);
        montant.dispatchEvent(new Event('input'));
    });

    recalculer();
})();
</script>
</body>
</html>
