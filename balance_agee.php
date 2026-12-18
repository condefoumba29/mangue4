<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$compteFiltre = preg_replace('/\s+/', '', (string) ($_GET['compte'] ?? ''));
$typeTiers = trim((string) ($_GET['type_tiers'] ?? 'tous'));
if (!in_array($typeTiers, ['tous', 'client', 'fournisseur', 'salarie', 'autre'], true)) {
    $typeTiers = 'tous';
}

// Date de référence pour l'ancienneté : 31/12 de l'année choisie,
// ou aujourd'hui si l'exercice choisi n'est pas encore terminé.
$aujourdhui = new DateTimeImmutable('today');
$dateReference = new DateTimeImmutable($anneeSelection . '-12-31');
if ($dateReference > $aujourdhui) {
    $dateReference = $aujourdhui;
}

$erreur = '';
$tousLesTiers = [];
$balanceAgee = [];

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );

    // 1. Les tiers viennent du plan tiers.
    $tiersEnregistres = $pdo->query(
        'SELECT id, numero_tiers, intitule, abrege, type_tiers, compte_collectif
         FROM plan_tiers
         ORDER BY intitule, numero_tiers'
    )->fetchAll();

    foreach ($tiersEnregistres as $tier) {
        $numero = trim((string) ($tier['numero_tiers'] ?? ''));
        $compteCollectif = trim((string) ($tier['compte_collectif'] ?? ''));
        if ($numero === '') {
            continue;
        }

        $type = trim((string) ($tier['type_tiers'] ?? 'autre'));
        $prefixe = $compteCollectif . $numero;
        $tousLesTiers[(int) $tier['id']] = [
            'numero' => $numero,
            'intitule' => trim((string) ($tier['intitule'] ?? '')),
            'type' => $type,
            'compte_collectif' => $compteCollectif,
            'prefixe_compte' => $prefixe,
        ];

        if ($typeTiers !== 'tous' && $type !== $typeTiers) {
            continue;
        }
        if ($compteFiltre !== '' && strpos($prefixe, $compteFiltre) !== 0 && strpos($compteFiltre, $prefixe) !== 0) {
            continue;
        }

        $balanceAgee[(int) $tier['id']] = $tousLesTiers[(int) $tier['id']] + [
            'ecritures' => [],
            'sens' => '',
            'solde' => 0.0,
            '0_30' => 0.0,
            '31_60' => 0.0,
            '61_90' => 0.0,
            '90_plus' => 0.0,
        ];
    }

    // 2. Écritures jusqu'à la fin de l'année choisie (créances encore ouvertes des années précédentes comprises)
    //    (les lignes de création de compte n'ont pas de date : elles sont exclues).
    if ($balanceAgee !== []) {
        $conditions = [];
        $parametres = [
            ':fin' => $anneeSelection . '-12-31',
        ];
        // Pièces d'à-nouveau et de clôture de « Fin d'exercice » : exclues. Les factures et règlements d'origine
        // des exercices précédents sont repris à leur vraie date, pour une ancienneté juste après une clôture.
        $piecesExclues = [];
        if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_comptables'")->fetchColumn() > 0) {
            foreach ($pdo->query('SELECT piece_cloture, piece_ouverture FROM exercices_comptables') as $ligneExercice) {
                foreach (['piece_cloture', 'piece_ouverture'] as $colonne) {
                    if (!empty($ligneExercice[$colonne])) {
                        $piecesExclues[] = (int) $ligneExercice[$colonne];
                    }
                }
            }
        }
        $exclusionPieces = $piecesExclues ? ' AND piece NOT IN (' . implode(',', $piecesExclues) . ')' : '';
        foreach (array_values($balanceAgee) as $index => $tier) {
            $parametre = ':compte_' . $index;
            $conditions[] = 'TRIM(CAST(compte AS CHAR)) LIKE ' . $parametre . ' ESCAPE \'!\'';
            $parametres[$parametre] = strtr($tier['prefixe_compte'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }

        $requete = $pdo->prepare(
            'SELECT id, date, TRIM(CAST(compte AS CHAR)) AS compte,
                    COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
             FROM comptes_syscohada8
             WHERE compte IS NOT NULL
               AND TRIM(CAST(compte AS CHAR)) <> \'\'
               AND date IS NOT NULL
               AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)
               AND date <= :fin' . $exclusionPieces . '
               AND (' . implode(' OR ', $conditions) . ')
             ORDER BY date ASC, id ASC'
        );
        $requete->execute($parametres);

        // Le préfixe le plus long l'emporte (ex. 411001 avant 4110).
        $tiersParPrefixe = $balanceAgee;
        uasort($tiersParPrefixe, static function ($a, $b) {
            return strlen($b['prefixe_compte']) <=> strlen($a['prefixe_compte']);
        });

        foreach ($requete->fetchAll() as $ecriture) {
            foreach ($tiersParPrefixe as $id => $tier) {
                if (strpos($ecriture['compte'], $tier['prefixe_compte']) === 0) {
                    $balanceAgee[$id]['ecritures'][] = $ecriture;
                    break;
                }
            }
        }
    }

    // 3. Lettrage automatique : les règlements soldent d'abord les factures les plus anciennes,
    //    puis le reste dû est réparti par ancienneté.
    foreach ($balanceAgee as $id => $tier) {
        $soldeNet = 0.0;
        foreach ($tier['ecritures'] as $ecriture) {
            $soldeNet += (float) $ecriture['debit'] - (float) $ecriture['credit'];
        }
        $soldeNet = round($soldeNet, 2);

        if (abs($soldeNet) < 0.005) {
            $balanceAgee[$id]['sens'] = '';
            unset($balanceAgee[$id]['ecritures']);
            continue;
        }

        // Débiteur : les factures sont au débit. Créditeur : elles sont au crédit.
        $signe = $soldeNet > 0 ? 1 : -1;
        $factures = [];
        $reglements = 0.0;
        foreach ($tier['ecritures'] as $ecriture) {
            $montant = $signe * ((float) $ecriture['debit'] - (float) $ecriture['credit']);
            if ($montant > 0) {
                $factures[] = ['date' => $ecriture['date'], 'reste' => $montant];
            } elseif ($montant < 0) {
                $reglements += -$montant;
            }
        }

        foreach ($factures as &$facture) {
            if ($reglements <= 0) {
                break;
            }
            $impute = min($facture['reste'], $reglements);
            $facture['reste'] -= $impute;
            $reglements -= $impute;
        }
        unset($facture);

        foreach ($factures as $facture) {
            if ($facture['reste'] < 0.005) {
                continue;
            }
            $dateFacture = DateTimeImmutable::createFromFormat('!Y-m-d', substr((string) $facture['date'], 0, 10));
            $jours = $dateFacture !== false ? (int) $dateFacture->diff($dateReference)->format('%r%a') : 0;

            if ($jours <= 30) {
                $tranche = '0_30';
            } elseif ($jours <= 60) {
                $tranche = '31_60';
            } elseif ($jours <= 90) {
                $tranche = '61_90';
            } else {
                $tranche = '90_plus';
            }
            $balanceAgee[$id][$tranche] += $facture['reste'];
            $balanceAgee[$id]['solde'] += $facture['reste'];
        }

        $balanceAgee[$id]['sens'] = $signe > 0 ? 'debiteur' : 'crediteur';
        unset($balanceAgee[$id]['ecritures']);
    }

    // Les soldes les plus élevés d'abord, puis par intitulé.
    uasort($balanceAgee, static function ($a, $b) {
        return [$b['solde'], $a['intitule']] <=> [$a['solde'], $b['intitule']];
    });
} catch (Throwable $e) {
    $erreur = 'Impossible de calculer la balance âgée. Vérifiez que la base mangue4, la table comptes_syscohada8 et le plan tiers sont disponibles.';
    $tousLesTiers = [];
    $balanceAgee = [];
}

