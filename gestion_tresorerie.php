<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/tresorerie_commun.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

// Gestion de la trésorerie : position et flux des comptes de classe 5 (trésorerie),
// calculés à partir des écritures déjà comptabilisées dans comptes_syscohada8.
// Page en lecture seule : aucune écriture n'est créée ni modifiée ici.

const TRESO_MOIS = [1 => 'Janv.', 2 => 'Févr.', 3 => 'Mars', 4 => 'Avr.', 5 => 'Mai', 6 => 'Juin',
    7 => 'Juil.', 8 => 'Août', 9 => 'Sept.', 10 => 'Oct.', 11 => 'Nov.', 12 => 'Déc.'];
const TRESO_MOIS_LONGS = [1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril', 5 => 'Mai', 6 => 'Juin',
    7 => 'Juillet', 8 => 'Août', 9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'];

// Regroupement pour les tuiles de synthèse (catégories et fonctions : tresorerie_commun.php).
const TRESO_GROUPE_BANQUE = ['52', '53', '54', '56'];
const TRESO_GROUPE_CAISSE = ['57'];

$erreur = '';
$lignes = [];            // code compte => données de position
$fluxMensuels = [];      // mois => ['enc' => x, 'dec' => y]
$libellesPlan = [];
$soldeOuvertureTotal = 0.0;
$positionTotale = 0.0;

$anneeParDefaut = anneeComptableParDefaut();
$an = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($an < 2000 || $an > 2100) {
    $an = $anneeParDefaut;
}
$debutAnnee = sprintf('%04d-01-01', $an);
$finAnnee = sprintf('%04d-12-31', $an);

// Date d'arrêté de la position : par défaut aujourd'hui si l'année est en cours, sinon le 31/12.
$arreteDefaut = ($an === (int) date('Y')) ? date('Y-m-d') : $finAnnee;
$arrete = (string) ($_GET['arrete'] ?? $arreteDefaut);
if (DateTimeImmutable::createFromFormat('!Y-m-d', $arrete) === false) {
    $arrete = $arreteDefaut;
}
if ($arrete < $debutAnnee) {
    $arrete = $debutAnnee;
} elseif ($arrete > $finAnnee) {
    $arrete = $finAnnee;
}
$moisArrete = (int) substr($arrete, 5, 2);

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    // Libellés du plan comptable pour les comptes de classe 5.
    foreach ($pdo->query("SELECT TRIM(code) AS code, MAX(libelle) AS libelle FROM comptes_syscohada8
                           WHERE code IS NOT NULL AND LEFT(TRIM(code), 1) = '5'
                           GROUP BY TRIM(code)")->fetchAll() as $compte) {
        $libellesPlan[(string) $compte['code']] = trim((string) $compte['libelle']);
    }

    // Journaux de clôture / à-nouveau : exclus des flux (ce ne sont pas des mouvements de trésorerie réels).
    $exclusionType = "LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')";

    // 1. Solde d'ouverture de l'année = solde comptable au 31/12 de l'année précédente, calculé comme
    //    dans fin_exercice.php : il repart du dernier à-nouveau, sans recompter les années déjà clôturées.
    $ouvertures = [];
    foreach (tresoSoldesAu($pdo, sprintf('%04d-12-31', $an - 1)) as $code => $solde) {
        if (tresoPrefixe((string) $code) !== null) {
            $ouvertures[(string) $code] = $solde;
        }
    }

    // 2. Flux de l'année par compte et par mois (hors clôture / à-nouveau), jusqu'au 31/12.
    $requeteFlux = $pdo->prepare(
        "SELECT TRIM(CAST(compte AS CHAR)) AS compte, MONTH(date) AS mois,
                SUM(COALESCE(debit, 0)) AS enc, SUM(COALESCE(credit, 0)) AS decaisse
         FROM comptes_syscohada8
         WHERE date BETWEEN :debut AND :fin AND LEFT(TRIM(CAST(compte AS CHAR)), 1) = '5'
           AND $exclusionType
         GROUP BY TRIM(CAST(compte AS CHAR)), MONTH(date)"
    );
    $requeteFlux->execute([':debut' => $debutAnnee, ':fin' => $finAnnee]);
    $fluxParCompte = [];     // code => [mois => ['enc','dec']]
    foreach ($requeteFlux->fetchAll() as $row) {
        $code = (string) $row['compte'];
        if (tresoPrefixe($code) === null) {
            continue;
        }
        $mois = (int) $row['mois'];
        $fluxParCompte[$code][$mois] = ['enc' => (float) $row['enc'], 'dec' => (float) $row['decaisse']];
    }

    // 3. Flux exact jusqu'à la date d'arrêté (pour la position par compte, précis au jour près).
    $requetePosition = $pdo->prepare(
        "SELECT TRIM(CAST(compte AS CHAR)) AS compte,
                SUM(COALESCE(debit, 0)) AS enc, SUM(COALESCE(credit, 0)) AS decaisse
         FROM comptes_syscohada8
         WHERE date BETWEEN :debut AND :arrete AND LEFT(TRIM(CAST(compte AS CHAR)), 1) = '5'
           AND $exclusionType
         GROUP BY TRIM(CAST(compte AS CHAR))"
    );
    $requetePosition->execute([':debut' => $debutAnnee, ':arrete' => $arrete]);
    $fluxArrete = [];
    foreach ($requetePosition->fetchAll() as $row) {
        $code = (string) $row['compte'];
        if (tresoPrefixe($code) === null) {
            continue;
        }
        $fluxArrete[$code] = ['enc' => (float) $row['enc'], 'dec' => (float) $row['decaisse']];
    }

    // Construction de la position par compte.
    $codes = array_unique(array_merge(
        array_keys($ouvertures),
        array_keys($fluxParCompte),
        array_keys($fluxArrete)
    ));
    foreach ($codes as $code) {
        $code = (string) $code;
        $prefixe = tresoPrefixe($code);
        if ($prefixe === null) {
            continue;
        }
        $ouverture = $ouvertures[$code] ?? 0.0;
        $encArrete = $fluxArrete[$code]['enc'] ?? 0.0;
        $decArrete = $fluxArrete[$code]['dec'] ?? 0.0;
        $solde = $ouverture + $encArrete - $decArrete;

        // Rien à afficher si le compte n'a jamais bougé et n'a aucun solde.
        if ($ouverture == 0.0 && $encArrete == 0.0 && $decArrete == 0.0
            && empty($fluxParCompte[$code])) {
            continue;
        }

        $lignes[$prefixe][$code] = [
            'libelle' => $libellesPlan[$code] ?? ('Compte ' . $code),
            'ouverture' => $ouverture,
            'enc' => $encArrete,
            'dec' => $decArrete,
            'solde' => $solde,
        ];
        $soldeOuvertureTotal += $ouverture;
        $positionTotale += $solde;
    }
    foreach ($lignes as &$comptesCategorie) {
        ksort($comptesCategorie, SORT_STRING);
    }
    unset($comptesCategorie);
    uksort($lignes, static fn ($a, $b) => strcmp((string) $a, (string) $b));

    // Flux mensuels agrégés (tous comptes de trésorerie confondus) sur l'année complète.
    for ($m = 1; $m <= 12; $m++) {
        $fluxMensuels[$m] = ['enc' => 0.0, 'dec' => 0.0];
    }
    foreach ($fluxParCompte as $parMois) {
        foreach ($parMois as $mois => $valeurs) {
            if ($mois >= 1 && $mois <= 12) {
                $fluxMensuels[$mois]['enc'] += $valeurs['enc'];
                $fluxMensuels[$mois]['dec'] += $valeurs['dec'];
            }
        }
    }
} catch (Throwable $exception) {
    error_log('Gestion trésorerie : ' . $exception->getMessage());
    $erreur = 'Impossible d’accéder à la base de données (table comptes_syscohada8).';
    $lignes = [];
    $fluxMensuels = [];
}

// Tuiles de synthèse à la date d'arrêté.
$positionBanque = 0.0;
$positionCaisse = 0.0;
foreach ($lignes as $prefixe => $comptes) {
    // PHP convertit les clés « numériques » en entiers : on compare en chaîne.
    $prefixe = (string) $prefixe;
    foreach ($comptes as $ligne) {
        if (in_array($prefixe, TRESO_GROUPE_BANQUE, true)) {
            $positionBanque += $ligne['solde'];
        } elseif (in_array($prefixe, TRESO_GROUPE_CAISSE, true)) {
            $positionCaisse += $ligne['solde'];
        }
    }
}
$variationAnnee = $positionTotale - $soldeOuvertureTotal;

// Totaux mensuels + solde cumulé de fin de mois (solde d'ouverture + flux cumulés).
$totalEncAnnee = 0.0;
$totalDecAnnee = 0.0;
$soldeCumule = $soldeOuvertureTotal;
$soldesFinMois = [];
for ($m = 1; $m <= 12; $m++) {
    $enc = $fluxMensuels[$m]['enc'] ?? 0.0;
    $dec = $fluxMensuels[$m]['dec'] ?? 0.0;
    $totalEncAnnee += $enc;
    $totalDecAnnee += $dec;
    $soldeCumule += $enc - $dec;
    $soldesFinMois[$m] = $soldeCumule;
}

function tresoClasseSolde(float $valeur): string
{
    return $valeur < 0 ? 'negatif' : 'positif';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion de la trésorerie</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .treso-page { min-height: 100vh; }
        .treso-zone { display: flex; min-height: calc(100vh - 38px); }
        .treso-sidebar { width: 60px; min-width: 60px; }
        .treso-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .carte p.aide { margin: 0 0 14px; color: #5b6370; font-size: 13px; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .message.info { background: #fff7ec; border-color: #f2d2a8; color: #7a4a10; }
        .filtres { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; }
        .filtres label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .filtres input { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; }
        .btn { min-height: 36px; border: 1px solid transparent; border-radius: 6px; padding: 0 16px; font-weight: 700; font-size: 14px; cursor: pointer; }
        .btn.contour { background: #fff; color: #c25a00; border-color: #f2b77a; }
        .btn:hover { filter: brightness(1.06); }
        .tuiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .tuile { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; padding: 12px 14px; }
        .tuile span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #6b7380; margin-bottom: 4px; }
        .tuile strong { font-size: 17px; }
        .tuile small { display: block; color: #6b7380; margin-top: 3px; }
        .tableau { overflow-x: auto; }
        table.treso { width: 100%; border-collapse: collapse; font-size: 12px; }
        table.treso th, table.treso td { padding: 6px 8px; border-bottom: 1px solid #eceff3; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.treso th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .3px; }
        table.treso td.gauche, table.treso th.gauche { text-align: left; white-space: normal; }
        table.treso tr.categorie td { background: #e7f0fa; color: #1c4f82; font-weight: 700; text-align: left; font-size: 13px; }
        table.treso tr.sous-total td { background: #f6f8fa; font-weight: 700; border-top: 2px solid #dfe3e8; }
        table.treso tr.total td { background: #eef3f8; font-weight: 700; border-top: 2px solid #c6d2de; font-size: 13px; }
        table.treso .compte { font-weight: 700; color: #2c5d8f; }
        .positif { color: #1f7a3d; }
        .negatif { color: #b3261e; font-weight: 700; }
        .legende { font-size: 12px; color: #5b6370; margin-top: 10px; }
        @media (max-width: 900px) {
            .treso-zone { display: block; }
            .treso-sidebar { display: none; }
            .treso-contenu { padding: 10px; }
        }
    </style>
</head>
<body>
<div class="java1 treso-page">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Gestion de la trésorerie</div>

    <div class="java3 treso-zone">
        <aside class="java4 treso-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="treso-contenu">
            <section class="carte">
                <h1>Trésorerie <?php echo (int) $an; ?></h1>
                <p class="aide">Position et flux des comptes de trésorerie (classe 5 : banques, caisse, etc.), calculés à partir des écritures comptabilisées. Les journaux de clôture et d’à-nouveau sont exclus des encaissements et décaissements. Page en lecture seule. Pour pointer un compte de banque avec son relevé : <a href="rapprochement_bancaire.php">rapprochement bancaire</a>.</p>

                <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo tresoEchapper($erreur); ?></div><?php endif; ?>

                <form method="get" class="filtres" action="gestion_tresorerie.php">
                    <label>Année
                        <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $an; ?>">
                    </label>
                    <label>Position au
                        <input type="date" name="arrete" min="<?php echo tresoEchapper($debutAnnee); ?>" max="<?php echo tresoEchapper($finAnnee); ?>" value="<?php echo tresoEchapper($arrete); ?>">
                    </label>
                    <button type="submit" class="btn contour">Afficher</button>
                </form>
            </section>

            <div class="tuiles">
                <div class="tuile"><span>Trésorerie au <?php echo tresoEchapper(tresoDateFr($arrete)); ?></span><strong class="<?php echo tresoClasseSolde($positionTotale); ?>"><?php echo tresoMontant($positionTotale); ?></strong><small>Ouverture : <?php echo tresoMontant($soldeOuvertureTotal); ?></small></div>
                <div class="tuile"><span>Banques et assimilés</span><strong class="<?php echo tresoClasseSolde($positionBanque); ?>"><?php echo tresoMontant($positionBanque); ?></strong><small>Comptes 52, 53, 54, 56</small></div>
                <div class="tuile"><span>Caisse</span><strong class="<?php echo tresoClasseSolde($positionCaisse); ?>"><?php echo tresoMontant($positionCaisse); ?></strong><small>Comptes 57</small></div>
                <div class="tuile"><span>Variation sur l’année</span><strong class="<?php echo tresoClasseSolde($variationAnnee); ?>"><?php echo tresoMontant($variationAnnee); ?></strong><small>Depuis le solde d’ouverture</small></div>
            </div>

            <section class="carte">
                <h2>Position par compte au <?php echo tresoEchapper(tresoDateFr($arrete)); ?></h2>
                <?php if ($lignes === []): ?>
                    <div class="message info">Aucun compte de trésorerie (classe 5) avec un solde ou des mouvements pour <?php echo (int) $an; ?>.</div>
                <?php else: ?>
                    <div class="tableau">
                        <table class="treso">
                            <thead>
                                <tr>
                                    <th class="gauche">Compte</th>
                                    <th>Solde d’ouverture</th>
                                    <th>Encaissements</th>
                                    <th>Décaissements</th>
                                    <th>Solde</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($lignes as $prefixe => $comptes): ?>
                                    <?php
                                    $stOuv = 0.0; $stEnc = 0.0; $stDec = 0.0; $stSolde = 0.0;
                                    foreach ($comptes as $l) { $stOuv += $l['ouverture']; $stEnc += $l['enc']; $stDec += $l['dec']; $stSolde += $l['solde']; }
                                    ?>
                                    <tr class="categorie"><td colspan="5"><?php echo tresoEchapper($prefixe . ' — ' . TRESO_CATEGORIES[$prefixe]); ?></td></tr>
                                    <?php foreach ($comptes as $code => $ligne): ?>
                                        <tr>
                                            <td class="gauche"><span class="compte"><?php echo tresoEchapper($code); ?></span> <?php echo tresoEchapper($ligne['libelle']); ?></td>
                                            <td><?php echo tresoMontant($ligne['ouverture']); ?></td>
                                            <td><?php echo $ligne['enc'] != 0.0 ? tresoMontant($ligne['enc']) : '<span style="color:#b8bec7">—</span>'; ?></td>
                                            <td><?php echo $ligne['dec'] != 0.0 ? tresoMontant($ligne['dec']) : '<span style="color:#b8bec7">—</span>'; ?></td>
                                            <td class="<?php echo tresoClasseSolde($ligne['solde']); ?>"><?php echo tresoMontant($ligne['solde']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr class="sous-total">
                                        <td class="gauche">Total <?php echo tresoEchapper(mb_strtolower(TRESO_CATEGORIES[$prefixe])); ?></td>
                                        <td><?php echo tresoMontant($stOuv); ?></td>
                                        <td><?php echo tresoMontant($stEnc); ?></td>
                                        <td><?php echo tresoMontant($stDec); ?></td>
                                        <td class="<?php echo tresoClasseSolde($stSolde); ?>"><?php echo tresoMontant($stSolde); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="total">
                                    <td class="gauche">Trésorerie totale</td>
                                    <td><?php echo tresoMontant($soldeOuvertureTotal); ?></td>
                                    <td><?php echo tresoMontant(array_sum(array_map(static fn ($c) => array_sum(array_column($c, 'enc')), $lignes))); ?></td>
                                    <td><?php echo tresoMontant(array_sum(array_map(static fn ($c) => array_sum(array_column($c, 'dec')), $lignes))); ?></td>
                                    <td class="<?php echo tresoClasseSolde($positionTotale); ?>"><?php echo tresoMontant($positionTotale); ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="legende">Solde = solde d’ouverture + encaissements − décaissements jusqu’à la date d’arrêté. Un solde négatif (rouge) sur une banque indique un découvert.</p>
                <?php endif; ?>
            </section>

            <section class="carte">
                <h2>Flux de trésorerie mois par mois (<?php echo (int) $an; ?>)</h2>
                <?php if ($erreur !== ''): ?>
                    <div class="message info">Données indisponibles.</div>
                <?php else: ?>
                    <div class="tableau">
                        <table class="treso">
                            <thead>
                                <tr>
                                    <th class="gauche">Mois</th>
                                    <th>Encaissements</th>
                                    <th>Décaissements</th>
                                    <th>Flux net</th>
                                    <th>Solde fin de mois</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="sous-total">
                                    <td class="gauche">Solde d’ouverture</td>
                                    <td>—</td><td>—</td><td>—</td>
                                    <td class="<?php echo tresoClasseSolde($soldeOuvertureTotal); ?>"><?php echo tresoMontant($soldeOuvertureTotal); ?></td>
                                </tr>
                                <?php for ($m = 1; $m <= 12; $m++): $enc = $fluxMensuels[$m]['enc'] ?? 0.0; $dec = $fluxMensuels[$m]['dec'] ?? 0.0; $net = $enc - $dec; ?>
                                    <tr>
                                        <td class="gauche"><?php echo tresoEchapper(TRESO_MOIS_LONGS[$m]); ?></td>
                                        <td><?php echo $enc != 0.0 ? tresoMontant($enc) : '<span style="color:#b8bec7">—</span>'; ?></td>
                                        <td><?php echo $dec != 0.0 ? tresoMontant($dec) : '<span style="color:#b8bec7">—</span>'; ?></td>
                                        <td class="<?php echo tresoClasseSolde($net); ?>"><?php echo tresoMontant($net); ?></td>
                                        <td class="<?php echo tresoClasseSolde($soldesFinMois[$m]); ?>"><?php echo tresoMontant($soldesFinMois[$m]); ?></td>
                                    </tr>
                                <?php endfor; ?>
                                <tr class="total">
                                    <td class="gauche">Total <?php echo (int) $an; ?></td>
                                    <td><?php echo tresoMontant($totalEncAnnee); ?></td>
                                    <td><?php echo tresoMontant($totalDecAnnee); ?></td>
                                    <td class="<?php echo tresoClasseSolde($totalEncAnnee - $totalDecAnnee); ?>"><?php echo tresoMontant($totalEncAnnee - $totalDecAnnee); ?></td>
                                    <td class="<?php echo tresoClasseSolde($soldesFinMois[12]); ?>"><?php echo tresoMontant($soldesFinMois[12]); ?></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="legende">Encaissements = débits des comptes de trésorerie (entrées d’argent) ; décaissements = crédits (sorties). Le solde de fin de mois cumule le solde d’ouverture et les flux nets, sur l’année entière (indépendamment de la date d’arrêté ci-dessus).</p>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>
</body>
</html>
