<?php
require_once __DIR__ . '/auth_guard.php';

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$typeRecu = $_GET['type_tiers'] ?? 'tous';
$typeFiltre = is_string($typeRecu) ? trim($typeRecu) : 'tous';
if (!in_array($typeFiltre, ['tous', 'client', 'fournisseur', 'salarie', 'autre'], true)) {
    $typeFiltre = 'tous';
}

// Par défaut, les tiers sans écriture sur l'année sont masqués (case pour les afficher).
$afficherSansEcriture = !empty($_GET['sans_ecriture']);

$tierRecu = $_GET['tier'] ?? '';
$tierFiltre = is_string($tierRecu) || is_int($tierRecu) ? trim((string) $tierRecu) : '';
$erreur = '';
$tiers = [];
$ecrituresParTier = [];
$tiersPourRecherche = [];
$totaux = ['debit' => 0.0, 'credit' => 0.0];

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

    $tiersEnregistres = $pdo->query(
        'SELECT id, numero_tiers, intitule, abrege, type_tiers, compte_collectif,
                adresse, telephone, conditions_reglement
         FROM plan_tiers
         ORDER BY intitule, numero_tiers'
    )->fetchAll();

    foreach ($tiersEnregistres as $tier) {
        $type = trim((string) ($tier['type_tiers'] ?? 'autre'));
        if ($typeFiltre !== 'tous' && $type !== $typeFiltre) {
            continue;
        }

        $numero = trim((string) ($tier['numero_tiers'] ?? ''));
        $compteCollectif = trim((string) ($tier['compte_collectif'] ?? ''));
        $prefixeCompte = $compteCollectif . $numero;
        if ($numero === '' || $prefixeCompte === '') {
            continue;
        }

        $tiers[(int) $tier['id']] = [
            'numero' => $numero,
            'intitule' => trim((string) ($tier['intitule'] ?? '')),
            'abrege' => trim((string) ($tier['abrege'] ?? '')),
            'adresse' => trim((string) ($tier['adresse'] ?? '')),
            'telephone' => trim((string) ($tier['telephone'] ?? '')),
            'conditions' => trim((string) ($tier['conditions_reglement'] ?? '')),
            'type' => $type,
            'compte_collectif' => $compteCollectif,
            'prefixe_compte' => $prefixeCompte,
        ];
    }

    if ($tierFiltre !== '' && (!ctype_digit($tierFiltre) || !isset($tiers[(int) $tierFiltre]))) {
        $tierFiltre = '';
    }

    $tiersPourRecherche = $tierFiltre !== ''
        ? [(int) $tierFiltre => $tiers[(int) $tierFiltre]]
        : $tiers;

    if ($tiersPourRecherche !== []) {
        $conditionsComptes = [];
        $parametres = [
            ':annee' => $anneeSelection,
            ':annee_date' => $anneeSelection,
        ];

        foreach (array_values($tiersPourRecherche) as $index => $tier) {
            $parametre = ':compte_' . $index;
            $prefixe = strtr($tier['prefixe_compte'], ['!' => '!!', '%' => '!%', '_' => '!_']);
            $conditionsComptes[] = 'TRIM(CAST(compte AS CHAR)) LIKE ' . $parametre . ' ESCAPE \'!\'';
            $parametres[$parametre] = $prefixe . '%';
        }

        $sql = 'SELECT id, date, annee, TRIM(CAST(compte AS CHAR)) AS compte,
                       intitule_compte, type_journal, piece, libelle_piece,
                       COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
                FROM comptes_syscohada8
                WHERE compte IS NOT NULL
                  AND TRIM(CAST(compte AS CHAR)) <> \'\'
                  AND (
                        (annee IS NOT NULL AND CAST(annee AS UNSIGNED) = :annee)
                        OR (
                            (annee IS NULL OR TRIM(CAST(annee AS CHAR)) = \'\')
                            AND YEAR(date) = :annee_date
                        )
                  )
                  AND (' . implode(' OR ', $conditionsComptes) . ')
                ORDER BY compte ASC, date ASC, piece ASC, id ASC';

        $requete = $pdo->prepare($sql);
        $requete->execute($parametres);

        $tiersParPrefixe = $tiersPourRecherche;
        uasort($tiersParPrefixe, static function ($a, $b) {
            return strlen($b['prefixe_compte']) <=> strlen($a['prefixe_compte']);
        });

        foreach ($requete->fetchAll() as $ecriture) {
            $compteEcriture = trim((string) $ecriture['compte']);
            $idTier = null;
            foreach ($tiersParPrefixe as $id => $tier) {
                if (strpos($compteEcriture, $tier['prefixe_compte']) === 0) {
                    $idTier = $id;
                    break;
                }
            }

            if ($idTier === null) {
                continue;
            }

            $ecriture['debit'] = (float) $ecriture['debit'];
            $ecriture['credit'] = (float) $ecriture['credit'];
            $ecrituresParTier[$idTier][$compteEcriture][] = $ecriture;
            $totaux['debit'] += $ecriture['debit'];
            $totaux['credit'] += $ecriture['credit'];
        }
    }
} catch (Throwable $exception) {
    $erreur = 'Impossible de charger le livre des tiers. Vérifiez que la base mangue4, la table comptes_syscohada8 et le plan tiers sont disponibles.';
    $tiers = [];
    $tiersPourRecherche = [];
    $ecrituresParTier = [];
    $totaux = ['debit' => 0.0, 'credit' => 0.0];
}

