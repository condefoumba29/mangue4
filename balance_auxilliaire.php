<?php
require_once __DIR__ . '/auth_guard.php';

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$typeFiltre = trim((string) ($_GET['type_tiers'] ?? 'tous'));
if (!in_array($typeFiltre, ['tous', 'client', 'fournisseur', 'salarie', 'autre'], true)) {
    $typeFiltre = 'tous';
}

$erreur = '';
$tiers = [];
$mouvementsAffectes = 0;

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

    $requeteTiers = $pdo->query(
        'SELECT id, numero_tiers, intitule, abrege, type_tiers, compte_collectif,
                adresse, telephone, conditions_reglement
         FROM plan_tiers
         ORDER BY numero_tiers'
    );

    foreach ($requeteTiers->fetchAll() as $tier) {
        $type = trim((string) ($tier['type_tiers'] ?? 'autre'));
        if ($typeFiltre !== 'tous' && $type !== $typeFiltre) {
            continue;
        }

        $numero = trim((string) ($tier['numero_tiers'] ?? ''));
        $compteCollectif = trim((string) ($tier['compte_collectif'] ?? ''));
        $intitule = trim((string) ($tier['intitule'] ?? ''));
        $abrege = trim((string) ($tier['abrege'] ?? ''));
        $prefixeCompte = $compteCollectif . $numero;

        if ($numero === '' || $prefixeCompte === '') {
            continue;
        }

        $tiers[(int) $tier['id']] = [
            'numero' => $numero,
            'intitule' => $intitule,
            'abrege' => $abrege,
            'adresse' => trim((string) ($tier['adresse'] ?? '')),
            'telephone' => trim((string) ($tier['telephone'] ?? '')),
            'conditions' => trim((string) ($tier['conditions_reglement'] ?? '')),
            'type' => $type,
            'compte_collectif' => $compteCollectif,
            'prefixe_compte' => $prefixeCompte,
            'compte_complet' => $prefixeCompte . ($abrege !== '' ? $abrege : $intitule),
            'debit' => 0.0,
            'credit' => 0.0,
            'solde_debiteur' => 0.0,
            'solde_crediteur' => 0.0,
        ];
    }

    $requeteMouvements = $pdo->prepare(
        'SELECT TRIM(compte) AS compte,
                COALESCE(SUM(debit), 0) AS debit,
                COALESCE(SUM(credit), 0) AS credit
         FROM comptes_syscohada8
         WHERE annee = :annee
           AND compte IS NOT NULL
           AND TRIM(compte) <> \'\'
         GROUP BY TRIM(compte)'
    );
    $requeteMouvements->execute([':annee' => $anneeSelection]);

    $tiersParCompteComplet = [];
    foreach ($tiers as $id => $tier) {
        if ($tier['compte_complet'] !== '') {
            $tiersParCompteComplet[$tier['compte_complet']] = $id;
        }
    }

    $tiersParPrefixe = $tiers;
    uasort($tiersParPrefixe, static function ($a, $b) {
        return strlen($b['prefixe_compte']) <=> strlen($a['prefixe_compte']);
    });

    foreach ($requeteMouvements->fetchAll() as $mouvement) {
        $compteEcriture = trim((string) ($mouvement['compte'] ?? ''));
        $idTier = $tiersParCompteComplet[$compteEcriture] ?? null;

        if ($idTier === null) {
            foreach ($tiersParPrefixe as $id => $tier) {
                if (strpos($compteEcriture, $tier['prefixe_compte']) === 0) {
                    $idTier = $id;
                    break;
                }
            }
        }

        if ($idTier === null || !isset($tiers[$idTier])) {
            continue;
        }

        $tiers[$idTier]['debit'] += (float) $mouvement['debit'];
        $tiers[$idTier]['credit'] += (float) $mouvement['credit'];
        $mouvementsAffectes++;
    }

    foreach ($tiers as &$tier) {
        $solde = $tier['debit'] - $tier['credit'];
        $tier['solde_debiteur'] = max(0.0, $solde);
        $tier['solde_crediteur'] = max(0.0, -$solde);
    }
    unset($tier);
} catch (Throwable $exception) {
    $erreur = 'Impossible de calculer la balance auxiliaire. Vérifiez que la base mangue4, la table comptes_syscohada8 et le plan tiers sont disponibles.';
    $tiers = [];
    $mouvementsAffectes = 0;
}

