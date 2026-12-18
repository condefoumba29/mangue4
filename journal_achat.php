<?php 

require_once __DIR__ . '/session_app.php';

 
require_once __DIR__ . '/auth_guard.php';
$id = $_GET['id'] ?? '';
$anneeParam = $_GET['annee'] ?? '';
$annee = is_string($anneeParam) && preg_match('/^(20[0-9]{2}|2100)$/', $anneeParam)
    ? (int) $anneeParam
    : anneeComptableParDefaut();
$expires = $_GET['expires'] ?? '';
$signature = $_GET['sig'] ?? '';
if (
    !is_string($id) ||
    $id === '' ||
    !is_scalar($expires) ||
    !preg_match('/^\d+$/', (string) $expires) ||
    !is_string($signature) ||
    (isset($_GET['annee']) && (!is_string($anneeParam) || !preg_match('/^(20[0-9]{2}|2100)$/', $anneeParam)))
) {
    http_response_code(403);
    exit('Accès refusé : lien invalide ou expiré !');
}
$params = isset($_GET['annee'])
    ? 'id=' . $id . '&annee=' . $anneeParam . '&expires=' . $expires
    : 'id=' . $id . '&expires=' . $expires;
$signatureAttendue = hash_hmac('sha256', $params, 'MA_CLE_SECRETE');
if (!hash_equals($signatureAttendue, $signature) || time() > (int) $expires) {
    http_response_code(403);
    exit('Accès refusé : lien invalide ou expiré !');
}
$pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8', BDD_UTILISATEUR, BDD_MOT_DE_PASSE);
$requeteEcritures = $pdo->prepare(
    "SELECT date, piece, compte, intitule_compte, libelle_piece,
            COALESCE(debit, 0) AS debit, COALESCE(credit, 0) AS credit
     FROM comptes_syscohada8
     WHERE type_journal = :type_journal
       AND YEAR(date) = :annee
       AND date IS NOT NULL
       AND date IS NOT NULL
       AND COALESCE(CAST(piece AS CHAR), '') NOT IN ('', '0', '00')
     ORDER BY date DESC, piece DESC, CASE WHEN COALESCE(debit, 0) <> 0 THEN 0 ELSE 1 END ASC, id ASC"
);
$requeteEcritures->execute([':type_journal' => $id, ':annee' => $annee]);
$ecritures = $requeteEcritures->fetchAll(PDO::FETCH_ASSOC);

?>










<!-- Language: HTML & CSS -->
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Journal des achats</title>
<link rel="stylesheet" href="chelsea1.css">
<link rel="stylesheet" href="journal-ui.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">

<?php require __DIR__ . '/menu_principal.php'; ?>

<div class="oiseau6">Journal des achats</div>

<div class="java3">
<div class="java4">
<a href="java1.html">
<div class="java8">

</div></a>
<div class="java9">

</div>
<div class="oiseau1">

</div>

<div class="oiseau2">

</div>
<div class="oiseau3">

</div>
<div class="oiseau4">

</div>


</div>


<div class="document1">
    <div class="journal-action-links">
            <a href="journal4.php?annee=<?php echo $annee; ?>">Retour aux journaux</a>
            <a href="mois_achat.php?annee=<?php echo $annee; ?>">Trier par mois</a>
    </div>
    <div class="tableau8">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Pièce</th>
                    <th>Compte</th>
                    <th>Intitulé du compte</th>
                    <th>Libellé</th>
                    <th>Débit</th>
                    <th>Crédit</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($ecritures as $ecriture): ?>
                    <tr>
                        <td><?php echo htmlspecialchars((string) $ecriture['date'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $ecriture['piece'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $ecriture['compte'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $ecriture['intitule_compte'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) $ecriture['libelle_piece'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo montantDebitCreditAffichage($ecriture['debit']); ?></td>
                        <td><?php echo montantDebitCreditAffichage($ecriture['credit']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

 

</div>






</div>














</div>
 







</div>
 
</body>
</html>