function echapperLivreTiers($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantLivreTiers($valeur): string
{
    return number_format((float) $valeur, 0, ',', ' ');
}

function libelleTypeLivreTiers($type): string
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
    <title>Livre des tiers</title>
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
        th, td { padding: 8px 10px; border: 1px solid #d7d7d7; text-align: right; font-size: 13px; }
        th { background: #ededed; text-align: center; }
        th:nth-child(-n+4), td:nth-child(-n+4) { text-align: left; }
        .entete-tier td, .entete-compte td { background: #f1f1f1; font-weight: bold; text-align: left; }
        .total-compte td, .total-general td { background: #f5f5f5; font-weight: bold; }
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

    <div class="oiseau6">Livre des tiers</div>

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
            <form class="filtres" method="get" action="Livre_tiers.php">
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
                <label style="display:flex; align-items:center; gap:6px; min-height:34px;">
                    <input type="checkbox" name="sans_ecriture" value="1" style="min-height:0; width:auto; margin:0;" <?php echo $afficherSansEcriture ? 'checked' : ''; ?>>
                    Afficher les tiers sans écriture
                </label>
                <button type="submit">Afficher</button>
            </form>

            <?php if ($erreur !== ''): ?>
                <div class="message error"><?php echo echapperLivreTiers($erreur); ?></div>
            <?php elseif ($tiersPourRecherche === []): ?>
                <div class="message info">Aucun tiers du plan tiers ne correspond aux filtres sélectionnés.</div>
            <?php elseif (!$afficherSansEcriture && ($nbMasques = count(array_diff_key($tiersPourRecherche, $ecrituresParTier))) > 0): ?>
                <div class="message info"><?php echo $nbMasques; ?> tiers sans écriture en <?php echo (int) $anneeSelection; ?> <?php echo $nbMasques > 1 ? 'sont masqués' : 'est masqué'; ?>. Cochez « Afficher les tiers sans écriture » pour les voir.</div>
            <?php endif; ?>

            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Journal</th>
                        <th>N° pièce</th>
                        <th>Libellé de l'écriture</th>
                        <th>Débit</th>
                        <th>Crédit</th>
                        <th>Solde progressif</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $totalDebitAffiche = 0.0;
                    $totalCreditAffiche = 0.0;
                    foreach ($tiersPourRecherche as $idTier => $tier):
                        $comptes = $ecrituresParTier[$idTier] ?? [];
                        if ($comptes === [] && !$afficherSansEcriture) {
                            continue;
                        }
                        $details = [
                            'Compte collectif' => $tier['compte_collectif'],
                            'Abréviation' => $tier['abrege'],
                            'Adresse' => $tier['adresse'],
                            'Téléphone' => $tier['telephone'],
                            'Conditions' => $tier['conditions'],
                        ];
                        $detailsAffiches = [];
                        foreach ($details as $etiquette => $valeur) {
                            if ($valeur !== '') {
                                $detailsAffiches[] = $etiquette . ' : ' . $valeur;
                            }
                        }
                        ?>
                        <tr class="entete-tier">
                            <td colspan="7">
                                <?php echo echapperLivreTiers($tier['prefixe_compte'] . ' - ' . $tier['intitule']); ?>
                                (<?php echo echapperLivreTiers(libelleTypeLivreTiers($tier['type'])); ?>)
                                <?php if ($detailsAffiches !== []): ?>
                                    <br><span style="font-weight: normal;"><?php echo echapperLivreTiers(implode(' · ', $detailsAffiches)); ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if ($comptes === []): ?>
                            <tr>
                                <td colspan="4" style="text-align:left; color:#666;">Aucune écriture sur ce compte pour <?php echo (int) $anneeSelection; ?>.</td>
                                <td><?php echo montantLivreTiers(0); ?></td>
                                <td><?php echo montantLivreTiers(0); ?></td>
                                <td><?php echo montantLivreTiers(0); ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($comptes as $compte => $ecritures): ?>
                            <?php
                            $soldeProgressif = 0.0;
                            $totalDebitCompte = 0.0;
                            $totalCreditCompte = 0.0;
                            ?>
                            <tr class="entete-compte">
                                <td colspan="7">
                                    Compte <?php echo echapperLivreTiers($compte); ?>
                                    — <?php echo echapperLivreTiers($tier['intitule']); ?>
                                </td>
                            </tr>
                            <?php foreach ($ecritures as $ecriture): ?>
                                <?php
                                $debit = (float) $ecriture['debit'];
                                $credit = (float) $ecriture['credit'];
                                $soldeProgressif += $debit - $credit;
                                $totalDebitCompte += $debit;
                                $totalCreditCompte += $credit;
                                $totalDebitAffiche += $debit;
                                $totalCreditAffiche += $credit;
                                ?>
                                <tr>
                                    <td><?php echo echapperLivreTiers($ecriture['date']); ?></td>
                                    <td><?php echo echapperLivreTiers($ecriture['type_journal']); ?></td>
                                    <td><?php echo echapperLivreTiers($ecriture['piece']); ?></td>
                                    <td><?php echo echapperLivreTiers($ecriture['libelle_piece']); ?></td>
                                    <td><?php echo montantLivreTiers($debit); ?></td>
                                    <td><?php echo montantLivreTiers($credit); ?></td>
                                    <td><?php echo montantLivreTiers($soldeProgressif); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="total-compte">
                                <td colspan="4">Totaux et solde du compte <?php echo echapperLivreTiers($compte); ?></td>
                                <td><?php echo montantLivreTiers($totalDebitCompte); ?></td>
                                <td><?php echo montantLivreTiers($totalCreditCompte); ?></td>
                                <td><?php echo montantLivreTiers($soldeProgressif); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if ($tiersPourRecherche !== []): ?>
                        <tr class="total-general">
                            <td colspan="4">Totaux généraux</td>
                            <td><?php echo montantLivreTiers($totalDebitAffiche); ?></td>
                            <td><?php echo montantLivreTiers($totalCreditAffiche); ?></td>
                            <td><?php echo montantLivreTiers($totalDebitAffiche - $totalCreditAffiche); ?></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </main>
    </div>
</div>
</body>
</html>