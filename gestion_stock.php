<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

// Gestion simple de stock : articles, entrées / sorties, seuil d'alerte.
// Le stock d'un article est toujours égal à la somme de ses mouvements (le stock initial est un mouvement d'entrée).

function stockEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function stockMontant($valeur): string
{
    $valeur = (float) $valeur;
    return number_format($valeur, floor($valeur) == $valeur ? 0 : 2, ',', ' ');
}

// Après chaque enregistrement, on recharge la page (un F5 ne renvoie pas le formulaire).
function stockRediriger(string $succes, string $erreur): void
{
    $_SESSION['stock_flash'] = ['succes' => $succes, 'erreur' => $erreur];
    header('Location: gestion_stock.php', true, 303);
    exit;
}

// Nombre entier positif ou nul saisi (espaces tolérés), sinon null. Une saisie vide vaut $defaut.
function stockEntierSaisi($valeur, ?int $defaut = null): ?int
{
    $texte = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim((string) $valeur));
    if ($texte === '') {
        return $defaut;
    }
    return preg_match('/^\d{1,9}$/', $texte) ? (int) $texte : null;
}

function stockTableExiste(PDO $pdo, string $table): bool
{
    $requete = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
    $requete->execute([':table' => $table]);
    return (bool) $requete->fetchColumn();
}

$succes = '';
$erreur = '';
if (!empty($_SESSION['stock_flash']) && is_array($_SESSION['stock_flash'])) {
    $succes = (string) ($_SESSION['stock_flash']['succes'] ?? '');
    $erreur = (string) ($_SESSION['stock_flash']['erreur'] ?? '');
    unset($_SESSION['stock_flash']);
}

