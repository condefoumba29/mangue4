<?php
// Clôture mensuelle des journaux : partielle (ajouts encore possibles) ou totale (plus rien).
// Une clôture est définitive : elle ne peut jamais être levée, seulement passée de partielle à totale.
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/journaux.php';
require_once __DIR__ . '/cloture_journaux_commun.php';

function cjEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function cjMontant($valeur): string
{
    return number_format((float) $valeur, 0, ',', ' ');
}

function cjRediriger(int $exercice, string $succes, string $erreur): void
{
    $_SESSION['flash_cloture_journaux'] = [$succes, $erreur];
    header('Location: cloture_journaux.php?exercice=' . $exercice, true, 303);
    exit;
}

// Mois (« AAAA-MM ») couverts par une période [début, fin].
function cjMoisPeriode(string $debut, string $fin): array
{
    $mois = [];
    $courant = new DateTimeImmutable(substr($debut, 0, 7) . '-01');
    $dernier = new DateTimeImmutable(substr($fin, 0, 7) . '-01');
    while ($courant <= $dernier) {
        $mois[] = $courant->format('Y-m');
        $courant = $courant->modify('+1 month');
    }
    return $mois;
}

$erreur = '';
$succes = '';
[$succes, $erreur] = $_SESSION['flash_cloture_journaux'] ?? ['', ''];
unset($_SESSION['flash_cloture_journaux']);

