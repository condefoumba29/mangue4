<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/cloture_journaux_commun.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

/*
 * Gestion de la TVA
 *  - TVA facturée (comptes 443x) et TVA récupérable (comptes 445x) d'une période
 *  - Crédit de TVA antérieur (compte 4449)
 *  - TVA due (4441) ou crédit à reporter (4449)
 *  - Écriture de liquidation (journal des opérations diverses) et historique des déclarations
 */

const TVA_PREFIXE_COLLECTEE = '443';
const TVA_PREFIXE_DEDUCTIBLE = '445';
const TVA_COMPTE_DUE = '4441';
const TVA_COMPTE_CREDIT = '4449';
const TVA_JOURNAL = 'Operations diverses';
const TVA_CODE_JOURNAL = 'Od';

const TVA_MOIS = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

function tvaSource(): array
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
}

$source = tvaSource();
$anneeSelection = (int) ($source['annee'] ?? anneeComptableParDefaut());
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = anneeComptableParDefaut();
}
$periodicite = (string) ($source['periodicite'] ?? 'mensuelle');
if (!in_array($periodicite, ['mensuelle', 'trimestrielle', 'annuelle'], true)) {
    $periodicite = 'mensuelle';
}
$maxPeriode = ['mensuelle' => 12, 'trimestrielle' => 4, 'annuelle' => 1][$periodicite];
$periodeParDefaut = $periodicite === 'mensuelle' ? (int) date('n') : ($periodicite === 'trimestrielle' ? (int) ceil(date('n') / 3) : 1);
if ($anneeSelection !== (int) date('Y')) {
    $periodeParDefaut = 1;
}
$periode = (int) ($source['periode'] ?? $periodeParDefaut);
if ($periode < 1 || $periode > $maxPeriode) {
    $periode = 1;
}

function tvaBornes(int $annee, string $periodicite, int $periode): array
{
    if ($periodicite === 'mensuelle') {
        $debut = new DateTimeImmutable(sprintf('%04d-%02d-01', $annee, $periode));
        $fin = $debut->modify('last day of this month');
    } elseif ($periodicite === 'trimestrielle') {
        $debut = new DateTimeImmutable(sprintf('%04d-%02d-01', $annee, ($periode - 1) * 3 + 1));
        $fin = $debut->modify('+2 months')->modify('last day of this month');
    } else {
        $debut = new DateTimeImmutable(sprintf('%04d-01-01', $annee));
        $fin = new DateTimeImmutable(sprintf('%04d-12-31', $annee));
    }
    return [$debut->format('Y-m-d'), $fin->format('Y-m-d')];
}

function tvaLibellePeriode(int $annee, string $periodicite, int $periode): string
{
    if ($periodicite === 'mensuelle') {
        return TVA_MOIS[$periode] . ' ' . $annee;
    }
    if ($periodicite === 'trimestrielle') {
        return ($periode === 1 ? '1er' : $periode . 'e') . ' trimestre ' . $annee;
    }
    return 'Année ' . $annee;
}

function tvaMontant($valeur): string
{
    return montantFormate((float) $valeur);
}

function tvaEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function tvaDate($date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $date, 0, 10));
    return $objet ? $objet->format('d/m/Y') : '';
}

function tvaUrl(array $parametres): string
{
    return 'gestion_tva.php?' . http_build_query($parametres);
}

function tvaRediriger(array $parametres, string $success = '', string $erreur = ''): void
{
    $_SESSION['tva_flash'] = ['success' => $success, 'erreur' => $erreur];
    header('Location: ' . tvaUrl($parametres), true, 303);
    exit;
}

[$dateDebut, $dateFin] = tvaBornes($anneeSelection, $periodicite, $periode);
$libellePeriode = tvaLibellePeriode($anneeSelection, $periodicite, $periode);
$parametresVue = ['annee' => $anneeSelection, 'periodicite' => $periodicite, 'periode' => $periode];

$erreur = '';
$success = '';
if (!empty($_SESSION['tva_flash']) && is_array($_SESSION['tva_flash'])) {
    $success = (string) ($_SESSION['tva_flash']['success'] ?? '');
    $erreur = (string) ($_SESSION['tva_flash']['erreur'] ?? '');
    unset($_SESSION['tva_flash']);
}

$comptesTva = [];
$ecrituresTva = [];
$declarations = [];
$declarationPeriode = null;
$chiffreAffaires = 0;
$tvaCollectee = 0;
$tvaDeductible = 0;
$creditAnterieur = 0;
$exerciceCloture = false;

/**
 * Condition commune : lignes de la période, hors à-nouveaux / clôture et hors écritures de liquidation de TVA.
 */
