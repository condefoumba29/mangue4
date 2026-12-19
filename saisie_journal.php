<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/journaux.php';
require_once __DIR__ . '/cloture_journaux_commun.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

/*
 * Saisie du journal « au kilomètre » :
 * on choisit un journal et un mois, puis on saisit les lignes dans une grille (jour, pièce, compte, libellé, débit, crédit).
 * Chaque pièce doit être équilibrée ; l'enregistrement écrit toutes les lignes dans comptes_syscohada8.
 */

const SJ_MOIS = [1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

function sjEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function sjMontant($valeur): string
{
    return montantFormate((float) $valeur);
}

function sjUrl(array $parametres): string
{
    $parametres = array_filter($parametres, static function ($valeur) {
        return $valeur !== null && $valeur !== '' && $valeur !== 0;
    });
    return 'saisie_journal.php' . ($parametres ? '?' . http_build_query($parametres) : '');
}

function sjRediriger(array $parametres, string $success = '', string $erreur = ''): void
{
    $_SESSION['sj_flash'] = ['success' => $success, 'erreur' => $erreur];
    header('Location: ' . sjUrl($parametres), true, 303);
    exit;
}

function sjTableExiste(PDO $pdo, string $table): bool
{
    $requete = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
    $requete->execute([':table' => $table]);
    return (bool) $requete->fetchColumn();
}

/** Raison pour laquelle une pièce ne peut pas être modifiée ici, ou '' si elle le peut. */
function sjPieceProtegee(PDO $pdo, int $piece): string
{
    $requete = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE piece_cloture = :p OR piece_ouverture = :p2');
    $requete->execute([':p' => $piece, ':p2' => $piece]);
    if ($requete->fetchColumn()) {
        return 'Cette pièce est une écriture de clôture ou d’à-nouveau : elle ne peut pas être modifiée.';
    }
    if (sjTableExiste($pdo, 'declarations_tva')) {
        $requete = $pdo->prepare('SELECT 1 FROM declarations_tva WHERE piece = :p');
        $requete->execute([':p' => $piece]);
        if ($requete->fetchColumn()) {
            return 'Cette pièce a été générée par une déclaration de TVA : annulez-la depuis la page Gestion de la TVA.';
        }
    }
    // Écritures générées par la facturation : comme dans Sage, le document reste verrouillé mais son écriture
    // reste modifiable en comptabilité tant que le journal n'est pas clôturé (contrôle ci-dessous).
    // Journal clôturé (partiel ou total) pour le mois de la pièce : ni modification ni suppression.
    return refusModificationPiece($pdo, $piece);
}

$source = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
$journalSelection = trim((string) ($source['journal'] ?? ''));
$anneeSelection = (int) ($source['annee'] ?? anneeComptableParDefaut());
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = anneeComptableParDefaut();
}
$moisSelection = (int) ($source['mois'] ?? date('n'));
if ($moisSelection < 1 || $moisSelection > 12) {
    $moisSelection = (int) date('n');
}
$pieceAModifier = (int) ($_GET['modifier'] ?? 0);

$premierJour = new DateTimeImmutable(sprintf('%04d-%02d-01', $anneeSelection, $moisSelection));
$joursDansMois = (int) $premierJour->format('t');
$dateDebut = $premierJour->format('Y-m-d');
$dateFin = $premierJour->modify('last day of this month')->format('Y-m-d');
$parametresVue = ['journal' => $journalSelection, 'annee' => $anneeSelection, 'mois' => $moisSelection];

$erreur = '';
$success = '';
if (!empty($_SESSION['sj_flash']) && is_array($_SESSION['sj_flash'])) {
    $success = (string) ($_SESSION['sj_flash']['success'] ?? '');
    $erreur = (string) ($_SESSION['sj_flash']['erreur'] ?? '');
    unset($_SESSION['sj_flash']);
}

