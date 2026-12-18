<?php
// Suppression par l'utilisateur de son propre compte (ligne de utilisateurs_application).
// Les écritures comptables et le journal d'audit sont conservés : seul l'accès est supprimé.
require_once __DIR__ . '/auth_guard.php';

function echapperSuppression($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

$erreur = '';
$utilisateurId = (int) ($_SESSION['utilisateur_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    exigerCsrfPost();

    try {
        $tentatives = $_SESSION['tentatives_suppression'] ?? ['count' => 0, 'debut' => time()];
        if (time() - (int) $tentatives['debut'] > 900) {
            $tentatives = ['count' => 0, 'debut' => time()];
        }
        if ((int) $tentatives['count'] >= 5) {
            throw new RuntimeException('Trop de tentatives. Attendez 15 minutes avant de réessayer.');
        }

        if (($_POST['confirmation'] ?? '') !== 'SUPPRIMER') {
            throw new RuntimeException('Tapez SUPPRIMER en majuscules pour confirmer.');
        }

        $pdo = auditConnexionBase();
        $recherche = $pdo->prepare('SELECT id, nom, email, mot_de_passe FROM utilisateurs_application WHERE id = :id LIMIT 1');
        $recherche->execute([':id' => $utilisateurId]);
        $utilisateur = $recherche->fetch();
        if (!$utilisateur) {
            throw new RuntimeException('Compte introuvable : il a peut-être déjà été supprimé.');
        }

        if (!password_verify((string) ($_POST['mot_de_passe'] ?? ''), (string) $utilisateur['mot_de_passe'])) {
            $tentatives['count'] = (int) $tentatives['count'] + 1;
            $_SESSION['tentatives_suppression'] = $tentatives;
            auditerEvenement($pdo, 'SUPPRESSION_COMPTE_ECHEC', 'Suppression du compte refusée (mot de passe incorrect)');
            throw new RuntimeException('Mot de passe incorrect.');
        }

        // Traçabilité avant de supprimer (la session porte encore l'identité).
        auditerEvenement($pdo, 'SUPPRESSION_COMPTE', 'Suppression de son propre compte (' . $utilisateur['email'] . ')');
        $pdo->prepare('DELETE FROM utilisateurs_application WHERE id = :id')->execute([':id' => $utilisateurId]);

        $_SESSION = [];
        $params = session_get_cookie_params();
        if (ini_get('session.use_cookies')) {
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
        header('Location: index.php?compte_supprime=1');
        exit;
    } catch (PDOException $exception) {
        error_log('Suppression du compte : ' . $exception->getMessage());
        $erreur = 'La suppression a échoué (base de données). Réessayez plus tard.';
    } catch (RuntimeException $exception) {
        $erreur = $exception->getMessage();
    }
}

$csrf = $_SESSION['csrf_auth'] ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Supprimer mon compte</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px; background: #e9e9e9; color: #222; font-family: Arial, Helvetica, sans-serif; }
        .carte { width: min(100%, 460px); padding: 26px; border: 1px solid #d2d2d2; border-radius: 8px; background: #fff; box-shadow: 0 8px 24px #0000001a; }
        h1 { margin: 0 0 10px; color: #8a1f1f; font-size: 22px; }
        p { margin: 0 0 14px; line-height: 1.5; color: #444; }
        ul { margin: 0 0 16px; padding-left: 20px; color: #444; line-height: 1.5; }
        .message { padding: 11px 13px; border: 1px solid #d0b1b1; border-radius: 6px; background: #f7eaea; color: #762323; font-size: 14px; }
        form { display: grid; gap: 13px; }
        label { display: grid; gap: 6px; font-size: 14px; font-weight: 600; color: #414141; }
        input { width: 100%; min-height: 42px; padding: 9px 11px; border: 1px solid #c6c6c6; border-radius: 6px; font: inherit; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 4px; }
        .danger, .annuler { min-height: 42px; display: inline-flex; align-items: center; padding: 8px 14px; border-radius: 6px; font: inherit; font-weight: 700; text-decoration: none; cursor: pointer; }
        .danger { border: 1px solid #8a1f1f; background: #a12a2a; color: #fff; }
        .danger:hover { background: #8a1f1f; }
        .annuler { border: 1px solid #aaa; background: #fff; color: #333; }
    </style>
</head>
<body>
<main class="carte">
    <h1>Supprimer mon compte</h1>
    <p>Compte : <strong><?php echo echapperSuppression($_SESSION['utilisateur_nom'] ?? ''); ?></strong></p>
    <ul>
        <li>Votre compte utilisateur sera définitivement supprimé : vous ne pourrez plus vous connecter avec.</li>
        <li>Les écritures comptables, factures et le journal d’audit sont conservés.</li>
    </ul>
    <?php if ($erreur !== ''): ?>
        <p class="message" role="alert"><?php echo echapperSuppression($erreur); ?></p>
    <?php endif; ?>
    <form method="post" action="supprimer_compte.php" onsubmit="return confirm('Supprimer définitivement votre compte ?');">
        <input type="hidden" name="csrf_token" value="<?php echo echapperSuppression($csrf); ?>">
        <label>Votre mot de passe
            <input type="password" name="mot_de_passe" autocomplete="current-password" required>
        </label>
        <label>Tapez SUPPRIMER pour confirmer
            <input type="text" name="confirmation" autocomplete="off" pattern="SUPPRIMER" required>
        </label>
        <div class="actions">
            <button class="danger" type="submit">Supprimer définitivement</button>
            <a class="annuler" href="tableau.php">Annuler</a>
        </div>
    </form>
</main>
</body>
</html>