function echapperBalanceAuxiliaire($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantBalanceAuxiliaire($valeur): string
{
    return number_format((float) $valeur, 0, ',', ' ');
}

function libelleTypeBalanceAuxiliaire($type): string
{
    $libelles = [
        'client' => 'Client',
        'fournisseur' => 'Fournisseur',
        'salarie' => 'Salarié',
        'autre' => 'Autre',
    ];

    return $libelles[$type] ?? ucfirst((string) $type);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Balance auxiliaire</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f3f3f3; }
        .java1 { min-height: 100vh; }
        .java2 { background: #fff; }
        .java3 { display: flex; }
        .java4 { width: 60px; min-width: 60px; background: #f0f0f0; border-right: 1px solid #d0d0d0; }
        .tableau2 { flex: 1; min-width: 0; padding: 18px; overflow-x: auto; }
        .filtres { display: flex; gap: 12px; align-items: end; flex-wrap: wrap; margin-bottom: 14px; padding: 10px 12px; background: #f7f7f7; border: 1px solid #d9d9d9; border-radius: 5px; }
        .filtres label { display: grid; gap: 5px; font-size: 13px; }
        .filtres input, .filtres select, .filtres button { min-height: 34px; padding: 6px 10px; border: 1px solid #b9b9b9; border-radius: 4px; }
        .filtres button { color: #fff; background: #666; cursor: pointer; }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        .tableau2 th, .tableau2 td { padding: 11px 10px; height: auto; border: 1px solid #d7d7d7; text-align: right; font-size: 14px; white-space: nowrap; }
        /* Colonnes de texte (intitulé, adresse, conditions…) : retour à la ligne ; les montants restent sur une ligne. */
        .tableau2 td:nth-child(3), .tableau2 td:nth-child(7), .tableau2 td:nth-child(9) { white-space: normal; overflow-wrap: anywhere; }
        .tableau2 th { background: #ededed; text-align: center; white-space: normal; letter-spacing: 0; font-size: 13px; }
        .tableau2 th:nth-child(-n+9), .tableau2 td:nth-child(-n+9) { text-align: left; }
        .total-row td { background: #f5f5f5; font-weight: bold; }
        .tableau2 .total-row td + td { text-align: right; }
        .message { margin: 12px 0; padding: 10px; border-radius: 4px; }
        .message.error { color: #7a1c1c; background: #fde8e8; border: 1px solid #e6b1b1; }
        .message.info { color: #3c5267; background: #eaf3fb; border: 1px solid #c5dced; }
        @media (max-width: 900px) { .java3 { display: block; } .java4 { width: 100%; min-width: 100%; height: 60px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Balance auxiliaire</div>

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
            <form class="filtres" method="get" action="balance_auxilliaire.php">
                <label>
                    Année
                    <input type="number" name="annee" min="2000" max="2100" value="<?php echo (int) $anneeSelection; ?>">
                </label>
                <label>
                    Type de tiers
                    <select name="type_tiers">
                        <option value="tous" <?php echo $typeFiltre === 'tous' ? 'selected' : ''; ?>>Tous</option>
                        <option value="client" <?php echo $typeFiltre === 'client' ? 'selected' : ''; ?>>Clients</option>
                        <option value="fournisseur" <?php echo $typeFiltre === 'fournisseur' ? 'selected' : ''; ?>>Fournisseurs</option>
                        <option value="salarie" <?php echo $typeFiltre === 'salarie' ? 'selected' : ''; ?>>Salariés</option>
                        <option value="autre" <?php echo $typeFiltre === 'autre' ? 'selected' : ''; ?>>Autres</option>
                    </select>
                </label>
                <button type="submit">Afficher</button>
            </form>

            <?php if ($erreur !== ''): ?>
                <div class="message error"><?php echo echapperBalanceAuxiliaire($erreur); ?></div>
            <?php endif; ?>

            <?php if ($erreur === '' && empty($tiers)): ?>
                <div class="message info">Aucun tiers enregistré dans le plan tiers pour ce type.</div>
            <?php endif; ?>

            <?php if ($erreur === '' && !empty($tiers)): ?>
            <table>
                <thead>
                    <tr>
                        <th>Compte tiers</th>
                        <th>N° tiers</th>
                        <th>Intitulé</th>
                        <th>Abréviation</th>
                        <th>Type</th>
                        <th>Compte collectif</th>
                        <th>Adresse</th>
                        <th>Téléphone</th>
                        <th>Conditions</th>
                        <th>Total débit</th>
                        <th>Total crédit</th>
                        <th>Solde débiteur</th>
                        <th>Solde créditeur</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $totaux = [
                        'debit' => 0.0,
                        'credit' => 0.0,
                        'solde_debiteur' => 0.0,
                        'solde_crediteur' => 0.0,
                    ];
                    ?>
                    <?php foreach ($tiers as $tier): ?>
                        <?php
                        foreach ($totaux as $cle => $valeur) {
                            $totaux[$cle] += $tier[$cle];
                        }
                        ?>
                        <tr>
                            <td><?php echo echapperBalanceAuxiliaire($tier['prefixe_compte']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['numero']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['intitule']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['abrege']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire(libelleTypeBalanceAuxiliaire($tier['type'])); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['compte_collectif']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['adresse']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['telephone']); ?></td>
                            <td><?php echo echapperBalanceAuxiliaire($tier['conditions']); ?></td>
                            <td><?php echo montantBalanceAuxiliaire($tier['debit']); ?></td>
                            <td><?php echo montantBalanceAuxiliaire($tier['credit']); ?></td>
                            <td><?php echo montantBalanceAuxiliaire($tier['solde_debiteur']); ?></td>
                            <td><?php echo montantBalanceAuxiliaire($tier['solde_crediteur']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="9">Total</td>
                        <td><?php echo montantBalanceAuxiliaire($totaux['debit']); ?></td>
                        <td><?php echo montantBalanceAuxiliaire($totaux['credit']); ?></td>
                        <td><?php echo montantBalanceAuxiliaire($totaux['solde_debiteur']); ?></td>
                        <td><?php echo montantBalanceAuxiliaire($totaux['solde_crediteur']); ?></td>
                    </tr>
                </tbody>
            </table>
            <?php endif; ?>
        </main>
    </div>
</div>
</body>
</html>