$journaux = [];
$ecrituresMois = [];
$lignesPrechargees = [];
$prochainNumero = 0;
$exerciceCloture = false;
$avertissementPeriode = '';
$periodeSaisie = '';
$statutClotureMois = '';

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

    // Journaux proposés : la même liste que dans « Saisir une pièce » (java2), avec leur code pour l'enregistrement.
    $journaux = journauxSaisie($pdo);
    if ($journalSelection !== '' && !array_key_exists($journalSelection, $journaux)) {
        $journalSelection = '';
        $parametresVue['journal'] = '';
    }

    $statutClotureMois = $journalSelection !== '' ? statutClotureJournal($pdo, $journalSelection, $dateDebut) : '';

    $verifierCloture = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee');
    $verifierCloture->execute([':annee' => $anneeSelection]);
    $exerciceCloture = (bool) $verifierCloture->fetchColumn();

    // Période de saisie autorisée : du début de l'exercice en cours à aujourd'hui.
    $bornesSaisie = bornesSaisieCourante($pdo);
    $periodeSaisie = is_array($bornesSaisie)
        ? 'du ' . dateFrControle($bornesSaisie[0]) . ' au ' . dateFrControle($bornesSaisie[1])
        : '';
    $avertissementPeriode = is_string($bornesSaisie)
        ? $bornesSaisie
        : (($dateFin < $bornesSaisie[0] || $dateDebut > $bornesSaisie[1])
            ? 'Ce mois est hors de la période de saisie autorisée (' . $periodeSaisie . ') : il est consultable mais aucune écriture ne peut y être passée.'
            : '');

    // =================== ACTIONS ===================
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        if ($journalSelection === '') {
            sjRediriger($parametresVue, '', 'Choisissez un journal.');
        }
        if ($exerciceCloture) {
            sjRediriger($parametresVue, '', 'L’exercice ' . $anneeSelection . ' est clôturé : aucune écriture ne peut y être passée ou modifiée.');
        }

        if ($action === 'supprimer_piece') {
            // Un mois hors de la période de saisie (avant l'exercice en cours ou dans le futur) est en lecture seule.
            if ($periodeSaisie === '' || $dateFin < $bornesSaisie[0] || $dateDebut > $bornesSaisie[1]) {
                sjRediriger($parametresVue, '', $periodeSaisie !== '' ? 'Ce mois est hors de la période de saisie (' . $periodeSaisie . ') : la pièce ne peut pas être supprimée.' : (string) $bornesSaisie);
            }
            $piece = (int) ($_POST['piece'] ?? 0);
            $raison = sjPieceProtegee($pdo, $piece);
            if ($raison !== '') {
                sjRediriger($parametresVue, '', $raison);
            }
            $suppression = $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal AND date BETWEEN :debut AND :fin');
            $suppression->execute([':piece' => $piece, ':journal' => $journalSelection, ':debut' => $dateDebut, ':fin' => $dateFin]);
            sjRediriger($parametresVue, $suppression->rowCount() > 0 ? 'La pièce ' . $piece . ' a été supprimée.' : '', $suppression->rowCount() > 0 ? '' : 'Pièce introuvable dans ce journal pour ce mois.');
        }

        if ($action === 'enregistrer') {
            $pieceRemplacee = (int) ($_POST['piece_remplacee'] ?? 0);
            $lignesRecues = json_decode((string) ($_POST['lignes_json'] ?? '[]'), true);
            if (!is_array($lignesRecues) || $lignesRecues === []) {
                sjRediriger($parametresVue, '', 'Aucune ligne à enregistrer.');
            }
            // En cas de refus, la grille est conservée pour être corrigée (effacée après un enregistrement réussi).
            $_SESSION['sj_brouillon'] = [
                'cle' => $journalSelection . '|' . $anneeSelection . '|' . $moisSelection,
                'piece' => $pieceRemplacee,
                'lignes' => array_values(array_filter($lignesRecues, 'is_array')),
            ];
            if ($pieceRemplacee > 0) {
                $raison = sjPieceProtegee($pdo, $pieceRemplacee);
                if ($raison !== '') {
                    sjRediriger($parametresVue, '', $raison);
                }
            }
            // Journal clôturé totalement pour ce mois : plus aucun ajout.
            $refusCloture = refusAjoutJournal($pdo, $journalSelection, $dateDebut);
            if ($refusCloture !== '') {
                sjRediriger($parametresVue, '', $refusCloture);
            }

            $libellePlan = $pdo->prepare('SELECT MAX(libelle) AS libelle, MAX(compte_mouvement) AS mouvement, COUNT(*) AS nb FROM comptes_syscohada8 WHERE TRIM(code) = :code');
            $tiersPlan = $pdo->prepare('SELECT intitule, abrege FROM plan_tiers WHERE TRIM(compte_collectif) = :collectif AND TRIM(numero_tiers) = :numero LIMIT 1');

            $pieces = [];
            foreach ($lignesRecues as $index => $ligne) {
                $numeroLigne = $index + 1;
                $groupe = (int) ($ligne['groupe'] ?? 0);
                $jour = (int) ($ligne['jour'] ?? 0);
                $compte = preg_replace('/\D+/', '', (string) ($ligne['compte'] ?? ''));
                $libelle = trim((string) ($ligne['libelle'] ?? ''));
                $debit = montantSaisi($ligne['debit'] ?? '') ?? 0.0;
                $credit = montantSaisi($ligne['credit'] ?? '') ?? 0.0;
                $collectif = preg_replace('/\D+/', '', (string) ($ligne['tiers_collectif'] ?? ''));
                $numeroTiers = trim((string) ($ligne['tiers_numero'] ?? ''));

                if ($groupe < 1) {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : numéro de pièce manquant.');
                }
                if ($jour < 1 || $jour > $joursDansMois) {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : le jour doit être compris entre 1 et ' . $joursDansMois . '.');
                }
                $erreurDate = controlerDateSaisie($pdo, sprintf('%04d-%02d-%02d', $anneeSelection, $moisSelection, $jour));
                if ($erreurDate !== null) {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : ' . $erreurDate);
                }
                if ($compte === '' || strlen($compte) > 12) {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : compte invalide.');
                }
                if ($libelle === '') {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : le libellé est obligatoire.');
                }
                if ($debit < 0 || $credit < 0 || ($debit > 0) === ($credit > 0)) {
                    sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : saisissez un montant au débit OU au crédit.');
                }

                $intitule = trim((string) ($ligne['intitule'] ?? ''));
                $tiersJava = '';
                if ($collectif !== '' && $numeroTiers !== '') {
                    // Ligne de tiers : le compte doit être compte collectif + n° tiers d'une fiche du plan tiers.
                    $tiersPlan->execute([':collectif' => $collectif, ':numero' => $numeroTiers]);
                    $tiers = $tiersPlan->fetch();
                    if (!$tiers || $compte !== $collectif . preg_replace('/\D+/', '', $numeroTiers)) {
                        sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : le tiers ' . $collectif . $numeroTiers . ' est introuvable dans le plan tiers.');
                    }
                    $intitule = $intitule !== '' ? $intitule : (string) $tiers['intitule'];
                    $tiersJava = $collectif . $numeroTiers . (trim((string) $tiers['abrege']) !== '' ? trim((string) $tiers['abrege']) : (string) $tiers['intitule']);
                } else {
                    $collectif = '';
                    $numeroTiers = '';
                    $libellePlan->execute([':code' => $compte]);
                    $infoCompte = $libellePlan->fetch();
                    if (!$infoCompte || (int) $infoCompte['nb'] === 0) {
                        sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : le compte ' . $compte . ' n’existe pas dans le plan comptable.');
                    }
                    if ($infoCompte['mouvement'] !== null && (int) $infoCompte['mouvement'] === 0) {
                        sjRediriger($parametresVue, '', 'Ligne ' . $numeroLigne . ' : le compte ' . $compte . ' est un compte de regroupement, choisissez un sous-compte.');
                    }
                    $intitule = $intitule !== '' ? $intitule : (string) $infoCompte['libelle'];
                }

                $pieces[$groupe][] = [
                    'date' => sprintf('%04d-%02d-%02d', $anneeSelection, $moisSelection, $jour),
                    'compte' => $compte,
                    'intitule' => mb_substr($intitule, 0, 255),
                    'libelle' => mb_substr($libelle, 0, 255),
                    'debit' => $debit,
                    'credit' => $credit,
                    'collectif' => $collectif !== '' ? $collectif : null,
                    'numero' => $numeroTiers !== '' ? $numeroTiers : null,
                    'tiers_java' => $tiersJava,
                ];
            }

            $numeroPrevu = $pieceRemplacee > 0 ? $pieceRemplacee : apercuProchainNumeroPiece($pdo);
            $rang = 0;
            foreach ($pieces as $groupe => $lignes) {
                $totalDebit = array_sum(array_column($lignes, 'debit'));
                $totalCredit = array_sum(array_column($lignes, 'credit'));
                $numeroAffiche = $pieceRemplacee > 0 ? $pieceRemplacee : $numeroPrevu + $rang;
                $rang++;
                if (!montantsEgaux($totalDebit, $totalCredit)) {
                    sjRediriger($parametresVue, '', 'La pièce n° ' . $numeroAffiche . ' n’est pas équilibrée (débit ' . sjMontant($totalDebit) . ' / crédit ' . sjMontant($totalCredit) . ').');
                }
                if (count($lignes) < 2) {
                    sjRediriger($parametresVue, '', 'La pièce n° ' . $numeroAffiche . ' doit comporter au moins deux lignes.');
                }
            }
            if ($pieceRemplacee > 0 && count($pieces) !== 1) {
                sjRediriger($parametresVue + ['modifier' => $pieceRemplacee], '', 'En modification, la grille ne doit contenir qu’une seule pièce.');
            }

            assurerCompteurPieces($pdo);
            $insertion = $pdo->prepare(
                'INSERT INTO comptes_syscohada8
                    (date, compte, intitule_compte, libelle_piece, piece, debit, credit, type_journal, code_journal, annee, mois,
                     compte_collectif_tiers, numero_tiers, tiers_java)
                 VALUES (:date, :compte, :intitule, :libelle, :piece, :debit, :credit, :journal, :code, :annee, :mois,
                         :collectif, :numero, :tiers_java)'
            );

            $pdo->beginTransaction();
            if ($pieceRemplacee > 0) {
                $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE piece = :piece AND TRIM(type_journal) = :journal')
                    ->execute([':piece' => $pieceRemplacee, ':journal' => $journalSelection]);
            }
            $numerosPieces = [];
            foreach ($pieces as $lignes) {
                if ($pieceRemplacee > 0) {
                    $piece = $pieceRemplacee;
                } else {
                    $piece = prochainNumeroPiece($pdo);
                }
                $numerosPieces[] = $piece;
                foreach ($lignes as $ligne) {
                    $insertion->execute([
                        ':date' => $ligne['date'],
                        ':compte' => (int) $ligne['compte'],
                        ':intitule' => $ligne['intitule'],
                        ':libelle' => $ligne['libelle'],
                        ':piece' => $piece,
                        ':debit' => $ligne['debit'],
                        ':credit' => $ligne['credit'],
                        ':journal' => $journalSelection,
                        ':code' => $journaux[$journalSelection],
                        ':annee' => $anneeSelection,
                        ':mois' => $moisSelection,
                        ':collectif' => $ligne['collectif'],
                        ':numero' => $ligne['numero'],
                        ':tiers_java' => $ligne['tiers_java'],
                    ]);
                }
            }
            $pdo->commit();
            unset($_SESSION['sj_brouillon']);

            $nbLignes = array_sum(array_map('count', $pieces));
            sjRediriger(
                $parametresVue,
                $pieceRemplacee > 0
                    ? 'La pièce ' . $pieceRemplacee . ' a été modifiée (' . $nbLignes . ' lignes).'
                    : count($pieces) . ' pièce(s) et ' . $nbLignes . ' ligne(s) enregistrées dans le journal ' . $journalSelection . ' (n° ' . implode(', ', $numerosPieces) . ').'
            );
        }

        sjRediriger($parametresVue, '', 'Action inconnue.');
    }

    // =================== DONNÉES ===================
    if ($journalSelection !== '') {
        $requete = $pdo->prepare(
            "SELECT id, date, piece, TRIM(CAST(compte AS CHAR)) AS compte, intitule_compte, libelle_piece,
                    COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit,
                    compte_collectif_tiers, numero_tiers
             FROM comptes_syscohada8
             WHERE TRIM(type_journal) = :journal
               AND date BETWEEN :debut AND :fin
               AND piece IS NOT NULL
               AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)
             ORDER BY date DESC, piece DESC, CASE WHEN COALESCE(debit, 0) <> 0 THEN 0 ELSE 1 END ASC, id ASC"
        );
        $requete->execute([':journal' => $journalSelection, ':debut' => $dateDebut, ':fin' => $dateFin]);
        foreach ($requete->fetchAll() as $ligne) {
            $ecrituresMois[(int) $ligne['piece']][] = $ligne;
        }

        // Grille refusée au dernier enregistrement : on la recharge telle quelle.
        $brouillon = $_SESSION['sj_brouillon'] ?? null;
        unset($_SESSION['sj_brouillon']);
        if (is_array($brouillon) && ($brouillon['cle'] ?? '') === $journalSelection . '|' . $anneeSelection . '|' . $moisSelection && $erreur !== '') {
            foreach ((array) $brouillon['lignes'] as $ligne) {
                $lignesPrechargees[] = [
                    'groupe' => (int) ($ligne['groupe'] ?? 1),
                    'jour' => (int) ($ligne['jour'] ?? 1),
                    'compte' => (string) ($ligne['compte'] ?? ''),
                    'intitule' => (string) ($ligne['intitule'] ?? ''),
                    'libelle' => (string) ($ligne['libelle'] ?? ''),
                    'debit' => montantArrondi($ligne['debit'] ?? 0) ?: '',
                    'credit' => montantArrondi($ligne['credit'] ?? 0) ?: '',
                    'tiers_collectif' => (string) ($ligne['tiers_collectif'] ?? ''),
                    'tiers_numero' => (string) ($ligne['tiers_numero'] ?? ''),
                ];
            }
            if ((int) ($brouillon['piece'] ?? 0) > 0) {
                $pieceAModifier = (int) $brouillon['piece'];
            }
        }

        if ($pieceAModifier > 0 && $lignesPrechargees !== []) {
            // Modification reprise depuis le brouillon : rien d'autre à charger.
        } elseif ($pieceAModifier > 0) {
            if (!isset($ecrituresMois[$pieceAModifier])) {
                $erreur = 'La pièce ' . $pieceAModifier . ' n’existe pas dans ce journal pour ce mois.';
                $pieceAModifier = 0;
            } else {
                $raison = sjPieceProtegee($pdo, $pieceAModifier);
                if ($raison !== '') {
                    $erreur = $raison;
                    $pieceAModifier = 0;
                } else {
                    foreach ($ecrituresMois[$pieceAModifier] as $ligne) {
                        $lignesPrechargees[] = [
                            'groupe' => 1,
                            'jour' => (int) substr((string) $ligne['date'], 8, 2),
                            'compte' => $ligne['compte'],
                            'intitule' => (string) $ligne['intitule_compte'],
                            'libelle' => (string) $ligne['libelle_piece'],
                            'debit' => (float) $ligne['debit'] ?: '',
                            'credit' => (float) $ligne['credit'] ?: '',
                            'tiers_collectif' => (string) $ligne['compte_collectif_tiers'],
                            'tiers_numero' => (string) $ligne['numero_tiers'],
                        ];
                    }
                }
            }
        }
        // Numéro réel que recevra la prochaine pièce enregistrée (affiché dans la grille).
        $prochainNumero = apercuProchainNumeroPiece($pdo);
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Saisie journal : ' . $exception->getMessage());
    $erreur = messageClotureJournal($exception) ?? 'Une erreur est survenue avec la base de données (mangue4). Réessayez ou vérifiez les tables.';
}