function formatMonetaire($valeur) {
    return number_format((float) $valeur, 0, ',', ' ');
}

function echapper($valeur) {
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function libelleTypeBalanceAgee($type) {
    $libelles = [
        'client' => 'Client',
        'fournisseur' => 'Fournisseur',
        'salarie' => 'Salarié',
        'autre' => 'Autre',
    ];
    return $libelles[$type] ?? ucfirst((string) $type);
}

function libelleSensBalanceAgee($sens) {
    if ($sens === 'debiteur') {
        return 'Débiteur';
    }
    if ($sens === 'crediteur') {
        return 'Créditeur';
    }
    return 'Soldé';
}

$tranches = ['0_30', '31_60', '61_90', '90_plus', 'solde'];
$totauxParSens = [
    'debiteur' => array_fill_keys($tranches, 0.0),
    'crediteur' => array_fill_keys($tranches, 0.0),
];
foreach ($balanceAgee as $ligne) {
    if (isset($totauxParSens[$ligne['sens']])) {
        foreach ($tranches as $tranche) {
            $totauxParSens[$ligne['sens']][$tranche] += $ligne[$tranche];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Balance âgée</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f3f3f3; }
        .java1 { min-height: 100vh; }
        .java2 { background: #fff; }
        .java3 { display: flex; }
        .java4 { width: 60px; min-width: 60px; background: #f0f0f0; border-right: 1px solid #d0d0d0; }
        .tableau2 { flex: 1; min-width: 0; padding: 18px; overflow-x: auto; }
        .document9 { margin-bottom: 12px; }
        .filtres { display: flex; gap: 12px; align-items: end; flex-wrap: wrap; background: #f7f7f7; border: 1px solid #d9d9d9; padding: 10px 12px; border-radius: 5px; }
        .filtres label { display: grid; gap: 5px; font-size: 13px; }
        .filtres input, .filtres select, .filtres button { min-height: 34px; border: 1px solid #b9b9b9; border-radius: 4px; padding: 6px 10px; }
        .filtres button { background: #666; color: #fff; cursor: pointer; }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        th, td { border: 1px solid #d7d7d7; padding: 8px 10px; text-align: right; font-size: 13px; white-space: nowrap; }
        th:nth-child(-n+4), td:nth-child(-n+4) { text-align: left; }
        thead th { background: #ededed; text-align: center; }
        .solde-nul td { color: #888; }
        .total-row td { background: #f5f5f5; font-weight: bold; }
        .message { margin: 12px 0; padding: 10px; border-radius: 4px; }
        .message.error { background: #fde8e8; color: #7a1c1c; border: 1px solid #e6b1b1; }
        .message.info { color: #3c5267; background: #eaf3fb; border: 1px solid #c5dced; }
        @media (max-width: 900px) { .java3 { display: block; } .java4 { width: 100%; min-width: 100%; height: 60px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Balance âgée</div>

    <div class="java3">
        <aside class="java4" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="tableau2">
            <div class="document9">
                <form class="filtres" method="get" action="balance_agee.php">
                    <label>
                        Année
                        <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
                    </label>
                    <label>
                        Type tiers
                        <select name="type_tiers">
                            <option value="tous" <?php echo $typeTiers === 'tous' ? 'selected' : ''; ?>>Tous</option>
                            <option value="client" <?php echo $typeTiers === 'client' ? 'selected' : ''; ?>>Clients</option>
                            <option value="fournisseur" <?php echo $typeTiers === 'fournisseur' ? 'selected' : ''; ?>>Fournisseurs</option>
                            <option value="salarie" <?php echo $typeTiers === 'salarie' ? 'selected' : ''; ?>>Salariés</option>
                            <option value="autre" <?php echo $typeTiers === 'autre' ? 'selected' : ''; ?>>Autres</option>
                        </select>
                    </label>
                    <label>
                        Compte
                        <input type="text" name="compte" list="compte-balance-agee" value="<?php echo echapper($compteFiltre); ?>" placeholder="Ex. 411001" autocomplete="off">
                    </label>
                    <datalist id="compte-balance-agee">
                        <?php foreach ($tousLesTiers as $tier): ?>
                            <option value="<?php echo echapper($tier['prefixe_compte']); ?>"><?php echo echapper($tier['prefixe_compte'] . ' - ' . $tier['intitule']); ?></option>
                        <?php endforeach; ?>
                    </datalist>
                    <button type="submit">Afficher</button>
                </form>
            </div>

            <?php if ($erreur !== ''): ?>
                <div class="message error"><?php echo echapper($erreur); ?></div>
            <?php elseif ($balanceAgee === []): ?>
                <div class="message info">Aucun tiers du plan tiers ne correspond aux filtres sélectionnés.</div>
            <?php else: ?>
                <div class="message info">
                    Ancienneté calculée au <?php echo echapper($dateReference->format('d/m/Y')); ?>.
                    Les règlements sont imputés sur les factures les plus anciennes.
                </div>
            <?php endif; ?>

            <table>
                <thead>
                    <tr>
                        <th>Compte tiers</th>
                        <th>Intitulé</th>
                        <th>Type</th>
                        <th>Sens</th>
                        <th>0-30 jours</th>
                        <th>31-60 jours</th>
                        <th>61-90 jours</th>
                        <th>90+ jours</th>
                        <th>Solde</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($balanceAgee as $ligne): ?>
                        <tr class="<?php echo $ligne['sens'] === '' ? 'solde-nul' : ''; ?>">
                            <td><?php echo echapper($ligne['prefixe_compte']); ?></td>
                            <td><?php echo echapper($ligne['intitule']); ?></td>
                            <td><?php echo echapper(libelleTypeBalanceAgee($ligne['type'])); ?></td>
                            <td><?php echo echapper(libelleSensBalanceAgee($ligne['sens'])); ?></td>
                            <td><?php echo formatMonetaire($ligne['0_30']); ?></td>
                            <td><?php echo formatMonetaire($ligne['31_60']); ?></td>
                            <td><?php echo formatMonetaire($ligne['61_90']); ?></td>
                            <td><?php echo formatMonetaire($ligne['90_plus']); ?></td>
                            <td><?php echo formatMonetaire($ligne['solde']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach (['debiteur' => 'Total soldes débiteurs', 'crediteur' => 'Total soldes créditeurs'] as $sens => $libelleTotal): ?>
                        <tr class="total-row">
                            <td colspan="4"><?php echo echapper($libelleTotal); ?></td>
                            <td><?php echo formatMonetaire($totauxParSens[$sens]['0_30']); ?></td>
                            <td><?php echo formatMonetaire($totauxParSens[$sens]['31_60']); ?></td>
                            <td><?php echo formatMonetaire($totauxParSens[$sens]['61_90']); ?></td>
                            <td><?php echo formatMonetaire($totauxParSens[$sens]['90_plus']); ?></td>
                            <td><?php echo formatMonetaire($totauxParSens[$sens]['solde']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </main>
    </div>
</div>
</body>
</html>
