<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

// Comptes budgétables : charges (6), produits (7) et investissements (20 à 27).
// Les amortissements et dépréciations (28, 29) sont exclus des investissements.
const BUDGET_MOIS = [1 => 'Janv.', 2 => 'Févr.', 3 => 'Mars', 4 => 'Avr.', 5 => 'Mai', 6 => 'Juin',
    7 => 'Juil.', 8 => 'Août', 9 => 'Sept.', 10 => 'Oct.', 11 => 'Nov.', 12 => 'Déc.'];
const BUDGET_MOIS_LONGS = [1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
    7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'];
const BUDGET_SECTIONS = [
    'charges' => 'Charges (classe 6)',
    'produits' => 'Produits (classe 7)',
    'investissements' => 'Investissements (comptes 20 à 27)',
];

function budgetSection(string $compte): ?string
{
    if ($compte === '' || !ctype_digit($compte)) {
        return null;
    }
    if ($compte[0] === '6') {
        return 'charges';
    }
    if ($compte[0] === '7') {
        return 'produits';
    }
    if ($compte[0] === '2' && strlen($compte) >= 2 && $compte[1] >= '0' && $compte[1] <= '7') {
        return 'investissements';
    }
    return null;
}

function budgetEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function budgetMontant($valeur): string
{
    return montantFormate((float) $valeur);
}

function budgetRediriger(int $annee, string $compte, string $succes, string $erreur): void
{
    $_SESSION['budget_flash'] = ['success' => $succes, 'erreur' => $erreur];
    $parametres = ['annee' => $annee];
    if ($compte !== '') {
        $parametres['compte'] = $compte;
    }
    header('Location: gestion_budgetaire.php?' . http_build_query($parametres), true, 303);
    exit;
}

function budgetTableExiste(PDO $pdo, string $table): bool
{
    $requete = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
    $requete->execute([':table' => $table]);
    return (bool) $requete->fetchColumn();
}

$erreur = '';
$success = '';
if (!empty($_SESSION['budget_flash']) && is_array($_SESSION['budget_flash'])) {
    $success = (string) ($_SESSION['budget_flash']['success'] ?? '');
    $erreur = (string) ($_SESSION['budget_flash']['erreur'] ?? '');
    unset($_SESSION['budget_flash']);
}

$anneeParDefaut = anneeComptableParDefaut();
$an = (int) ($_POST['annee'] ?? $_GET['annee'] ?? $anneeParDefaut);
if ($an < 2000 || $an > 2100) {
    $an = $anneeParDefaut;
}
$compteFiltre = preg_replace('/\D+/', '', (string) ($_POST['compte_filtre'] ?? $_GET['compte'] ?? ''));

$lignes = [];            // clé = compte affiché
$horsPerimetre = [];     // budgets enregistrés sur des comptes non budgétables
$comptesBudgetables = [];
$libellesPlan = [];

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    $pdo->exec("CREATE TABLE IF NOT EXISTS budget_compte (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        compte VARCHAR(20) NOT NULL,
        annee SMALLINT UNSIGNED NOT NULL,
        mois TINYINT UNSIGNED NOT NULL,
        montant DECIMAL(15,2) NOT NULL DEFAULT 0,
        libelle VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_budget_compte (compte, annee, mois)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'save_budget') {
            $compte = preg_replace('/\D+/', '', (string) ($_POST['compte'] ?? ''));
            $moisSaisi = (string) ($_POST['mois'] ?? '');
            $montantSaisi = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) ($_POST['montant'] ?? '')));
            $libelle = mb_substr(trim((string) ($_POST['libelle'] ?? '')), 0, 255);
            $anneeBudget = (int) ($_POST['annee_budget'] ?? $an);

            if ($anneeBudget < 2000 || $anneeBudget > 2100) {
                budgetRediriger($an, $compteFiltre, '', 'L’année du budget doit être comprise entre 2000 et 2100.');
            }
            if (budgetSection($compte) === null) {
                budgetRediriger($an, $compteFiltre, '', 'Seuls les comptes de charges (6), de produits (7) et d’investissement (20 à 27) peuvent recevoir un budget.');
            }
            $existe = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE TRIM(code) = :code');
            $existe->execute([':code' => $compte]);
            if ((int) $existe->fetchColumn() === 0) {
                budgetRediriger($an, $compteFiltre, '', 'Le compte ' . $compte . ' n’existe pas dans le plan comptable.');
            }
            if ($montantSaisi === '' || !is_numeric($montantSaisi) || (float) $montantSaisi < 0) {
                budgetRediriger($an, $compteFiltre, '', 'Saisissez un montant positif ou nul.');
            }
            $montant = round((float) $montantSaisi, 2);

            if ($moisSaisi === 'repartir') {
                // Montant annuel réparti sur les 12 mois ; l'arrondi est reporté sur décembre.
                $mensuel = floor($montant / 12);
                $repartition = array_fill(1, 12, $mensuel);
                $repartition[12] = $montant - $mensuel * 11;
            } else {
                $mois = (int) $moisSaisi;
                if ($mois < 1 || $mois > 12) {
                    budgetRediriger($an, $compteFiltre, '', 'Choisissez un mois.');
                }
                $repartition = [$mois => $montant];
            }

            $enregistrer = $pdo->prepare(
                'INSERT INTO budget_compte (compte, annee, mois, montant, libelle)
                 VALUES (:compte, :annee, :mois, :montant, :libelle)
                 ON DUPLICATE KEY UPDATE montant = VALUES(montant), libelle = VALUES(libelle), updated_at = CURRENT_TIMESTAMP'
            );
            $supprimer = $pdo->prepare('DELETE FROM budget_compte WHERE compte = :compte AND annee = :annee AND mois = :mois');
            $pdo->beginTransaction();
            foreach ($repartition as $mois => $valeur) {
                if ($valeur == 0.0) {
                    // Un montant nul retire le budget du mois.
                    $supprimer->execute([':compte' => $compte, ':annee' => $anneeBudget, ':mois' => $mois]);
                } else {
                    $enregistrer->execute([
                        ':compte' => $compte,
                        ':annee' => $anneeBudget,
                        ':mois' => $mois,
                        ':montant' => number_format($valeur, 2, '.', ''),
                        ':libelle' => $libelle,
                    ]);
                }
            }
            $pdo->commit();
            $quand = $moisSaisi === 'repartir' ? 'réparti sur les 12 mois de ' . $anneeBudget : 'de ' . BUDGET_MOIS_LONGS[(int) $moisSaisi] . ' ' . $anneeBudget;
            budgetRediriger($anneeBudget, $compteFiltre, $montant == 0.0
                ? 'Budget du compte ' . $compte . ' ' . $quand . ' retiré.'
                : 'Budget du compte ' . $compte . ' ' . $quand . ' enregistré.', '');
        }

        if ($action === 'delete_budget') {
            $id = (int) ($_POST['id'] ?? 0);
            $ligne = $pdo->prepare('SELECT compte, mois, annee FROM budget_compte WHERE id = :id');
            $ligne->execute([':id' => $id]);
            $budget = $ligne->fetch();
            if (!$budget) {
                budgetRediriger($an, $compteFiltre, '', 'Ligne de budget introuvable.');
            }
            $pdo->prepare('DELETE FROM budget_compte WHERE id = :id')->execute([':id' => $id]);
            budgetRediriger($an, $compteFiltre, 'Budget du compte ' . $budget['compte'] . ' de ' . BUDGET_MOIS_LONGS[(int) $budget['mois']] . ' ' . $budget['annee'] . ' supprimé.', '');
        }

        budgetRediriger($an, $compteFiltre, '', 'Action inconnue.');
    }

    // Plan comptable : libellés et liste des comptes budgétables.
    foreach ($pdo->query("SELECT TRIM(code) AS code, MAX(libelle) AS libelle FROM comptes_syscohada8
                           WHERE code IS NOT NULL AND TRIM(code) <> '' AND LEFT(TRIM(code), 1) IN ('2', '6', '7')
                           GROUP BY TRIM(code) ORDER BY TRIM(code)")->fetchAll() as $compte) {
        $code = (string) $compte['code'];
        $libellesPlan[$code] = trim((string) $compte['libelle']);
        if (budgetSection($code) !== null) {
            $comptesBudgetables[$code] = $libellesPlan[$code];
        }
    }

    // Budgets de l'année.
    $budgets = [];
    $requeteBudgets = $pdo->prepare('SELECT id, TRIM(compte) AS compte, mois, montant, libelle FROM budget_compte WHERE annee = :annee ORDER BY compte, mois');
    $requeteBudgets->execute([':annee' => $an]);
    foreach ($requeteBudgets->fetchAll() as $budget) {
        $code = (string) $budget['compte'];
        $entree = ['id' => (int) $budget['id'], 'montant' => (float) $budget['montant'], 'libelle' => (string) $budget['libelle']];
        if (budgetSection($code) === null) {
            $horsPerimetre[] = $entree + ['compte' => $code, 'mois' => (int) $budget['mois']];
        } else {
            $budgets[$code][(int) $budget['mois']] = $entree;
        }
    }

    // Réalisations : écritures de l'année hors clôture et à-nouveau.
    $exclusionPieces = '';
    if (budgetTableExiste($pdo, 'exercices_comptables')) {
        $exclusionPieces = ' AND piece NOT IN (SELECT piece_cloture FROM exercices_comptables WHERE piece_cloture IS NOT NULL)
                            AND piece NOT IN (SELECT piece_ouverture FROM exercices_comptables WHERE piece_ouverture IS NOT NULL)';
    }
    $requeteReel = $pdo->prepare(
        "SELECT TRIM(CAST(compte AS CHAR)) AS compte, MONTH(date) AS mois,
                SUM(COALESCE(debit, 0)) AS debit, SUM(COALESCE(credit, 0)) AS credit
         FROM comptes_syscohada8
         WHERE date BETWEEN :debut AND :fin
           AND LEFT(TRIM(CAST(compte AS CHAR)), 1) IN ('2', '6', '7')
           AND LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')
           $exclusionPieces
         GROUP BY TRIM(CAST(compte AS CHAR)), MONTH(date)"
    );
    $requeteReel->execute([':debut' => sprintf('%04d-01-01', $an), ':fin' => sprintf('%04d-12-31', $an)]);

    // Chaque écriture est rattachée au compte budgété le plus précis qui la contient (ex. 6011 sous un budget 601),
    // sinon à son propre compte : aucune écriture n'est comptée deux fois.
    $codesBudgetes = array_keys($budgets);
    usort($codesBudgetes, static fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    $reels = [];
    $sousComptes = [];
    foreach ($requeteReel->fetchAll() as $ecriture) {
        $compte = (string) $ecriture['compte'];
        if (budgetSection($compte) === null) {
            continue;
        }
        $cle = $compte;
        foreach ($codesBudgetes as $codeBudget) {
            if (str_starts_with($compte, (string) $codeBudget)) {
                $cle = (string) $codeBudget;
                break;
            }
        }
        $sens = budgetSection($cle) === 'produits'
            ? (float) $ecriture['credit'] - (float) $ecriture['debit']
            : (float) $ecriture['debit'] - (float) $ecriture['credit'];
        $reels[$cle][(int) $ecriture['mois']] = ($reels[$cle][(int) $ecriture['mois']] ?? 0) + $sens;
        if ($cle !== $compte) {
            $sousComptes[$cle][$compte] = true;
        }
    }

    foreach (array_unique(array_merge(array_map('strval', array_keys($budgets)), array_map('strval', array_keys($reels)))) as $code) {
        if ($compteFiltre !== '' && !str_starts_with($code, $compteFiltre)) {
            continue;
        }
        $budgetAnnuel = 0.0;
        $reelAnnuel = 0.0;
        $mois = [];
        for ($m = 1; $m <= 12; $m++) {
            $b = $budgets[$code][$m]['montant'] ?? 0.0;
            $r = $reels[$code][$m] ?? 0.0;
            $mois[$m] = ['budget' => $b, 'reel' => $r, 'budget_ligne' => $budgets[$code][$m] ?? null];
            $budgetAnnuel += $b;
            $reelAnnuel += $r;
        }
        $section = budgetSection($code);
        // Écart favorable positif : dépense sous le budget, ou recette au-dessus du budget.
        $ecart = $section === 'produits' ? $reelAnnuel - $budgetAnnuel : $budgetAnnuel - $reelAnnuel;
        $lignes[$section][$code] = [
            'libelle' => $libellesPlan[$code] ?? ('Compte ' . $code),
            'mois' => $mois,
            'budget' => $budgetAnnuel,
            'reel' => $reelAnnuel,
            'ecart' => $ecart,
            'sous_comptes' => array_keys($sousComptes[$code] ?? []),
        ];
    }
    foreach ($lignes as &$comptesSection) {
        ksort($comptesSection, SORT_STRING);
    }
    unset($comptesSection);
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Gestion budgétaire : ' . $exception->getMessage());
    $erreur = 'Impossible d’accéder à la base de données mangue4 (tables comptes_syscohada8 / budget_compte).';
    $lignes = [];
    $horsPerimetre = [];
}

$totauxSections = [];
foreach (BUDGET_SECTIONS as $cle => $titre) {
    $totaux = ['budget' => 0.0, 'reel' => 0.0, 'ecart' => 0.0, 'mois' => array_fill(1, 12, ['budget' => 0.0, 'reel' => 0.0])];
    foreach ($lignes[$cle] ?? [] as $ligne) {
        $totaux['budget'] += $ligne['budget'];
        $totaux['reel'] += $ligne['reel'];
        $totaux['ecart'] += $ligne['ecart'];
        for ($m = 1; $m <= 12; $m++) {
            $totaux['mois'][$m]['budget'] += $ligne['mois'][$m]['budget'];
            $totaux['mois'][$m]['reel'] += $ligne['mois'][$m]['reel'];
        }
    }
    $totauxSections[$cle] = $totaux;
}
$resultatBudget = $totauxSections['produits']['budget'] - $totauxSections['charges']['budget'];
$resultatReel = $totauxSections['produits']['reel'] - $totauxSections['charges']['reel'];
$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');

function budgetTaux(float $budget, float $reel): string
{
    return $budget > 0 ? number_format($reel / $budget * 100, 0, ',', ' ') . ' %' : '—';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion budgétaire</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .budget-page { min-height: 100vh; }
        .budget-zone { display: flex; min-height: calc(100vh - 38px); }
        .budget-sidebar { width: 60px; min-width: 60px; }
        .budget-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .carte p.aide { margin: 0 0 14px; color: #5b6370; font-size: 13px; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.succes { background: #e9f7ee; border-color: #a7d6b0; color: #1e5d32; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .message.info { background: #fff7ec; border-color: #f2d2a8; color: #7a4a10; }
        .filtres, .formulaire { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .filtres label, .formulaire label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .filtres input, .formulaire input, .formulaire select { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; }
        .formulaire { background: #f8f9fb; border: 1px solid #e3e6eb; border-radius: 6px; padding: 14px; }
        .formulaire .large { min-width: 260px; }
        .btn { min-height: 36px; border: 1px solid transparent; border-radius: 6px; padding: 0 16px; font-weight: 700; font-size: 14px; cursor: pointer; }
        .btn.principal { background: #f28c1b; color: #fff; }
        .btn.fort { background: #d9690b; color: #fff; }
        .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
        .btn:hover { filter: brightness(1.06); }
        .tuiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .tuile { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; padding: 12px 14px; }
        .tuile span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #6b7380; margin-bottom: 4px; }
        .tuile strong { font-size: 17px; }
        .tuile small { display: block; color: #6b7380; margin-top: 3px; }
        .tableau { overflow-x: auto; }
        table.budget { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.budget th, table.budget td { padding: 6px 7px; border-bottom: 1px solid #eceff3; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.budget th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .3px; }
        table.budget td.gauche, table.budget th.gauche { text-align: left; white-space: normal; }
        table.budget td .reel { display: block; color: #2c5d8f; font-size: 11px; }
        table.budget td .reel.depasse { color: #b3261e; font-weight: 700; }
        table.budget tr.section td { background: #fff1e0; color: #8a4300; font-weight: 700; text-align: left; font-size: 13px; }
        table.budget tr.sous-total td { background: #f6f8fa; font-weight: 700; border-top: 2px solid #dfe3e8; }
        table.budget .compte { font-weight: 700; color: #2c5d8f; }
        table.budget .sous { display: block; color: #8a919c; font-size: 11px; font-weight: 400; }
        .favorable { color: #1f7a3d; font-weight: 700; }
        .defavorable { color: #b3261e; font-weight: 700; }
        .supprimer-mois { display: inline-flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; }
        .supprimer-mois form { display: inline; margin: 0; }
        .supprimer-mois button { border: 1px solid #f2b77a; background: #fff; color: #c25a00; border-radius: 4px; padding: 2px 6px; font-size: 11px; cursor: pointer; }
        .supprimer-mois button:hover { background: #fff3e6; }
        .legende { font-size: 12px; color: #5b6370; margin-top: 10px; }
        @media (max-width: 900px) {
            .budget-zone { display: block; }
            .budget-sidebar { display: none; }
            .budget-contenu { padding: 10px; }
        }
    </style>
</head>
<body>
<div class="java1 budget-page">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Gestion budgétaire</div>

    <div class="java3 budget-zone">
        <aside class="java4 budget-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="budget-contenu">
            <section class="carte">
                <h1>Suivi budgétaire <?php echo (int) $an; ?></h1>
                <p class="aide">Budgets par compte de charges, de produits et d’investissement, comparés aux écritures réellement passées (hors clôture et à-nouveau). Un budget posé sur un compte parent (ex. 601) regroupe ses sous-comptes (6011, 6012…).</p>

                <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo budgetEchapper($erreur); ?></div><?php endif; ?>
                <?php if ($success !== ''): ?><div class="message succes" role="status"><?php echo budgetEchapper($success); ?></div><?php endif; ?>

                <form method="get" class="filtres" action="gestion_budgetaire.php">
                    <label>Année
                        <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $an; ?>">
                    </label>
                    <label>Compte (début du numéro)
                        <input type="text" name="compte" inputmode="numeric" value="<?php echo budgetEchapper($compteFiltre); ?>" placeholder="Ex. 6 ou 601" autocomplete="off">
                    </label>
                    <button type="submit" class="btn contour">Afficher</button>
                </form>
            </section>

            <section class="carte">
                <h2>Saisir ou modifier un budget</h2>
                <form method="post" class="formulaire" action="gestion_budgetaire.php">
                    <input type="hidden" name="csrf_token" value="<?php echo budgetEchapper($jetonCsrf); ?>">
                    <input type="hidden" name="action" value="save_budget">
                    <input type="hidden" name="annee" value="<?php echo (int) $an; ?>">
                    <input type="hidden" name="compte_filtre" value="<?php echo budgetEchapper($compteFiltre); ?>">
                    <label>Compte
                        <input class="large" type="text" name="compte" list="liste-comptes" placeholder="Ex. 6011 ou 601" required autocomplete="off" inputmode="numeric">
                        <datalist id="liste-comptes">
                            <?php foreach ($comptesBudgetables as $code => $libelle): ?>
                                <option value="<?php echo budgetEchapper($code); ?>"><?php echo budgetEchapper($code . ' - ' . $libelle); ?></option>
                            <?php endforeach; ?>
                        </datalist>
                    </label>
                    <label>Année
                        <input type="number" name="annee_budget" min="2000" max="2100" value="<?php echo (int) $an; ?>" required>
                    </label>
                    <label>Mois
                        <select name="mois" required>
                            <?php foreach (BUDGET_MOIS_LONGS as $m => $nomMois): ?>
                                <option value="<?php echo $m; ?>"><?php echo budgetEchapper($nomMois); ?></option>
                            <?php endforeach; ?>
                            <option value="repartir">Toute l’année (montant annuel réparti sur 12 mois)</option>
                        </select>
                    </label>
                    <label>Montant budgété
                        <input type="number" name="montant" step="<?php echo montantPas(); ?>" min="0" required placeholder="0 = retirer le budget">
                    </label>
                    <label>Libellé (facultatif)
                        <input type="text" name="libelle" maxlength="255" placeholder="Ex. Budget fournitures">
                    </label>
                    <button type="submit" class="btn principal">Enregistrer le budget</button>
                </form>
                <p class="legende">Un montant de 0 retire le budget du mois choisi. Ressaisir un mois déjà budgété remplace son montant.</p>
            </section>

            <div class="tuiles">
                <div class="tuile"><span>Charges : budget / réel</span><strong><?php echo budgetMontant($totauxSections['charges']['budget']); ?> / <?php echo budgetMontant($totauxSections['charges']['reel']); ?></strong><small>Réalisé : <?php echo budgetTaux($totauxSections['charges']['budget'], $totauxSections['charges']['reel']); ?></small></div>
                <div class="tuile"><span>Produits : budget / réel</span><strong><?php echo budgetMontant($totauxSections['produits']['budget']); ?> / <?php echo budgetMontant($totauxSections['produits']['reel']); ?></strong><small>Réalisé : <?php echo budgetTaux($totauxSections['produits']['budget'], $totauxSections['produits']['reel']); ?></small></div>
                <div class="tuile"><span>Investissements : budget / réel</span><strong><?php echo budgetMontant($totauxSections['investissements']['budget']); ?> / <?php echo budgetMontant($totauxSections['investissements']['reel']); ?></strong><small>Réalisé : <?php echo budgetTaux($totauxSections['investissements']['budget'], $totauxSections['investissements']['reel']); ?></small></div>
                <div class="tuile"><span>Résultat (produits − charges)</span><strong class="<?php echo $resultatReel >= $resultatBudget ? 'favorable' : 'defavorable'; ?>"><?php echo budgetMontant($resultatReel); ?></strong><small>Budgété : <?php echo budgetMontant($resultatBudget); ?></small></div>
            </div>

            <section class="carte">
                <h2>Budget et réalisé par compte</h2>
                <?php if ($lignes === []): ?>
                    <div class="message info">Aucun budget ni aucune écriture de charges, de produits ou d’investissement pour <?php echo (int) $an; ?><?php echo $compteFiltre !== '' ? ' sur les comptes commençant par ' . budgetEchapper($compteFiltre) : ''; ?>.</div>
                <?php else: ?>
                    <div class="tableau">
                        <table class="budget">
                            <thead>
                                <tr>
                                    <th class="gauche">Compte</th>
                                    <?php foreach (BUDGET_MOIS as $nomMois): ?><th><?php echo budgetEchapper($nomMois); ?></th><?php endforeach; ?>
                                    <th>Budget</th>
                                    <th>Réel</th>
                                    <th>Écart</th>
                                    <th>Réalisé</th>
                                    <th>Supprimer un mois</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (BUDGET_SECTIONS as $cleSection => $titreSection): ?>
                                    <?php if (empty($lignes[$cleSection])) { continue; } ?>
                                    <tr class="section"><td colspan="18"><?php echo budgetEchapper($titreSection); ?></td></tr>
                                    <?php foreach ($lignes[$cleSection] as $code => $ligne): ?>
                                        <tr>
                                            <td class="gauche">
                                                <span class="compte"><?php echo budgetEchapper($code); ?></span> <?php echo budgetEchapper($ligne['libelle']); ?>
                                                <?php if ($ligne['sous_comptes'] !== []): ?><span class="sous">dont <?php echo budgetEchapper(implode(', ', $ligne['sous_comptes'])); ?></span><?php endif; ?>
                                            </td>
                                            <?php for ($m = 1; $m <= 12; $m++): $cellule = $ligne['mois'][$m]; ?>
                                                <?php
                                                $depasse = $cellule['budget'] > 0 && ($cleSection === 'produits' ? $cellule['reel'] < $cellule['budget'] : $cellule['reel'] > $cellule['budget']);
                                                $titre = $cellule['budget_ligne'] !== null && $cellule['budget_ligne']['libelle'] !== '' ? ' title="' . budgetEchapper($cellule['budget_ligne']['libelle']) . '"' : '';
                                                ?>
                                                <td<?php echo $titre; ?>>
                                                    <?php echo $cellule['budget'] != 0.0 ? budgetMontant($cellule['budget']) : '<span style="color:#b8bec7">—</span>'; ?>
                                                    <?php if ($cellule['reel'] != 0.0): ?><span class="reel<?php echo $depasse ? ' depasse' : ''; ?>"><?php echo budgetMontant($cellule['reel']); ?></span><?php endif; ?>
                                                </td>
                                            <?php endfor; ?>
                                            <td><?php echo budgetMontant($ligne['budget']); ?></td>
                                            <td><?php echo budgetMontant($ligne['reel']); ?></td>
                                            <td class="<?php echo $ligne['ecart'] >= 0 ? 'favorable' : 'defavorable'; ?>"><?php echo budgetMontant($ligne['ecart']); ?></td>
                                            <td><?php echo budgetTaux($ligne['budget'], $ligne['reel']); ?></td>
                                            <td>
                                                <div class="supprimer-mois">
                                                    <?php for ($m = 1; $m <= 12; $m++): $budgetLigne = $ligne['mois'][$m]['budget_ligne']; ?>
                                                        <?php if ($budgetLigne !== null): ?>
                                                            <form method="post" action="gestion_budgetaire.php" onsubmit="return confirm('Supprimer le budget du compte <?php echo budgetEchapper($code); ?> pour <?php echo budgetEchapper(BUDGET_MOIS_LONGS[$m]); ?> ?');">
                                                                <input type="hidden" name="csrf_token" value="<?php echo budgetEchapper($jetonCsrf); ?>">
                                                                <input type="hidden" name="action" value="delete_budget">
                                                                <input type="hidden" name="id" value="<?php echo (int) $budgetLigne['id']; ?>">
                                                                <input type="hidden" name="annee" value="<?php echo (int) $an; ?>">
                                                                <input type="hidden" name="compte_filtre" value="<?php echo budgetEchapper($compteFiltre); ?>">
                                                                <button type="submit" title="Supprimer le budget de <?php echo budgetEchapper(BUDGET_MOIS_LONGS[$m]); ?>"><?php echo budgetEchapper(BUDGET_MOIS[$m]); ?> ×</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    <?php endfor; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php $total = $totauxSections[$cleSection]; ?>
                                    <tr class="sous-total">
                                        <td class="gauche">Total <?php echo budgetEchapper(mb_strtolower(explode(' (', $titreSection)[0])); ?></td>
                                        <?php for ($m = 1; $m <= 12; $m++): ?>
                                            <td><?php echo budgetMontant($total['mois'][$m]['budget']); ?><span class="reel"><?php echo budgetMontant($total['mois'][$m]['reel']); ?></span></td>
                                        <?php endfor; ?>
                                        <td><?php echo budgetMontant($total['budget']); ?></td>
                                        <td><?php echo budgetMontant($total['reel']); ?></td>
                                        <td class="<?php echo $total['ecart'] >= 0 ? 'favorable' : 'defavorable'; ?>"><?php echo budgetMontant($total['ecart']); ?></td>
                                        <td><?php echo budgetTaux($total['budget'], $total['reel']); ?></td>
                                        <td></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="legende">Dans chaque mois : le budget en haut, le réel en bleu en dessous (en rouge s’il dépasse le budget pour une charge, ou s’il reste en dessous pour un produit). Écart positif (vert) = favorable : dépense sous le budget ou recette au-dessus.</p>
                <?php endif; ?>
            </section>

            <?php if ($horsPerimetre !== []): ?>
                <section class="carte">
                    <h2>Budgets enregistrés sur des comptes non budgétables (<?php echo (int) $an; ?>)</h2>
                    <div class="message info">Ces budgets ont été saisis sur des comptes de bilan (classes 1, 3, 4, 5, ou amortissements 28/29). Ils ne sont pas suivis. Vous pouvez les supprimer.</div>
                    <div class="tableau">
                        <table class="budget">
                            <thead><tr><th class="gauche">Compte</th><th class="gauche">Mois</th><th>Montant</th><th class="gauche">Libellé</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($horsPerimetre as $budget): ?>
                                    <tr>
                                        <td class="gauche"><span class="compte"><?php echo budgetEchapper($budget['compte']); ?></span></td>
                                        <td class="gauche"><?php echo budgetEchapper(BUDGET_MOIS_LONGS[$budget['mois']] ?? (string) $budget['mois']); ?></td>
                                        <td><?php echo budgetMontant($budget['montant']); ?></td>
                                        <td class="gauche"><?php echo budgetEchapper($budget['libelle']); ?></td>
                                        <td>
                                            <form method="post" action="gestion_budgetaire.php" onsubmit="return confirm('Supprimer ce budget du compte <?php echo budgetEchapper($budget['compte']); ?> ?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo budgetEchapper($jetonCsrf); ?>">
                                                <input type="hidden" name="action" value="delete_budget">
                                                <input type="hidden" name="id" value="<?php echo (int) $budget['id']; ?>">
                                                <input type="hidden" name="annee" value="<?php echo (int) $an; ?>">
                                                <input type="hidden" name="compte_filtre" value="<?php echo budgetEchapper($compteFiltre); ?>">
                                                <button type="submit" class="btn contour">Supprimer</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>
</body>
</html>
