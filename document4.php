<?php
// Ajout d'une ligne à la pièce en cours de « Saisir une pièce » (java2.php), avec contrôles avant enregistrement.
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/journaux.php';
exigerCsrfPost();
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

function refuserLigne(string $message): void
{
    $_SESSION['erreur_saisie'] = $message;
    header('Location: java2.php', true, 303);
    exit;
}

function montantLigne($valeur): ?int
{
    $texte = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim((string) $valeur));
    if ($texte === '') {
        return 0;
    }
    if (!is_numeric($texte) || (float) $texte < 0) {
        return null;
    }
    return (int) round((float) $texte);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['ajouter'])) {
    header('Location: java2.php', true, 303);
    exit;
}

$date = trim((string) ($_POST['date'] ?? ''));
$compteSaisi = trim((string) ($_POST['compte'] ?? ''));
$libellePiece = trim((string) ($_POST['libelle'] ?? ''));
$piece = (int) ($_POST['piece'] ?? 0);
$intituleCompte = trim((string) ($_POST['intitule_compte'] ?? ''));
$typeJournal = trim((string) ($_POST['type_journal'] ?? ''));
$debit = montantLigne($_POST['debit'] ?? '');
$credit = montantLigne($_POST['credit'] ?? '');
$compteCollectifTier = trim((string) ($_POST['tier_compte_parent'] ?? ''));
$numeroTier = trim((string) ($_POST['tier_numero'] ?? ''));

// La ligne doit appartenir à la pièce ouverte dans cette session. Pièce 0 = aucune pièce commencée :
// le numéro sera attribué juste avant l'enregistrement de cette première ligne.
$pieceSession = (int) ($_SESSION['mon_nombre'] ?? 0);
if ($piece < 0 || $piece !== $pieceSession) {
    refuserLigne('La pièce en cours a changé : rechargez la page et ressaisissez la ligne.');
}
$dateLigne = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
if (!$dateLigne || $dateLigne->format('Y-m-d') !== $date) {
    refuserLigne('Saisissez une date valide.');
}
if ($typeJournal === '') {
    refuserLigne('Choisissez un journal.');
}
if ($libellePiece === '' || mb_strlen($libellePiece) > 255) {
    refuserLigne('Le libellé de la pièce est obligatoire (255 caractères au plus).');
}
if ($debit === null || $credit === null) {
    refuserLigne('Les montants doivent être des nombres positifs.');
}
if (($debit > 0) === ($credit > 0)) {
    refuserLigne('Saisissez un montant au débit OU au crédit (pas les deux, pas aucun).');
}