$totalMoisDebit = 0;
$totalMoisCredit = 0;
foreach ($ecrituresMois as $lignes) {
    foreach ($lignes as $ligne) {
        $totalMoisDebit += (float) $ligne['debit'];
        $totalMoisCredit += (float) $ligne['credit'];
    }
}
$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
$saisiePossible = $journalSelection !== '' && !$exerciceCloture && $avertissementPeriode === '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Saisie du journal</title>
<link rel="stylesheet" href="mangue6.css">
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
<style>
  .java1 { height: auto; min-height: 100vh; background: #eef0f3; }
  .java3 { height: auto; min-height: calc(100vh - 70px); align-items: stretch; }
  .java4 { height: auto; min-height: 100%; flex-shrink: 0; }

  .sj { flex: 1; min-width: 0; padding: 22px 26px 40px; font-family: Arial, sans-serif; color: #2b2f36; }
  .sj-conteneur { max-width: 1280px; margin: 0 auto; display: grid; gap: 18px; }
  .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); }
  .carte > header { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 14px 18px; border-bottom: 1px solid #eceff3; }
  .carte > header h2 { margin: 0; font-size: 15px; text-align: left; color: #2b2f36; }
  .carte .corps { padding: 18px; }

  .sj-entete { display: flex; flex-wrap: wrap; gap: 14px; align-items: end; padding: 16px 18px; }
  .sj label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; margin: 0; }
  .sj-entete select, .sj-entete input { box-sizing: border-box; height: 38px; padding: 6px 10px; border: 1px solid #cfd5dd; border-radius: 6px; font-size: 14px; font-family: inherit; background: #fff; margin: 0; width: auto; }
  .sj-entete select:focus, .sj-entete input:focus { outline: none; border-color: #f28c1b; box-shadow: 0 0 0 3px rgba(242, 140, 27, .18); }
  .sj-stats { margin-left: auto; display: flex; gap: 10px; flex-wrap: wrap; }
  .sj-stat { background: #f6f8fa; border: 1px solid #e6e9ee; border-radius: 6px; padding: 7px 12px; font-size: 12px; color: #6b7380; }
  .sj-stat strong { display: block; font-size: 15px; color: #2b2f36; font-variant-numeric: tabular-nums; }

  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; height: 38px; padding: 0 16px; border: 1px solid transparent; border-radius: 6px; font-size: 14px; font-weight: 700; font-family: inherit; cursor: pointer; text-decoration: none; white-space: nowrap; margin: 0; }
  .btn.principal { background: #f28c1b; color: #fff; }
  .btn.fort { background: #d9690b; color: #fff; }
  .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
  .btn.petit { height: 28px; padding: 0 10px; font-size: 12px; }
  .btn:hover { filter: brightness(1.06); }
  .btn:disabled { opacity: .45; cursor: not-allowed; filter: none; }

  .message { padding: 11px 14px; border-radius: 6px; font-size: 13px; border: 1px solid; }
  .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
  .message.succes { background: #e7f6ec; border-color: #bfe3cb; color: #1f6b38; }
  .message.info { background: #fff6ec; border-color: #f6d3ad; color: #8a4b08; }

  /* Grille de saisie */
  .grille-zone { overflow-x: auto; }
  table.grille { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 13px; }
  .grille thead th { position: sticky; top: 0; background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; text-align: left; padding: 9px 6px; border-bottom: 2px solid #e1e5ea; height: auto; }
  .grille td { padding: 3px 4px; border-bottom: 1px solid #f0f2f5; height: auto; text-align: left; vertical-align: middle; }
  .grille tr:nth-child(even) { background: transparent; }
  .grille tbody tr:hover { background: #fffaf3; cursor: default; }
  .grille tr.debut-piece td { border-top: 2px solid #f6d3ad; }
  .grille input { box-sizing: border-box; width: 100%; height: 32px; margin: 0; padding: 4px 7px; border: 1px solid transparent; border-radius: 4px; background: transparent; font-size: 13px; font-family: inherit; color: #2b2f36; }
  .grille input:hover { border-color: #e1e5ea; background: #fff; }
  .grille input:focus { outline: none; border-color: #f28c1b; background: #fff; box-shadow: 0 0 0 2px rgba(242, 140, 27, .18); }
  .grille input.montant { text-align: right; font-variant-numeric: tabular-nums; }
  .grille input.erreur { border-color: #e0786f; background: #fff5f4; }
  .grille .col-num { width: 34px; color: #9aa1ab; font-size: 11px; text-align: center; }
  .grille .col-jour { width: 58px; }
  .grille .col-piece { width: 64px; }
  .grille .col-compte { width: 130px; }
  .grille .col-montant { width: 130px; }
  .grille .col-action { width: 34px; text-align: center; }
  .grille .piece-badge { display: inline-block; min-width: 26px; text-align: center; padding: 3px 6px; border-radius: 4px; background: #fff1e0; color: #b35600; font-weight: 700; font-size: 12px; }
  .grille .tiers-marque { font-size: 10px; color: #2c5d8f; font-weight: 700; margin-left: 4px; }
  .supprimer-ligne { border: 0; background: transparent; color: #b8bec7; font-size: 18px; cursor: pointer; line-height: 1; }
  .supprimer-ligne:hover { color: #c0392b; }
  .grille tfoot td { padding: 10px 8px; font-weight: 700; background: #f6f8fa; border-top: 2px solid #e1e5ea; }
  .grille tfoot .n { text-align: right; font-variant-numeric: tabular-nums; }

  .sj-barre { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-top: 14px; }
  .sj-barre .groupe { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .etat-pieces { display: flex; gap: 6px; flex-wrap: wrap; }
  .etat { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
  .etat.ok { background: #e7f6ec; color: #1f7a3d; }
  .etat.ko { background: #fdeceb; color: #a12a22; }
  .aide-clavier { font-size: 11px; color: #8a919c; margin-top: 10px; }
  .aide-clavier kbd { background: #f3f5f8; border: 1px solid #dfe3e8; border-radius: 3px; padding: 1px 5px; font-size: 11px; }

  /* Liste de suggestions */
  #suggestions { position: absolute; z-index: 2000; min-width: 360px; max-height: 300px; overflow-y: auto; background: #fff; border: 1px solid #cfd5dd; border-radius: 6px; box-shadow: 0 10px 26px rgba(20, 30, 50, .18); font-family: Arial, sans-serif; font-size: 13px; }
  #suggestions .titre { padding: 6px 10px; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; color: #8a919c; background: #f6f8fa; }
  #suggestions .option { display: flex; gap: 10px; padding: 7px 10px; cursor: pointer; }
  #suggestions .option strong { min-width: 70px; color: #b35600; }
  #suggestions .option.active, #suggestions .option:hover { background: #fff1e0; }
  #suggestions .option.inactif { color: #a3a9b2; cursor: not-allowed; }
  #suggestions .option.inactif strong { color: #a3a9b2; }

  /* Écritures enregistrées */
  table.liste { width: 100%; border-collapse: collapse; font-size: 13px; }
  .liste th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; text-align: left; padding: 9px 12px; border-bottom: 1px solid #e1e5ea; height: auto; }
  .liste td { padding: 8px 12px; border-bottom: 1px solid #f0f2f5; height: auto; text-align: left; }
  .liste tr:nth-child(even) { background: transparent; }
  .liste tbody tr:hover { background: #fafbfc; cursor: default; }
  .liste .n { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  .liste tr.entete-piece td { background: #fff8f0; font-weight: 700; border-top: 1px solid #f6d3ad; }
  .liste tr.entete-piece form { display: inline; }
  .liste tfoot td { font-weight: 700; background: #f6f8fa; }
  .vide { padding: 24px; text-align: center; color: #8a919c; font-size: 13px; }

  @media (max-width: 900px) {
    .sj { padding: 12px; }
    .java3 { display: block; }
    .java4 { display: none; }
    .sj-stats { margin-left: 0; }
  }
</style>
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">Saisie du journal</div>

<div class="java3">
  <div class="java4">
    <a href="java1.html"><div class="java8"></div></a>
    <div class="java9"></div>
    <div class="oiseau1"></div>
    <div class="oiseau2"></div>
    <div class="oiseau3"></div>
    <div class="oiseau4"></div>
  </div>

  <main class="sj">
    <div class="sj-conteneur">

      <!-- Journal et période -->
      <section class="carte">
        <form class="sj-entete" method="get" action="saisie_journal.php">
          <label>
            Journal
            <select name="journal" required onchange="this.form.submit()">
              <option value="">Choisissez un journal</option>
              <?php foreach ($journaux as $libelle => $code): ?>
                <option value="<?php echo sjEchapper($libelle); ?>" <?php echo $libelle === $journalSelection ? 'selected' : ''; ?>><?php echo sjEchapper($libelle); ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>
            Mois
            <select name="mois" onchange="this.form.submit()">
              <?php foreach (SJ_MOIS as $numero => $nom): ?>
                <option value="<?php echo $numero; ?>" <?php echo $numero === $moisSelection ? 'selected' : ''; ?>><?php echo sjEchapper($nom); ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Année<input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>" style="width:92px;"></label>
          <button class="btn principal" type="submit">Ouvrir</button>
          <a class="btn contour" href="java4.php">+ Créer un journal</a>
          <?php if ($journalSelection !== ''): ?>
            <div class="sj-stats">
              <div class="sj-stat">Pièces du mois<strong><?php echo count($ecrituresMois); ?></strong></div>
              <div class="sj-stat">Total débit<strong><?php echo sjMontant($totalMoisDebit); ?></strong></div>
              <div class="sj-stat">Total crédit<strong><?php echo sjMontant($totalMoisCredit); ?></strong></div>
            </div>
          <?php endif; ?>
        </form>
      </section>

      <?php if ($erreur !== ''): ?>
        <div class="message erreur" role="alert"><?php echo sjEchapper($erreur); ?></div>
      <?php endif; ?>
      <?php if ($success !== ''): ?>
        <div class="message succes" role="status"><?php echo sjEchapper($success); ?></div>
      <?php endif; ?>

      <?php if ($journalSelection === ''): ?>
        <div class="message info">Choisissez un journal et un mois pour commencer la saisie.</div>
      <?php elseif ($exerciceCloture): ?>
        <div class="message info">L’exercice <?php echo (int) $anneeSelection; ?> est clôturé : la saisie est fermée. Les écritures restent consultables ci-dessous.</div>
      <?php elseif ($statutClotureMois === 'totale'): ?>
        <div class="message info">Le journal « <?php echo sjEchapper($journalSelection); ?> » est clôturé définitivement pour <?php echo sjEchapper(cjLibelleMois($dateDebut)); ?> (clôture totale) : aucun ajout, aucune modification, aucune suppression.</div>
      <?php elseif ($statutClotureMois === 'partielle'): ?>
        <div class="message info">Le journal « <?php echo sjEchapper($journalSelection); ?> » est en clôture partielle pour <?php echo sjEchapper(cjLibelleMois($dateDebut)); ?> : vous pouvez ajouter des pièces, mais les pièces existantes ne peuvent plus être modifiées ni supprimées.</div>
      <?php elseif ($avertissementPeriode !== ''): ?>
        <div class="message info"><?php echo sjEchapper($avertissementPeriode); ?></div>
      <?php elseif ($periodeSaisie !== ''): ?>
        <div class="message info">Période de saisie autorisée : <?php echo sjEchapper($periodeSaisie); ?>. Les pièces antidatées ou postdatées sont refusées.</div>
      <?php endif; ?>

      <?php if ($saisiePossible): ?>
      <!-- Grille de saisie -->
      <section class="carte">
        <header>
          <h2>
            <?php echo $pieceAModifier > 0 ? 'Modification de la pièce ' . (int) $pieceAModifier : 'Nouvelle saisie'; ?>
            — <?php echo sjEchapper($journalSelection); ?>, <?php echo sjEchapper(SJ_MOIS[$moisSelection] . ' ' . $anneeSelection); ?>
          </h2>
          <div class="etat-pieces" id="etat-pieces"></div>
        </header>
        <div class="corps">
          <form method="post" action="saisie_journal.php" id="form-saisie">
            <input type="hidden" name="csrf_token" value="<?php echo sjEchapper($jetonCsrf); ?>">
            <input type="hidden" name="action" value="enregistrer">
            <input type="hidden" name="journal" value="<?php echo sjEchapper($journalSelection); ?>">
            <input type="hidden" name="annee" value="<?php echo (int) $anneeSelection; ?>">
            <input type="hidden" name="mois" value="<?php echo (int) $moisSelection; ?>">
            <input type="hidden" name="piece_remplacee" value="<?php echo (int) $pieceAModifier; ?>">
            <input type="hidden" name="lignes_json" id="lignes_json" value="">

            <div class="grille-zone">
              <table class="grille" id="grille">
                <thead>
                  <tr>
                    <th class="col-num">#</th>
                    <th class="col-jour">Jour</th>
                    <th class="col-piece">Pièce</th>
                    <th class="col-compte">Compte / tiers</th>
                    <th>Intitulé du compte</th>
                    <th>Libellé</th>
                    <th class="col-montant" style="text-align:right;">Débit</th>
                    <th class="col-montant" style="text-align:right;">Crédit</th>
                    <th class="col-action"></th>
                  </tr>
                </thead>
                <tbody></tbody>
                <tfoot>
                  <tr>
                    <td colspan="6">Totaux de la saisie</td>
                    <td class="n" id="total-debit">0</td>
                    <td class="n" id="total-credit">0</td>
                    <td></td>
                  </tr>
                </tfoot>
              </table>
            </div>

            <div class="sj-barre">
              <div class="groupe">
                <button type="button" class="btn contour" id="btn-ligne">+ Ligne</button>
                <button type="button" class="btn contour" id="btn-piece" <?php echo $pieceAModifier > 0 ? 'disabled title="Une seule pièce en modification"' : ''; ?>>+ Nouvelle pièce</button>
                <button type="button" class="btn contour" id="btn-equilibrer">Équilibrer la pièce</button>
              </div>
              <div class="groupe">
                <?php if ($pieceAModifier > 0): ?>
                  <a class="btn contour" href="<?php echo sjEchapper(sjUrl($parametresVue)); ?>">Annuler la modification</a>
                <?php else: ?>
                  <button type="button" class="btn contour" id="btn-vider">Vider la grille</button>
                <?php endif; ?>
                <button type="submit" class="btn fort" id="btn-enregistrer">✓ Enregistrer</button>
              </div>
            </div>
            <div class="aide-clavier">
              <kbd>Entrée</kbd> passe au champ suivant (en fin de ligne, crée la ligne suivante et propose le montant qui équilibre la pièce) ·
              <kbd>↑</kbd> <kbd>↓</kbd> changent de ligne · dans « Compte », tapez un code, un intitulé ou un tiers puis choisissez dans la liste ·
              une pièce équilibrée fait démarrer la pièce suivante automatiquement.
            </div>
          </form>
        </div>
      </section>
      <?php endif; ?>

      <?php if ($journalSelection !== ''): ?>
      <!-- Écritures du mois -->
      <section class="carte">
        <header>
          <h2>Écritures enregistrées — <?php echo sjEchapper($journalSelection . ', ' . SJ_MOIS[$moisSelection] . ' ' . $anneeSelection); ?></h2>
        </header>
        <?php if ($ecrituresMois === []): ?>
          <div class="vide">Aucune écriture dans ce journal pour ce mois.</div>
        <?php else: ?>
          <table class="liste">
            <thead><tr><th>Date</th><th>Compte</th><th>Intitulé</th><th>Libellé</th><th class="n">Débit</th><th class="n">Crédit</th></tr></thead>
            <tbody>
              <?php foreach ($ecrituresMois as $piece => $lignes): ?>
                <tr class="entete-piece">
                  <td colspan="4">
                    Pièce <?php echo (int) $piece; ?>
                    <?php if ($saisiePossible): ?>
                      &nbsp;<a class="btn contour petit" href="<?php echo sjEchapper(sjUrl($parametresVue + ['modifier' => (int) $piece])); ?>">Modifier</a>
                      <form method="post" action="saisie_journal.php" onsubmit="return confirm('Supprimer la pièce <?php echo (int) $piece; ?> ?');">
                        <input type="hidden" name="csrf_token" value="<?php echo sjEchapper($jetonCsrf); ?>">
                        <input type="hidden" name="action" value="supprimer_piece">
                        <input type="hidden" name="piece" value="<?php echo (int) $piece; ?>">
                        <?php foreach ($parametresVue as $cle => $valeur): ?><input type="hidden" name="<?php echo sjEchapper($cle); ?>" value="<?php echo sjEchapper($valeur); ?>"><?php endforeach; ?>
                        <button class="btn contour petit" type="submit">Supprimer</button>
                      </form>
                    <?php endif; ?>
                  </td>
                  <td class="n"><?php echo sjMontant(array_sum(array_column($lignes, 'debit'))); ?></td>
                  <td class="n"><?php echo sjMontant(array_sum(array_column($lignes, 'credit'))); ?></td>
                </tr>
                <?php foreach ($lignes as $ligne): ?>
                  <tr>
                    <td><?php echo sjEchapper(date('d/m/Y', strtotime($ligne['date']))); ?></td>
                    <td><strong><?php echo sjEchapper($ligne['compte']); ?></strong></td>
                    <td><?php echo sjEchapper($ligne['intitule_compte']); ?></td>
                    <td><?php echo sjEchapper($ligne['libelle_piece']); ?></td>
                    <td class="n"><?php echo (float) $ligne['debit'] ? sjMontant($ligne['debit']) : ''; ?></td>
                    <td class="n"><?php echo (float) $ligne['credit'] ? sjMontant($ligne['credit']) : ''; ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td colspan="4">Total du mois</td><td class="n"><?php echo sjMontant($totalMoisDebit); ?></td><td class="n"><?php echo sjMontant($totalMoisCredit); ?></td></tr></tfoot>
          </table>
        <?php endif; ?>
      </section>
      <?php endif; ?>

    </div>
  </main>
</div>
</div>

<?php if ($saisiePossible): ?>
<div id="suggestions" hidden></div>
<script>
(function () {
  var JOURS_MAX = <?php echo (int) $joursDansMois; ?>;
  var JOUR_DEFAUT = <?php echo ((int) date('Y') === $anneeSelection && (int) date('n') === $moisSelection) ? (int) date('j') : 1; ?>;
  var MODIFICATION = <?php echo $pieceAModifier > 0 ? 'true' : 'false'; ?>;
  // Premier numéro de pièce réel : la pièce modifiée, ou le prochain numéro libre.
  var NUMERO_DEPART = <?php echo $pieceAModifier > 0 ? (int) $pieceAModifier : (int) $prochainNumero; ?>;
  var prechargees = <?php echo json_encode($lignesPrechargees, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

  var corps = document.querySelector('#grille tbody');
  var boite = document.getElementById('suggestions');
  var CHAMPS = ['jour', 'compte', 'intitule', 'libelle', 'debit', 'credit'];

  // Décimales de la monnaie de l'exercice (0 pour le franc guinéen, 2 pour le franc congolais).
  var DECIMALES = <?php echo (int) monnaieDecimales(); ?>;
  function arrondi(n) { var f = Math.pow(10, DECIMALES); return Math.round(n * f) / f; }
  function nombre(valeur) {
    var n = parseFloat(String(valeur || '').replace(/\s/g, '').replace(',', '.'));
    return isNaN(n) ? 0 : arrondi(n);
  }
  function format(n) { return arrondi(n).toLocaleString('fr-FR', { minimumFractionDigits: DECIMALES, maximumFractionDigits: DECIMALES }); }
  function lignes() { return Array.prototype.slice.call(corps.querySelectorAll('tr.ligne')); }
  function champ(tr, nom) { return tr.querySelector('[data-champ="' + nom + '"]'); }

  function creerLigne(donnees, apres) {
    donnees = donnees || {};
    var tr = document.createElement('tr');
    tr.className = 'ligne';
    tr.dataset.groupe = donnees.groupe || 1;
    tr.dataset.tiersCollectif = donnees.tiers_collectif || '';
    tr.dataset.tiersNumero = donnees.tiers_numero || '';
    tr.innerHTML =
      '<td class="col-num"></td>' +
      '<td><input data-champ="jour" inputmode="numeric" maxlength="2"></td>' +
      '<td><span class="piece-badge"></span></td>' +
      '<td><input data-champ="compte" autocomplete="off" placeholder="Code ou nom"></td>' +
      '<td><input data-champ="intitule" tabindex="-1"></td>' +
      '<td><input data-champ="libelle" maxlength="255"></td>' +
      '<td><input data-champ="debit" class="montant" inputmode="decimal"></td>' +
      '<td><input data-champ="credit" class="montant" inputmode="decimal"></td>' +
      '<td class="col-action"><button type="button" class="supprimer-ligne" title="Supprimer la ligne" tabindex="-1">×</button></td>';
    champ(tr, 'jour').value = donnees.jour || JOUR_DEFAUT;
    champ(tr, 'compte').value = donnees.compte || '';
    champ(tr, 'intitule').value = donnees.intitule || '';
    champ(tr, 'libelle').value = donnees.libelle || '';
    champ(tr, 'debit').value = donnees.debit ? format(nombre(donnees.debit)) : '';
    champ(tr, 'credit').value = donnees.credit ? format(nombre(donnees.credit)) : '';
    if (apres && apres.nextSibling) {
      corps.insertBefore(tr, apres.nextSibling);
    } else {
      corps.appendChild(tr);
    }
    brancher(tr);
    rafraichir();
    return tr;
  }

  var numeroPiece = function (g) { return g; };

  function soldePiece(groupe) {
    var solde = 0;
    lignes().forEach(function (tr) {
      if (tr.dataset.groupe === String(groupe)) {
        solde += nombre(champ(tr, 'debit').value) - nombre(champ(tr, 'credit').value);
      }
    });
    return arrondi(solde);
  }

  function ligneVide(tr) {
    return !champ(tr, 'compte').value.trim() && !nombre(champ(tr, 'debit').value) && !nombre(champ(tr, 'credit').value);
  }

  function rafraichir() {
    var totalD = 0, totalC = 0, groupes = {}, precedent = null;
    // Chaque pièce de la grille reçoit le numéro réel qu'elle aura à l'enregistrement (dans l'ordre d'apparition).
    var numeros = {}, rang = 0;
    lignes().forEach(function (tr) {
      if (!ligneVide(tr) && !(tr.dataset.groupe in numeros)) { numeros[tr.dataset.groupe] = rang++; }
    });
    lignes().forEach(function (tr) {
      if (!(tr.dataset.groupe in numeros)) { numeros[tr.dataset.groupe] = rang++; }
    });
    numeroPiece = function (g) {
      if (!NUMERO_DEPART) { return g; }
      return MODIFICATION ? NUMERO_DEPART : NUMERO_DEPART + (numeros[g] || 0);
    };
    lignes().forEach(function (tr, i) {
      tr.querySelector('.col-num').textContent = i + 1;
      tr.querySelector('.piece-badge').textContent = numeroPiece(tr.dataset.groupe);
      tr.classList.toggle('debut-piece', precedent !== null && precedent !== tr.dataset.groupe);
      precedent = tr.dataset.groupe;
      var compte = champ(tr, 'compte');
      var marque = tr.querySelector('.tiers-marque');
      if (tr.dataset.tiersCollectif && !marque) {
        compte.insertAdjacentHTML('afterend', '<span class="tiers-marque">TIERS</span>');
      } else if (!tr.dataset.tiersCollectif && marque) {
        marque.remove();
      }
      var d = nombre(champ(tr, 'debit').value), c = nombre(champ(tr, 'credit').value);
      totalD += d; totalC += c;
      if (!ligneVide(tr)) {
        groupes[tr.dataset.groupe] = (groupes[tr.dataset.groupe] || 0) + d - c;
      }
    });
    document.getElementById('total-debit').textContent = format(totalD);
    document.getElementById('total-credit').textContent = format(totalC);
    var etat = document.getElementById('etat-pieces');
    etat.innerHTML = '';
    var toutesOk = true, auMoinsUne = false;
    Object.keys(groupes).forEach(function (g) {
      auMoinsUne = true;
      var ok = arrondi(groupes[g]) === 0;
      toutesOk = toutesOk && ok;
      var span = document.createElement('span');
      span.className = 'etat ' + (ok ? 'ok' : 'ko');
      span.textContent = 'Pièce ' + numeroPiece(g) + (ok ? ' équilibrée' : ' : écart ' + format(Math.abs(groupes[g])));
      etat.appendChild(span);
    });
    document.getElementById('btn-enregistrer').disabled = !(auMoinsUne && toutesOk);
  }

  function groupeMax() {
    var max = 0;
    lignes().forEach(function (tr) { max = Math.max(max, parseInt(tr.dataset.groupe, 10) || 0); });
    return max;
  }

  // Pièce terminée : au moins deux lignes avec un montant, et équilibrée.
  function pieceTerminee(groupe) {
    var lignesAvecMontant = lignes().filter(function (l) {
      return l.dataset.groupe === String(groupe) && (nombre(champ(l, 'debit').value) || nombre(champ(l, 'credit').value));
    }).length;
    return lignesAvecMontant >= 2 && soldePiece(groupe) === 0;
  }

  // Nouvelle ligne après « tr » : dans la même pièce (avec le montant qui l'équilibre s'il en manque un).
  // On ne passe à la pièce suivante que si la pièce est terminée et que ce n'est pas le bouton « + Ligne » (memePiece).
  function ligneSuivante(tr, memePiece) {
    var groupe = tr.dataset.groupe;
    var solde = soldePiece(groupe);
    var nouvellePiece = !memePiece && !MODIFICATION && pieceTerminee(groupe);
    var donnees = { jour: champ(tr, 'jour').value, libelle: champ(tr, 'libelle').value, groupe: groupe };
    if (nouvellePiece) {
      donnees.groupe = groupeMax() + 1;
      donnees.libelle = '';
    } else if (solde > 0) {
      donnees.credit = solde;
    } else if (solde < 0) {
      donnees.debit = -solde;
    }
    var nouvelle = creerLigne(donnees, tr);
    champ(nouvelle, nouvellePiece ? 'jour' : 'compte').focus();
    return nouvelle;
  }

  function brancher(tr) {
    tr.querySelectorAll('input').forEach(function (input) {
      input.addEventListener('input', function () {
        input.classList.remove('erreur');
        var nom = input.dataset.champ;
        if (nom === 'debit' && input.value.trim() !== '') champ(tr, 'credit').value = '';
        if (nom === 'credit' && input.value.trim() !== '') champ(tr, 'debit').value = '';
        if (nom === 'compte') {
          tr.dataset.tiersCollectif = '';
          tr.dataset.tiersNumero = '';
          champ(tr, 'intitule').value = '';
          rechercher(input);
        }
        rafraichir();
      });
      input.addEventListener('focus', function () { if (input.select) input.select(); });
      input.addEventListener('blur', function () {
        var nom = input.dataset.champ;
        if ((nom === 'debit' || nom === 'credit') && input.value.trim() !== '') {
          input.value = nombre(input.value) ? format(nombre(input.value)) : '';
        }
        if (nom === 'jour') {
          var j = parseInt(input.value, 10);
          input.classList.toggle('erreur', !(j >= 1 && j <= JOURS_MAX));
        }
        if (nom === 'compte') {
          setTimeout(function () { if (!boite.contains(document.activeElement)) fermerSuggestions(); }, 150);
          completerIntitule(tr);
        }
        rafraichir();
      });
      input.addEventListener('keydown', function (e) { clavier(e, tr, input); });
    });
    tr.querySelector('.supprimer-ligne').addEventListener('click', function () {
      if (lignes().length > 1) {
        tr.remove();
      } else {
        tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
        champ(tr, 'jour').value = JOUR_DEFAUT;
      }
      rafraichir();
    });
  }

  function clavier(e, tr, input) {
    var nom = input.dataset.champ;
    if (!boite.hidden && nom === 'compte' && ['ArrowDown', 'ArrowUp', 'Enter', 'Escape'].indexOf(e.key) !== -1) {
      e.preventDefault();
      naviguerSuggestions(e.key, tr);
      return;
    }
    if (e.key === 'Enter') {
      e.preventDefault();
      // On saute « débit » quand le montant est au crédit, et inversement.
      var ordre = ['jour', 'compte', 'libelle', 'debit', 'credit'];
      var i = ordre.indexOf(nom);
      if (nom === 'debit' && nombre(input.value)) i = ordre.length - 1;
      if (i === -1 || i === ordre.length - 1) {
        var suivant = tr.nextElementSibling;
        if (suivant && ligneVide(suivant) === false) {
          champ(suivant, 'compte').focus();
        } else if (suivant) {
          champ(suivant, 'compte').focus();
        } else {
          ligneSuivante(tr);
        }
      } else {
        champ(tr, ordre[i + 1]).focus();
      }
    } else if (e.key === 'ArrowDown' && nom !== 'compte') {
      e.preventDefault();
      if (tr.nextElementSibling) champ(tr.nextElementSibling, nom).focus();
    } else if (e.key === 'ArrowUp' && nom !== 'compte') {
      e.preventDefault();
      if (tr.previousElementSibling) champ(tr.previousElementSibling, nom).focus();
    }
  }

  // ---------- Recherche de comptes et de tiers ----------
  var minuterie = null, champActif = null, options = [], indexActif = -1;

  function rechercher(input) {
    clearTimeout(minuterie);
    var terme = input.value.trim();
    champActif = input;
    if (terme.length < 2) { fermerSuggestions(); return; }
    minuterie = setTimeout(function () {
      Promise.all([
        fetch('recherche_comptes.php?q=' + encodeURIComponent(terme), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).catch(function () { return {}; }),
        fetch('recherche_tiers.php?q=' + encodeURIComponent(terme), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).catch(function () { return {}; })
      ]).then(function (reponses) {
        if (champActif !== input || input.value.trim() !== terme) return;
        afficherSuggestions(input, (reponses[0] && reponses[0].comptes) || [], (reponses[1] && reponses[1].tiers) || []);
      });
    }, 220);
  }

  function afficherSuggestions(input, comptes, tiers) {
    boite.innerHTML = '';
    options = [];
    indexActif = -1;
    function section(titre) {
      var div = document.createElement('div');
      div.className = 'titre';
      div.textContent = titre;
      boite.appendChild(div);
    }
    function option(code, libelle, actif, choix) {
      var div = document.createElement('div');
      div.className = 'option' + (actif ? '' : ' inactif');
      var fort = document.createElement('strong');
      fort.textContent = code;
      div.appendChild(fort);
      div.appendChild(document.createTextNode(libelle));
      if (actif) {
        div.addEventListener('mousedown', function (e) { e.preventDefault(); choix(); });
        options.push({ element: div, choix: choix });
      }
      boite.appendChild(div);
    }
    var tr = input.closest('tr');
    if (tiers.length) {
      section('Tiers');
      tiers.forEach(function (t) {
        var code = (t.compte_collectif || '') + (t.numero_tiers || '');
        option(code, t.intitule + (t.type_tiers ? ' (' + t.type_tiers + ')' : ''), /^\d+$/.test(code), function () {
          input.value = code;
          tr.dataset.tiersCollectif = t.compte_collectif || '';
          tr.dataset.tiersNumero = t.numero_tiers || '';
          champ(tr, 'intitule').value = t.intitule || '';
          apresChoix(tr);
        });
      });
    }
    if (comptes.length) {
      section('Comptes');
      comptes.forEach(function (c) {
        option(c.code, c.libelle + (c.imputable ? '' : ' — regroupement'), !!c.imputable, function () {
          input.value = c.code;
          tr.dataset.tiersCollectif = '';
          tr.dataset.tiersNumero = '';
          champ(tr, 'intitule').value = c.libelle || '';
          apresChoix(tr);
        });
      });
    }
    if (!tiers.length && !comptes.length) {
      section('Aucun compte ni tiers trouvé');
    }
    var rect = input.getBoundingClientRect();
    boite.style.left = (rect.left + window.scrollX) + 'px';
    boite.style.top = (rect.bottom + window.scrollY + 2) + 'px';
    boite.hidden = false;
    if (options.length) activer(0);
  }

  function activer(i) {
    options.forEach(function (o) { o.element.classList.remove('active'); });
    indexActif = i;
    if (options[i]) {
      options[i].element.classList.add('active');
      options[i].element.scrollIntoView({ block: 'nearest' });
    }
  }

  function naviguerSuggestions(touche, tr) {
    if (touche === 'Escape') { fermerSuggestions(); return; }
    if (touche === 'ArrowDown') { activer(Math.min(options.length - 1, indexActif + 1)); return; }
    if (touche === 'ArrowUp') { activer(Math.max(0, indexActif - 1)); return; }
    if (touche === 'Enter') {
      if (options[indexActif]) options[indexActif].choix();
      else { fermerSuggestions(); champ(tr, 'libelle').focus(); }
    }
  }

  function apresChoix(tr) {
    fermerSuggestions();
    rafraichir();
    var libelle = champ(tr, 'libelle');
    if (libelle.value.trim() === '') {
      libelle.focus();
    } else {
      champ(tr, nombre(champ(tr, 'credit').value) ? 'credit' : 'debit').focus();
    }
  }

  function fermerSuggestions() {
    boite.hidden = true;
    boite.innerHTML = '';
    options = [];
  }

  // Compte tapé directement : on retrouve son intitulé.
  function completerIntitule(tr) {
    var compte = champ(tr, 'compte').value.trim();
    if (!/^\d{2,12}$/.test(compte) || champ(tr, 'intitule').value.trim() !== '') return;
    fetch('recherche_comptes.php?q=' + encodeURIComponent(compte), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (reponse) {
        var trouve = (reponse.comptes || []).filter(function (c) { return c.code === compte; })[0];
        if (trouve && champ(tr, 'compte').value.trim() === compte && champ(tr, 'intitule').value.trim() === '') {
          champ(tr, 'intitule').value = trouve.libelle;
        }
      })
      .catch(function () {});
  }

  // ---------- Boutons ----------
  document.getElementById('btn-ligne').addEventListener('click', function () {
    // « + Ligne » ajoute toujours une ligne à la pièce en cours (« + Nouvelle pièce » en commence une autre).
    var actif = document.activeElement && document.activeElement.closest ? document.activeElement.closest('tr.ligne') : null;
    var groupe = (actif || lignes().slice(-1)[0]).dataset.groupe;
    var derniere = lignes().filter(function (l) { return l.dataset.groupe === groupe; }).slice(-1)[0];
    ligneSuivante(derniere, true);
  });
  document.getElementById('btn-piece').addEventListener('click', function () {
    var derniere = lignes().slice(-1)[0];
    var nouvelle = creerLigne({ groupe: groupeMax() + 1, jour: champ(derniere, 'jour').value }, derniere);
    champ(nouvelle, 'jour').focus();
  });
  document.getElementById('btn-equilibrer').addEventListener('click', function () {
    var actif = document.activeElement && document.activeElement.closest ? document.activeElement.closest('tr.ligne') : null;
    var tr = actif || lignes().slice(-1)[0];
    var solde = soldePiece(tr.dataset.groupe);
    if (solde === 0) { alert('La pièce ' + numeroPiece(tr.dataset.groupe) + ' est déjà équilibrée.'); return; }
    var dernierePiece = lignes().filter(function (l) { return l.dataset.groupe === tr.dataset.groupe; }).slice(-1)[0];
    var nouvelle = creerLigne({ groupe: tr.dataset.groupe, jour: champ(dernierePiece, 'jour').value, libelle: champ(dernierePiece, 'libelle').value, debit: solde < 0 ? -solde : '', credit: solde > 0 ? solde : '' }, dernierePiece);
    champ(nouvelle, 'compte').focus();
  });
  var vider = document.getElementById('btn-vider');
  if (vider) {
    vider.addEventListener('click', function () {
      if (!confirm('Vider toute la grille ?')) return;
      corps.innerHTML = '';
      champ(creerLigne({ groupe: 1 }), 'jour').focus();
    });
  }

  document.getElementById('form-saisie').addEventListener('submit', function (e) {
    var donnees = [];
    var erreur = '';
    lignes().forEach(function (tr, i) {
      if (ligneVide(tr)) return;
      var ligne = {
        groupe: parseInt(tr.dataset.groupe, 10),
        jour: champ(tr, 'jour').value.trim(),
        compte: champ(tr, 'compte').value.trim(),
        intitule: champ(tr, 'intitule').value.trim(),
        libelle: champ(tr, 'libelle').value.trim(),
        debit: nombre(champ(tr, 'debit').value),
        credit: nombre(champ(tr, 'credit').value),
        tiers_collectif: tr.dataset.tiersCollectif,
        tiers_numero: tr.dataset.tiersNumero
      };
      if (!erreur) {
        if (!ligne.compte) { erreur = 'Ligne ' + (i + 1) + ' : compte manquant.'; champ(tr, 'compte').classList.add('erreur'); }
        else if (!ligne.libelle) { erreur = 'Ligne ' + (i + 1) + ' : libellé manquant.'; champ(tr, 'libelle').classList.add('erreur'); }
        else if ((ligne.debit > 0) === (ligne.credit > 0)) { erreur = 'Ligne ' + (i + 1) + ' : saisissez un débit OU un crédit.'; champ(tr, 'debit').classList.add('erreur'); }
      }
      donnees.push(ligne);
    });
    if (erreur) { e.preventDefault(); alert(erreur); return; }
    document.getElementById('lignes_json').value = JSON.stringify(donnees);
  });

  document.addEventListener('click', function (e) {
    if (!boite.contains(e.target) && (!champActif || e.target !== champActif)) fermerSuggestions();
  });
  window.addEventListener('beforeunload', function (e) {
    if (window.__envoi) return;
    var aDesDonnees = lignes().some(function (tr) { return !ligneVide(tr); });
    if (aDesDonnees) { e.preventDefault(); e.returnValue = ''; }
  });
  document.getElementById('form-saisie').addEventListener('submit', function (e) { if (!e.defaultPrevented) window.__envoi = true; });

  // ---------- Démarrage ----------
  if (prechargees.length) {
    prechargees.forEach(function (l) { creerLigne(l); });
  } else {
    creerLigne({ groupe: 1 });
  }
  var premiere = lignes()[0];
  champ(premiere, prechargees.length ? 'compte' : 'jour').focus();
})();
</script>
<?php endif; ?>
</body>
</html>
