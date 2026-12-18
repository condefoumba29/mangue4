<?php require_once __DIR__ . '/session_app.php'; ?>
<?php require_once __DIR__ . '/auth_guard.php'; ?>
<?php exigerCsrfPost(); ?>
<?php
$sessionTierJava = trim((string) ($_SESSION['tiers_java'] ?? ''));
$sessionTierIntitule = trim((string) ($_SESSION['intitule_compte'] ?? ''));
$pdoSaisie = new PdoAudite(
    'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8',
    BDD_UTILISATEUR,
    BDD_MOT_DE_PASSE,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

require_once __DIR__ . '/numerotation_pieces.php';
// Le numéro de pièce n'est PAS réservé à l'ouverture de la page : il est attribué par document4.php
// à l'enregistrement de la première ligne. Ouvrir la page puis partir (déconnexion, autre appareil…)
// ne consomme donc aucun numéro et ne crée pas de trou dans la suite.
$pieceEnCours = (int) ($_SESSION['mon_nombre'] ?? 0);
// Numéro qui sera attribué à la première ligne (affichage seulement, rien n'est réservé).
$numeroAffiche = $pieceEnCours > 0 ? $pieceEnCours : apercuProchainNumeroPiece($pdoSaisie);

$messageSaisie = (string) ($_SESSION['message_saisie'] ?? '');
unset($_SESSION['message_saisie']);

if (($_POST['action'] ?? '') === 'supprimer_piece_en_cours') {
    if ($pieceEnCours <= 0) {
        $_SESSION['message_saisie'] = 'Aucune écriture à supprimer pour la saisie en cours.';
        header('Location: java2.php', true, 303);
        exit;
    }
    // Journal clôturé (partiel ou total) pour le mois de la pièce : suppression interdite.
    require_once __DIR__ . '/cloture_journaux_commun.php';
    $refusCloture = refusModificationPiece($pdoSaisie, $pieceEnCours);
    if ($refusCloture !== '') {
        $_SESSION['erreur_saisie'] = $refusCloture;
        header('Location: java2.php', true, 303);
        exit;
    }
    $pdoSaisie->beginTransaction();
    try {
        $suppression = $pdoSaisie->prepare(
            'DELETE FROM comptes_syscohada8 WHERE piece = :piece AND piece <> 1'
        );
        $suppression->execute([':piece' => $pieceEnCours]);
        $nombreSupprime = $suppression->rowCount();
        $pdoSaisie->commit();
        // Le numéro abandonné est rendu au compteur s'il est le dernier attribué (pas de trou dans la suite).
        libererNumeroPiece($pdoSaisie, $pieceEnCours);

        unset(
            $_SESSION['mon_nombre'],
            $_SESSION['date_java4'],
            $_SESSION['libelle_java4'],
            $_SESSION['type_journal'],
            $_SESSION['tiers_java'],
            $_SESSION['intitule_compte']
        );
        $_SESSION['message_saisie'] = $nombreSupprime > 0
            ? 'La saisie en cours a été supprimée.'
            : 'Aucune écriture à supprimer pour la saisie en cours.';
    } catch (Throwable $exception) {
        if ($pdoSaisie->inTransaction()) {
            $pdoSaisie->rollBack();
        }
        error_log('Suppression de la saisie en cours impossible : ' . $exception->getMessage());
        $_SESSION['message_saisie'] = 'La suppression de la saisie en cours a échoué.';
    }

    header('Location: java2.php', true, 303);
    exit;
}

$java4 = false;
if ($pieceEnCours > 0) {
    $java2 = $pdoSaisie->prepare(
        'SELECT * FROM comptes_syscohada8 WHERE piece = :piece ORDER BY id DESC LIMIT 1'
    );
    $java2->execute([':piece' => $pieceEnCours]);
    $java4 = $java2->fetch(PDO::FETCH_OBJ);
}

if ($java4) {
    $_SESSION['date_java4'] = $java4->date;
    $_SESSION['libelle_java4'] = $java4->libelle_piece;
    $_SESSION['type_journal'] = $java4->type_journal;
}
$java8 = (string) ($_SESSION['date_java4'] ?? '');
// Bornes de date : du début de l'exercice en cours à aujourd'hui (contrôle refait par document4.php).
require_once __DIR__ . '/controle_dates.php';
$bornesDate = bornesSaisieCourante($pdoSaisie);
$avertissementExercice = is_string($bornesDate) ? $bornesDate : '';
$dateMin = is_array($bornesDate) ? $bornesDate[0] : '';
$dateMax = is_array($bornesDate) ? $bornesDate[1] : '';
$dateChamp = $java8 !== '' ? $java8 : $dateMax;
$java6 = (string) ($_SESSION['libelle_java4'] ?? '');
$mangue6 = (string) ($_SESSION['type_journal'] ?? '');

$mangue1 = [];
if ($pieceEnCours > 0) {
    $course8 = $pdoSaisie->prepare(
        'SELECT * FROM comptes_syscohada8 WHERE piece = :piece ORDER BY id ASC'
    );
    $course8->execute([':piece' => $pieceEnCours]);
    $mangue1 = $course8->fetchAll(PDO::FETCH_OBJ);
}
$nombreEcrituresEnCours = count($mangue1);
// Refus envoyé par document4.php (ajout de ligne) : affiché comme une erreur.
$erreurSaisie = (string) ($_SESSION['erreur_saisie'] ?? '');
unset($_SESSION['erreur_saisie']);

if(isset($_POST['enregistrer'])){
    $totaux = ['nombre_ecritures' => 0, 'debit_java' => 0, 'credit_java' => 0];
    if ($pieceEnCours > 0) {
        $requeteTotaux = $pdoSaisie->prepare(
            'SELECT COUNT(*) AS nombre_ecritures,
                    COALESCE(SUM(debit), 0) AS debit_java,
                    COALESCE(SUM(credit), 0) AS credit_java
             FROM comptes_syscohada8
             WHERE piece = :piece'
        );
        $requeteTotaux->execute([':piece' => $pieceEnCours]);
        $totaux = $requeteTotaux->fetch(PDO::FETCH_ASSOC);
    }

    if (
        (int) $totaux['nombre_ecritures'] > 0 &&
        (int) $totaux['debit_java'] === (int) $totaux['credit_java']
    ) {
        // Pièce terminée : on libère la session. Le numéro suivant ne sera attribué qu'à la première ligne
        // de la prochaine pièce (aucune ligne « marque » n'est plus ajoutée dans la table des écritures).
        $_SESSION['message_saisie'] = 'La pièce n° ' . $pieceEnCours . ' est enregistrée. Vous pouvez saisir la pièce suivante.';
        unset(
            $_SESSION['mon_nombre'],
            $_SESSION['date_java4'],
            $_SESSION['libelle_java4'],
            $_SESSION['type_journal'],
            $_SESSION['tiers_java'],
            $_SESSION['intitule_compte']
        );
        header('Location: java2.php');
        exit;
    }

    $erreurSaisie = (int) $totaux['nombre_ecritures'] === 0
        ? 'Ajoutez au moins une ligne avant d’enregistrer la pièce.'
        : 'Impossible d’enregistrer : le total des débits doit être égal au total des crédits.';
}

// Totaux de la pièce en cours, pour l'affichage.
$totalDebitPiece = 0;
$totalCreditPiece = 0;
foreach ($mangue1 as $ligneEnCours) {
    $totalDebitPiece += (float) $ligneEnCours->debit;
    $totalCreditPiece += (float) $ligneEnCours->credit;
}
$ecartPiece = $totalDebitPiece - $totalCreditPiece;
$pieceEquilibree = $nombreEcrituresEnCours > 0 && abs($ecartPiece) < 0.005;

require_once __DIR__ . '/journaux.php';
$journauxDisponibles = array_keys(journauxSaisie($pdoSaisie));

function echapperSaisie($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantSaisie($valeur): string
{
    return number_format((float) $valeur, 0, ',', ' ');
}

?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Saisir une pièce</title>
<link rel="stylesheet" href="mangue6.css">
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
<style>
  /* Mise en page générale (propre à cette page) */
  .java1 { height: auto; min-height: 100vh; background: #eef0f3; }
  .java3 { height: auto; min-height: calc(100vh - 70px); align-items: stretch; }
  .java4 { height: auto; min-height: 100%; flex-shrink: 0; }

  .saisie { flex: 1; min-width: 0; padding: 22px 26px 40px; font-family: Arial, sans-serif; color: #2b2f36; }
  .saisie-conteneur { max-width: 1180px; margin: 0 auto; display: grid; gap: 18px; }

  .saisie-carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, 0.06); }
  .saisie-carte > header { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; padding: 14px 18px; border-bottom: 1px solid #eceff3; }
  .saisie-carte > header h2 { margin: 0; font-size: 15px; font-weight: 700; color: #2b2f36; text-align: left; letter-spacing: .2px; }
  .saisie-carte > .saisie-corps { padding: 18px; }

  /* Bandeau de la pièce en cours */
  .saisie-resume { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; }
  .saisie-info { background: #f6f8fa; border: 1px solid #e6e9ee; border-radius: 6px; padding: 10px 12px; }
  .saisie-info span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #6b7380; margin-bottom: 4px; }
  .saisie-info strong { font-size: 15px; color: #2b2f36; word-break: break-word; }
  .saisie-info.libelle { grid-column: span 2; }
  .badge { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 700; }
  .badge::before { content: ''; width: 8px; height: 8px; border-radius: 50%; background: currentColor; }
  .badge.ok { background: #e7f6ec; color: #1f7a3d; }
  .badge.ko { background: #fdeceb; color: #a12a22; }
  .badge.vide { background: #eef0f3; color: #6b7380; }

  /* Messages */
  .saisie-message { padding: 11px 14px; border-radius: 6px; font-size: 13px; border: 1px solid; }
  .saisie-message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
  .saisie-message.info { background: #eaf2fb; border-color: #c8dbf0; color: #2c4f75; }

  /* Saisie du compte / de l'intitulé avec suggestions (comptes et tiers) */
  .saisie label { display: block; margin: 0 0 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
  .champ.auto { position: relative; }
  .suggestions { position: absolute; z-index: 1000; top: 64px; right: 0; left: 0; max-height: 290px; overflow-y: auto; border: 1px solid #cfd5dd; border-radius: 6px; background: #fff; box-shadow: 0 8px 22px rgba(20, 30, 50, .15); }
  .suggestion { display: flex; align-items: center; gap: 10px; width: 100%; padding: 8px 12px; border: 0; border-bottom: 1px solid #f0f2f5; background: #fff; color: #2b2f36; text-align: left; cursor: pointer; font-size: 13px; font-family: inherit; }
  .suggestion:hover, .suggestion.actif { background: #fff3e6; }
  .suggestion .code { min-width: 84px; font-weight: 700; color: #2c5d8f; }
  .suggestion .tag { margin-left: auto; padding: 1px 7px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap; }
  .suggestion .tag.tiers { background: #fff1e0; color: #b35600; }
  .suggestion .tag.collectif { background: #eef0f3; color: #6b7380; }
  .suggestion.non-imputable { color: #8a919c; }
  .suggestions .vide { padding: 10px 12px; color: #8a919c; font-size: 13px; }
  .message-compte { min-height: 16px; padding-top: 4px; color: #6b7380; font-size: 12px; }
  .message-compte.ok { color: #1f7a3d; }
  .message-compte.erreur { color: #a12a22; }

  /* Formulaire de ligne */
  .saisie-grille { display: grid; grid-template-columns: repeat(12, 1fr); gap: 14px 16px; }
  .champ { display: flex; flex-direction: column; }
  .c3 { grid-column: span 3; } .c4 { grid-column: span 4; } .c5 { grid-column: span 5; } .c6 { grid-column: span 6; } .c8 { grid-column: span 8; } .c12 { grid-column: span 12; }

  /* Neutralise les largeurs et marges fixes de mangue6.css sur cette page */
  .saisie label[for] { margin-left: 0; }
  .saisie input[type="text"], .saisie input[type="search"], .saisie input[type="date"], .saisie select,
  .saisie .date, .saisie .compte, .saisie .libelle, .saisie .intitule_compte, .saisie .debit, .saisie .credit,
  .saisie .type_journal, .saisie .date_compte, .saisie .date_tiers {
    box-sizing: border-box; width: 100%; height: 38px; margin: 0; padding: 7px 11px;
    border: 1px solid #cfd5dd; border-radius: 6px; background: #fff; color: #2b2f36; font-size: 14px; font-family: inherit;
    transition: border-color .15s, box-shadow .15s;
  }
  .saisie input:focus, .saisie select:focus { outline: none; border-color: #3d7cc9; box-shadow: 0 0 0 3px rgba(61, 124, 201, .18); }
  .saisie .debit, .saisie .credit { text-align: right; font-variant-numeric: tabular-nums; }
  .saisie .debit { border-left: 4px solid #3d7cc9; }
  .saisie .credit { border-left: 4px solid #c9893d; }
  .aide { font-size: 11px; color: #8a919c; margin-top: 4px; }

  /* Boutons */
  .saisie-actions { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 20px; padding-top: 16px; border-top: 1px solid #eceff3; }
  .saisie-actions .groupe { display: flex; gap: 10px; flex-wrap: wrap; }
  .saisie .btn, .saisie .ajouter, .saisie .enregistrer, .saisie .supprimer {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    width: auto; height: 40px; min-height: 40px; margin: 0; padding: 0 18px;
    border: 1px solid transparent; border-radius: 6px; font-size: 14px; font-weight: 700; font-family: inherit;
    cursor: pointer; line-height: 1; white-space: nowrap; transition: filter .15s, transform .05s;
  }
  .saisie .btn:active { transform: translateY(1px); }
  .saisie .ajouter { background: #f28c1b; color: #fff; }
  .saisie .enregistrer { background: #d9690b; color: #fff; }
  .saisie .supprimer { background: #fff; color: #c25a00; border-color: #f2b77a; }
  .saisie .ajouter:hover, .saisie .enregistrer:hover { filter: brightness(1.08); }
  .saisie .supprimer:hover { background: #fff3e6; }
  .saisie .supprimer:disabled { opacity: .45; cursor: not-allowed; background: #fff; }

  /* Tableau des lignes */
  .saisie-tableau { overflow-x: auto; }
  .saisie-tableau table { width: 100%; border-collapse: collapse; font-size: 13px; }
  .saisie-tableau thead th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; text-align: left; padding: 10px 14px; border-bottom: 1px solid #e1e5ea; height: auto; }
  .saisie-tableau td { padding: 10px 14px; border-bottom: 1px solid #f0f2f5; text-align: left; height: auto; }
  .saisie-tableau tr:nth-child(even) { background: #fafbfc; }
  .saisie-tableau tbody tr:hover { background: #f1f6fc; cursor: default; }
  .saisie-tableau .nombre { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  .saisie-tableau tfoot td { background: #f6f8fa; font-weight: 700; border-top: 2px solid #dfe3e8; }
  .saisie-tableau tfoot tr.ecart td { background: #fff; font-weight: 600; }
  .saisie-tableau .compte-num { font-weight: 700; color: #2c5d8f; }
  .saisie-vide { padding: 28px; text-align: center; color: #8a919c; font-size: 13px; }

  @media (max-width: 900px) {
    .saisie { padding: 14px; }
    .c3, .c4, .c5, .c6, .c8 { grid-column: span 12; }
    .saisie-info.libelle { grid-column: span 1; }
    .java3 { display: block; }
    .java4 { display: none; }
  }
</style>
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">Saisir une pièce</div>

<div class="java3">

  <div class="java4">
    <a href="java1.html"><div class="java8"></div></a>
    <div class="java9"></div>
    <div class="oiseau1"></div>
    <div class="oiseau2"></div>
    <div class="oiseau3"></div>
    <div class="oiseau4"></div>
  </div>

  <main class="saisie">
    <div class="saisie-conteneur">

      <?php if ($erreurSaisie !== ''): ?>
        <div class="saisie-message erreur" role="alert"><?php echo echapperSaisie($erreurSaisie); ?></div>
      <?php endif; ?>
      <?php if ($avertissementExercice !== '' && $avertissementExercice !== $erreurSaisie): ?>
        <div class="saisie-message erreur" role="alert"><?php echo echapperSaisie($avertissementExercice); ?></div>
      <?php elseif ($dateMin !== ''): ?>
        <div class="saisie-message info" role="status">Dates autorisées : du <?php echo echapperSaisie(dateFrControle($dateMin)); ?> (début de l’exercice en cours) au <?php echo echapperSaisie(dateFrControle($dateMax)); ?> (aujourd’hui).</div>
      <?php endif; ?>
      <?php if ($messageSaisie !== ''): ?>
        <div class="saisie-message info" role="status"><?php echo echapperSaisie($messageSaisie); ?></div>
      <?php endif; ?>

      <!-- Pièce en cours -->
      <section class="saisie-carte">
        <header>
          <h2>Pièce en cours</h2>
          <?php if ($nombreEcrituresEnCours === 0): ?>
            <span class="badge vide">Aucune ligne</span>
          <?php elseif ($pieceEquilibree): ?>
            <span class="badge ok">Équilibrée — prête à enregistrer</span>
          <?php else: ?>
            <span class="badge ko">Déséquilibrée : écart de <?php echo montantSaisie(abs($ecartPiece)); ?></span>
          <?php endif; ?>
        </header>
        <div class="saisie-corps">
          <div class="saisie-resume">
            <?php if ($pieceEnCours > 0): ?>
              <div class="saisie-info"><span>N° de pièce</span><strong><?php echo $pieceEnCours; ?></strong></div>
            <?php else: ?>
              <div class="saisie-info" title="Le numéro est attribué à l’ajout de la première ligne"><span>N° de pièce (prévu)</span><strong><?php echo (int) $numeroAffiche; ?></strong></div>
            <?php endif; ?>
            <div class="saisie-info"><span>Journal</span><strong><?php echo $mangue6 !== '' ? echapperSaisie($mangue6) : '—'; ?></strong></div>
            <div class="saisie-info"><span>Date</span><strong><?php echo $java8 !== '' ? echapperSaisie($java8) : '—'; ?></strong></div>
            <div class="saisie-info"><span>Lignes</span><strong><?php echo (int) $nombreEcrituresEnCours; ?></strong></div>
            <div class="saisie-info libelle"><span>Libellé</span><strong><?php echo $java6 !== '' ? echapperSaisie($java6) : '—'; ?></strong></div>
          </div>
        </div>
      </section>

      <!-- Nouvelle ligne -->
      <section class="saisie-carte">
        <header><h2>Ajouter une ligne</h2></header>
        <div class="saisie-corps">

          <form action="document4.php" method="POST" autocomplete="off" id="mon_formulaire">
            <input type="hidden" name="csrf_token" value="<?php echo echapperSaisie($_SESSION['csrf_auth']); ?>">
            <input type="hidden" name="piece" value="<?php echo $pieceEnCours; ?>">
            <input type="hidden" name="annee" value="<?php echo anneeComptableParDefaut(); ?>">
            <input type="hidden" name="mois" value="<?php echo date('m'); ?>">
            <input type="hidden" name="compte_java">
            <input type="hidden" name="intitule_java">
            <input type="hidden" name="tier_compte">
            <input type="hidden" name="tier_intitule">
            <input type="hidden" name="tier_compte_parent">
            <input type="hidden" name="tier_numero">

            <div class="saisie-grille">
              <div class="champ c4">
                <label for="type_journal">Journal</label>
                <select name="type_journal" id="type_journal" class="type_journal" required>
                  <option value="">Choisissez un journal</option>
                  <?php foreach ($journauxDisponibles as $journal): ?>
                    <option value="<?php echo echapperSaisie($journal); ?>" <?php echo $journal === trim($mangue6) ? 'selected' : ''; ?>><?php echo echapperSaisie($journal); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="champ c3">
                <label for="date">Date</label>
                <input type="date" id="date" class="date" name="date" value="<?php echo echapperSaisie($dateChamp); ?>"<?php if ($dateMin !== ''): ?> min="<?php echo echapperSaisie($dateMin); ?>" max="<?php echo echapperSaisie($dateMax); ?>"<?php endif; ?> required>
              </div>
              <div class="champ c5">
                <label for="libelle">Libellé de la pièce</label>
                <input type="text" id="libelle" class="libelle" name="libelle" value="<?php echo echapperSaisie($java6); ?>" placeholder="Ex. Achat de marchandises" required>
              </div>

              <div class="champ c4 auto">
                <label for="compte">Compte ou tiers</label>
                <input type="text" id="compte" class="compte" name="compte" value="<?php echo echapperSaisie($sessionTierJava); ?>" placeholder="N° de compte, n° de tiers ou nom" required autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="suggestions_compte" aria-expanded="false">
                <div id="suggestions_compte" class="suggestions" role="listbox" aria-label="Comptes et tiers correspondants" hidden></div>
                <div id="message_compte" class="message-compte" role="status" aria-live="polite"></div>
              </div>
              <div class="champ c8 auto">
                <label for="intitule_compte">Intitulé du compte</label>
                <input type="text" id="intitule_compte" class="intitule_compte" name="intitule_compte" value="<?php echo echapperSaisie($sessionTierIntitule); ?>" placeholder="S’affiche tout seul, ou tapez un nom pour chercher" required autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="suggestions_intitule" aria-expanded="false">
                <div id="suggestions_intitule" class="suggestions" role="listbox" aria-label="Comptes et tiers correspondants" hidden></div>
              </div>

              <div class="champ c6">
                <label for="debit">Débit</label>
                <input type="text" id="debit" class="debit" name="debit" inputmode="decimal" placeholder="0">
              </div>
              <div class="champ c6">
                <label for="credit">Crédit</label>
                <input type="text" id="credit" class="credit" name="credit" inputmode="decimal" placeholder="0">
                <?php if ($nombreEcrituresEnCours > 0 && !$pieceEquilibree): ?>
                  <div class="aide">Pour équilibrer : <?php echo $ecartPiece > 0 ? 'crédit' : 'débit'; ?> de <?php echo montantSaisie(abs($ecartPiece)); ?></div>
                <?php endif; ?>
              </div>
            </div>

            <div class="saisie-actions">
              <div class="groupe">
                <button type="submit" class="ajouter" name="ajouter" value="1">+ Ajouter la ligne</button>
                <button type="submit" class="enregistrer" form="form-enregistrer" name="enregistrer" value="1" <?php echo $pieceEquilibree ? '' : 'title="La pièce doit être équilibrée"'; ?>>✓ Enregistrer la pièce</button>
              </div>
              <button type="submit" class="supprimer" form="form-supprimer" <?php echo $nombreEcrituresEnCours === 0 ? 'disabled' : ''; ?>>Supprimer la saisie</button>
            </div>
          </form>

          <form action="java2.php" method="post" id="form-enregistrer">
            <input type="hidden" name="csrf_token" value="<?php echo echapperSaisie($_SESSION['csrf_auth']); ?>">
          </form>
          <form action="java2.php" method="post" id="form-supprimer" onsubmit="return confirm('Supprimer toutes les écritures de la saisie en cours ?');">
            <input type="hidden" name="csrf_token" value="<?php echo echapperSaisie($_SESSION['csrf_auth']); ?>">
            <input type="hidden" name="action" value="supprimer_piece_en_cours">
          </form>
        </div>
      </section>

      <!-- Lignes de la pièce -->
      <section class="saisie-carte">
        <header>
          <h2>Lignes de la pièce</h2>
          <span style="font-size:12px; color:#6b7380;"><?php echo (int) $nombreEcrituresEnCours; ?> ligne<?php echo $nombreEcrituresEnCours > 1 ? 's' : ''; ?></span>
        </header>
        <?php if ($nombreEcrituresEnCours === 0): ?>
          <div class="saisie-vide">Aucune ligne pour l’instant. Recherchez un compte, saisissez un montant, puis cliquez sur « Ajouter la ligne ».</div>
        <?php else: ?>
          <div class="saisie-tableau">
            <table>
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Pièce</th>
                  <th>Compte</th>
                  <th>Intitulé du compte</th>
                  <th class="nombre">Débit</th>
                  <th class="nombre">Crédit</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($mangue1 as $mangue2): ?>
                  <tr>
                    <td><?php echo echapperSaisie($mangue2->date); ?></td>
                    <td><?php echo echapperSaisie($mangue2->piece); ?></td>
                    <td class="compte-num"><?php echo echapperSaisie($mangue2->compte); ?></td>
                    <td><?php echo echapperSaisie($mangue2->intitule_compte); ?></td>
                    <td class="nombre"><?php echo montantDebitCreditAffichage($mangue2->debit, 0); ?></td>
                    <td class="nombre"><?php echo montantDebitCreditAffichage($mangue2->credit, 0); ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
              <tfoot>
                <tr>
                  <td colspan="4">Totaux</td>
                  <td class="nombre"><?php echo montantSaisie($totalDebitPiece); ?></td>
                  <td class="nombre"><?php echo montantSaisie($totalCreditPiece); ?></td>
                </tr>
                <tr class="ecart">
                  <td colspan="4">Écart (débit − crédit)</td>
                  <td colspan="2" class="nombre" style="color: <?php echo $pieceEquilibree ? '#1f7a3d' : '#a12a22'; ?>;"><?php echo montantSaisie($ecartPiece); ?></td>
                </tr>
              </tfoot>
            </table>
          </div>
        <?php endif; ?>
      </section>

    </div>
  </main>
</div>
</div>

<script src="js/jquery-3.7.1.min.js"></script>
<script>
$(function () {
  // Saisie directe du compte : en tapant un n° de compte, un n° de tiers ou un nom (dans « Compte » ou dans « Intitulé »),
  // les comptes du plan et les tiers correspondants s'affichent sous le champ. Un compte exact remplit l'intitulé tout seul.
  var $compte = $('#compte');
  var $intitule = $('#intitule_compte');
  var $message = $('#message_compte');
  var $parent = $('input[name="tier_compte_parent"]');
  var $numero = $('input[name="tier_numero"]');
  var boites = { compte: $('#suggestions_compte'), intitule: $('#suggestions_intitule') };
  var champs = { compte: $compte, intitule: $intitule };
  var minuteur = null;
  var requetes = [];
  var dernierTerme = '';
  var intituleAutomatique = $.trim($intitule.val()) === '';
  var resultats = [];
  var actif = -1;
  var sessionTiers = <?php echo ($sessionTierJava !== '' || $sessionTierIntitule !== '') ? 'true' : 'false'; ?>;

  function message(texte, classe) {
    $message.text(texte || '').removeClass('ok erreur').addClass(classe || '');
  }

  function viderTiers() {
    $parent.val('');
    $numero.val('');
  }

  function fermer() {
    $.each(boites, function (cle, $boite) { $boite.empty().prop('hidden', true); champs[cle].attr('aria-expanded', 'false'); });
    resultats = [];
    actif = -1;
  }

  function annulerRequetes() {
    $.each(requetes, function (_, r) { if (r && r.abort) r.abort(); });
    requetes = [];
  }

  // Interroge en parallèle le plan comptable et le plan tiers.
  function rechercher(terme) {
    annulerRequetes();
    var rComptes = $.getJSON('recherche_comptes.php', { q: terme });
    var rTiers = $.getJSON('recherche_tiers.php', { q: terme });
    requetes = [rComptes, rTiers];
    var comptes = $.Deferred(), tiers = $.Deferred();
    rComptes.done(function (r) { comptes.resolve(r && r.success ? r.comptes : []); }).fail(function () { comptes.resolve([]); });
    rTiers.done(function (r) { tiers.resolve(r && r.success ? r.tiers : []); }).fail(function () { tiers.resolve([]); });
    return $.when(comptes, tiers).then(function (listeComptes, listeTiers) {
      var liste = [];
      $.each(listeTiers || [], function (_, t) {
        var collectif = String(t.compte_collectif || ''), numero = String(t.numero_tiers || '');
        liste.push({
          type: 'tiers',
          code: collectif + numero,
          libelle: String(t.intitule || ''),
          tiersJava: String(t.tiers_java || (collectif + numero + (t.abrege || t.intitule || ''))),
          collectif: collectif,
          numero: numero,
          typeTiers: String(t.type_tiers || ''),
          imputable: true
        });
      });
      var codesTiers = {};
      $.each(liste, function (_, t) { codesTiers[t.code] = true; });
      $.each(listeComptes || [], function (_, c) {
        // Un compte tiers créé depuis le plan tiers figure aussi dans le plan : on garde seulement la version tiers.
        if (codesTiers[String(c.code)]) return;
        liste.push({ type: 'compte', code: String(c.code), libelle: String(c.libelle || ''), imputable: !!c.imputable });
      });
      return liste;
    });
  }

  function exact(liste, terme) {
    var t = $.trim(terme).toLowerCase();
    for (var i = 0; i < liste.length; i++) {
      if (liste[i].code.toLowerCase() === t || (liste[i].tiersJava && liste[i].tiersJava.toLowerCase() === t)) {
        return liste[i];
      }
    }
    return null;
  }

  function afficher(cle, liste) {
    var $boite = boites[cle];
    $.each(boites, function (autre, $b) { if (autre !== cle) $b.empty().prop('hidden', true); });
    $boite.empty();
    resultats = liste;
    actif = -1;
    if (!liste.length) {
      $boite.append($('<div class="vide">').text('Aucun compte ni tiers correspondant.'));
    }
    $.each(liste, function (i, item) {
      var $option = $('<button type="button" class="suggestion" role="option" tabindex="-1">').attr('data-index', i);
      if (!item.imputable) $option.addClass('non-imputable');
      $option.append($('<span class="code">').text(item.code));
      $option.append($('<span>').text(item.libelle));
      if (item.type === 'tiers') {
        $option.append($('<span class="tag tiers">').text('Tiers' + (item.typeTiers ? ' · ' + item.typeTiers : '')));
      } else if (!item.imputable) {
        $option.append($('<span class="tag collectif">').text('regroupement'));
      }
      $boite.append($option);
    });
    $boite.prop('hidden', false);
    champs[cle].attr('aria-expanded', 'true');
  }

  function surligner(index) {
    var $options = $('.suggestions:visible .suggestion');
    if (!$options.length) return;
    actif = (index + $options.length) % $options.length;
    $options.removeClass('actif').eq(actif).addClass('actif')[0].scrollIntoView({ block: 'nearest' });
  }

  // Applique un compte ou un tiers choisi : compte, intitulé et rattachement au plan tiers.
  function choisir(item, depuisListe) {
    if (!item.imputable) {
      message('Le compte ' + item.code + ' est un compte de regroupement : choisissez un sous-compte (ex. ' + item.code + '1).', 'erreur');
      if (intituleAutomatique) $intitule.val('');
      return false;
    }
    if (item.type === 'tiers') {
      $compte.val(item.tiersJava);
      $parent.val(item.collectif);
      $numero.val(item.numero);
      message('Tiers ' + item.code + ' — ' + item.libelle, 'ok');
    } else {
      if (depuisListe) $compte.val(item.code);
      viderTiers();
      message('Compte ' + item.code + ' — ' + item.libelle, 'ok');
    }
    $intitule.val(item.libelle);
    intituleAutomatique = true;
    if (depuisListe) {
      fermer();
      $('#debit').trigger('focus');
    }
    return true;
  }

  function lancer(cle) {
    var terme = $.trim(champs[cle].val());
    window.clearTimeout(minuteur);
    if (terme.length < 2) {
      annulerRequetes();
      fermer();
      if (cle === 'compte') {
        message(terme ? 'Continuez la saisie…' : '');
        if (intituleAutomatique) $intitule.val('');
      }
      return;
    }
    minuteur = window.setTimeout(function () {
      dernierTerme = terme;
      rechercher(terme).done(function (liste) {
        if ($.trim(champs[cle].val()) !== dernierTerme) return;
        afficher(cle, liste);
        if (cle === 'compte') {
          var trouve = exact(liste, terme);
          if (trouve) {
            // Le numéro tapé correspond exactement à un compte ou un tiers : l'intitulé s'affiche tout de suite.
            choisir(trouve, false);
          } else {
            viderTiers();
            if (intituleAutomatique) $intitule.val('');
            message(liste.length ? liste.length + ' résultat(s) : choisissez dans la liste.' : 'Compte inconnu dans le plan comptable et le plan tiers.', liste.length ? '' : 'erreur');
          }
        }
      });
    }, 200);
  }

  $compte.on('input', function () {
    viderTiers();
    lancer('compte');
  });

  $intitule.on('input', function () {
    intituleAutomatique = false;
    lancer('intitule');
  });

  // Un tiers trouvé par son numéro (ex. 41138) est enregistré sous sa forme complète (ex. 41138FC), comme les autres lignes.
  $compte.on('change', function () {
    var trouve = exact(resultats, $compte.val());
    if (trouve && trouve.type === 'tiers' && $parent.val() !== '') $compte.val(trouve.tiersJava);
  });

  $(champs.compte).add(champs.intitule).on('keydown', function (event) {
    var ouvert = $('.suggestions:visible .suggestion').length > 0;
    if (event.key === 'ArrowDown' && ouvert) { event.preventDefault(); surligner(actif + 1); }
    else if (event.key === 'ArrowUp' && ouvert) { event.preventDefault(); surligner(actif - 1); }
    else if (event.key === 'Escape') { fermer(); }
    else if (event.key === 'Enter' && ouvert) {
      event.preventDefault();
      var index = actif >= 0 ? actif : 0;
      var trouve = actif < 0 && this.id === 'compte' ? exact(resultats, $compte.val()) : null;
      choisir(trouve || resultats[index], true);
    }
  });

  $(document).on('mousedown', '.suggestion', function (event) {
    event.preventDefault();
    var item = resultats[parseInt($(this).attr('data-index'), 10)];
    if (item) choisir(item, true);
  });

  $(document).on('mousedown', function (event) {
    if (!$(event.target).closest('.champ.auto').length) fermer();
  });

  // Compte déjà rempli à l'ouverture (reprise d'un tiers) : on retrouve son intitulé et son rattachement.
  if ($.trim($compte.val()).length >= 2) {
    rechercher($.trim($compte.val())).done(function (liste) {
      var trouve = exact(liste, $compte.val());
      if (trouve) choisir(trouve, false);
    });
  }

  // Une ligne est soit au débit, soit au crédit : saisir l'un vide l'autre.
  $('.debit').on('input', function () { if ($.trim(this.value) !== '') $('.credit').val(''); });
  $('.credit').on('input', function () { if ($.trim(this.value) !== '') $('.debit').val(''); });

  $('#mon_formulaire').on('submit', function (event) {
    var trouve = exact(resultats, $compte.val());
    if (trouve && trouve.type === 'tiers' && $parent.val() !== '') $compte.val(trouve.tiersJava);
    if ($.trim($intitule.val()) === '') {
      event.preventDefault();
      message('Choisissez un compte ou un tiers existant : l’intitulé doit être rempli.', 'erreur');
      $compte.trigger('focus');
      return;
    }
    if (sessionTiers && navigator.sendBeacon) {
      // Oublie le tiers mémorisé en session pour que la ligne suivante reparte d'un compte vide.
      var donnees = new FormData();
      donnees.append('csrf_token', <?php echo json_encode((string) ($_SESSION['csrf_auth'] ?? '')); ?>);
      donnees.append('tiers_java', '');
      donnees.append('intitule_compte', '');
      navigator.sendBeacon('save_tier_session.php', donnees);
    }
  });
});
</script>
</body>
</html>