function tvaConditionPeriode(string $alias = 'e'): string
{
    return "{$alias}.date BETWEEN :debut AND :fin
        AND (COALESCE({$alias}.debit, 0) <> 0 OR COALESCE({$alias}.credit, 0) <> 0)
        AND LOWER(TRIM(COALESCE({$alias}.type_journal, ''))) NOT IN ('à nouveau', 'a nouveau', 'clôture', 'cloture')
        AND {$alias}.piece NOT IN (SELECT piece FROM declarations_tva)
        AND {$alias}.piece NOT IN (SELECT piece_cloture FROM exercices_comptables WHERE piece_cloture IS NOT NULL)
        AND {$alias}.piece NOT IN (SELECT piece_ouverture FROM exercices_comptables WHERE piece_ouverture IS NOT NULL)";
}

/** Calcule la TVA de la période. */
function tvaCalculer(PDO $pdo, string $debut, string $fin, int $annee): array
{
    $bornes = [':debut' => $debut, ':fin' => $fin];

    $requete = $pdo->prepare(
        "SELECT TRIM(CAST(e.compte AS CHAR)) AS compte, MAX(e.intitule_compte) AS intitule,
                SUM(COALESCE(e.debit, 0)) AS debit, SUM(COALESCE(e.credit, 0)) AS credit
         FROM comptes_syscohada8 e
         WHERE (TRIM(CAST(e.compte AS CHAR)) LIKE '" . TVA_PREFIXE_COLLECTEE . "%' OR TRIM(CAST(e.compte AS CHAR)) LIKE '" . TVA_PREFIXE_DEDUCTIBLE . "%')
           AND " . tvaConditionPeriode() . "
         GROUP BY TRIM(CAST(e.compte AS CHAR))
         ORDER BY TRIM(CAST(e.compte AS CHAR))"
    );
    $requete->execute($bornes);
    $comptes = [];
    $collectee = 0;
    $deductible = 0;
    foreach ($requete->fetchAll() as $ligne) {
        $estCollectee = strpos($ligne['compte'], TVA_PREFIXE_COLLECTEE) === 0;
        $solde = montantArrondi($estCollectee
            ? (float) $ligne['credit'] - (float) $ligne['debit']
            : (float) $ligne['debit'] - (float) $ligne['credit']);
        $ligne['nature'] = $estCollectee ? 'collectee' : 'deductible';
        $ligne['solde'] = $solde;
        $comptes[] = $ligne;
        if ($estCollectee) {
            $collectee += $solde;
        } else {
            $deductible += $solde;
        }
    }

    $requete = $pdo->prepare(
        "SELECT COALESCE(SUM(COALESCE(e.credit, 0) - COALESCE(e.debit, 0)), 0)
         FROM comptes_syscohada8 e
         WHERE TRIM(CAST(e.compte AS CHAR)) LIKE '70%' AND " . tvaConditionPeriode()
    );
    $requete->execute($bornes);
    $chiffreAffaires = montantArrondi($requete->fetchColumn());

    // Crédit de TVA à reporter : solde débiteur du 4449 entre le 1er janvier (à-nouveaux compris) et la veille de la période.
    $requete = $pdo->prepare(
        "SELECT COALESCE(SUM(COALESCE(debit, 0) - COALESCE(credit, 0)), 0)
         FROM comptes_syscohada8
         WHERE TRIM(CAST(compte AS CHAR)) = :compte_credit
           AND date >= :debut_annee AND date < :debut"
    );
    $requete->execute([':compte_credit' => TVA_COMPTE_CREDIT, ':debut_annee' => sprintf('%04d-01-01', $annee), ':debut' => $debut]);
    $creditAnterieur = max(0, montantArrondi($requete->fetchColumn()));

    return [$comptes, montantArrondi($collectee), montantArrondi($deductible), $chiffreAffaires, $creditAnterieur];
}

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

    $pdo->exec("CREATE TABLE IF NOT EXISTS declarations_tva (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        periodicite VARCHAR(15) NOT NULL,
        annee SMALLINT UNSIGNED NOT NULL,
        periode TINYINT UNSIGNED NOT NULL,
        date_debut DATE NOT NULL,
        date_fin DATE NOT NULL,
        chiffre_affaires DECIMAL(18,2) NOT NULL DEFAULT 0,
        tva_collectee DECIMAL(18,2) NOT NULL DEFAULT 0,
        tva_deductible DECIMAL(18,2) NOT NULL DEFAULT 0,
        credit_anterieur DECIMAL(18,2) NOT NULL DEFAULT 0,
        tva_due DECIMAL(18,2) NOT NULL DEFAULT 0,
        credit_a_reporter DECIMAL(18,2) NOT NULL DEFAULT 0,
        piece INT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_declarations_tva_periode (date_debut, date_fin),
        KEY idx_declarations_tva_piece (piece)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $verifierCloture = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee');
    $verifierCloture->execute([':annee' => $anneeSelection]);
    $exerciceCloture = (bool) $verifierCloture->fetchColumn();

    // =================== ACTIONS ===================
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'liquider') {
            if ($exerciceCloture) {
                tvaRediriger($parametresVue, '', 'L’exercice ' . $anneeSelection . ' est clôturé : impossible de passer l’écriture.');
            }
            $erreurDate = controlerDateInventaire($pdo, $dateFin);
            if ($erreurDate !== null) {
                tvaRediriger($parametresVue, '', 'Liquidation impossible. ' . $erreurDate);
            }
            $refusCloture = refusAjoutJournal($pdo, TVA_JOURNAL, $dateFin);
            if ($refusCloture !== '') {
                tvaRediriger($parametresVue, '', 'Liquidation impossible. ' . $refusCloture);
            }
            $chevauchement = $pdo->prepare('SELECT piece FROM declarations_tva WHERE NOT (date_fin < :debut OR date_debut > :fin) LIMIT 1');
            $chevauchement->execute([':debut' => $dateDebut, ':fin' => $dateFin]);
            if ($chevauchement->fetchColumn()) {
                tvaRediriger($parametresVue, '', 'Une déclaration existe déjà sur tout ou partie de cette période.');
            }

            [$comptes, $collectee, $deductible, $ca, $credit] = tvaCalculer($pdo, $dateDebut, $dateFin, $anneeSelection);
            $net = montantArrondi($collectee - $deductible - $credit);
            if ($collectee == 0 && $deductible == 0) {
                tvaRediriger($parametresVue, '', 'Aucune TVA facturée ni récupérable sur cette période : rien à déclarer (le crédit éventuel reste reporté sur le ' . TVA_COMPTE_CREDIT . ').');
            }

            // Lignes de l'écriture de liquidation : on solde 443x et 445x, on impute le crédit antérieur,
            // puis on constate la TVA due (4441) ou le nouveau crédit (4449).
            $lignes = [];
            foreach ($comptes as $compte) {
                if ($compte['solde'] == 0) {
                    continue;
                }
                $auDebit = $compte['nature'] === 'collectee' ? $compte['solde'] > 0 : $compte['solde'] < 0;
                $lignes[] = ['compte' => $compte['compte'], 'intitule' => (string) $compte['intitule'], 'debit' => $auDebit ? abs($compte['solde']) : 0, 'credit' => $auDebit ? 0 : abs($compte['solde'])];
            }
            if ($credit > 0) {
                $lignes[] = ['compte' => TVA_COMPTE_CREDIT, 'intitule' => 'Etat, crédit de T.V.A. à reporter', 'debit' => 0, 'credit' => $credit];
            }
            if ($net > 0) {
                $lignes[] = ['compte' => TVA_COMPTE_DUE, 'intitule' => 'Etat, T.V.A. due', 'debit' => 0, 'credit' => $net];
            } elseif ($net < 0) {
                $lignes[] = ['compte' => TVA_COMPTE_CREDIT, 'intitule' => 'Etat, crédit de T.V.A. à reporter', 'debit' => -$net, 'credit' => 0];
            }

            $totalDebit = array_sum(array_column($lignes, 'debit'));
            $totalCredit = array_sum(array_column($lignes, 'credit'));
            if (!montantsEgaux($totalDebit, $totalCredit) || $totalDebit == 0) {
                tvaRediriger($parametresVue, '', 'L’écriture de liquidation n’est pas équilibrée : opération annulée.');
            }

            assurerCompteurPieces($pdo);

            $insertion = $pdo->prepare(
                'INSERT INTO comptes_syscohada8
                    (date, compte, intitule_compte, libelle_piece, piece, debit, credit, type_journal, code_journal, annee, mois)
                 VALUES (:date, :compte, :intitule_compte, :libelle_piece, :piece, :debit, :credit, :type_journal, :code_journal, :annee, :mois)'
            );
            $pdo->beginTransaction();
            $piece = prochainNumeroPiece($pdo);
            foreach ($lignes as $ligne) {
                $insertion->execute([
                    ':date' => $dateFin,
                    ':compte' => (int) $ligne['compte'],
                    ':intitule_compte' => $ligne['intitule'],
                    ':libelle_piece' => 'Déclaration de TVA - ' . $libellePeriode,
                    ':piece' => $piece,
                    ':debit' => $ligne['debit'],
                    ':credit' => $ligne['credit'],
                    ':type_journal' => TVA_JOURNAL,
                    ':code_journal' => TVA_CODE_JOURNAL,
                    ':annee' => $anneeSelection,
                    ':mois' => (int) substr($dateFin, 5, 2),
                ]);
            }
            $pdo->prepare(
                'INSERT INTO declarations_tva
                    (periodicite, annee, periode, date_debut, date_fin, chiffre_affaires, tva_collectee, tva_deductible,
                     credit_anterieur, tva_due, credit_a_reporter, piece)
                 VALUES (:periodicite, :annee, :periode, :debut, :fin, :ca, :collectee, :deductible, :credit, :due, :report, :piece)'
            )->execute([
                ':periodicite' => $periodicite,
                ':annee' => $anneeSelection,
                ':periode' => $periode,
                ':debut' => $dateDebut,
                ':fin' => $dateFin,
                ':ca' => $ca,
                ':collectee' => $collectee,
                ':deductible' => $deductible,
                ':credit' => $credit,
                ':due' => max(0, $net),
                ':report' => max(0, -$net),
                ':piece' => $piece,
            ]);
            $pdo->commit();

            tvaRediriger(
                $parametresVue,
                'Déclaration de ' . $libellePeriode . ' enregistrée (pièce ' . $piece . '). '
                    . ($net > 0 ? 'TVA à payer : ' . tvaMontant($net) . ' (compte ' . TVA_COMPTE_DUE . ').' : 'Crédit de TVA à reporter : ' . tvaMontant(max(0, -$net)) . ' (compte ' . TVA_COMPTE_CREDIT . ').')
            );
        }

        if ($action === 'annuler') {
            $idDeclaration = (int) ($_POST['declaration_id'] ?? 0);
            $requete = $pdo->prepare('SELECT * FROM declarations_tva WHERE id = :id');
            $requete->execute([':id' => $idDeclaration]);
            $declaration = $requete->fetch();
            if (!$declaration) {
                tvaRediriger($parametresVue, '', 'Déclaration introuvable.');
            }
            $verifierCloture->execute([':annee' => (int) $declaration['annee']]);
            if ($verifierCloture->fetchColumn()) {
                tvaRediriger($parametresVue, '', 'L’exercice ' . $declaration['annee'] . ' est clôturé : la déclaration ne peut plus être annulée.');
            }
            $refusCloture = refusModificationPiece($pdo, (int) $declaration['piece']);
            if ($refusCloture !== '') {
                tvaRediriger($parametresVue, '', 'Annulation impossible. ' . $refusCloture);
            }
            $suivante = $pdo->prepare('SELECT 1 FROM declarations_tva WHERE date_debut > :fin LIMIT 1');
            $suivante->execute([':fin' => $declaration['date_fin']]);
            if ($suivante->fetchColumn()) {
                tvaRediriger($parametresVue, '', 'Annulez d’abord les déclarations des périodes suivantes (le crédit de TVA s’y reporte).');
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece AND type_journal = :journal')
                ->execute([':piece' => (int) $declaration['piece'], ':journal' => TVA_JOURNAL]);
            $pdo->prepare('DELETE FROM declarations_tva WHERE id = :id')->execute([':id' => $idDeclaration]);
            $pdo->commit();
            tvaRediriger($parametresVue, 'La déclaration et son écriture (pièce ' . $declaration['piece'] . ') ont été annulées.');
        }

        tvaRediriger($parametresVue, '', 'Action inconnue.');
    }

    // =================== DONNÉES ===================
    [$comptesTva, $tvaCollectee, $tvaDeductible, $chiffreAffaires, $creditAnterieur] = tvaCalculer($pdo, $dateDebut, $dateFin, $anneeSelection);

    $requete = $pdo->prepare('SELECT * FROM declarations_tva WHERE date_debut = :debut AND date_fin = :fin');
    $requete->execute([':debut' => $dateDebut, ':fin' => $dateFin]);
    $declarationPeriode = $requete->fetch() ?: null;

    $requete = $pdo->prepare(
        "SELECT e.date, e.piece, e.type_journal, TRIM(CAST(e.compte AS CHAR)) AS compte, e.intitule_compte, e.libelle_piece,
                COALESCE(e.debit, 0) AS debit, COALESCE(e.credit, 0) AS credit
         FROM comptes_syscohada8 e
         WHERE (TRIM(CAST(e.compte AS CHAR)) LIKE '" . TVA_PREFIXE_COLLECTEE . "%' OR TRIM(CAST(e.compte AS CHAR)) LIKE '" . TVA_PREFIXE_DEDUCTIBLE . "%')
           AND " . tvaConditionPeriode() . "
         ORDER BY e.date, e.piece, e.id"
    );
    $requete->execute([':debut' => $dateDebut, ':fin' => $dateFin]);
    $ecrituresTva = $requete->fetchAll();

    $requete = $pdo->prepare('SELECT * FROM declarations_tva WHERE annee = :annee ORDER BY date_debut');
    $requete->execute([':annee' => $anneeSelection]);
    $declarations = $requete->fetchAll();
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Gestion TVA : ' . $exception->getMessage());
    $erreur = messageClotureJournal($exception) ?? 'Une erreur est survenue avec la base de données (mangue4). Réessayez ou vérifiez les tables.';
}