$annee = (int) $dateLigne->format('Y');
$mois = (int) $dateLigne->format('n');

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    // Date dans l'exercice en cours, ni antidatée ni postdatée.
    $erreurDate = controlerDateSaisie($pdo, $date);
    if ($erreurDate !== null) {
        refuserLigne($erreurDate);
    }

    // Exercice clôturé : plus aucune saisie.
    $tableExercices = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_comptables'")->fetchColumn();
    if ($tableExercices > 0) {
        $cloture = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee LIMIT 1');
        $cloture->execute([':annee' => $annee]);
        if ($cloture->fetchColumn()) {
            refuserLigne('L’exercice ' . $annee . ' est clôturé : la saisie y est fermée.');
        }
    }

    // Journal existant (même liste que le menu) et son code.
    $journauxConnus = journauxSaisie($pdo);
    if (!array_key_exists($typeJournal, $journauxConnus)) {
        refuserLigne('Le journal « ' . $typeJournal . ' » n’existe pas.');
    }
    $infoJournal = ['code' => $journauxConnus[$typeJournal]];

    // Journal clôturé totalement pour ce mois : plus aucun ajout.
    require_once __DIR__ . '/cloture_journaux_commun.php';
    $refusCloture = refusAjoutJournal($pdo, $typeJournal, $date);
    if ($refusCloture !== '') {
        refuserLigne($refusCloture);
    }

    // Compte : soit un tiers du plan tiers (collectif + n°), soit un compte imputable du plan comptable.
    $tiersJava = '';
    $collectif = null;
    $numero = null;
    if (preg_match('/^[0-9]{1,12}$/', $compteCollectifTier) && preg_match('/^[0-9]{1,12}$/', $numeroTier)) {
        $tiers = $pdo->prepare('SELECT intitule FROM plan_tiers WHERE TRIM(compte_collectif) = :collectif AND TRIM(numero_tiers) = :numero LIMIT 1');
        $tiers->execute([':collectif' => $compteCollectifTier, ':numero' => $numeroTier]);
        $infoTiers = $tiers->fetch();
        if (!$infoTiers) {
            refuserLigne('Le tiers ' . $compteCollectifTier . $numeroTier . ' est introuvable dans le plan tiers.');
        }
        $collectif = $compteCollectifTier;
        $numero = $numeroTier;
        $tiersJava = $compteSaisi;
        $compte = $compteCollectifTier . $numeroTier;
        if ($intituleCompte === '') {
            $intituleCompte = (string) $infoTiers['intitule'];
        }
    } else {
        $compte = preg_replace('/\D+/', '', $compteSaisi);
        if ($compte === '' || strlen($compte) > 12 || $compte !== $compteSaisi) {
            refuserLigne('Choisissez un compte existant (numéro uniquement) ou un tiers dans la liste.');
        }
        $plan = $pdo->prepare('SELECT MAX(libelle) AS libelle, MAX(compte_mouvement) AS mouvement, COUNT(*) AS nb FROM comptes_syscohada8 WHERE TRIM(code) = :code');
        $plan->execute([':code' => $compte]);
        $infoCompte = $plan->fetch();
        if (!$infoCompte || (int) $infoCompte['nb'] === 0) {
            refuserLigne('Le compte ' . $compte . ' n’existe pas dans le plan comptable.');
        }
        if ($infoCompte['mouvement'] !== null && (int) $infoCompte['mouvement'] === 0) {
            refuserLigne('Le compte ' . $compte . ' est un compte de regroupement : choisissez un sous-compte.');
        }
        if ($intituleCompte === '') {
            $intituleCompte = (string) $infoCompte['libelle'];
        }
    }

    // Première ligne d'une nouvelle pièce : le numéro est pris au compteur et la ligne enregistrée
    // dans la même transaction. Si l'enregistrement échoue, le compteur revient en arrière (pas de trou).
    $nouvellePiece = $piece === 0;
    if ($nouvellePiece) {
        require_once __DIR__ . '/numerotation_pieces.php';
        assurerCompteurPieces($pdo);
        $pdo->beginTransaction();
        $piece = prochainNumeroPiece($pdo);
    }

    $insertion = $pdo->prepare(
        'INSERT INTO comptes_syscohada8
            (date, compte, libelle_piece, piece, intitule_compte, debit, credit, type_journal, code_journal, annee, mois,
             compte_collectif_tiers, numero_tiers, tiers_java)
         VALUES
            (:date, :compte, :libelle_piece, :piece, :intitule_compte, :debit, :credit, :type_journal, :code_journal, :annee, :mois,
             :compte_collectif_tiers, :numero_tiers, :tiers_java)'
    );
    $insertion->execute([
        ':date' => $date,
        ':compte' => (int) $compte,
        ':libelle_piece' => $libellePiece,
        ':piece' => $piece,
        ':intitule_compte' => mb_substr($intituleCompte, 0, 255),
        ':debit' => $debit,
        ':credit' => $credit,
        ':type_journal' => $typeJournal,
        ':code_journal' => (string) $infoJournal['code'],
        ':annee' => $annee,
        ':mois' => $mois,
        ':compte_collectif_tiers' => $collectif,
        ':numero_tiers' => $numero,
        ':tiers_java' => $tiersJava,
    ]);
    if ($nouvellePiece) {
        $pdo->commit();
        $_SESSION['mon_nombre'] = $piece;
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Ajout de ligne (document4) : ' . $exception->getMessage());
    refuserLigne((function_exists('messageClotureJournal') ? messageClotureJournal($exception) : null)
        ?? 'La ligne n’a pas pu être enregistrée. Réessayez.');
}

header('Location: java2.php', true, 303);
exit;
