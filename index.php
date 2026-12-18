<?php
require_once __DIR__ . '/config_bdd.php';
require_once __DIR__ . '/securite_http.php';
require_once __DIR__ . '/session_app.php';
// La page contient un jeton de formulaire lié à la session : jamais de mise en cache.
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
require_once __DIR__ . '/url_crypto.php';
normaliserParametresGetChiffres();

$pdo = null;
$inscriptionOuverte = false;
$premierCompte = false;
$erreur = '';
$succes = '';
$activeTab = 'connexion';

if (!isset($_SESSION['csrf_auth'])) {
    $_SESSION['csrf_auth'] = bin2hex(random_bytes(32));
}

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
    $pdo->exec("CREATE TABLE IF NOT EXISTS utilisateurs_application (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        nom VARCHAR(100) NOT NULL,
        email VARCHAR(190) NOT NULL,
        mot_de_passe VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_utilisateurs_application_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_login_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        scope ENUM('account', 'ip') NOT NULL,
        scope_hash CHAR(64) NOT NULL,
        attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_auth_login_scope_time (scope, scope_hash, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Inscription ouverte depuis la page de connexion.
    $inscriptionOuverte = true;
    $premierCompte = (int) $pdo->query('SELECT COUNT(*) FROM utilisateurs_application')->fetchColumn() === 0;

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $activeTab = (($_POST['action'] ?? '') === 'inscription') ? 'inscription' : 'connexion';
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf_auth'], $csrf)) {
            throw new RuntimeException('Le formulaire a expiré. Rechargez la page et réessayez.');
        }

        $action = $_POST['action'] ?? '';
        if ($action === 'inscription') {
            if (!$inscriptionOuverte) {
                $activeTab = 'connexion';
                throw new RuntimeException('Les inscriptions sont fermées. Demandez à un utilisateur de l’application de vous créer un compte.');
            }
            $nom = trim((string) ($_POST['nom'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $motDePasse = (string) ($_POST['mot_de_passe'] ?? '');
            $confirmation = (string) ($_POST['confirmation'] ?? '');

            if ($nom === '' || mb_strlen($nom) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || mb_strlen($email) > 190 || strlen($motDePasse) < 10 || strlen($motDePasse) > 72
                || $motDePasse !== $confirmation) {
                throw new RuntimeException('Vérifiez le nom, l’adresse e-mail et le mot de passe (10 caractères minimum, confirmation identique).');
            }

            $ajout = $pdo->prepare('INSERT INTO utilisateurs_application (nom, email, mot_de_passe) VALUES (:nom, :email, :mot_de_passe)');
            try {
                $ajout->execute([
                    ':nom' => $nom,
                    ':email' => $email,
                    ':mot_de_passe' => password_hash($motDePasse, PASSWORD_DEFAULT),
                ]);
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    throw new RuntimeException('Cette adresse e-mail est déjà inscrite. Connectez-vous ou utilisez une autre adresse.');
                }
                throw $exception;
            }

            session_regenerate_id(true);
            $_SESSION['utilisateur_id'] = (int) $pdo->lastInsertId();
            $_SESSION['utilisateur_nom'] = $nom;
            $_SESSION['csrf_auth'] = bin2hex(random_bytes(32));
            auditerEvenement($pdo, 'INSCRIPTION', 'Création du compte ' . $email . ' par inscription');
            header('Location: tableau.php');
            exit;
        }

        if ($action === 'connexion') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $motDePasse = (string) ($_POST['mot_de_passe'] ?? '');
            $identifiantsLimite = [
                'account' => hash('sha256', $email),
                'ip' => hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown')),
            ];
            $pdo->exec('DELETE FROM auth_login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
            $compterTentatives = $pdo->prepare(
                'SELECT COUNT(*) FROM auth_login_attempts
                 WHERE scope = :scope AND scope_hash = :scope_hash
                   AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
            );
            foreach ($identifiantsLimite as $scope => $scopeHash) {
                $compterTentatives->execute([':scope' => $scope, ':scope_hash' => $scopeHash]);
                if ((int) $compterTentatives->fetchColumn() >= 8) {
                    auditerEvenement($pdo, 'CONNEXION_BLOQUEE', 'Connexion refusée (trop de tentatives) pour ' . $email);
                    throw new RuntimeException('Trop de tentatives. Attendez 15 minutes avant de réessayer.');
                }
            }

            $tentatives = $_SESSION['tentatives_connexion'] ?? ['count' => 0, 'debut' => time()];
            if (time() - (int) $tentatives['debut'] > 900) {
                $tentatives = ['count' => 0, 'debut' => time()];
            }
            if ((int) $tentatives['count'] >= 8) {
                auditerEvenement($pdo, 'CONNEXION_BLOQUEE', 'Connexion refusée (trop de tentatives) pour ' . $email);
                throw new RuntimeException('Trop de tentatives. Attendez 15 minutes avant de réessayer.');
            }

            $recherche = $pdo->prepare('SELECT id, nom, mot_de_passe FROM utilisateurs_application WHERE email = :email LIMIT 1');
            $recherche->execute([':email' => $email]);
            $utilisateur = $recherche->fetch();
            if (!$utilisateur || !password_verify($motDePasse, $utilisateur['mot_de_passe'])) {
                $enregistrerTentative = $pdo->prepare(
                    'INSERT INTO auth_login_attempts (scope, scope_hash) VALUES (:scope, :scope_hash)'
                );
                foreach ($identifiantsLimite as $scope => $scopeHash) {
                    $enregistrerTentative->execute([':scope' => $scope, ':scope_hash' => $scopeHash]);
                }
                $tentatives['count'] = (int) $tentatives['count'] + 1;
                $_SESSION['tentatives_connexion'] = $tentatives;
                auditerEvenement($pdo, 'CONNEXION_ECHEC', 'Échec de connexion pour ' . $email . ($utilisateur ? ' (mot de passe incorrect)' : ' (compte inconnu)'));
                throw new RuntimeException('Adresse e-mail ou mot de passe incorrect.');
            }

            $effacerTentatives = $pdo->prepare(
                'DELETE FROM auth_login_attempts WHERE (scope = :scope_account AND scope_hash = :hash_account)
                    OR (scope = :scope_ip AND scope_hash = :hash_ip)'
            );
            $effacerTentatives->execute([
                ':scope_account' => 'account',
                ':hash_account' => $identifiantsLimite['account'],
                ':scope_ip' => 'ip',
                ':hash_ip' => $identifiantsLimite['ip'],
            ]);
            unset($_SESSION['tentatives_connexion']);
            session_regenerate_id(true);
            $_SESSION['utilisateur_id'] = (int) $utilisateur['id'];
            $_SESSION['utilisateur_nom'] = (string) $utilisateur['nom'];
            $_SESSION['csrf_auth'] = bin2hex(random_bytes(32));
            auditerEvenement($pdo, 'CONNEXION', 'Connexion réussie (' . $email . ')');
            header('Location: tableau.php');
            exit;
        }

        throw new RuntimeException('Action de formulaire inconnue.');
    }
} catch (PDOException $exception) {
    // PDOException hérite de RuntimeException : on ne montre pas le message SQL brut.
    error_log('Connexion : ' . $exception->getMessage());
    $erreur = 'Connexion à la base impossible. Vérifiez que WAMP et la base mangue4 sont démarrés.';
} catch (RuntimeException $exception) {
    $erreur = $exception->getMessage();
} catch (Throwable $exception) {
    $erreur = 'Connexion à la base impossible. Vérifiez que WAMP et la base mangue4 sont démarrés.';
}

function echapperAuth($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#686868">
    <title>Connexion | Gestion comptable</title>
    <style>
        :root { color-scheme: light; --fond: #e1e1e1; --gris: #c9c9c9; --fonce: #686868; --bord: #c7c7c7; --texte: #262626; }
        * { box-sizing: border-box; }
        body { min-height: 100vh; margin: 0; padding: 24px; display: grid; place-items: center; background: var(--fond); color: var(--texte); font-family: Arial, Helvetica, sans-serif; }
        .auth-shell { width: min(100%, 980px); min-height: 580px; display: grid; grid-template-columns: 0.92fr 1.08fr; overflow: hidden; border: 1px solid #bbb; border-radius: 12px; background: #f7f7f7; box-shadow: 0 18px 50px #00000020; }
        .auth-brand { display: flex; flex-direction: column; justify-content: space-between; padding: clamp(28px, 5vw, 52px); background: #686868; color: #fff; }
        .brand-mark { width: 54px; height: 54px; display: grid; place-items: center; border: 1px solid #ffffff70; border-radius: 12px; background: #ffffff14; font-size: 25px; font-weight: 700; }
        .auth-brand h1 { max-width: 360px; margin: 30px 0 12px; font-size: clamp(30px, 4vw, 43px); line-height: 1.08; }
        .auth-brand p { max-width: 350px; margin: 0; color: #ededed; line-height: 1.65; }
        .brand-foot { color: #e2e2e2; font-size: 13px; }
        .auth-panel { padding: clamp(26px, 5vw, 54px); display: flex; flex-direction: column; justify-content: center; }
        .auth-panel h2 { margin: 0 0 8px; color: #292929; font-size: 26px; }
        .intro { margin: 0 0 24px; color: #666; line-height: 1.5; }
        .tabs { display: grid; grid-template-columns: 1fr 1fr; gap: 5px; margin-bottom: 22px; padding: 4px; border: 1px solid #d2d2d2; border-radius: 7px; background: #e9e9e9; }
        .tab { min-height: 39px; border: 0; border-radius: 5px; background: transparent; color: #555; font-weight: 600; cursor: pointer; }
        .tab[aria-selected="true"] { background: #fff; color: #222; box-shadow: 0 1px 4px #00000018; }
        .auth-form { display: grid; gap: 15px; }
        .field { display: grid; gap: 7px; }
        .field label { color: #414141; font-size: 14px; font-weight: 600; }
        .field input { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid #c6c6c6; border-radius: 6px; background: #fff; color: #222; font: inherit; }
        .field input:focus { border-color: #686868; outline: 3px solid #68686826; }
        .submit { min-height: 45px; margin-top: 4px; border: 1px solid #555; border-radius: 6px; background: #686868; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        .submit:hover { background: #555; }
        .message { margin: 0 0 16px; padding: 11px 13px; border: 1px solid #d0b1b1; border-radius: 6px; background: #f7eaea; color: #762323; font-size: 14px; line-height: 1.45; }
        .session-card { padding: 17px; border: 1px solid #d2d2d2; border-radius: 7px; background: #eee; }
        .session-card p { margin: 0 0 14px; }
        .session-actions { display: flex; flex-wrap: wrap; gap: 10px; }
        .session-actions a, .session-actions button { min-height: 40px; display: inline-flex; align-items: center; justify-content: center; padding: 8px 13px; border: 1px solid #555; border-radius: 5px; background: #686868; color: #fff; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
        .session-actions .secondary { border-color: #aaa; background: #fff; color: #333; }
        .session-actions .danger-link { border-color: #d9a7a7; color: #8a1f1f; }
        .fine-print { margin: 18px 0 0; color: #777; font-size: 12px; line-height: 1.5; }
        [hidden] { display: none !important; }
        @media (max-width: 720px) {
            body { padding: 12px; }
            .auth-shell { min-height: 0; grid-template-columns: 1fr; }
            .auth-brand { min-height: 210px; padding: 24px; }
            .auth-brand h1 { margin: 18px 0 7px; font-size: 30px; }
            .brand-foot { margin-top: 20px; }
            .auth-panel { padding: 26px 22px; }
        }
    </style>
</head>
<body>
<main class="auth-shell">
    <section class="auth-brand" aria-label="Présentation">
        <div>
            <div class="brand-mark" aria-hidden="true">G</div>
            <h1>Votre gestion comptable, en un seul espace.</h1>
            <p>Connectez-vous pour retrouver vos journaux, états comptables, budgets et amortissements.</p>
        </div>
        <div class="brand-foot">Espace de travail sécurisé · SYSCOHADA</div>
    </section>
    <section class="auth-panel">
        <?php if ($erreur !== ''): ?>
            <p class="message" role="alert"><?php echo echapperAuth($erreur); ?></p>
        <?php endif; ?>
        <?php if (isset($_GET['connexion']) && $_GET['connexion'] === 'requise'): ?>
            <p class="message" role="status">Connectez-vous pour accéder aux pages de l’application.</p>
        <?php elseif (isset($_GET['deconnecte'])): ?>
            <p class="intro" role="status">Vous êtes déconnecté.</p>
        <?php elseif (isset($_GET['compte_supprime'])): ?>
            <p class="intro" role="status">Votre compte a été supprimé.</p>
        <?php endif; ?>
        <?php if (isset($_SESSION['utilisateur_id'])): ?>
            <h2>Bonjour, <?php echo echapperAuth($_SESSION['utilisateur_nom'] ?? ''); ?></h2>
            <p class="intro">Vous êtes déjà connecté à votre espace comptable.</p>
            <div class="session-card">
                <p>Accédez à l’application ou fermez votre session.</p>
                <div class="session-actions">
                    <a href="tableau.php">Ouvrir le tableau de bord</a>
                    <form action="deconnexion.php" method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo echapperAuth($_SESSION['csrf_auth']); ?>">
                        <button class="secondary" type="submit">Se déconnecter</button>
                    </form>
                    <a class="secondary danger-link" href="supprimer_compte.php">Supprimer mon compte</a>
                </div>
            </div>
        <?php else: ?>
            <h2>Accéder à l’application</h2>
            <?php if ($inscriptionOuverte): ?>
            <p class="intro"><?php echo !empty($premierCompte) ? 'Aucun compte n’existe encore : créez votre compte pour commencer.' : 'Connectez-vous avec votre adresse e-mail et votre mot de passe, ou créez un compte.'; ?></p>
            <div class="tabs" role="tablist" aria-label="Connexion ou inscription">
                <button class="tab" id="tab-connexion" type="button" role="tab" aria-controls="form-connexion" aria-selected="<?php echo $activeTab === 'inscription' ? 'false' : 'true'; ?>">Connexion</button>
                <button class="tab" id="tab-inscription" type="button" role="tab" aria-controls="form-inscription" aria-selected="<?php echo $activeTab === 'inscription' ? 'true' : 'false'; ?>">Inscription</button>
            </div>
            <?php else: ?>
            <p class="intro">Connectez-vous avec votre adresse e-mail et votre mot de passe.</p>
            <?php endif; ?>
            <form class="auth-form" id="form-connexion" method="post" action="index.php" role="tabpanel" aria-labelledby="tab-connexion" <?php echo $activeTab === 'inscription' ? 'hidden' : ''; ?>>
                <input type="hidden" name="csrf_token" value="<?php echo echapperAuth($_SESSION['csrf_auth']); ?>">
                <input type="hidden" name="action" value="connexion">
                <div class="field"><label for="connexion-email">Adresse e-mail</label><input id="connexion-email" type="email" name="email" autocomplete="username" required></div>
                <div class="field"><label for="connexion-password">Mot de passe</label><input id="connexion-password" type="password" name="mot_de_passe" autocomplete="current-password" required></div>
                <button class="submit" type="submit">Se connecter</button>
            </form>
            <?php if ($inscriptionOuverte): ?>
            <form class="auth-form" id="form-inscription" method="post" action="index.php" role="tabpanel" aria-labelledby="tab-inscription" <?php echo $activeTab !== 'inscription' ? 'hidden' : ''; ?>>
                <input type="hidden" name="csrf_token" value="<?php echo echapperAuth($_SESSION['csrf_auth']); ?>">
                <input type="hidden" name="action" value="inscription">
                <div class="field"><label for="inscription-nom">Nom complet</label><input id="inscription-nom" type="text" name="nom" maxlength="100" autocomplete="name" required></div>
                <div class="field"><label for="inscription-email">Adresse e-mail</label><input id="inscription-email" type="email" name="email" maxlength="190" autocomplete="email" required></div>
                <div class="field"><label for="inscription-password">Mot de passe</label><input id="inscription-password" type="password" name="mot_de_passe" minlength="10" maxlength="72" autocomplete="new-password" required><small>10 à 72 caractères.</small></div>
                <div class="field"><label for="inscription-confirmation">Confirmer le mot de passe</label><input id="inscription-confirmation" type="password" name="confirmation" minlength="10" maxlength="72" autocomplete="new-password" required></div>
                <button class="submit" type="submit">Créer mon compte</button>
            </form>
            <?php else: ?>
            <p class="fine-print">Pas encore de compte ? Demandez à un utilisateur de l’application de vous en créer un (menu Paramètres → Utilisateurs).</p>
            <?php endif; ?>
            <p class="fine-print">Les mots de passe sont enregistrés sous forme chiffrée (hachage sécurisé) et ne sont jamais conservés en clair.</p>
        <?php endif; ?>
    </section>
</main>
<script>
(() => {
    const tabs = [document.getElementById('tab-connexion'), document.getElementById('tab-inscription')];
    const forms = [document.getElementById('form-connexion'), document.getElementById('form-inscription')];
    if (!tabs[0] || !tabs[1]) return;
    tabs.forEach((tab, index) => tab.addEventListener('click', () => {
        tabs.forEach((item, current) => item.setAttribute('aria-selected', String(current === index)));
        forms.forEach((form, current) => { form.hidden = current !== index; });
    }));
})();
</script>
</body>
</html>