$tvaNette = $tvaCollectee - $tvaDeductible - $creditAnterieur;
$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion de la TVA</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f3f4f6; color: #2b2f36; }
        .tva-zone { display: flex; min-height: calc(100vh - 38px); }
        .tva-sidebar { width: 60px; min-width: 60px; }
        .tva-contenu { flex: 1; min-width: 0; padding: 22px 26px 40px; }
        .tva-conteneur { max-width: 1180px; margin: 0 auto; display: grid; gap: 18px; }
        .carte { background: #fff; border: 1px solid #e2e5ea; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .05); }
        .carte > header { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding: 14px 18px; border-bottom: 1px solid #eef0f3; }
        .carte > header h2 { margin: 0; font-size: 15px; }
        .carte .corps { padding: 18px; }
        .filtres { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; padding: 14px 18px; }
        .filtres label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .filtres input, .filtres select { height: 36px; padding: 6px 10px; border: 1px solid #cfd5dd; border-radius: 6px; font-size: 14px; font-family: inherit; }
        .periode-titre { font-size: 13px; color: #6b7380; margin-left: auto; }
        .periode-titre strong { color: #2b2f36; font-size: 15px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; height: 38px; padding: 0 16px; border: 1px solid transparent; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer; text-decoration: none; font-family: inherit; }
        .btn.principal { background: #f28c1b; color: #fff; }
        .btn.fort { background: #d9690b; color: #fff; }
        .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
        .btn.petit { height: 28px; padding: 0 10px; font-size: 12px; }
        .btn:hover { filter: brightness(1.06); }
        .message { padding: 11px 14px; border-radius: 6px; font-size: 13px; border: 1px solid; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .message.succes { background: #e7f6ec; border-color: #bfe3cb; color: #1f6b38; }
        .message.info { background: #fff6ec; border-color: #f6d3ad; color: #8a4b08; }
        .synthese { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; }
        .tuile { border: 1px solid #e6e9ee; border-radius: 8px; padding: 14px; background: #fafbfc; }
        .tuile span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #6b7380; margin-bottom: 6px; }
        .tuile strong { font-size: 20px; font-variant-numeric: tabular-nums; }
        .tuile small { display: block; margin-top: 4px; color: #8a919c; font-size: 11px; }
        .tuile.resultat { border-width: 2px; }
        .tuile.resultat.due { border-color: #f28c1b; background: #fff6ec; }
        .tuile.resultat.due strong { color: #c25a00; }
        .tuile.resultat.credit { border-color: #3f9b5c; background: #eef8f1; }
        .tuile.resultat.credit strong { color: #1f7a3d; }
        .calcul { margin-top: 16px; font-size: 13px; color: #4a515c; background: #f6f8fa; border-radius: 6px; padding: 10px 14px; font-variant-numeric: tabular-nums; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; text-align: left; padding: 9px 12px; border-bottom: 1px solid #e1e5ea; }
        td { padding: 9px 12px; border-bottom: 1px solid #f0f2f5; }
        td.n, th.n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        tfoot td { font-weight: 700; background: #f6f8fa; }
        .vide { padding: 22px; text-align: center; color: #8a919c; font-size: 13px; }
        .pastille { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 700; }
        .pastille.collectee { background: #fff1e0; color: #b35600; }
        .pastille.deductible { background: #e9f2fb; color: #2c5d8f; }
        .apercu-ecriture { margin-top: 14px; }
        .actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 16px; }
        @media (max-width: 900px) {
            .tva-zone { display: block; }
            .tva-sidebar { display: none; }
            .tva-contenu { padding: 12px; }
            .periode-titre { margin-left: 0; }
            table { display: block; overflow-x: auto; }
        }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Gestion de la TVA</div>

    <div class="java3 tva-zone">
        <aside class="java4 tva-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="tva-contenu">
            <div class="tva-conteneur">

                <section class="carte">
                    <form class="filtres" method="get" action="gestion_tva.php" id="form-periode">
                        <label>Année<input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>" style="width:96px;"></label>
                        <label>
                            Périodicité
                            <select name="periodicite" onchange="this.form.periode.value = 1; this.form.submit();">
                                <option value="mensuelle" <?php echo $periodicite === 'mensuelle' ? 'selected' : ''; ?>>Mensuelle</option>
                                <option value="trimestrielle" <?php echo $periodicite === 'trimestrielle' ? 'selected' : ''; ?>>Trimestrielle</option>
                                <option value="annuelle" <?php echo $periodicite === 'annuelle' ? 'selected' : ''; ?>>Annuelle</option>
                            </select>
                        </label>
                        <label>
                            Période
                            <select name="periode">
                                <?php for ($i = 1; $i <= $maxPeriode; $i++): ?>
                                    <option value="<?php echo $i; ?>" <?php echo $i === $periode ? 'selected' : ''; ?>><?php echo tvaEchapper($periodicite === 'mensuelle' ? TVA_MOIS[$i] : ($periodicite === 'trimestrielle' ? 'Trimestre ' . $i : 'Année entière')); ?></option>
                                <?php endfor; ?>
                            </select>
                        </label>
                        <button class="btn principal" type="submit">Afficher</button>
                        <div class="periode-titre">Période : <strong><?php echo tvaEchapper($libellePeriode); ?></strong> (du <?php echo tvaDate($dateDebut); ?> au <?php echo tvaDate($dateFin); ?>)</div>
                    </form>
                </section>

                <?php if ($erreur !== ''): ?>
                    <div class="message erreur" role="alert"><?php echo tvaEchapper($erreur); ?></div>
                <?php endif; ?>
                <?php if ($success !== ''): ?>
                    <div class="message succes" role="status"><?php echo tvaEchapper($success); ?></div>
                <?php endif; ?>

                <!-- Synthèse -->
                <section class="carte">
                    <header>
                        <h2>Déclaration de TVA — <?php echo tvaEchapper($libellePeriode); ?></h2>
                        <?php if ($declarationPeriode): ?>
                            <span class="pastille deductible">Déclarée — pièce <?php echo (float) $declarationPeriode['piece']; ?></span>
                        <?php else: ?>
                            <span class="pastille collectee">Non déclarée</span>
                        <?php endif; ?>
                    </header>
                    <div class="corps">
                        <?php
                        // Une période déclarée affiche les montants figés au moment de la déclaration.
                        $affCa = $declarationPeriode ? (float) $declarationPeriode['chiffre_affaires'] : $chiffreAffaires;
                        $affCollectee = $declarationPeriode ? (float) $declarationPeriode['tva_collectee'] : $tvaCollectee;
                        $affDeductible = $declarationPeriode ? (float) $declarationPeriode['tva_deductible'] : $tvaDeductible;
                        $affCredit = $declarationPeriode ? (float) $declarationPeriode['credit_anterieur'] : $creditAnterieur;
                        $affNette = $affCollectee - $affDeductible - $affCredit;
                        ?>
                        <div class="synthese">
                            <div class="tuile"><span>Chiffre d’affaires HT</span><strong><?php echo tvaMontant($affCa); ?></strong><small>Comptes 70x</small></div>
                            <div class="tuile"><span>TVA facturée</span><strong><?php echo tvaMontant($affCollectee); ?></strong><small>Comptes <?php echo TVA_PREFIXE_COLLECTEE; ?>x (ventes)</small></div>
                            <div class="tuile"><span>TVA récupérable</span><strong><?php echo tvaMontant($affDeductible); ?></strong><small>Comptes <?php echo TVA_PREFIXE_DEDUCTIBLE; ?>x (achats)</small></div>
                            <div class="tuile"><span>Crédit antérieur</span><strong><?php echo tvaMontant($affCredit); ?></strong><small>Compte <?php echo TVA_COMPTE_CREDIT; ?> reporté</small></div>
                            <?php if ($affNette >= 0): ?>
                                <div class="tuile resultat due"><span>TVA à payer</span><strong><?php echo tvaMontant($affNette); ?></strong><small>Compte <?php echo TVA_COMPTE_DUE; ?> — État, TVA due</small></div>
                            <?php else: ?>
                                <div class="tuile resultat credit"><span>Crédit de TVA</span><strong><?php echo tvaMontant(-$affNette); ?></strong><small>Reporté sur la période suivante (<?php echo TVA_COMPTE_CREDIT; ?>)</small></div>
                            <?php endif; ?>
                        </div>
                        <div class="calcul">
                            TVA facturée <?php echo tvaMontant($affCollectee); ?>
                            − TVA récupérable <?php echo tvaMontant($affDeductible); ?>
                            − crédit antérieur <?php echo tvaMontant($affCredit); ?>
                            = <strong><?php echo tvaMontant($affNette); ?></strong>
                            <?php echo $affNette >= 0 ? '(à payer)' : '(crédit à reporter)'; ?>
                        </div>

                        <?php if ($declarationPeriode): ?>
                            <div class="actions">
                                <span style="font-size:13px; color:#4a515c;">Écriture de liquidation passée le <?php echo tvaDate($declarationPeriode['date_fin']); ?> dans le journal <?php echo tvaEchapper(TVA_JOURNAL); ?> (pièce <?php echo (float) $declarationPeriode['piece']; ?>).</span>
                                <?php if (!$exerciceCloture): ?>
                                    <form method="post" action="gestion_tva.php" onsubmit="return confirm('Annuler cette déclaration et supprimer son écriture ?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo tvaEchapper($jetonCsrf); ?>">
                                        <input type="hidden" name="action" value="annuler">
                                        <input type="hidden" name="declaration_id" value="<?php echo (float) $declarationPeriode['id']; ?>">
                                        <?php foreach ($parametresVue as $cle => $valeur): ?><input type="hidden" name="<?php echo tvaEchapper($cle); ?>" value="<?php echo tvaEchapper($valeur); ?>"><?php endforeach; ?>
                                        <button class="btn contour petit" type="submit">Annuler la déclaration</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($exerciceCloture): ?>
                            <div class="message info" style="margin-top:14px;">L’exercice <?php echo (int) $anneeSelection; ?> est clôturé : aucune écriture ne peut plus y être passée.</div>
                        <?php elseif ($tvaCollectee == 0 && $tvaDeductible == 0): ?>
                            <div class="message info" style="margin-top:14px;">
                                Aucune écriture de TVA sur cette période. Les montants apparaissent dès qu’une écriture est passée sur un compte <?php echo TVA_PREFIXE_COLLECTEE; ?>x ou <?php echo TVA_PREFIXE_DEDUCTIBLE; ?>x (saisie de pièce ou facture comptabilisée).
                                <?php if ($creditAnterieur > 0): ?>Le crédit de <?php echo tvaMontant($creditAnterieur); ?> reste reporté sur le compte <?php echo TVA_COMPTE_CREDIT; ?>.<?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="apercu-ecriture">
                                <h3 style="font-size:13px; margin:0 0 8px; color:#4a515c;">Écriture qui sera passée au <?php echo tvaDate($dateFin); ?> (journal <?php echo tvaEchapper(TVA_JOURNAL); ?>)</h3>
                                <table>
                                    <thead><tr><th>Compte</th><th>Intitulé</th><th class="n">Débit</th><th class="n">Crédit</th></tr></thead>
                                    <tbody>
                                        <?php foreach ($comptesTva as $compte): if ($compte['solde'] == 0) { continue; }
                                            $auDebit = $compte['nature'] === 'collectee' ? $compte['solde'] > 0 : $compte['solde'] < 0; ?>
                                            <tr><td><?php echo tvaEchapper($compte['compte']); ?></td><td><?php echo tvaEchapper($compte['intitule']); ?></td>
                                                <td class="n"><?php echo $auDebit ? tvaMontant(abs($compte['solde'])) : ''; ?></td>
                                                <td class="n"><?php echo $auDebit ? '' : tvaMontant(abs($compte['solde'])); ?></td></tr>
                                        <?php endforeach; ?>
                                        <?php if ($creditAnterieur > 0): ?>
                                            <tr><td><?php echo TVA_COMPTE_CREDIT; ?></td><td>Etat, crédit de T.V.A. à reporter (imputation)</td><td class="n"></td><td class="n"><?php echo tvaMontant($creditAnterieur); ?></td></tr>
                                        <?php endif; ?>
                                        <?php if ($tvaNette > 0): ?>
                                            <tr><td><?php echo TVA_COMPTE_DUE; ?></td><td>Etat, T.V.A. due</td><td class="n"></td><td class="n"><?php echo tvaMontant($tvaNette); ?></td></tr>
                                        <?php elseif ($tvaNette < 0): ?>
                                            <tr><td><?php echo TVA_COMPTE_CREDIT; ?></td><td>Etat, crédit de T.V.A. à reporter</td><td class="n"><?php echo tvaMontant(-$tvaNette); ?></td><td class="n"></td></tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="actions">
                                <form method="post" action="gestion_tva.php" onsubmit="return confirm('Passer l’écriture de liquidation de la TVA pour <?php echo tvaEchapper($libellePeriode); ?> ?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo tvaEchapper($jetonCsrf); ?>">
                                    <input type="hidden" name="action" value="liquider">
                                    <?php foreach ($parametresVue as $cle => $valeur): ?><input type="hidden" name="<?php echo tvaEchapper($cle); ?>" value="<?php echo tvaEchapper($valeur); ?>"><?php endforeach; ?>
                                    <button class="btn fort" type="submit">Valider la déclaration et passer l’écriture</button>
                                </form>
                                <button class="btn contour" type="button" onclick="window.print()">Imprimer</button>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <!-- Détail par compte -->
                <section class="carte">
                    <header><h2>Détail par compte de TVA</h2></header>
                    <?php if ($comptesTva === []): ?>
                        <div class="vide">Aucun mouvement sur les comptes de TVA pour cette période.</div>
                    <?php else: ?>
                        <table>
                            <thead><tr><th>Compte</th><th>Intitulé</th><th>Nature</th><th class="n">Débit</th><th class="n">Crédit</th><th class="n">Solde TVA</th></tr></thead>
                            <tbody>
                                <?php foreach ($comptesTva as $compte): ?>
                                    <tr>
                                        <td><?php echo tvaEchapper($compte['compte']); ?></td>
                                        <td><?php echo tvaEchapper($compte['intitule']); ?></td>
                                        <td><span class="pastille <?php echo $compte['nature']; ?>"><?php echo $compte['nature'] === 'collectee' ? 'Facturée' : 'Récupérable'; ?></span></td>
                                        <td class="n"><?php echo tvaMontant($compte['debit']); ?></td>
                                        <td class="n"><?php echo tvaMontant($compte['credit']); ?></td>
                                        <td class="n"><strong><?php echo tvaMontant($compte['solde']); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>

                <!-- Écritures -->
                <section class="carte">
                    <header><h2>Écritures de TVA de la période</h2><span style="font-size:12px; color:#6b7380;"><?php echo count($ecrituresTva); ?> ligne(s)</span></header>
                    <?php if ($ecrituresTva === []): ?>
                        <div class="vide">Aucune écriture.</div>
                    <?php else: ?>
                        <table>
                            <thead><tr><th>Date</th><th>Journal</th><th>Pièce</th><th>Compte</th><th>Libellé</th><th class="n">Débit</th><th class="n">Crédit</th></tr></thead>
                            <tbody>
                                <?php $totalD = 0; $totalC = 0; foreach ($ecrituresTva as $ligne): $totalD += (float) $ligne['debit']; $totalC += (float) $ligne['credit']; ?>
                                    <tr>
                                        <td><?php echo tvaDate($ligne['date']); ?></td>
                                        <td><?php echo tvaEchapper($ligne['type_journal']); ?></td>
                                        <td><?php echo tvaEchapper($ligne['piece']); ?></td>
                                        <td><?php echo tvaEchapper($ligne['compte'] . ' ' . $ligne['intitule_compte']); ?></td>
                                        <td><?php echo tvaEchapper($ligne['libelle_piece']); ?></td>
                                        <td class="n"><?php echo (float) $ligne['debit'] ? tvaMontant($ligne['debit']) : ''; ?></td>
                                        <td class="n"><?php echo (float) $ligne['credit'] ? tvaMontant($ligne['credit']) : ''; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot><tr><td colspan="5">Totaux</td><td class="n"><?php echo tvaMontant($totalD); ?></td><td class="n"><?php echo tvaMontant($totalC); ?></td></tr></tfoot>
                        </table>
                    <?php endif; ?>
                </section>

                <!-- Historique -->
                <section class="carte">
                    <header><h2>Déclarations de <?php echo (int) $anneeSelection; ?></h2></header>
                    <?php if ($declarations === []): ?>
                        <div class="vide">Aucune déclaration enregistrée pour cette année.</div>
                    <?php else: ?>
                        <table>
                            <thead><tr><th>Période</th><th class="n">CA HT</th><th class="n">TVA facturée</th><th class="n">TVA récupérable</th><th class="n">Crédit antérieur</th><th class="n">TVA à payer</th><th class="n">Crédit reporté</th><th>Pièce</th></tr></thead>
                            <tbody>
                                <?php $totalDue = 0; foreach ($declarations as $declaration): $totalDue += (int) $declaration['tva_due']; ?>
                                    <tr>
                                        <td><a href="<?php echo tvaEchapper(tvaUrl(['annee' => (int) $declaration['annee'], 'periodicite' => $declaration['periodicite'], 'periode' => (int) $declaration['periode']])); ?>"><?php echo tvaEchapper(tvaLibellePeriode((int) $declaration['annee'], $declaration['periodicite'], (int) $declaration['periode'])); ?></a></td>
                                        <td class="n"><?php echo tvaMontant($declaration['chiffre_affaires']); ?></td>
                                        <td class="n"><?php echo tvaMontant($declaration['tva_collectee']); ?></td>
                                        <td class="n"><?php echo tvaMontant($declaration['tva_deductible']); ?></td>
                                        <td class="n"><?php echo tvaMontant($declaration['credit_anterieur']); ?></td>
                                        <td class="n"><?php echo tvaMontant($declaration['tva_due']); ?></td>
                                        <td class="n"><?php echo tvaMontant($declaration['credit_a_reporter']); ?></td>
                                        <td><?php echo (int) $declaration['piece']; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot><tr><td colspan="5">Total TVA à payer sur l’année</td><td class="n"><?php echo tvaMontant($totalDue); ?></td><td colspan="2"></td></tr></tfoot>
                        </table>
                    <?php endif; ?>
                </section>

            </div>
        </main>
    </div>
</div>
</body>
</html>
