<?php
// Lettrage des comptes (comme dans Sage 100 : Traitement › Lettrage).
//   - lettrage manuel : on coche des lignes d'un même compte dont les débits égalent les crédits ;
//   - lettrage automatique : montants identiques débit / crédit, puis compte soldé ;
//   - délettrage : retire un code de lettrage (toutes les lignes qui le portent).
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/lettrage_commun.php';

function ltEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function ltMontant($valeur): string
{
    return montantFormate((float) $valeur);
}

function ltUrl(array $parametres): string
{
    $parametres = array_filter($parametres, static fn($v) => $v !== '' && $v !== null && $v !== 0);
    return 'lettrage.php' . ($parametres ? '?' . http_build_query($parametres) : '');
}

function ltRediriger(array $parametres, string $succes, string $erreur = ''): void
{
    $_SESSION['flash_lettrage'] = [$succes, $erreur];
    header('Location: ' . ltUrl($parametres), true, 303);
    exit;
}

// Lettre un groupe de lignes (déjà vérifié : même compte, non lettrées, équilibré).
function ltLettrerGroupe(PDO $pdo, int $compte, array $ids, string $mode, string $utilisateur): string
{
    $lettre = prochaineLettre($pdo, $compte);
    $insertion = $pdo->prepare('INSERT INTO lettrages (ligne_id, compte, lettre, mode, lettre_le, lettre_par)
        VALUES (:id, :compte, :lettre, :mode, NOW(), :par)');
    foreach ($ids as $id) {
        $insertion->execute([':id' => (int) $id, ':compte' => $compte, ':lettre' => $lettre, ':mode' => $mode, ':par' => $utilisateur]);
    }
    return $lettre;
}

// Lettrage automatique d'un compte sur une période. Renvoie le nombre de codes créés.
function ltLettrageAutomatique(PDO $pdo, int $compte, string $debut, string $fin, bool $parMontant, bool $siSolde, string $utilisateur): int
{
    $stmt = $pdo->prepare('SELECT e.id, COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit
        FROM comptes_syscohada8 e
        LEFT JOIN lettrages l ON l.ligne_id = e.id
        WHERE e.compte = :compte AND e.date IS NOT NULL AND e.date BETWEEN :debut AND :fin
          AND l.ligne_id IS NULL AND (COALESCE(e.debit, 0) <> 0 OR COALESCE(e.credit, 0) <> 0)
        ORDER BY e.date, e.piece, e.id
        FOR UPDATE');
    $stmt->execute([':compte' => $compte, ':debut' => $debut, ':fin' => $fin]);
    $lignes = $stmt->fetchAll();
    $codes = 0;

    if ($parMontant) {
        // Une ligne au débit et une ligne au crédit du même montant, les plus anciennes d'abord.
        $creditsLibres = [];
        foreach ($lignes as $index => $ligne) {
            $solde = (float) $ligne['debit'] - (float) $ligne['credit'];
            if ($solde < 0) {
                $creditsLibres[number_format(-$solde, 2, '.', '')][] = $index; // clé texte : un montant décimal ne peut pas servir de clé de tableau
            }
        }
        $utilisees = [];
        foreach ($lignes as $index => $ligne) {
            $solde = (float) $ligne['debit'] - (float) $ligne['credit'];
            $cle = number_format($solde, 2, '.', '');
            if ($solde <= 0 || empty($creditsLibres[$cle])) {
                continue;
            }
            $indexCredit = array_shift($creditsLibres[$cle]);
            ltLettrerGroupe($pdo, $compte, [(int) $ligne['id'], (int) $lignes[$indexCredit]['id']], 'automatique', $utilisateur);
            $utilisees[$index] = true;
            $utilisees[$indexCredit] = true;
            $codes++;
        }
        $lignes = array_values(array_filter($lignes, static fn($l, $i) => !isset($utilisees[$i]), ARRAY_FILTER_USE_BOTH));
    }

    if ($siSolde && count($lignes) >= 2) {
        // Le reste du compte se solde : un seul code pour toutes les lignes restantes.
        $totalDebit = array_sum(array_map(static fn($l) => (float) $l['debit'], $lignes));
        $totalCredit = array_sum(array_map(static fn($l) => (float) $l['credit'], $lignes));
        if (montantsEgaux($totalDebit, $totalCredit) && $totalDebit > 0) {
            ltLettrerGroupe($pdo, $compte, array_map(static fn($l) => (int) $l['id'], $lignes), 'automatique', $utilisateur);
            $codes++;
        }
    }
    return $codes;
}

$erreur = '';
$succes = '';
[$succes, $erreur] = $_SESSION['flash_lettrage'] ?? ['', ''];
unset($_SESSION['flash_lettrage']);

$exercices = [];
$comptes = [];
$lignes = [];
$groupesDesequilibres = [];
$compteChoisi = 0;
$etat = 'non';
$periodeChoisie = '';
$debut = '1900-01-01';
$fin = '2999-12-31';
$totaux = ['debit' => 0, 'credit' => 0, 'nl_debit' => 0, 'nl_credit' => 0];

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    assurerLettrages($pdo);

    // Périodes : exercices définis, sinon années civiles qui contiennent des écritures.
    foreach (exercicesDefinis($pdo) as $ligne) {
        $exercices[(int) $ligne['exercice']] = ['debut' => $ligne['date_debut'], 'fin' => $ligne['date_fin']];
    }
    foreach ($pdo->query('SELECT DISTINCT YEAR(date) AS annee FROM comptes_syscohada8 WHERE date IS NOT NULL') as $ligne) {
        $annee = (int) $ligne['annee'];
        if ($annee < 2000 || $annee > 2100 || isset($exercices[$annee])) {
            continue;
        }
        $chevauche = false;
        foreach ($exercices as $p) {
            if ($annee . '-01-01' <= $p['fin'] && $annee . '-12-31' >= $p['debut']) {
                $chevauche = true;
            }
        }
        if (!$chevauche) {
            $exercices[$annee] = ['debut' => $annee . '-01-01', 'fin' => $annee . '-12-31'];
        }
    }
    krsort($exercices);

    $source = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
    $compteChoisi = (int) ($source['compte'] ?? 0);
    $etat = in_array($source['etat'] ?? '', ['non', 'oui', 'tous'], true) ? $source['etat'] : 'non';
    $periodeChoisie = (string) ($source['periode'] ?? '');
    if ($periodeChoisie === '') {
        // Par défaut : l'exercice qui contient aujourd'hui, sinon le plus récent.
        foreach ($exercices as $numero => $p) {
            if (date('Y-m-d') >= $p['debut'] && date('Y-m-d') <= $p['fin']) {
                $periodeChoisie = (string) $numero;
                break;
            }
        }
        if ($periodeChoisie === '' && $exercices) {
            $periodeChoisie = (string) array_key_first($exercices);
        }
    }
    if ($periodeChoisie !== 'tout' && isset($exercices[(int) $periodeChoisie])) {
        $debut = $exercices[(int) $periodeChoisie]['debut'];
        $fin = $exercices[(int) $periodeChoisie]['fin'];
    } else {
        $periodeChoisie = 'tout';
    }
    $retour = ['compte' => $compteChoisi, 'etat' => $etat, 'periode' => $periodeChoisie];

    // ----- Actions -----
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        $utilisateur = mb_substr((string) ($_SESSION['utilisateur_nom'] ?? ''), 0, 150);
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['lignes'] ?? [])))));

        if ($action === 'lettrer') {
            if (count($ids) < 2) {
                ltRediriger($retour, '', 'Cochez au moins deux lignes à lettrer.');
            }
            $pdo->beginTransaction();
            $marqueurs = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT e.id, e.compte, COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit, l.lettre
                FROM comptes_syscohada8 e LEFT JOIN lettrages l ON l.ligne_id = e.id
                WHERE e.id IN ($marqueurs) AND e.date IS NOT NULL FOR UPDATE");
            $stmt->execute($ids);
            $choisies = $stmt->fetchAll();
            $erreurLettrage = '';
            if (count($choisies) !== count($ids)) {
                $erreurLettrage = 'Une des lignes cochées n’existe plus. Rechargez la page.';
            } elseif (count(array_unique(array_column($choisies, 'compte'))) > 1) {
                $erreurLettrage = 'Les lignes à lettrer doivent appartenir au même compte.';
            } elseif (array_filter($choisies, static fn($l) => $l['lettre'] !== null)) {
                $erreurLettrage = 'Une des lignes cochées est déjà lettrée. Délettrez-la d’abord.';
            } else {
                $totalDebit = array_sum(array_map(static fn($l) => (float) $l['debit'], $choisies));
                $totalCredit = array_sum(array_map(static fn($l) => (float) $l['credit'], $choisies));
                if (!montantsEgaux($totalDebit, $totalCredit)) {
                    $erreurLettrage = 'Lettrage impossible : débit ' . ltMontant($totalDebit) . ' ≠ crédit ' . ltMontant($totalCredit)
                        . ' (écart ' . ltMontant(abs($totalDebit - $totalCredit)) . '). Les lignes lettrées doivent se solder.';
                }
            }
            if ($erreurLettrage !== '') {
                $pdo->rollBack();
                ltRediriger($retour, '', $erreurLettrage);
            }
            $lettre = ltLettrerGroupe($pdo, (int) $choisies[0]['compte'], $ids, 'manuel', $utilisateur);
            $pdo->commit();
            ltRediriger($retour, count($ids) . ' lignes lettrées avec le code « ' . $lettre . ' ».');
        }

        if ($action === 'delettrer') {
            if ($ids === []) {
                ltRediriger($retour, '', 'Cochez les lignes lettrées à délettrer.');
            }
            $pdo->beginTransaction();
            $marqueurs = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $pdo->prepare("SELECT DISTINCT compte, lettre FROM lettrages WHERE ligne_id IN ($marqueurs) FOR UPDATE");
            $stmt->execute($ids);
            $groupes = $stmt->fetchAll();
            if ($groupes === []) {
                $pdo->rollBack();
                ltRediriger($retour, '', 'Aucune des lignes cochées n’est lettrée.');
            }
            $suppression = $pdo->prepare('DELETE FROM lettrages WHERE compte = :compte AND lettre = :lettre');
            $nb = 0;
            foreach ($groupes as $groupe) {
                $suppression->execute([':compte' => (int) $groupe['compte'], ':lettre' => $groupe['lettre']]);
                $nb += $suppression->rowCount();
            }
            $pdo->commit();
            ltRediriger($retour, 'Délettrage effectué : code' . (count($groupes) > 1 ? 's ' : ' ')
                . implode(', ', array_column($groupes, 'lettre')) . ' retiré' . (count($groupes) > 1 ? 's' : '') . ' (' . $nb . ' lignes).');
        }

        if ($action === 'automatique') {
            $parMontant = !empty($_POST['par_montant']);
            $siSolde = !empty($_POST['si_solde']);
            if (!$parMontant && !$siSolde) {
                ltRediriger($retour, '', 'Choisissez au moins une méthode de lettrage automatique.');
            }
            $portee = (string) ($_POST['portee'] ?? 'compte');
            if ($portee === 'compte') {
                if ($compteChoisi <= 0) {
                    ltRediriger($retour, '', 'Choisissez d’abord un compte.');
                }
                $cibles = [$compteChoisi];
            } else {
                $prefixe = $portee === 'tiers' ? '4' : '';
                $stmt = $pdo->prepare("SELECT DISTINCT compte FROM comptes_syscohada8
                    WHERE date IS NOT NULL AND compte <> 0 AND date BETWEEN :debut AND :fin
                      AND CAST(compte AS CHAR) LIKE :prefixe ORDER BY compte");
                $stmt->execute([':debut' => $debut, ':fin' => $fin, ':prefixe' => $prefixe . '%']);
                $cibles = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            }
            $pdo->beginTransaction();
            $codes = 0;
            $comptesTouches = 0;
            foreach ($cibles as $compte) {
                $faits = ltLettrageAutomatique($pdo, $compte, $debut, $fin, $parMontant, $siSolde, $utilisateur);
                $codes += $faits;
                $comptesTouches += $faits > 0 ? 1 : 0;
            }
            $pdo->commit();
            ltRediriger($retour, $codes > 0
                ? 'Lettrage automatique : ' . $codes . ' code' . ($codes > 1 ? 's' : '') . ' créé' . ($codes > 1 ? 's' : '')
                    . ($portee === 'compte' ? '.' : ' sur ' . $comptesTouches . ' compte' . ($comptesTouches > 1 ? 's' : '') . '.')
                : 'Lettrage automatique : aucune ligne ne correspond aux méthodes choisies.');
        }

        ltRediriger($retour, '', 'Action inconnue.');
    }

    // ----- Comptes mouvementés sur la période -----
    $stmt = $pdo->prepare("SELECT e.compte,
            MAX(NULLIF(TRIM(e.intitule_compte), '')) AS intitule,
            SUM(CASE WHEN l.ligne_id IS NULL AND (COALESCE(e.debit,0) <> 0 OR COALESCE(e.credit,0) <> 0) THEN 1 ELSE 0 END) AS non_lettrees
        FROM comptes_syscohada8 e
        LEFT JOIN lettrages l ON l.ligne_id = e.id
        WHERE e.date IS NOT NULL AND e.compte <> 0 AND e.date BETWEEN :debut AND :fin
        GROUP BY e.compte ORDER BY CAST(e.compte AS CHAR)");
    $stmt->execute([':debut' => $debut, ':fin' => $fin]);
    // ----- Tiers du plan tiers ayant des écritures, puis les autres comptes mouvementés sur la période -----
    $mouvementes = [];
    foreach ($stmt->fetchAll() as $ligne) {
        $mouvementes[(int) $ligne['compte']] = $ligne;
    }
    $tiersPlan = $pdo->query("SELECT TRIM(compte_collectif) AS collectif, TRIM(numero_tiers) AS numero, intitule
        FROM plan_tiers ORDER BY intitule, numero_tiers")->fetchAll();
    foreach ($tiersPlan as $t) {
        $numeroCompte = $t['collectif'] . $t['numero'];
        if (!preg_match('/^[0-9]{2,12}$/', $numeroCompte) || (int) $numeroCompte > 2147483647) {
            continue;
        }
        $numeroCompte = (int) $numeroCompte;
        if (!isset($mouvementes[$numeroCompte])) {
            continue; // tiers sans écriture sur la période : rien à lettrer
        }
        $comptes[$numeroCompte] = [
            'compte' => $numeroCompte,
            'intitule' => trim((string) $t['intitule']) ?: ($mouvementes[$numeroCompte]['intitule'] ?? ''),
            'non_lettrees' => $mouvementes[$numeroCompte]['non_lettrees'] ?? 0,
            'tiers' => true,
            'mouvemente' => isset($mouvementes[$numeroCompte]),
        ];
    }
    foreach ($mouvementes as $numeroCompte => $ligne) {
        if (!isset($comptes[$numeroCompte])) {
            $comptes[$numeroCompte] = $ligne + ['tiers' => false, 'mouvemente' => true];
        }
    }
    if ($compteChoisi === 0 && $comptes) {
        // Par défaut : le premier tiers qui a des lignes non lettrées, sinon le premier compte de classe 4 dans ce cas,
        // sinon le premier tiers.
        foreach ([static fn($n, $c) => $c['tiers'] && (int) $c['non_lettrees'] > 0,
                  static fn($n, $c) => str_starts_with((string) $n, '4') && (int) $c['non_lettrees'] > 0,
                  static fn($n, $c) => $c['tiers']] as $critere) {
            foreach ($comptes as $numero => $c) {
                if ($critere($numero, $c)) {
                    $compteChoisi = $numero;
                    break 2;
                }
            }
        }
    }

    // ----- Lignes du compte choisi -----
    if ($compteChoisi > 0) {
        $stmt = $pdo->prepare("SELECT e.id, e.date, TRIM(e.type_journal) AS journal, e.piece, e.libelle_piece,
                COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit, l.lettre, l.mode, l.lettre_le
            FROM comptes_syscohada8 e
            LEFT JOIN lettrages l ON l.ligne_id = e.id
            WHERE e.compte = :compte AND e.date IS NOT NULL AND e.date BETWEEN :debut AND :fin
              AND (COALESCE(e.debit, 0) <> 0 OR COALESCE(e.credit, 0) <> 0)
            ORDER BY e.date, e.piece, e.id");
        $stmt->execute([':compte' => $compteChoisi, ':debut' => $debut, ':fin' => $fin]);
        foreach ($stmt->fetchAll() as $ligne) {
            $totaux['debit'] += (float) $ligne['debit'];
            $totaux['credit'] += (float) $ligne['credit'];
            if ($ligne['lettre'] === null) {
                $totaux['nl_debit'] += (float) $ligne['debit'];
                $totaux['nl_credit'] += (float) $ligne['credit'];
            }
            if ($etat === 'tous' || ($etat === 'non') === ($ligne['lettre'] === null)) {
                $lignes[] = $ligne;
            }
        }
        // Codes dont les lignes ne se soldent plus (ligne modifiée ou supprimée depuis le lettrage).
        $stmt = $pdo->prepare('SELECT l.lettre FROM lettrages l JOIN comptes_syscohada8 e ON e.id = l.ligne_id
            WHERE l.compte = :compte GROUP BY l.lettre
            HAVING SUM(COALESCE(e.debit, 0)) <> SUM(COALESCE(e.credit, 0))');
        $stmt->execute([':compte' => $compteChoisi]);
        $groupesDesequilibres = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Lettrage : ' . $exception->getMessage());
    $erreur = 'Une erreur est survenue avec la base de données. Réessayez.';
}

$numerosComptes = array_keys($comptes);
$position = array_search($compteChoisi, $numerosComptes, true);
$comptePrecedent = $position !== false && $position > 0 ? $numerosComptes[$position - 1] : null;
$compteSuivant = $position !== false && $position < count($numerosComptes) - 1 ? $numerosComptes[$position + 1] : null;
$intituleCompte = $comptes[$compteChoisi]['intitule'] ?? '';
$jeton = (string) ($_SESSION['csrf_auth'] ?? '');
$soldeNonLettre = $totaux['nl_debit'] - $totaux['nl_credit'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lettrage des comptes</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .java1 { height: auto; min-height: 100vh; background: #eef0f3; }
        .lt-zone { display: flex; min-height: calc(100vh - 38px); }
        .lt-sidebar { width: 60px; min-width: 60px; }
        .lt-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h1, .carte h2 { text-align: left; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .aide { margin: 0; color: #5b6370; font-size: 13px; line-height: 1.5; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.succes { background: #e9f7ee; border-color: #a7d6b0; color: #1e5d32; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .filtres { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .filtres label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .filtres select { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; max-width: 100%; }
        .filtres .lt-compte select { min-width: 320px; }
        .navigation { display: flex; gap: 6px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 36px; border: 1px solid transparent; border-radius: 6px; padding: 0 14px; font-weight: 700; font-size: 13px; cursor: pointer; text-decoration: none; box-sizing: border-box; }
        .btn.principal { background: #1f6f43; color: #fff; }
        .btn.principal:disabled { background: #a9c3b4; cursor: not-allowed; }
        .btn.contour { background: #fff; color: #2c5d8f; border-color: #b8cde2; }
        .btn.danger { background: #fff; color: #a8261c; border-color: #eab4ae; }
        .btn.inactif { opacity: .4; pointer-events: none; }
        .resume { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-top: 14px; }
        .resume div { background: #f8f9fb; border: 1px solid #e3e6eb; border-radius: 6px; padding: 8px 10px; font-size: 12px; color: #5b6370; }
        .resume strong { display: block; font-size: 15px; color: #2b2f36; margin-top: 2px; }
        .tableau { overflow-x: auto; }
        table.lignes { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.lignes th, table.lignes td { padding: 7px 8px; border-bottom: 1px solid #eceff3; text-align: left; white-space: nowrap; }
        table.lignes td, table.lignes th { border-left: 0; border-right: 0; }
        table.lignes th { background: #f3f5f8; font-size: 11px; text-transform: uppercase; color: #4a515c; position: sticky; top: 0; }
        table.lignes td.libelle { white-space: normal; min-width: 180px; }
        table.lignes .nombre { text-align: right; font-variant-numeric: tabular-nums; }
        table.lignes tr.lettree td { color: #6b7280; }
        table.lignes tr.choisie td { background: #fff7e6; }
        table.lignes input[type=checkbox] { width: auto; height: auto; margin: 0; }
        .code { display: inline-block; min-width: 34px; padding: 2px 6px; border-radius: 4px; background: #e7f1ea; color: #1e5d32; font-weight: 700; text-align: center; letter-spacing: .5px; }
        .code.auto { background: #e8eef8; color: #2c4f80; }
        .code.alerte { background: #fdeceb; color: #a8261c; }
        .selection { position: sticky; bottom: 0; display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; justify-content: space-between;
            margin-top: 12px; padding: 10px 12px; background: #fff; border: 1px solid #dfe3e8; border-radius: 6px; box-shadow: 0 -2px 8px rgba(20, 30, 50, .06); font-size: 13px; }
        .selection .chiffres { display: flex; flex-wrap: wrap; gap: 6px 16px; }
        .ecart.ok { color: #1e5d32; font-weight: 700; }
        .ecart.ko { color: #a8261c; font-weight: 700; }
        .selection .boutons { display: flex; gap: 8px; flex-wrap: wrap; }
        .auto-form { display: flex; flex-wrap: wrap; gap: 10px 22px; align-items: center; font-size: 13px; }
        .auto-form fieldset { border: 1px solid #e3e6eb; border-radius: 6px; padding: 8px 12px; margin: 0; display: flex; flex-wrap: wrap; gap: 6px 16px; }
        .auto-form legend { font-size: 12px; font-weight: 700; color: #4a515c; padding: 0 4px; }
        .auto-form label { display: inline-flex; align-items: center; gap: 6px; }
        .auto-form input { width: auto; height: auto; margin: 0; }
        .vide { padding: 18px; text-align: center; color: #6b7280; font-size: 13px; }
        @media (max-width: 900px) {
            .lt-zone { display: block; }
            .lt-sidebar { display: none; }
            .lt-contenu { padding: 10px; }
            .filtres .lt-compte, .filtres .lt-compte select { min-width: 0; width: 100%; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <div class="oiseau6">Lettrage</div>

    <div class="java3 lt-zone">
        <aside class="java4 lt-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="lt-contenu">
            <section class="carte">
                <h1>Lettrage des comptes</h1>
                <p class="aide">Rapprochez les lignes d’un compte qui se soldent (une facture et son règlement, par exemple) : cochez-les, puis « Lettrer ».
                    Elles reçoivent un code commun (AAA, AAB…). Une pièce qui contient une ligne lettrée ne peut plus être modifiée ni supprimée tant qu’elle n’est pas délettrée.</p>
            </section>

            <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo ltEchapper($erreur); ?></div><?php endif; ?>
            <?php if ($succes !== ''): ?><div class="message succes" role="status"><?php echo ltEchapper($succes); ?></div><?php endif; ?>

            <section class="carte">
                <form method="get" class="filtres" action="lettrage.php">
                    <label class="lt-compte">Compte
                        <select name="compte" onchange="this.form.submit()">
                            <?php if (!$comptes): ?><option value="0">Aucune écriture sur la période</option><?php endif; ?>
                            <?php $classe = null; ?>
                            <?php foreach ($comptes as $numero => $c): ?>
                                <?php $classeCompte = !empty($c['tiers']) ? 'T' : substr((string) $numero, 0, 1); ?>
                                <?php if ($classeCompte !== $classe): ?>
                                    <?php if ($classe !== null): ?></optgroup><?php endif; ?>
                                    <optgroup label="<?php echo $classeCompte === 'T' ? 'Tiers (plan tiers)' : 'Classe ' . ltEchapper($classeCompte); ?>">
                                    <?php $classe = $classeCompte; ?>
                                <?php endif; ?>
                                <option value="<?php echo (int) $numero; ?>" <?php echo $numero === $compteChoisi ? 'selected' : ''; ?>>
                                    <?php echo ltEchapper($numero . ($c['intitule'] ? ' - ' . $c['intitule'] : '') . (empty($c['mouvemente']) ? ' (aucune écriture)' : ((int) $c['non_lettrees'] > 0 ? ' (' . (int) $c['non_lettrees'] . ' non lettrée' . ((int) $c['non_lettrees'] > 1 ? 's' : '') . ')' : ' ✓'))); ?>
                                </option>
                            <?php endforeach; ?>
                            <?php if ($classe !== null): ?></optgroup><?php endif; ?>
                        </select>
                    </label>
                    <label>Lignes
                        <select name="etat" onchange="this.form.submit()">
                            <option value="non" <?php echo $etat === 'non' ? 'selected' : ''; ?>>Non lettrées</option>
                            <option value="oui" <?php echo $etat === 'oui' ? 'selected' : ''; ?>>Lettrées</option>
                            <option value="tous" <?php echo $etat === 'tous' ? 'selected' : ''; ?>>Toutes</option>
                        </select>
                    </label>
                    <label>Période
                        <select name="periode" onchange="this.form.submit()">
                            <?php foreach ($exercices as $numero => $p): ?>
                                <option value="<?php echo (int) $numero; ?>" <?php echo (string) $numero === $periodeChoisie ? 'selected' : ''; ?>>Exercice <?php echo (int) $numero; ?> (<?php echo ltEchapper(dateFrControle($p['debut'])); ?> – <?php echo ltEchapper(dateFrControle($p['fin'])); ?>)</option>
                            <?php endforeach; ?>
                            <option value="tout" <?php echo $periodeChoisie === 'tout' ? 'selected' : ''; ?>>Toutes les dates</option>
                        </select>
                    </label>
                    <div class="navigation">
                        <a class="btn contour <?php echo $comptePrecedent === null ? 'inactif' : ''; ?>" href="<?php echo ltEchapper(ltUrl(['compte' => $comptePrecedent, 'etat' => $etat, 'periode' => $periodeChoisie])); ?>" title="Compte précédent">◀</a>
                        <a class="btn contour <?php echo $compteSuivant === null ? 'inactif' : ''; ?>" href="<?php echo ltEchapper(ltUrl(['compte' => $compteSuivant, 'etat' => $etat, 'periode' => $periodeChoisie])); ?>" title="Compte suivant">▶</a>
                    </div>
                    <noscript><button type="submit" class="btn contour">Afficher</button></noscript>
                </form>

                <?php if ($compteChoisi > 0): ?>
                    <div class="resume">
                        <div>Total débit<strong><?php echo ltMontant($totaux['debit']); ?></strong></div>
                        <div>Total crédit<strong><?php echo ltMontant($totaux['credit']); ?></strong></div>
                        <div>Solde du compte<strong><?php echo ltMontant(abs($totaux['debit'] - $totaux['credit'])); ?> <?php echo $totaux['debit'] >= $totaux['credit'] ? 'D' : 'C'; ?></strong></div>
                        <div>Solde non lettré<strong><?php echo ltMontant(abs($soldeNonLettre)); ?> <?php echo $soldeNonLettre >= 0 ? 'D' : 'C'; ?></strong></div>
                    </div>
                <?php endif; ?>
            </section>

            <?php if ($compteChoisi > 0): ?>
            <section class="carte">
                <h2><?php echo ltEchapper($compteChoisi . ($intituleCompte ? ' - ' . $intituleCompte : '')); ?></h2>
                <?php if ($groupesDesequilibres): ?>
                    <div class="message erreur">Code<?php echo count($groupesDesequilibres) > 1 ? 's' : ''; ?> <?php echo ltEchapper(implode(', ', array_keys($groupesDesequilibres))); ?> : les lignes ne se soldent plus (une ligne a été supprimée). Délettrez puis relettrez.</div>
                <?php endif; ?>
                <form method="post" action="lettrage.php" id="form-lettrage">
                    <input type="hidden" name="csrf_token" value="<?php echo ltEchapper($jeton); ?>">
                    <input type="hidden" name="compte" value="<?php echo (int) $compteChoisi; ?>">
                    <input type="hidden" name="etat" value="<?php echo ltEchapper($etat); ?>">
                    <input type="hidden" name="periode" value="<?php echo ltEchapper($periodeChoisie); ?>">
                    <div class="tableau">
                        <table class="lignes">
                            <thead>
                                <tr>
                                    <th><input type="checkbox" id="tout" title="Tout cocher / décocher" aria-label="Tout cocher"></th>
                                    <th>Date</th>
                                    <th>Journal</th>
                                    <th>Pièce</th>
                                    <th>Libellé</th>
                                    <th class="nombre">Débit</th>
                                    <th class="nombre">Crédit</th>
                                    <th>Lettre</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($lignes === []): ?>
                                    <tr><td colspan="8" class="vide"><?php echo abs($totaux['debit']) + abs($totaux['credit']) < 0.0000001 ? 'Aucune écriture sur ce compte pour la période choisie. Pour un tiers, choisissez-le lui-même (et non le compte collectif) lors de la saisie.' : ($etat === 'non' ? 'Toutes les lignes de ce compte sont lettrées sur la période.' : 'Aucune ligne.'); ?></td></tr>
                                <?php endif; ?>
                                <?php foreach ($lignes as $ligne): ?>
                                    <tr class="<?php echo $ligne['lettre'] !== null ? 'lettree' : ''; ?>">
                                        <td><input type="checkbox" class="case-ligne" name="lignes[]" value="<?php echo (int) $ligne['id']; ?>"
                                            data-debit="<?php echo (float) $ligne['debit']; ?>" data-credit="<?php echo (float) $ligne['credit']; ?>"
                                            data-lettree="<?php echo $ligne['lettre'] !== null ? 1 : 0; ?>" data-lettre="<?php echo ltEchapper((string) $ligne['lettre']); ?>"></td>
                                        <td><?php echo ltEchapper(dateFrControle((string) $ligne['date'])); ?></td>
                                        <td><?php echo ltEchapper($ligne['journal']); ?></td>
                                        <td><?php echo (int) $ligne['piece']; ?></td>
                                        <td class="libelle"><?php echo ltEchapper($ligne['libelle_piece']); ?></td>
                                        <td class="nombre"><?php echo (float) $ligne['debit'] ? ltMontant($ligne['debit']) : ''; ?></td>
                                        <td class="nombre"><?php echo (float) $ligne['credit'] ? ltMontant($ligne['credit']) : ''; ?></td>
                                        <td>
                                            <?php if ($ligne['lettre'] !== null): ?>
                                                <span class="code <?php echo isset($groupesDesequilibres[$ligne['lettre']]) ? 'alerte' : ($ligne['mode'] === 'automatique' ? 'auto' : ''); ?>"
                                                    title="<?php echo ltEchapper(($ligne['mode'] === 'automatique' ? 'Lettrage automatique' : 'Lettrage manuel') . ' du ' . dateFrControle(substr((string) $ligne['lettre_le'], 0, 10))); ?>"><?php echo ltEchapper($ligne['lettre']); ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($lignes !== []): ?>
                    <div class="selection">
                        <div class="chiffres">
                            <span>Sélection : <strong id="sel-nb">0</strong> ligne(s)</span>
                            <span>Débit <strong id="sel-debit">0</strong></span>
                            <span>Crédit <strong id="sel-credit">0</strong></span>
                            <span>Écart <span class="ecart" id="sel-ecart">0</span></span>
                        </div>
                        <div class="boutons">
                            <button type="submit" class="btn principal" name="action" value="lettrer" id="btn-lettrer" disabled>Lettrer</button>
                            <button type="submit" class="btn danger" name="action" value="delettrer" id="btn-delettrer" disabled
                                onclick="return confirm('Délettrer ? Toutes les lignes qui portent le même code seront délettrées.');">Délettrer</button>
                        </div>
                    </div>
                    <?php endif; ?>
                </form>
            </section>
            <?php endif; ?>

            <section class="carte">
                <h2>Lettrage automatique</h2>
                <form method="post" action="lettrage.php" class="auto-form" onsubmit="return confirm('Lancer le lettrage automatique ?');">
                    <input type="hidden" name="csrf_token" value="<?php echo ltEchapper($jeton); ?>">
                    <input type="hidden" name="action" value="automatique">
                    <input type="hidden" name="compte" value="<?php echo (int) $compteChoisi; ?>">
                    <input type="hidden" name="etat" value="<?php echo ltEchapper($etat); ?>">
                    <input type="hidden" name="periode" value="<?php echo ltEchapper($periodeChoisie); ?>">
                    <fieldset>
                        <legend>Méthodes</legend>
                        <label><input type="checkbox" name="par_montant" value="1" checked> Montants identiques (un débit et un crédit du même montant)</label>
                        <label><input type="checkbox" name="si_solde" value="1" checked> Compte soldé : lettrer ensemble les lignes restantes</label>
                    </fieldset>
                    <fieldset>
                        <legend>Comptes</legend>
                        <label><input type="radio" name="portee" value="compte" checked <?php echo $compteChoisi > 0 ? '' : 'disabled'; ?>> Ce compte<?php echo $compteChoisi > 0 ? ' (' . (int) $compteChoisi . ')' : ''; ?></label>
                        <label><input type="radio" name="portee" value="tiers"> Tous les comptes de tiers (classe 4)</label>
                        <label><input type="radio" name="portee" value="tous"> Tous les comptes</label>
                    </fieldset>
                    <button type="submit" class="btn contour">Lancer</button>
                </form>
                <p class="aide" style="margin-top:10px">Sur la période choisie ci-dessus, seules les lignes non lettrées sont traitées ; les plus anciennes sont rapprochées en premier.</p>
            </section>
        </main>
    </div>
</div>
<script>
(function () {
    var cases = Array.prototype.slice.call(document.querySelectorAll('.case-ligne'));
    if (!cases.length) return;
    var tout = document.getElementById('tout');
    var DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
    var arrondi = function (n) { var f = Math.pow(10, DECIMALES); return Math.round(n * f) / f; };
    var format = function (n) { return arrondi(n).toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES }); };
    function maj() {
        var d = 0, c = 0, nb = 0, lettrees = 0, libres = 0;
        cases.forEach(function (cb) {
            cb.closest('tr').classList.toggle('choisie', cb.checked);
            if (!cb.checked) return;
            nb++; d += +cb.dataset.debit; c += +cb.dataset.credit;
            if (cb.dataset.lettree === '1') lettrees++; else libres++;
        });
        d = arrondi(d); c = arrondi(c);
        document.getElementById('sel-nb').textContent = nb;
        document.getElementById('sel-debit').textContent = format(d);
        document.getElementById('sel-credit').textContent = format(c);
        var ecart = document.getElementById('sel-ecart');
        ecart.textContent = format(Math.abs(d - c)) + (d === c ? (nb ? ' ✓' : '') : (d > c ? ' D' : ' C'));
        ecart.className = 'ecart ' + (nb === 0 ? '' : (d === c ? 'ok' : 'ko'));
        document.getElementById('btn-lettrer').disabled = !(libres >= 2 && lettrees === 0 && d === c);
        document.getElementById('btn-delettrer').disabled = lettrees === 0;
        tout.checked = nb === cases.length;
    }
    cases.forEach(function (cb) { cb.addEventListener('change', maj); });
    tout.addEventListener('change', function () { cases.forEach(function (cb) { cb.checked = tout.checked; }); maj(); });
    // Cocher une ligne lettrée coche tout son code (comme Sage : on délettre un code entier).
    cases.forEach(function (cb) {
        cb.addEventListener('change', function () {
            if (cb.dataset.lettree !== '1') return;
            cases.forEach(function (autre) { if (autre.dataset.lettre === cb.dataset.lettre) autre.checked = cb.checked; });
            maj();
        });
    });
    maj();
})();
</script>
</body>
</html>