$articles = [];
$incoherents = [];

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_articles (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        nom VARCHAR(150) NOT NULL,
        reference VARCHAR(80) NULL,
        categorie VARCHAR(80) NULL,
        quantite INT NOT NULL DEFAULT 0,
        seuil_min INT NOT NULL DEFAULT 0,
        prix_unitaire DECIMAL(12,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_stock_reference (reference)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_mouvements (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        article_id INT UNSIGNED NOT NULL,
        type ENUM('entree','sortie') NOT NULL,
        quantite INT NOT NULL,
        motif VARCHAR(200) NOT NULL DEFAULT '',
        date_mouvement DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_stock_mouvement_article (article_id),
        CONSTRAINT fk_stock_mouvement_article FOREIGN KEY (article_id) REFERENCES stock_articles(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $documentsExistent = stockTableExiste($pdo, 'documents_commerciaux_lignes');

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'ajouter_article') {
            $nom = trim((string) ($_POST['nom'] ?? ''));
            $reference = trim((string) ($_POST['reference'] ?? ''));
            $categorie = trim((string) ($_POST['categorie'] ?? ''));
            $quantite = stockEntierSaisi($_POST['quantite'] ?? '', 0);
            $seuil = stockEntierSaisi($_POST['seuil_min'] ?? '', 0);
            $prixSaisi = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim((string) ($_POST['prix_unitaire'] ?? '')));
            $prixSaisi = $prixSaisi === '' ? '0' : $prixSaisi;

            if ($nom === '') {
                stockRediriger('', 'Le nom de l’article est obligatoire.');
            }
            if (mb_strlen($nom) > 150 || mb_strlen($reference) > 80 || mb_strlen($categorie) > 80) {
                stockRediriger('', 'Texte trop long : 150 caractères au plus pour le nom, 80 pour la référence et la catégorie.');
            }
            if ($quantite === null || $seuil === null) {
                stockRediriger('', 'La quantité initiale et le seuil doivent être des nombres entiers positifs ou nuls.');
            }
            if (!is_numeric($prixSaisi) || (float) $prixSaisi < 0 || (float) $prixSaisi >= 10000000000) {
                stockRediriger('', 'Le prix unitaire doit être un nombre positif ou nul.');
            }
            if ($reference !== '') {
                $doublon = $pdo->prepare('SELECT nom FROM stock_articles WHERE reference = :reference LIMIT 1');
                $doublon->execute([':reference' => $reference]);
                $existant = $doublon->fetchColumn();
                if ($existant !== false) {
                    stockRediriger('', 'La référence « ' . $reference . ' » est déjà utilisée par l’article « ' . $existant . ' ».');
                }
            }

            try {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO stock_articles (nom, reference, categorie, quantite, seuil_min, prix_unitaire)
                               VALUES (:nom, :reference, :categorie, :quantite, :seuil, :prix)')
                    ->execute([
                        ':nom' => $nom,
                        ':reference' => $reference !== '' ? $reference : null,
                        ':categorie' => $categorie !== '' ? $categorie : null,
                        ':quantite' => $quantite,
                        ':seuil' => $seuil,
                        ':prix' => number_format(round((float) $prixSaisi, 2), 2, '.', ''),
                    ]);
                // Le stock initial est enregistré comme une entrée : l'historique explique tout le stock.
                if ($quantite > 0) {
                    $pdo->prepare("INSERT INTO stock_mouvements (article_id, type, quantite, motif) VALUES (:article, 'entree', :quantite, 'Stock initial')")
                        ->execute([':article' => (int) $pdo->lastInsertId(), ':quantite' => $quantite]);
                }
                $pdo->commit();
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($exception->getCode() === '23000') {
                    // Référence créée entre-temps par un autre utilisateur.
                    stockRediriger('', 'La référence « ' . $reference . ' » est déjà utilisée par un autre article.');
                }
                throw $exception;
            }
            stockRediriger('Article « ' . $nom . ' » ajouté' . ($quantite > 0 ? ' avec un stock initial de ' . $quantite . '.' : '.'), '');
        }

        if ($action === 'mouvement') {
            $articleId = (int) ($_POST['article_id'] ?? 0);
            $type = (string) ($_POST['type_mouvement'] ?? '');
            $quantite = stockEntierSaisi($_POST['quantite_mouvement'] ?? '');
            $motif = mb_substr(trim((string) ($_POST['motif'] ?? '')), 0, 200);

            if (!in_array($type, ['entree', 'sortie'], true)) {
                stockRediriger('', 'Type de mouvement invalide : choisissez Entrée ou Sortie.');
            }
            if ($articleId <= 0 || $quantite === null || $quantite <= 0) {
                stockRediriger('', 'Sélectionnez un article et une quantité entière supérieure à zéro.');
            }

            $pdo->beginTransaction();
            // Verrouillage de l'article : deux mouvements simultanés ne peuvent pas s'écraser.
            $verrou = $pdo->prepare('SELECT nom, quantite FROM stock_articles WHERE id = :id FOR UPDATE');
            $verrou->execute([':id' => $articleId]);
            $article = $verrou->fetch();
            if (!$article) {
                $pdo->rollBack();
                stockRediriger('', 'Article introuvable.');
            }
            $stockActuel = (int) $article['quantite'];
            if ($type === 'sortie' && $quantite > $stockActuel) {
                $pdo->rollBack();
                stockRediriger('', 'Sortie refusée : il ne reste que ' . $stockActuel . ' « ' . $article['nom'] . ' » en stock (demandé : ' . $quantite . ').');
            }
            $pdo->prepare('UPDATE stock_articles SET quantite = quantite ' . ($type === 'sortie' ? '-' : '+') . ' :quantite WHERE id = :id')
                ->execute([':quantite' => $quantite, ':id' => $articleId]);
            $pdo->prepare('INSERT INTO stock_mouvements (article_id, type, quantite, motif) VALUES (:article, :type, :quantite, :motif)')
                ->execute([':article' => $articleId, ':type' => $type, ':quantite' => $quantite, ':motif' => $motif !== '' ? $motif : 'Mouvement manuel']);
            $pdo->commit();

            $nouveauStock = $type === 'sortie' ? $stockActuel - $quantite : $stockActuel + $quantite;
            stockRediriger(($type === 'sortie' ? 'Sortie' : 'Entrée') . ' de ' . $quantite . ' « ' . $article['nom'] . ' » enregistrée : stock ' . $nouveauStock . '.', '');
        }

        if ($action === 'supprimer_article') {
            $articleId = (int) ($_POST['article_id'] ?? 0);
            $pdo->beginTransaction();
            $verrou = $pdo->prepare('SELECT nom FROM stock_articles WHERE id = :id FOR UPDATE');
            $verrou->execute([':id' => $articleId]);
            $nom = $verrou->fetchColumn();
            if ($nom === false) {
                $pdo->rollBack();
                stockRediriger('', 'Article introuvable.');
            }
            // Un article utilisé dans un document validé (devis, facture, bon) ne peut pas être supprimé.
            // S'il n'est que dans des brouillons, ces lignes gardent leur désignation mais perdent le lien avec le stock.
            if ($documentsExistent) {
                $utilise = $pdo->prepare("SELECT COUNT(*) FROM documents_commerciaux_lignes l
                    JOIN documents_commerciaux d ON d.id = l.document_id
                    WHERE l.article_id = :id AND d.statut <> 'brouillon'");
                $utilise->execute([':id' => $articleId]);
                $nombreLignes = (int) $utilise->fetchColumn();
                if ($nombreLignes > 0) {
                    $pdo->rollBack();
                    stockRediriger('', 'Suppression refusée : « ' . $nom . ' » figure dans ' . $nombreLignes . ' ligne(s) de devis, factures ou bons validés (Facturation).');
                }
                $pdo->prepare('UPDATE documents_commerciaux_lignes SET article_id = NULL WHERE article_id = :id')->execute([':id' => $articleId]);
            }
            $mouvements = $pdo->prepare('DELETE FROM stock_mouvements WHERE article_id = :id');
            $mouvements->execute([':id' => $articleId]);
            $pdo->prepare('DELETE FROM stock_articles WHERE id = :id')->execute([':id' => $articleId]);
            $pdo->commit();
            stockRediriger('Article « ' . $nom . ' » supprimé avec ses ' . $mouvements->rowCount() . ' mouvement(s).', '');
        }

        stockRediriger('', 'Action inconnue.');
    }

    $sqlArticles = "SELECT a.*,
            (SELECT COUNT(*) FROM stock_mouvements m WHERE m.article_id = a.id) AS nb_mouvements,
            (SELECT COALESCE(SUM(CASE WHEN m.type = 'entree' THEN m.quantite ELSE -m.quantite END), 0)
               FROM stock_mouvements m WHERE m.article_id = a.id) AS somme_mouvements, "
        . ($documentsExistent
            ? "(SELECT COUNT(*) FROM documents_commerciaux_lignes l JOIN documents_commerciaux d ON d.id = l.document_id
                 WHERE l.article_id = a.id AND d.statut <> 'brouillon') AS nb_documents,
               (SELECT COUNT(*) FROM documents_commerciaux_lignes l JOIN documents_commerciaux d ON d.id = l.document_id
                 WHERE l.article_id = a.id AND d.statut = 'brouillon') AS nb_brouillons"
            : '0 AS nb_documents, 0 AS nb_brouillons') . '
        FROM stock_articles a ORDER BY a.nom ASC, a.id ASC';
    $articles = $pdo->query($sqlArticles)->fetchAll();
    foreach ($articles as $article) {
        if ((int) $article['quantite'] !== (int) $article['somme_mouvements']) {
            $incoherents[] = $article['nom'];
        }
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Gestion de stock : ' . $exception->getMessage());
    $erreur = 'Opération impossible : la base de données n’a pas pu être lue ou mise à jour. Réessayez.';
    $articles = [];
}

$jetonCsrf = (string) ($_SESSION['csrf_auth'] ?? '');
$valeurTotale = 0.0;
$sousSeuil = 0;
foreach ($articles as $article) {
    $valeurTotale += (int) $article['quantite'] * (float) $article['prix_unitaire'];
    if ((int) $article['quantite'] <= (int) $article['seuil_min']) {
        $sousSeuil++;
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestion des stocks</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #eef0f3; color: #2b2f36; }
        .stock-zone { display: flex; min-height: calc(100vh - 38px); }
        .stock-sidebar { width: 60px; min-width: 60px; }
        .stock-contenu { flex: 1; min-width: 0; padding: 20px; }
        .carte { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; box-shadow: 0 2px 8px rgba(20, 30, 50, .06); padding: 18px; margin-bottom: 18px; }
        .carte h1 { margin: 0 0 6px; font-size: 20px; }
        .carte h2 { margin: 0 0 12px; font-size: 15px; }
        .carte p.aide { margin: 0 0 14px; color: #5b6370; font-size: 13px; }
        .message { margin: 0 0 14px; padding: 10px 12px; border-radius: 6px; border: 1px solid; font-size: 13px; }
        .message.succes { background: #e9f7ee; border-color: #a7d6b0; color: #1e5d32; }
        .message.erreur { background: #fdeceb; border-color: #f2c4c0; color: #8f241d; }
        .message.info { background: #fff7ec; border-color: #f2d2a8; color: #7a4a10; }
        .grille { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .formulaire { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .formulaire label { display: grid; gap: 5px; font-size: 12px; font-weight: 700; color: #4a515c; }
        .formulaire input, .formulaire select { min-height: 36px; box-sizing: border-box; border: 1px solid #cfd5dd; border-radius: 6px; padding: 6px 10px; font-size: 14px; width: 100%; }
        .formulaire .large { grid-column: 1 / -1; }
        .btn { min-height: 36px; border: 1px solid transparent; border-radius: 6px; padding: 0 16px; font-weight: 700; font-size: 14px; cursor: pointer; }
        .btn.principal { background: #f28c1b; color: #fff; }
        .btn.danger { background: #fff; color: #b3261e; border-color: #f2c4c0; }
        .btn:disabled { opacity: .45; cursor: not-allowed; }
        .btn:hover:not(:disabled) { filter: brightness(1.06); }
        .tuiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .tuile { background: #fff; border: 1px solid #dfe3e8; border-radius: 8px; padding: 12px 14px; }
        .tuile span { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #6b7380; margin-bottom: 4px; }
        .tuile strong { font-size: 17px; }
        .tableau { overflow-x: auto; }
        table.stock { width: 100%; border-collapse: collapse; font-size: 13px; }
        table.stock th, table.stock td { padding: 7px 8px; border-bottom: 1px solid #eceff3; text-align: left; vertical-align: middle; }
        table.stock th { background: #f3f5f8; color: #4a515c; font-size: 11px; text-transform: uppercase; letter-spacing: .3px; }
        table.stock .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        table.stock form { margin: 0; }
        .alerte { color: #b3261e; font-weight: 700; }
        .correct { color: #1f7a3d; font-weight: 700; }
        .legende { font-size: 12px; color: #5b6370; margin-top: 10px; }
        @media (max-width: 900px) {
            .stock-zone { display: block; }
            .stock-sidebar { display: none; }
            .stock-contenu { padding: 10px; }
            .grille, .formulaire { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Gestion des stocks</div>

    <div class="java3 stock-zone">
        <aside class="java4 stock-sidebar" aria-hidden="true">
            <a href="java1.html"><div class="java8"></div></a>
            <div class="java9"></div>
            <div class="oiseau1"></div>
            <div class="oiseau2"></div>
            <div class="oiseau3"></div>
            <div class="oiseau4"></div>
        </aside>

        <main class="stock-contenu">
            <section class="carte">
                <h1>Gestion des stocks</h1>
                <p class="aide">Articles, entrées et sorties de stock. Le stock ne peut pas devenir négatif. Les factures et bons de livraison validés dans la Facturation mettent aussi le stock à jour.</p>
                <?php if ($erreur !== ''): ?><div class="message erreur" role="alert"><?php echo stockEchapper($erreur); ?></div><?php endif; ?>
                <?php if ($succes !== ''): ?><div class="message succes" role="status"><?php echo stockEchapper($succes); ?></div><?php endif; ?>
                <?php if ($incoherents !== []): ?>
                    <div class="message info">Stock différent de l’historique des mouvements pour : <?php echo stockEchapper(implode(', ', $incoherents)); ?>. Ces articles ont été créés avant la correction : leur stock initial n’a pas été enregistré comme mouvement.</div>
                <?php endif; ?>

                <div class="grille">
                    <form method="post" action="gestion_stock.php" class="formulaire">
                        <input type="hidden" name="csrf_token" value="<?php echo stockEchapper($jetonCsrf); ?>">
                        <input type="hidden" name="action" value="ajouter_article">
                        <h2 class="large">Ajouter un article</h2>
                        <label class="large">Nom
                            <input type="text" name="nom" maxlength="150" required>
                        </label>
                        <label>Référence (unique)
                            <input type="text" name="reference" maxlength="80">
                        </label>
                        <label>Catégorie
                            <input type="text" name="categorie" maxlength="80">
                        </label>
                        <label>Quantité initiale
                            <input type="number" name="quantite" min="0" step="1" value="0">
                        </label>
                        <label>Seuil d’alerte
                            <input type="number" name="seuil_min" min="0" step="1" value="0">
                        </label>
                        <label>Prix unitaire
                            <input type="number" name="prix_unitaire" min="0" step="0.01" value="0">
                        </label>
                        <div class="large"><button type="submit" class="btn principal">Enregistrer l’article</button></div>
                    </form>

                    <form method="post" action="gestion_stock.php" class="formulaire">
                        <input type="hidden" name="csrf_token" value="<?php echo stockEchapper($jetonCsrf); ?>">
                        <input type="hidden" name="action" value="mouvement">
                        <h2 class="large">Entrée ou sortie de stock</h2>
                        <label class="large">Article
                            <select name="article_id" required>
                                <option value="">Choisir un article</option>
                                <?php foreach ($articles as $article): ?>
                                    <option value="<?php echo (int) $article['id']; ?>"><?php echo stockEchapper($article['nom'] . ' (' . ($article['reference'] ?: 'sans réf.') . ') — stock ' . (int) $article['quantite']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Type
                            <select name="type_mouvement" required>
                                <option value="entree">Entrée</option>
                                <option value="sortie">Sortie</option>
                            </select>
                        </label>
                        <label>Quantité
                            <input type="number" name="quantite_mouvement" min="1" step="1" value="1" required>
                        </label>
                        <label class="large">Motif
                            <input type="text" name="motif" maxlength="200" placeholder="Ex. achat, vente, retour, casse…">
                        </label>
                        <div class="large"><button type="submit" class="btn principal">Enregistrer le mouvement</button></div>
                    </form>
                </div>
            </section>

            <div class="tuiles">
                <div class="tuile"><span>Articles</span><strong><?php echo count($articles); ?></strong></div>
                <div class="tuile"><span>Valeur du stock</span><strong><?php echo stockMontant($valeurTotale); ?></strong></div>
                <div class="tuile"><span>Au seuil d’alerte ou en dessous</span><strong class="<?php echo $sousSeuil > 0 ? 'alerte' : 'correct'; ?>"><?php echo $sousSeuil; ?></strong></div>
            </div>

            <section class="carte">
                <h2>Articles en stock</h2>
                <?php if ($articles === []): ?>
                    <div class="message info">Aucun article.</div>
                <?php else: ?>
                    <div class="tableau">
                        <table class="stock">
                            <thead>
                                <tr>
                                    <th>Article</th><th>Référence</th><th>Catégorie</th>
                                    <th class="num">Stock</th><th class="num">Seuil</th><th class="num">Prix unitaire</th><th class="num">Valeur</th>
                                    <th>État</th><th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($articles as $article): ?>
                                    <?php
                                    $stock = (int) $article['quantite'];
                                    $alerte = $stock <= (int) $article['seuil_min'];
                                    $nbDocuments = (int) $article['nb_documents'];
                                    $nbMouvements = (int) $article['nb_mouvements'];
                                    $nbBrouillons = (int) $article['nb_brouillons'];
                                    $confirmation = 'Supprimer « ' . $article['nom'] . ' »' . ($nbMouvements > 0 ? ' et ses ' . $nbMouvements . ' mouvement(s) de stock' : '') . ' ?'
                                        . ($nbBrouillons > 0 ? ' Il figure dans ' . $nbBrouillons . ' ligne(s) de brouillons : elles garderont leur désignation, sans lien avec le stock.' : '')
                                        . ' Cette action est définitive.';
                                    ?>
                                    <tr>
                                        <td><?php echo stockEchapper($article['nom']); ?></td>
                                        <td><?php echo stockEchapper($article['reference'] ?: '—'); ?></td>
                                        <td><?php echo stockEchapper($article['categorie'] ?: '—'); ?></td>
                                        <td class="num <?php echo $alerte ? 'alerte' : 'correct'; ?>"><?php echo $stock; ?></td>
                                        <td class="num"><?php echo (int) $article['seuil_min']; ?></td>
                                        <td class="num"><?php echo stockMontant($article['prix_unitaire']); ?></td>
                                        <td class="num"><?php echo stockMontant($stock * (float) $article['prix_unitaire']); ?></td>
                                        <td class="<?php echo $alerte ? 'alerte' : 'correct'; ?>"><?php echo $alerte ? 'À réapprovisionner' : 'OK'; ?></td>
                                        <td>
                                            <form method="post" action="gestion_stock.php" onsubmit="return confirm(this.dataset.message);" data-message="<?php echo stockEchapper($confirmation); ?>">
                                                <input type="hidden" name="csrf_token" value="<?php echo stockEchapper($jetonCsrf); ?>">
                                                <input type="hidden" name="action" value="supprimer_article">
                                                <input type="hidden" name="article_id" value="<?php echo (int) $article['id']; ?>">
                                                <button type="submit" class="btn danger"<?php echo $nbDocuments > 0 ? ' disabled title="Utilisé dans ' . $nbDocuments . ' ligne(s) de documents validés de la Facturation : suppression impossible."' : ''; ?>>Supprimer</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="legende">Un article utilisé dans un devis, une facture ou un bon validé ne peut pas être supprimé (dans un brouillon, oui). Supprimer un article efface aussi son historique de mouvements.</p>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>
</body>
</html>