$exercices = [];
$exerciceChoisi = 0;
$moisExercice = [];
$journaux = [];
$clotures = [];
$volumes = [];
$desequilibres = [];
$historique = [];
$aujourdhui = date('Y-m-d');

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    assurerCloturesJournaux($pdo);

    // Exercices : ceux définis (« Créer un exercice »), sinon les années civiles qui contiennent des écritures.
    foreach (exercicesDefinis($pdo) as $ligne) {
        $exercices[(int) $ligne['exercice']] = ['debut' => $ligne['date_debut'], 'fin' => $ligne['date_fin']];
    }
    foreach ($pdo->query('SELECT DISTINCT YEAR(date) AS annee FROM comptes_syscohada8 WHERE date IS NOT NULL') as $ligne) {
        $annee = (int) $ligne['annee'];
        if ($annee < 2000 || $annee > 2100 || isset($exercices[$annee])) {
            continue;
        }
        $chevauche = false;
        foreach ($exercices as $periode) {
            if ($annee . '-01-01' <= $periode['fin'] && $annee . '-12-31' >= $periode['debut']) {
                $chevauche = true;
            }
        }
        if (!$chevauche) {
            $exercices[$annee] = ['debut' => $annee . '-01-01', 'fin' => $annee . '-12-31'];
        }
    }
    $parDefaut = anneeComptableParDefaut();
    // Une année par défaut comprise dans un exercice défini (ex. 2026 dans l'exercice 2027 du 11/12/2026 au
    // 31/12/2027) : on propose cet exercice, sans créer une année civile qui le chevauche.
    if (!isset($exercices[$parDefaut])) {
        foreach ($exercices as $numeroExercice => $periodeExercice) {
            if ($parDefaut . '-01-01' <= $periodeExercice['fin'] && $parDefaut . '-12-31' >= $periodeExercice['debut']) {
                $parDefaut = (int) $numeroExercice;
                break;
            }
        }
    }
    if (!isset($exercices[$parDefaut])) {
        $exercices[$parDefaut] = ['debut' => $parDefaut . '-01-01', 'fin' => $parDefaut . '-12-31'];
    }
    krsort($exercices);
    $exerciceChoisi = (int) ($_POST['exercice'] ?? $_GET['exercice'] ?? $parDefaut);
    if (!isset($exercices[$exerciceChoisi])) {
        $exerciceChoisi = $parDefaut;
    }
    $periode = $exercices[$exerciceChoisi];
    $moisExercice = cjMoisPeriode($periode['debut'], $periode['fin']);

    // Journaux : la liste de saisie et tous les journaux qui contiennent des écritures datées.
    $journaux = array_keys(journauxSaisie($pdo));
    foreach ($pdo->query("SELECT DISTINCT TRIM(type_journal) AS journal FROM comptes_syscohada8
        WHERE date IS NOT NULL AND type_journal IS NOT NULL AND TRIM(type_journal) <> ''") as $ligne) {
        if (!in_array($ligne['journal'], $journaux, true)) {
            $journaux[] = $ligne['journal'];
        }
    }
    natcasesort($journaux);
    $journaux = array_values($journaux);

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'cloturer') {
        $moisDemande = (string) ($_POST['mois'] ?? '');
        $niveau = (string) ($_POST['niveau'] ?? '');
        $choisis = array_values(array_intersect($journaux, array_map('strval', (array) ($_POST['journaux'] ?? []))));

        if (!in_array($moisDemande, $moisExercice, true)) {
            cjRediriger($exerciceChoisi, '', 'Choisissez un mois de l’exercice.');
        }
        if ($moisDemande . '-01' > $aujourdhui) {
            cjRediriger($exerciceChoisi, '', 'Un mois qui n’a pas encore commencé ne peut pas être clôturé.');
        }
        if (!in_array($niveau, ['partielle', 'totale'], true)) {
            cjRediriger($exerciceChoisi, '', 'Choisissez le type de clôture : partielle ou totale.');
        }
        if ($choisis === []) {
            cjRediriger($exerciceChoisi, '', 'Cochez au moins un journal.');
        }
        if (empty($_POST['confirmation'])) {
            cjRediriger($exerciceChoisi, '', 'Cochez la case de confirmation : une clôture ne peut pas être levée.');
        }

        $annee = (int) substr($moisDemande, 0, 4);
        $mois = (int) substr($moisDemande, 5, 2);
        $dateMois = $moisDemande . '-01';
        $utilisateur = mb_substr((string) ($_SESSION['utilisateur_nom'] ?? ''), 0, 150);
        $pieceDesequilibree = $pdo->prepare('SELECT piece FROM comptes_syscohada8
            WHERE TRIM(type_journal) = :journal AND YEAR(date) = :annee AND MONTH(date) = :mois
            GROUP BY piece HAVING SUM(COALESCE(debit, 0)) <> SUM(COALESCE(credit, 0)) ORDER BY piece LIMIT 5');
        $audit = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'journal_audit'")->fetchColumn() > 0
            ? $pdo->prepare('INSERT INTO journal_audit (evenement, utilisateur_id, utilisateur_nom, exercice, ancien_type, detail, adresse_ip)
                VALUES (:evenement, :id, :nom, :exercice, :journal, :detail, :ip)')
            : null;

        $faits = [];
        $ignores = [];
        $refuses = [];
        $pdo->beginTransaction();
        try {
            foreach ($choisis as $journal) {
                $actuel = statutClotureJournal($pdo, $journal, $dateMois);
                if ($actuel === 'totale' || $actuel === $niveau) {
                    $ignores[] = $journal;
                    continue;
                }
                if ($niveau === 'totale') {
                    // Plus aucune correction possible après une clôture totale : les pièces doivent être équilibrées.
                    $pieceDesequilibree->execute([':journal' => $journal, ':annee' => $annee, ':mois' => $mois]);
                    $pieces = $pieceDesequilibree->fetchAll(PDO::FETCH_COLUMN);
                    if ($pieces) {
                        $refuses[] = $journal . ' (pièce' . (count($pieces) > 1 ? 's' : '') . ' déséquilibrée' . (count($pieces) > 1 ? 's' : '') . ' : n° ' . implode(', ', $pieces) . ')';
                        continue;
                    }
                }
                if ($actuel === '') {
                    $pdo->prepare("INSERT INTO clotures_journaux (journal, annee, mois, niveau, partielle_le, partielle_par, totale_le, totale_par)
                        VALUES (:journal, :annee, :mois, :niveau, :partielle_le, :partielle_par, :totale_le, :totale_par)")
                        ->execute([
                            ':journal' => $journal, ':annee' => $annee, ':mois' => $mois, ':niveau' => $niveau,
                            ':partielle_le' => $niveau === 'partielle' ? date('Y-m-d H:i:s') : null,
                            ':partielle_par' => $niveau === 'partielle' ? $utilisateur : null,
                            ':totale_le' => $niveau === 'totale' ? date('Y-m-d H:i:s') : null,
                            ':totale_par' => $niveau === 'totale' ? $utilisateur : null,
                        ]);
                } else {
                    // Partielle → totale : seul renforcement autorisé.
                    $pdo->prepare("UPDATE clotures_journaux SET niveau = 'totale', totale_le = NOW(), totale_par = :par
                        WHERE journal = :journal AND annee = :annee AND mois = :mois AND niveau = 'partielle'")
                        ->execute([':par' => $utilisateur, ':journal' => $journal, ':annee' => $annee, ':mois' => $mois]);
                }
                if ($audit) {
                    $audit->execute([
                        ':evenement' => $niveau === 'totale' ? 'CLOTURE_JOURNAL_TOTALE' : 'CLOTURE_JOURNAL_PARTIELLE',
                        ':id' => (int) ($_SESSION['utilisateur_id'] ?? 0) ?: null,
                        ':nom' => $utilisateur,
                        ':exercice' => $exerciceChoisi,
                        ':journal' => $journal,
                        ':detail' => 'Clôture ' . $niveau . ' du journal « ' . $journal . ' » pour ' . cjLibelleMois($dateMois),
                        ':ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                    ]);
                }
                $faits[] = $journal;
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        $messages = [];
        if ($faits) {
            $messages[] = 'Clôture ' . $niveau . ' de ' . cjLibelleMois($dateMois) . ' enregistrée pour : ' . implode(', ', $faits) . '.';
        }
        if ($ignores) {
            $messages[] = 'Déjà clôturé' . ($niveau === 'partielle' ? ' (partiel ou total)' : ' totalement') . ' : ' . implode(', ', $ignores) . '.';
        }
        cjRediriger(
            $exerciceChoisi,
            implode(' ', $messages),
            $refuses ? 'Clôture totale refusée pour : ' . implode(' ; ', $refuses) . '. Équilibrez ces pièces, puis recommencez.' : ''
        );
    }

    // Tableau de bord : statut, nombre de lignes et pièces déséquilibrées par journal et par mois.
    $stmt = $pdo->prepare('SELECT journal, annee, mois, niveau, partielle_le, partielle_par, totale_le, totale_par
        FROM clotures_journaux WHERE CONCAT(annee, \'-\', LPAD(mois, 2, \'0\')) BETWEEN :debut AND :fin
        ORDER BY annee, mois, journal');
    $stmt->execute([':debut' => substr($periode['debut'], 0, 7), ':fin' => substr($periode['fin'], 0, 7)]);
    foreach ($stmt->fetchAll() as $ligne) {
        $clotures[$ligne['journal']][sprintf('%04d-%02d', $ligne['annee'], $ligne['mois'])] = $ligne;
        $historique[] = $ligne;
    }
    $stmt = $pdo->prepare("SELECT TRIM(type_journal) AS journal, DATE_FORMAT(date, '%Y-%m') AS mois, COUNT(*) AS lignes
        FROM comptes_syscohada8 WHERE date BETWEEN :debut AND :fin AND type_journal IS NOT NULL
        GROUP BY TRIM(type_journal), DATE_FORMAT(date, '%Y-%m')");
    $stmt->execute([':debut' => $periode['debut'], ':fin' => $periode['fin']]);
    foreach ($stmt->fetchAll() as $ligne) {
        $volumes[$ligne['journal']][$ligne['mois']] = (int) $ligne['lignes'];
    }
    $stmt = $pdo->prepare("SELECT journal, mois, COUNT(*) AS nb FROM (
            SELECT TRIM(type_journal) AS journal, DATE_FORMAT(date, '%Y-%m') AS mois, piece
            FROM comptes_syscohada8 WHERE date BETWEEN :debut AND :fin AND type_journal IS NOT NULL
            GROUP BY TRIM(type_journal), DATE_FORMAT(date, '%Y-%m'), piece
            HAVING SUM(COALESCE(debit, 0)) <> SUM(COALESCE(credit, 0))
        ) x GROUP BY journal, mois");
    $stmt->execute([':debut' => $periode['debut'], ':fin' => $periode['fin']]);
    foreach ($stmt->fetchAll() as $ligne) {
        $desequilibres[$ligne['journal']][$ligne['mois']] = (int) $ligne['nb'];
    }
} catch (Throwable $exception) {
    error_log('Clôture des journaux : ' . $exception->getMessage());
    $erreur = messageClotureJournal($exception) ?? 'Une erreur est survenue avec la base de données. Réessayez.';
}

$moisCloturables = array_values(array_filter($moisExercice, static fn($m) => $m . '-01' <= $aujourdhui));
$moisParDefaut = $moisCloturables ? $moisCloturables[count($moisCloturables) - 1] : '';
$jeton = (string) ($_SESSION['csrf_auth'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Clôture des journaux</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .java1 { height: auto; min-height: 100vh; background: #eef0f3; }
        .cases input, .niveaux input, .confirmation input { width: auto; height: auto; margin: 2px 0 0; flex: none; }
        .cj-zone { display: flex; min-height: calc(100vh - 38px); }
        .cj-sidebar { width: 60px; min-width: 60px; }
        .cj-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .aide { margin: 0 0 14px; color: #5b6370; font-size: 13px; line-height: 1.5; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.succes { background: #e9f7ee; border-color: #a7d6b0; color: #1e5d32; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .regles { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; margin-bottom: 4px; }
        .regle { border: 1px solid #e3e6eb; border-radius: 6px; padding: 12px 14px; font-size: 13px; line-height: 1.5; }
        .regle strong { display: block; margin-bottom: 4px; font-size: 14px; }
        .regle.p { border-left: 4px solid #f28c1b; }
        .regle.t { border-left: 4px solid #5b2a86; }
        .filtres, .formulaire { display: flex; flex-wrap: wrap; gap: 14px; align-items: end; }
        .filtres label, .formulaire > label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        select { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; }
        .formulaire { background: #f8f9fb; border: 1px solid #e3e6eb; border-radius: 6px; padding: 14px; }
        .bloc { flex: 1 1 100%; }
        .bloc-titre { font-size: 12px; font-weight: 700; color: #4a515c; margin-bottom: 6px; }
        .cases { display: flex; flex-wrap: wrap; gap: 8px 16px; }
        .cases label { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 400; }
        .niveaux { display: flex; flex-wrap: wrap; gap: 10px; }
        .niveaux label { display: flex; gap: 8px; align-items: flex-start; border: 1px solid #dfe3e8; border-radius: 6px; padding: 9px 12px; background: #fff; font-size: 13px; font-weight: 400; max-width: 380px; cursor: pointer; }
        .formulaire > label.confirmation { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; color: #8f241d; font-weight: 700; }
        .btn { min-height: 38px; border: 1px solid transparent; border-radius: 6px; padding: 0 18px; font-weight: 700; font-size: 14px; cursor: pointer; }
        .btn.principal { background: #d9690b; color: #fff; }
        .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
        .btn.lien { background: none; border: 0; padding: 0; min-height: 0; color: #2c5d8f; font-weight: 400; font-size: 12px; text-decoration: underline; }
        .tableau { overflow-x: auto; }
        table.grille { border-collapse: collapse; font-size: 12px; width: 100%; }
        table.grille th, table.grille td { border: 1px solid #e6e9ee; padding: 6px 7px; text-align: center; white-space: nowrap; }
        table.grille th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; }
        table.grille td.journal { text-align: left; font-weight: 700; background: #fafbfc; position: sticky; left: 0; }
        .etat { display: inline-block; min-width: 22px; padding: 2px 6px; border-radius: 4px; font-weight: 700; }
        .etat.ouvert { color: #8a919c; }
        .etat.partielle { background: #fff1e0; color: #b35600; }
        .etat.totale { background: #efe6f6; color: #5b2a86; }
        .lignes { display: block; color: #8a919c; font-size: 10px; }
        .alerte { display: block; color: #b3261e; font-size: 10px; font-weight: 700; }
        .legende { font-size: 12px; color: #5b6370; margin-top: 10px; }
        table.histo { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.histo th, table.histo td { padding: 7px; border-bottom: 1px solid #eceff3; text-align: left; }
        table.histo th { background: #f3f5f8; font-size: 11px; text-transform: uppercase; color: #4a515c; }
        @media (max-width: 900px) {
            .cj-zone { display: block; }
            .cj-sidebar { display: none; }
            .cj-contenu { padding: 10px; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <div class="oiseau6">Clôture des journaux</div>

    <div class="java3 cj-zone">
        <aside class="java4 cj-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="cj-contenu">
            <section class="carte">
                <h1>Clôture mensuelle des journaux</h1>
                <p class="aide">Clôturez un mois pour un ou plusieurs journaux. <strong>Une clôture est définitive : elle ne peut jamais être levée.</strong> Une clôture partielle peut seulement être renforcée en clôture totale.</p>
                <div class="regles">
                    <div class="regle p"><strong>Clôture partielle</strong>Les écritures déjà passées ne peuvent plus être modifiées ni supprimées. On peut encore <u>ajouter</u> des écritures dans ce journal pour ce mois.</div>
                    <div class="regle t"><strong>Clôture totale (définitive)</strong>Plus aucun ajout, aucune modification, aucune suppression dans ce journal pour ce mois. Toutes les pièces doivent être équilibrées.</div>
                </div>
            </section>

            <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo cjEchapper($erreur); ?></div><?php endif; ?>
            <?php if ($succes !== ''): ?><div class="message succes" role="status"><?php echo cjEchapper($succes); ?></div><?php endif; ?>

            <?php if ($exercices): ?>
            <section class="carte">
                <form method="get" class="filtres" action="cloture_journaux.php">
                    <label>Exercice
                        <select name="exercice" onchange="this.form.submit()">
                            <?php foreach ($exercices as $numero => $p): ?>
                                <option value="<?php echo (int) $numero; ?>" <?php echo $numero === $exerciceChoisi ? 'selected' : ''; ?>><?php echo (int) $numero; ?> (du <?php echo cjEchapper(dateFrControle($p['debut'])); ?> au <?php echo cjEchapper(dateFrControle($p['fin'])); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <noscript><button type="submit" class="btn contour">Afficher</button></noscript>
                </form>
            </section>

            <section class="carte">
                <h2>Clôturer un mois</h2>
                <?php if ($moisCloturables === []): ?>
                    <p class="aide">Aucun mois de cet exercice n’a encore commencé : rien à clôturer.</p>
                <?php else: ?>
                <form method="post" class="formulaire" action="cloture_journaux.php" onsubmit="return confirm('Confirmer la clôture ? Elle est DÉFINITIVE et ne pourra jamais être levée.');">
                    <input type="hidden" name="csrf_token" value="<?php echo cjEchapper($jeton); ?>">
                    <input type="hidden" name="action" value="cloturer">
                    <input type="hidden" name="exercice" value="<?php echo (int) $exerciceChoisi; ?>">
                    <label>Mois
                        <select name="mois" required>
                            <?php foreach ($moisCloturables as $m): ?>
                                <option value="<?php echo cjEchapper($m); ?>" <?php echo $m === $moisParDefaut ? 'selected' : ''; ?>><?php echo cjEchapper(ucfirst(cjLibelleMois($m . '-01'))); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <div class="bloc">
                        <div class="bloc-titre">Journaux à clôturer
                            <button type="button" class="btn lien" onclick="document.querySelectorAll('.case-journal').forEach(c => c.checked = true)">tout cocher</button> ·
                            <button type="button" class="btn lien" onclick="document.querySelectorAll('.case-journal').forEach(c => c.checked = false)">tout décocher</button>
                        </div>
                        <div class="cases">
                            <?php foreach ($journaux as $journal): ?>
                                <label><input type="checkbox" class="case-journal" name="journaux[]" value="<?php echo cjEchapper($journal); ?>"> <?php echo cjEchapper($journal); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="bloc">
                        <div class="bloc-titre">Type de clôture
                            <button type="button" class="btn lien" onclick="document.querySelectorAll('input[name=niveau]').forEach(c => c.checked = false)">tout décocher</button>
                        </div>
                        <div class="niveaux">
                            <label><input type="radio" name="niveau" value="partielle" required> <span><strong>Partielle</strong> — ajout encore possible, pas de modification ni de suppression.</span></label>
                            <label><input type="radio" name="niveau" value="totale" required> <span><strong>Totale</strong> — plus aucun ajout, aucune modification, aucune suppression.</span></label>
                        </div>
                    </div>

                    <label class="confirmation bloc"><input type="checkbox" name="confirmation" value="1" required> Je comprends que cette clôture est définitive et ne pourra jamais être levée.</label>
                    <button type="submit" class="btn principal">Clôturer</button>
                </form>
                <?php endif; ?>
            </section>

            <section class="carte">
                <h2>État des journaux — exercice <?php echo (int) $exerciceChoisi; ?></h2>
                <div class="tableau">
                    <table class="grille">
                        <thead>
                            <tr>
                                <th>Journal</th>
                                <?php foreach ($moisExercice as $m): ?>
                                    <th><?php echo cjEchapper(['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][(int) substr($m, 5, 2)] . ' ' . substr($m, 2, 2)); ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($journaux as $journal): ?>
                                <tr>
                                    <td class="journal"><?php echo cjEchapper($journal); ?></td>
                                    <?php foreach ($moisExercice as $m): ?>
                                        <?php $statut = $clotures[$journal][$m]['niveau'] ?? ''; ?>
                                        <td>
                                            <?php if ($statut === 'totale'): ?>
                                                <span class="etat totale" title="Clôture totale">T</span>
                                            <?php elseif ($statut === 'partielle'): ?>
                                                <span class="etat partielle" title="Clôture partielle">P</span>
                                            <?php else: ?>
                                                <span class="etat ouvert" title="Ouvert">—</span>
                                            <?php endif; ?>
                                            <?php if (!empty($volumes[$journal][$m])): ?><span class="lignes"><?php echo (int) $volumes[$journal][$m]; ?> l.</span><?php endif; ?>
                                            <?php if (!empty($desequilibres[$journal][$m])): ?><span class="alerte" title="Pièce(s) déséquilibrée(s)">⚠ <?php echo (int) $desequilibres[$journal][$m]; ?></span><?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="legende"><span class="etat ouvert">—</span> ouvert · <span class="etat partielle">P</span> clôture partielle · <span class="etat totale">T</span> clôture totale · « 12 l. » = nombre de lignes d’écriture · <span class="alerte" style="display:inline">⚠</span> = pièces déséquilibrées (empêchent la clôture totale).</p>
            </section>

            <section class="carte">
                <h2>Historique des clôtures — exercice <?php echo (int) $exerciceChoisi; ?></h2>
                <?php if ($historique === []): ?>
                    <p class="aide">Aucune clôture pour cet exercice.</p>
                <?php else: ?>
                    <div class="tableau">
                        <table class="histo">
                            <thead><tr><th>Mois</th><th>Journal</th><th>État</th><th>Clôture partielle</th><th>Clôture totale</th></tr></thead>
                            <tbody>
                                <?php foreach ($historique as $ligne): ?>
                                    <tr>
                                        <td><?php echo cjEchapper(ucfirst(cjLibelleMois(sprintf('%04d-%02d-01', $ligne['annee'], $ligne['mois'])))); ?></td>
                                        <td><?php echo cjEchapper($ligne['journal']); ?></td>
                                        <td><span class="etat <?php echo cjEchapper($ligne['niveau']); ?>"><?php echo $ligne['niveau'] === 'totale' ? 'Totale' : 'Partielle'; ?></span></td>
                                        <td><?php echo $ligne['partielle_le'] ? cjEchapper(date('d/m/Y H:i', strtotime($ligne['partielle_le'])) . ($ligne['partielle_par'] ? ' — ' . $ligne['partielle_par'] : '')) : '—'; ?></td>
                                        <td><?php echo $ligne['totale_le'] ? cjEchapper(date('d/m/Y H:i', strtotime($ligne['totale_le'])) . ($ligne['totale_par'] ? ' — ' . $ligne['totale_par'] : '')) : '—'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </main>
    </div>
</div>
</body>
</html>
