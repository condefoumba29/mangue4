<?php
require_once __DIR__ . '/auth_guard.php';

$anneeParDefaut = anneeComptableParDefaut();
$annee = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($annee < 2000 || $annee > 2100) {
    $annee = $anneeParDefaut;
}

$pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$requete = $pdo->prepare(
    "SELECT MONTH(date) AS mois,
            COUNT(DISTINCT piece) AS nombre_pieces,
            COALESCE(SUM(debit), 0) AS debit,
            COALESCE(SUM(credit), 0) AS credit
     FROM comptes_syscohada8
     WHERE type_journal = 'Achats'
       AND date IS NOT NULL
       AND YEAR(date) = :annee
     GROUP BY MONTH(date)
     ORDER BY MONTH(date)"
);
$requete->execute([':annee' => $annee]);
$lignes = $requete->fetchAll();
$moisFrancais = [
    1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
    5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
    9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Journal des achats par mois</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="journal-ui.css">
</head>
<body>
<div class="java1">
    <div class="oiseau6">Journal des achats par mois — <?php echo $annee; ?></div>
    <div class="java3">
        <div class="java4"></div>
        <main class="document1">
            <form class="journal-year-filter" action="mois_achat.php" method="get">
                <label for="annee">Année à afficher</label>
                <input id="annee" type="number" name="annee" min="2000" max="2100" value="<?php echo $annee; ?>">
                <button type="submit">Afficher</button>
            </form>
            <div class="tableau8">
                <table>
                    <thead><tr><th>Mois</th><th>Pièces</th><th>Total débit</th><th>Total crédit</th></tr></thead>
                    <tbody>
                    <?php if ($lignes === []): ?>
                        <tr><td colspan="4">Aucune écriture pour les achats en <?php echo $annee; ?>.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($lignes as $ligne): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($moisFrancais[(int) $ligne['mois']] ?? '', ENT_QUOTES, 'UTF-8'); ?></td>
                            <td><?php echo (int) $ligne['nombre_pieces']; ?></td>
                            <td><?php echo montantDebitCreditAffichage($ligne['debit']); ?></td>
                            <td><?php echo montantDebitCreditAffichage($ligne['credit']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>
</div>
</body>
</html>
