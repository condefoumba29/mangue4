<?php
require_once __DIR__ . '/session_app.php';

require_once __DIR__ . '/auth_guard.php';

$erreur = '';
$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}
$comptesParRubrique = [
	'charges_exploitation' => [],
	'produits_exploitation' => [],
	'charges_financieres' => [],
	'produits_financiers' => [],
	'charges_hao' => [],
	'produits_hao' => [],
	'impot' => [],
];
$totaux = array_fill_keys(array_keys($comptesParRubrique), 0.0);

function echapperResultat($valeur)
{
	return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montantResultat($valeur)
{
	return number_format((float) $valeur, 0, ',', ' ');
}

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

	// Les lignes de plan (code/libelle) servent de référence aux écritures (compte).
	$requete = $pdo->prepare("SELECT e.compte,
			COALESCE(NULLIF(MAX(e.intitule_compte), ''), NULLIF(MAX(p.libelle), ''),
				NULLIF(MAX(e.libelle), ''), CONCAT('Compte ', e.compte)) AS intitule,
			COALESCE(NULLIF(MAX(e.classe), 0), MAX(p.classe),
				CAST(LEFT(TRIM(e.compte), 1) AS UNSIGNED)) AS classe,
			SUM(COALESCE(e.debit, 0)) AS debit,
			SUM(COALESCE(e.credit, 0)) AS credit
		FROM comptes_syscohada8 AS e
		LEFT JOIN (
			SELECT code, MAX(libelle) AS libelle, MAX(classe) AS classe
			FROM comptes_syscohada8
			WHERE code IS NOT NULL AND TRIM(code) <> ''
			GROUP BY code
		) AS p ON TRIM(p.code) = TRIM(e.compte)
		WHERE e.date IS NOT NULL
		  AND (
				(e.annee IS NOT NULL AND TRIM(CAST(e.annee AS CHAR)) <> '' AND CAST(e.annee AS UNSIGNED) = :annee_selection)
				OR (e.annee IS NULL AND YEAR(e.date) = :annee_selection_2)
				OR (TRIM(CAST(e.annee AS CHAR)) = '' AND YEAR(e.date) = :annee_selection_3)
		  )
		  AND e.compte IS NOT NULL
		  AND TRIM(e.compte) <> ''
		  AND LEFT(TRIM(e.compte), 1) IN ('6', '7', '8')
		GROUP BY e.compte
		HAVING SUM(COALESCE(e.debit, 0)) <> 0 OR SUM(COALESCE(e.credit, 0)) <> 0
		ORDER BY e.compte ASC");
	$requete->execute([
		':annee_selection' => $anneeSelection,
		':annee_selection_2' => $anneeSelection,
		':annee_selection_3' => $anneeSelection,
	]);

	foreach ($requete->fetchAll() as $ligne) {
		$compte = trim((string) $ligne['compte']);
		if ($compte === '') {
			continue;
		}
		$classe = (int) $ligne['classe'];
		$debit = (float) $ligne['debit'];
		$credit = (float) $ligne['credit'];
		$rubrique = null;
		$sens = 'charge';

		if ($classe === 6) {
			$rubrique = (preg_match('/^(67|687|697)/', $compte))
				? 'charges_financieres'
				: 'charges_exploitation';
		} elseif ($classe === 7) {
			$rubrique = (preg_match('/^(77|787|797)/', $compte))
				? 'produits_financiers'
				: 'produits_exploitation';
			$sens = 'produit';
		} elseif ($classe === 8) {
			if (strpos($compte, '89') === 0) {
				$rubrique = 'impot';
			} elseif (preg_match('/^(82|84|86|88)/', $compte)) {
				$rubrique = 'produits_hao';
				$sens = 'produit';
			} else {
				$rubrique = 'charges_hao';
			}
		}

		if ($rubrique === null) {
			continue;
		}

		$solde = $sens === 'produit' ? $credit - $debit : $debit - $credit;
		if (abs($solde) < 0.00001) {
			continue;
		}
		$comptesParRubrique[$rubrique][] = [
			'compte' => $compte,
			'intitule' => (string) $ligne['intitule'],
			'montant' => $solde,
		];
		$totaux[$rubrique] += $solde;
	}
} catch (Throwable $exception) {
	$erreur = 'Impossible de calculer le compte de résultat. Vérifiez la connexion à la base mangue4 et la présence de la table comptes_syscohada8.';
}

$resultatExploitation = $totaux['produits_exploitation'] - $totaux['charges_exploitation'];
$resultatFinancier = $totaux['produits_financiers'] - $totaux['charges_financieres'];
$resultatActivitesOrdinaires = $resultatExploitation + $resultatFinancier;
$resultatHao = $totaux['produits_hao'] - $totaux['charges_hao'];
$resultatAvantImpot = $resultatActivitesOrdinaires + $resultatHao;
$resultatNet = $resultatAvantImpot - $totaux['impot'];

$rubriques = [
	'charges_exploitation' => ['Charges d’exploitation', 'charge'],
	'produits_exploitation' => ['Produits d’exploitation', 'produit'],
	'charges_financieres' => ['Charges financières', 'charge'],
	'produits_financiers' => ['Produits financiers', 'produit'],
	'charges_hao' => ['Charges hors activités ordinaires', 'charge'],
	'produits_hao' => ['Produits hors activités ordinaires', 'produit'],
	'impot' => ['Impôt sur le résultat (compte 89)', 'charge'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>Compte de résultat SYSCOHADA</title>
	<link rel="stylesheet" href="chelsea1.css">
	<style>
		.resultat-page { min-height: 100vh; height: auto; }
		.resultat-zone { min-height: calc(100vh - 38px); height: auto; }
		.resultat-sidebar { flex: 0 0 46px; min-height: calc(100vh - 38px); height: auto; }
		.resultat-contenu { flex: 1; min-width: 0; padding: 24px; }
		.resultat-carte { padding: 20px; background: #fff; border: 1px solid #c9c9c9; box-shadow: 0 2px 8px rgba(0,0,0,.1); }
		.resultat-carte h1 { margin: 0 0 8px; color: #333; font-size: 24px; }
		.resultat-description { margin: 0 0 16px; color: #555; }
		.resultat-controles { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; margin: 0 0 16px; }
		.resultat-controles label { display: grid; gap: 5px; }
		.resultat-controles input, .resultat-controles button { min-height: 34px; padding: 6px 10px; border: 1px solid #a9a7a7; border-radius: 4px; }
		.resultat-controles button { background: #686868; color: #fff; cursor: pointer; }
		.resultat-table-conteneur { overflow-x: auto; }
		.resultat-table { width: 100%; border-collapse: collapse; background: #fff; }
		.resultat-table th { padding: 8px; border: 1px solid #c9c9c9; background: #b8b8b8; color: #111; text-align: left; }
		.resultat-table td { padding: 7px 8px; border: 1px solid #d4d4d4; }
		.resultat-table tbody tr:nth-child(even) { background: #f5f5f5; }
		.resultat-table .num { text-align: right; white-space: nowrap; }
		.resultat-table .rubrique td { background: #e5e5e5; font-weight: bold; }
		.resultat-table .total td { background: #d8d8d8; font-weight: bold; }
		.resultat-table .detail-compte { width: 100px; white-space: nowrap; }
		.resultat-resume { margin-top: 22px; }
		.resultat-resume h2 { font-size: 19px; }
		.resultat-erreur, .resultat-vide { padding: 12px; border: 1px solid #c9c9c9; background: #f1f1f1; }
		.resultat-erreur { border-color: #a66; background: #f8eaea; color: #702020; }
		@media (max-width: 760px) { .resultat-contenu { padding: 12px; } .resultat-carte { padding: 12px; } .resultat-table { min-width: 680px; } }
		@media print {
			@page { size: A4 portrait; margin: 12mm; }
			body, .java1, .java3 { width: 100%; min-height: 0; margin: 0 !important; padding: 0 !important; background: #fff !important; }
			.java2, .resultat-sidebar, .resultat-controles { display: none !important; }
			.resultat-contenu { padding: 0; }
			.resultat-carte { padding: 0; border: 0; box-shadow: none; }
			.resultat-table { min-width: 0; font-size: 9pt; }
		}
	</style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1 resultat-page">
	<?php require __DIR__ . '/menu_principal.php'; ?>
	<div class="oiseau6">Compte de résultat SYSCOHADA</div>
	<div class="java3 resultat-zone">
		<aside class="java4 resultat-sidebar" aria-hidden="true">
			<a href="java1.html"><div class="java8"></div></a>
			<div class="java9"></div><div class="oiseau1"></div><div class="oiseau2"></div><div class="oiseau3"></div><div class="oiseau4"></div>
		</aside>
		<main class="resultat-contenu">
			<section class="resultat-carte">
				<h1>Compte de résultat</h1>
				<p class="resultat-description">Mouvements des comptes de charges et de produits (classes 6, 7 et 8) de la table comptes_syscohada8, pour l’année comptable sélectionnée.</p>
				<form class="resultat-controles" method="get" action="resultat.php">
					<label>Année <input type="number" name="annee" min="2000" max="2100" value="<?php echo echapperResultat((string) $anneeSelection); ?>" required></label>
					<button type="submit">Calculer</button>
					<button type="button" onclick="window.print()">Imprimer</button>
				</form>

				<?php if ($erreur !== ''): ?>
					<div class="resultat-erreur"><?php echo echapperResultat($erreur); ?></div>
				<?php else: ?>
					<?php $nombreComptes = array_sum(array_map('count', $comptesParRubrique)); ?>
					<?php if ($nombreComptes === 0): ?>
						<div class="resultat-vide">Aucun mouvement des classes 6, 7 ou 8 n’a été trouvé sur cette période.</div>
					<?php else: ?>
						<div class="resultat-table-conteneur">
							<table class="resultat-table">
								<thead><tr><th>Compte</th><th>Intitulé</th><th>Charges</th><th>Produits</th></tr></thead>
								<?php foreach ($rubriques as $cle => $rubrique): ?>
									<tbody>
										<tr class="rubrique"><td colspan="4"><?php echo echapperResultat($rubrique[0]); ?></td></tr>
										<?php foreach ($comptesParRubrique[$cle] as $ligne): ?>
											<tr>
												<td class="detail-compte"><?php echo echapperResultat($ligne['compte']); ?></td>
												<td><?php echo echapperResultat($ligne['intitule']); ?></td>
												<td class="num"><?php echo $rubrique[1] === 'charge' ? montantResultat($ligne['montant']) : ''; ?></td>
												<td class="num"><?php echo $rubrique[1] === 'produit' ? montantResultat($ligne['montant']) : ''; ?></td>
											</tr>
										<?php endforeach; ?>
										<tr class="total">
											<td colspan="2">Total — <?php echo echapperResultat($rubrique[0]); ?></td>
											<td class="num"><?php echo $rubrique[1] === 'charge' ? montantResultat($totaux[$cle]) : ''; ?></td>
											<td class="num"><?php echo $rubrique[1] === 'produit' ? montantResultat($totaux[$cle]) : ''; ?></td>
										</tr>
									</tbody>
								<?php endforeach; ?>
							</table>
						</div>

						<div class="resultat-resume">
							<h2>Synthèse</h2>
							<div class="resultat-table-conteneur"><table class="resultat-table">
								<tbody>
									<tr><td>Résultat d’exploitation</td><td class="num"><?php echo montantResultat($resultatExploitation); ?></td></tr>
									<tr><td>Résultat financier</td><td class="num"><?php echo montantResultat($resultatFinancier); ?></td></tr>
									<tr class="total"><td>Résultat des activités ordinaires</td><td class="num"><?php echo montantResultat($resultatActivitesOrdinaires); ?></td></tr>
									<tr><td>Résultat hors activités ordinaires</td><td class="num"><?php echo montantResultat($resultatHao); ?></td></tr>
									<tr class="total"><td>Résultat avant impôt</td><td class="num"><?php echo montantResultat($resultatAvantImpot); ?></td></tr>
									<tr><td>Impôt sur le résultat</td><td class="num"><?php echo montantResultat($totaux['impot']); ?></td></tr>
									<tr class="total"><td>Résultat net de la période</td><td class="num"><?php echo montantResultat($resultatNet); ?></td></tr>
								</tbody>
							</table></div>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</main>
	</div>
</div>
</body>
</html>
