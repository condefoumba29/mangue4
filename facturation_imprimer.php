<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/facturation_commun.php';

$document = null;
$parametres = [];
$tiers = null;
$erreur = '';

try {
    $pdo = factPdo();
    $parametres = factParametres($pdo);
    $document = factChargerDocument($pdo, (int) ($_GET['doc'] ?? 0));
    if ($document && !empty($document['tiers_id'])) {
        $requete = $pdo->prepare('SELECT intitule, adresse, telephone, conditions_reglement FROM plan_tiers WHERE id = :id');
        $requete->execute([':id' => (int) $document['tiers_id']]);
        $tiers = $requete->fetch() ?: null;
    }
    if (!$document) {
        $erreur = 'Document introuvable.';
    }
} catch (Throwable $exception) {
    error_log('Impression facturation : ' . $exception->getMessage());
    $erreur = 'Impossible de charger le document.';
}

$devise = (string) ($parametres['devise'] ?? 'FCFA');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title><?php echo $document ? factEchapper(factLibelleType($document['domaine'], $document['type_document']) . ' ' . $document['numero']) : 'Document'; ?></title>
    <style>
        body { font-family: Arial, sans-serif; color: #222; margin: 0; background: #e9e9e9; }
        .page { width: 190mm; min-height: 270mm; margin: 12px auto; background: #fff; padding: 14mm; box-sizing: border-box; box-shadow: 0 2px 10px rgba(0,0,0,0.15); position: relative; }
        .barre { text-align: center; margin: 12px; }
        .barre button { padding: 8px 18px; font-size: 14px; background: #2f5d8a; color: #fff; border: none; border-radius: 4px; cursor: pointer; }
        .entete { display: flex; justify-content: space-between; gap: 20px; margin-bottom: 26px; }
        .societe strong { font-size: 18px; display: block; margin-bottom: 4px; }
        .societe, .destinataire { font-size: 12px; line-height: 1.5; }
        .titre { text-align: right; }
        .titre h1 { margin: 0 0 6px; font-size: 22px; color: #2f5d8a; text-transform: uppercase; letter-spacing: 1px; }
        .titre div { font-size: 12px; line-height: 1.6; }
        .destinataire { border: 1px solid #ccc; padding: 10px 12px; width: 75mm; margin-left: auto; margin-bottom: 20px; }
        .destinataire .etiquette { font-size: 10px; color: #777; text-transform: uppercase; }
        table.lignes { width: 100%; border-collapse: collapse; font-size: 12px; }
        .lignes th { background: #2f5d8a; color: #fff; padding: 7px 6px; text-align: left; }
        .lignes td { padding: 6px; border-bottom: 1px solid #e3e3e3; }
        .lignes .n { text-align: right; white-space: nowrap; }
        .bas { display: flex; justify-content: space-between; gap: 20px; margin-top: 16px; }
        .notes { font-size: 12px; white-space: pre-line; flex: 1; }
        table.totaux { border-collapse: collapse; font-size: 12px; min-width: 75mm; }
        .totaux td { padding: 5px 8px; }
        .totaux .n { text-align: right; white-space: nowrap; }
        .totaux tr.ttc td { font-weight: bold; font-size: 14px; background: #eef3f8; border-top: 2px solid #2f5d8a; }
        .mentions { position: absolute; bottom: 12mm; left: 14mm; right: 14mm; font-size: 10px; color: #555; text-align: center; border-top: 1px solid #ddd; padding-top: 6px; white-space: pre-line; }
        .brouillon { position: absolute; top: 40%; left: 0; right: 0; text-align: center; font-size: 70px; color: rgba(200, 0, 0, 0.12); transform: rotate(-25deg); font-weight: bold; pointer-events: none; }
        @media print {
            body { background: #fff; }
            .barre { display: none; }
            .page { margin: 0; box-shadow: none; width: auto; min-height: 0; height: 270mm; }
            @page { size: A4; margin: 10mm; }
        }
    </style>
</head>
<body>
<?php if ($erreur !== ''): ?>
    <div class="barre"><?php echo factEchapper($erreur); ?></div>
<?php else: ?>
    <?php $totaux = factCalculerTotaux($document['lignes']); ?>
    <div class="barre"><button type="button" onclick="window.print()">Imprimer / Enregistrer en PDF</button></div>
    <div class="page">
        <?php if ($document['statut'] === 'brouillon'): ?><div class="brouillon">BROUILLON</div><?php endif; ?>
        <div class="entete">
            <div class="societe">
                <strong><?php echo factEchapper($parametres['raison_sociale'] ?: 'Votre société'); ?></strong>
                <?php if ($parametres['adresse'] !== ''): ?><?php echo factEchapper($parametres['adresse']); ?><br><?php endif; ?>
                <?php if ($parametres['telephone'] !== ''): ?>Tél. : <?php echo factEchapper($parametres['telephone']); ?><br><?php endif; ?>
                <?php if ($parametres['email'] !== ''): ?><?php echo factEchapper($parametres['email']); ?><br><?php endif; ?>
                <?php if ($parametres['identifiant_fiscal'] !== ''): ?><?php echo factEchapper($parametres['identifiant_fiscal']); ?><?php endif; ?>
            </div>
            <div class="titre">
                <h1><?php echo factEchapper(factLibelleType($document['domaine'], $document['type_document'])); ?></h1>
                <div>N° <strong><?php echo factEchapper($document['numero']); ?></strong></div>
                <div>Date : <?php echo factEchapper(factDate($document['date_document'])); ?></div>
                <?php if (!empty($document['date_echeance'])): ?><div>Échéance : <?php echo factEchapper(factDate($document['date_echeance'])); ?></div><?php endif; ?>
                <?php if ($document['reference'] !== ''): ?><div>Référence : <?php echo factEchapper($document['reference']); ?></div><?php endif; ?>
            </div>
        </div>

        <div class="destinataire">
            <div class="etiquette"><?php echo $document['domaine'] === 'vente' ? 'Client' : 'Fournisseur'; ?></div>
            <strong><?php echo factEchapper($tiers['intitule'] ?? $document['tiers_intitule']); ?></strong><br>
            <?php if (!empty($tiers['adresse'])): ?><?php echo factEchapper($tiers['adresse']); ?><br><?php endif; ?>
            <?php if (!empty($tiers['telephone'])): ?>Tél. : <?php echo factEchapper($tiers['telephone']); ?><br><?php endif; ?>
            <?php if ($document['tiers_compte'] !== ''): ?>Compte : <?php echo factEchapper($document['tiers_compte']); ?><?php endif; ?>
        </div>

        <table class="lignes">
            <thead>
                <tr><th>Désignation</th><th class="n">Qté</th><th class="n">P.U. HT</th><th class="n">Remise</th><th class="n">TVA</th><th class="n">Montant HT</th></tr>
            </thead>
            <tbody>
                <?php foreach ($document['lignes'] as $ligne): ?>
                    <tr>
                        <td><?php echo factEchapper($ligne['designation']); ?></td>
                        <td class="n"><?php echo factQuantite($ligne['quantite']); ?></td>
                        <td class="n"><?php echo factMontant($ligne['prix_unitaire']); ?></td>
                        <td class="n"><?php echo (float) $ligne['remise'] > 0 ? factQuantite($ligne['remise']) . ' %' : ''; ?></td>
                        <td class="n"><?php echo factQuantite($ligne['taux_tva']); ?> %</td>
                        <td class="n"><?php echo factMontant($ligne['montant_ht']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="bas">
            <div class="notes">
                <?php if (!empty($tiers['conditions_reglement'])): ?>Conditions de règlement : <?php echo factEchapper($tiers['conditions_reglement']); ?>
<?php endif; ?><?php echo factEchapper((string) $document['notes']); ?>
            </div>
            <table class="totaux">
                <tr><td>Total HT</td><td class="n"><?php echo factMontant($totaux['ht']); ?></td></tr>
                <?php foreach ($totaux['detail_tva'] as $taux => $detail): ?>
                    <tr><td>TVA <?php echo factQuantite($taux); ?> %</td><td class="n"><?php echo factMontant($detail['tva']); ?></td></tr>
                <?php endforeach; ?>
                <tr class="ttc"><td>Total TTC</td><td class="n"><?php echo factMontant($totaux['ttc']); ?> <?php echo factEchapper($devise); ?></td></tr>
            </table>
        </div>

        <?php if (trim((string) ($parametres['mentions'] ?? '')) !== ''): ?>
            <div class="mentions"><?php echo factEchapper($parametres['mentions']); ?></div>
        <?php endif; ?>
    </div>
<?php endif; ?>
</body>
</html>
