<?php
// Paramètres → Utilisateurs : création et suppression des comptes d'accès à l'application.
require_once __DIR__ . '/auth_guard.php';

function echapperUtilisateur($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

$utilisateurConnecte = (int) ($_SESSION['utilisateur_id'] ?? 0);
$utilisateurs = [];
$erreurBase = '';

try {
    $pdo = new PdoAudite(
        'mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4',
        BDD_UTILISATEUR,
        BDD_MOT_DE_PASSE,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        exigerCsrfPost();
        $action = (string) ($_POST['action'] ?? '');
        $message = ['type' => 'erreur', 'texte' => 'Action inconnue.'];

        if ($action === 'creer') {
            $nom = trim((string) ($_POST['nom'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $motDePasse = (string) ($_POST['mot_de_passe'] ?? '');
            $confirmation = (string) ($_POST['confirmation'] ?? '');

            if ($nom === '' || mb_strlen($nom) > 100) {
                $message['texte'] = 'Le nom est obligatoire (100 caractères au plus).';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
                $message['texte'] = 'Saisissez une adresse e-mail valide.';
            } elseif (strlen($motDePasse) < 10 || strlen($motDePasse) > 72) {
                $message['texte'] = 'Le mot de passe doit contenir de 10 à 72 caractères.';
            } elseif ($motDePasse !== $confirmation) {
                $message['texte'] = 'La confirmation du mot de passe ne correspond pas.';
            } else {
                try {
                    $ajout = $pdo->prepare('INSERT INTO utilisateurs_application (nom, email, mot_de_passe) VALUES (:nom, :email, :mot_de_passe)');
                    $ajout->execute([
                        ':nom' => $nom,
                        ':email' => $email,
                        ':mot_de_passe' => password_hash($motDePasse, PASSWORD_DEFAULT),
                    ]);
                    $message = ['type' => 'succes', 'texte' => 'Le compte de ' . $nom . ' est créé. Communiquez-lui son mot de passe de façon sûre.'];
                } catch (PDOException $exception) {
                    $message['texte'] = $exception->getCode() === '23000'
                        ? 'Cette adresse e-mail est déjà utilisée par un autre compte.'
                        : 'Le compte n’a pas pu être créé.';
                }
            }
        } elseif ($action === 'supprimer') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                $message['texte'] = 'Utilisateur introuvable.';
            } elseif ($id === $utilisateurConnecte) {
                $message['texte'] = 'Vous ne pouvez pas supprimer votre propre compte.';
            } else {
                try {
                    $suppression = $pdo->prepare('DELETE FROM utilisateurs_application WHERE id = :id');
                    $suppression->execute([':id' => $id]);
                    $message = $suppression->rowCount() > 0
                        ? ['type' => 'succes', 'texte' => 'Le compte est supprimé.']
                        : ['type' => 'erreur', 'texte' => 'Utilisateur introuvable.'];
                } catch (PDOException $exception) {
                    $message['texte'] = 'Ce compte est lié à des données (clôtures, audit) et ne peut pas être supprimé.';
                }
            }
        }

        $_SESSION['flash_utilisateurs'] = $message;
        header('Location: gestion_utilisateurs.php', true, 303);
        exit;
    }

    $utilisateurs = $pdo->query('SELECT id, nom, email, created_at FROM utilisateurs_application ORDER BY nom, id')->fetchAll();
} catch (Throwable $exception) {
    error_log('Gestion des utilisateurs : ' . $exception->getMessage());
    $erreurBase = 'Impossible de lire la liste des utilisateurs. Vérifiez que la base est démarrée.';
}

$flash = $_SESSION['flash_utilisateurs'] ?? null;
unset($_SESSION['flash_utilisateurs']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Utilisateurs</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        body { margin: 0; background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
        .ut-layout { width: min(1100px, calc(100% - 32px)); margin: 28px auto 56px; display: grid; gap: 18px; }
        .ut-panel { padding: 22px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
        .ut-panel h1, .ut-panel h2 { margin: 0 0 14px; }
        .ut-panel h2 { font-size: 18px; }
        .ut-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 16px; }
        .ut-form label { display: grid; gap: 5px; font-weight: 600; font-size: 14px; }
        .ut-form input { min-height: 38px; padding: 6px 9px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
        .ut-form small { color: #666; font-weight: 400; }
        .ut-actions { grid-column: 1 / -1; }
        .ut-bouton { min-height: 38px; padding: 6px 16px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font-weight: 700; cursor: pointer; }
        .ut-bouton:hover { background: #d9690b; }
        .ut-supprimer { min-height: 32px; padding: 4px 12px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font-weight: 600; cursor: pointer; }
        .ut-supprimer:hover { background: #fdf0e3; }
        .ut-message { margin: 0; padding: 10px 12px; border-radius: 5px; }
        .ut-message.erreur { border: 1px solid #d8b1b1; background: #f8eaea; color: #702020; }
        .ut-message.succes { border: 1px solid #b6d3b6; background: #ecf6ec; color: #1f5a1f; }
        .ut-table-wrap { overflow-x: auto; }
        .ut-table { width: 100%; border-collapse: collapse; background: #fff; }
        .ut-table th, .ut-table td { padding: 8px 10px; border: 1px solid #d4d4d4; text-align: left; }
        .ut-table th { background: #d8d8d8; }
        .ut-moi { color: #666; font-style: italic; }
        @media (max-width: 700px) {
            .ut-layout { width: calc(100% - 20px); margin-top: 16px; }
            .ut-form { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <main class="ut-layout">
        <section class="ut-panel">
            <h1>Utilisateurs</h1>
            <?php if ($erreurBase !== ''): ?>
                <p class="ut-message erreur" role="alert"><?php echo echapperUtilisateur($erreurBase); ?></p>
            <?php endif; ?>
            <?php if (is_array($flash)): ?>
                <p class="ut-message <?php echo $flash['type'] === 'succes' ? 'succes' : 'erreur'; ?>" role="status"><?php echo echapperUtilisateur($flash['texte'] ?? ''); ?></p>
            <?php endif; ?>
        </section>

        <section class="ut-panel">
            <h2>Créer un compte</h2>
            <form class="ut-form" method="post" action="gestion_utilisateurs.php" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo echapperUtilisateur($_SESSION['csrf_auth'] ?? ''); ?>">
                <input type="hidden" name="action" value="creer">
                <label>Nom complet<input type="text" name="nom" maxlength="100" required></label>
                <label>Adresse e-mail<input type="email" name="email" maxlength="190" required></label>
                <label>Mot de passe <small>(10 à 72 caractères)</small><input type="password" name="mot_de_passe" minlength="10" maxlength="72" autocomplete="new-password" required></label>
                <label>Confirmer le mot de passe<input type="password" name="confirmation" minlength="10" maxlength="72" autocomplete="new-password" required></label>
                <div class="ut-actions"><button class="ut-bouton" type="submit">Créer le compte</button></div>
            </form>
        </section>

        <section class="ut-panel">
            <h2>Comptes existants (<?php echo count($utilisateurs); ?>)</h2>
            <div class="ut-table-wrap">
                <table class="ut-table">
                    <thead><tr><th>Nom</th><th>Adresse e-mail</th><th>Créé le</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($utilisateurs as $utilisateur): ?>
                        <tr>
                            <td><?php echo echapperUtilisateur($utilisateur['nom']); ?></td>
                            <td><?php echo echapperUtilisateur($utilisateur['email']); ?></td>
                            <td><?php echo echapperUtilisateur($utilisateur['created_at'] ? date('d/m/Y', strtotime((string) $utilisateur['created_at'])) : ''); ?></td>
                            <td>
                                <?php if ((int) $utilisateur['id'] === $utilisateurConnecte): ?>
                                    <span class="ut-moi">Vous</span>
                                <?php else: ?>
                                    <form method="post" action="gestion_utilisateurs.php" onsubmit="return confirm('Supprimer ce compte ?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo echapperUtilisateur($_SESSION['csrf_auth'] ?? ''); ?>">
                                        <input type="hidden" name="action" value="supprimer">
                                        <input type="hidden" name="id" value="<?php echo (int) $utilisateur['id']; ?>">
                                        <button class="ut-supprimer" type="submit">Supprimer</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</div>
</body>
</html>
