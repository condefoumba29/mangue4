<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

$anneeParDefaut = anneeComptableParDefaut();
$anneeSelection = (int) ($_GET['annee'] ?? $anneeParDefaut);
if ($anneeSelection < 2000 || $anneeSelection > 2100) {
    $anneeSelection = $anneeParDefaut;
}

$typeFiltre = trim((string) ($_GET['type'] ?? 'tous'));
if (!in_array($typeFiltre, ['tous', 'client', 'fournisseur', 'salarie', 'autre'], true)) {
    $typeFiltre = 'tous';
}

$pdo = null;
$erreur = '';
$success = '';
$tiers = [];
$comptesCollectifs = [];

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

    $pdo->exec("CREATE TABLE IF NOT EXISTS plan_tiers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        numero_tiers VARCHAR(50) NOT NULL,
        intitule VARCHAR(255) NOT NULL DEFAULT '',
        abrege VARCHAR(50) NOT NULL DEFAULT '',
        type_tiers VARCHAR(30) NOT NULL DEFAULT 'client',
        compte_collectif VARCHAR(50) NOT NULL DEFAULT '',
        adresse VARCHAR(255) NOT NULL DEFAULT '',
        telephone VARCHAR(50) NOT NULL DEFAULT '',
        conditions_reglement VARCHAR(255) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_plan_tiers_numero (numero_tiers)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $planTiersColumns = $pdo->query('SHOW COLUMNS FROM plan_tiers')->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('ice', $planTiersColumns, true)) {
        $pdo->exec('ALTER TABLE plan_tiers DROP COLUMN ice');
    }
    if (!in_array('abrege', $planTiersColumns, true)) {
        $pdo->exec('ALTER TABLE plan_tiers ADD COLUMN abrege VARCHAR(50) NOT NULL DEFAULT \'\' AFTER intitule');
    }

    $syscohadaColumns = $pdo->query('SHOW COLUMNS FROM comptes_syscohada8')->fetchAll(PDO::FETCH_COLUMN);
    $requiredSyscohadaCols = [
        'numero_tiers' => 'VARCHAR(50) NULL DEFAULT NULL',
        'intitule_tiers' => 'VARCHAR(255) NULL DEFAULT NULL',
        'type_tiers' => 'VARCHAR(30) NULL DEFAULT NULL',
        'compte_collectif_tiers' => 'VARCHAR(20) NULL DEFAULT NULL',
        'adresse_tiers' => 'VARCHAR(255) NULL DEFAULT NULL',
        'telephone_tiers' => 'VARCHAR(50) NULL DEFAULT NULL',
        'conditions_reglement_tiers' => 'VARCHAR(255) NULL DEFAULT NULL',
        'tiers_java' => 'VARCHAR(255) NULL DEFAULT NULL',
    ];
    foreach ($requiredSyscohadaCols as $colonne => $definition) {
        if (!in_array($colonne, $syscohadaColumns, true)) {
            $pdo->exec('ALTER TABLE comptes_syscohada8 ADD COLUMN ' . $colonne . ' ' . $definition . ' AFTER exercice8');
        }
    }

    $comptesCollectifs = $pdo->query(
        "SELECT TRIM(code) AS code,
                MAX(TRIM(libelle)) AS libelle
         FROM comptes_syscohada8
         WHERE code IS NOT NULL AND TRIM(code) <> ''
         GROUP BY TRIM(code)
         ORDER BY CAST(MIN(TRIM(code)) AS UNSIGNED), MIN(TRIM(code))"
    )->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        $action = $_POST['action'];

        if ($action === 'save_tier') {
            $numero = trim((string) ($_POST['numero_tiers'] ?? ''));
            $intitule = trim((string) ($_POST['intitule'] ?? ''));
            $abrege = trim((string) ($_POST['abrege'] ?? ''));
            $type = trim((string) ($_POST['type_tiers'] ?? 'client'));
            $compteCollectif = trim((string) ($_POST['compte_collectif'] ?? ''));
            $adresse = trim((string) ($_POST['adresse'] ?? ''));
            $telephone = trim((string) ($_POST['telephone'] ?? ''));
            $conditions = trim((string) ($_POST['conditions_reglement'] ?? ''));

            if ($numero === '' || $intitule === '') {
                $erreur = 'Le numéro du tiers et l’intitulé sont obligatoires.';
            } else {
                $type = in_array($type, ['client', 'fournisseur', 'salarie', 'autre'], true) ? $type : 'client';
                $compteCollectif = preg_replace('/\D+/', '', $compteCollectif);
                if ($compteCollectif === '') {
                    $compteCollectif = $type === 'fournisseur' ? '401' : '411';
                }

                $codeSyscohada = $compteCollectif . preg_replace('/[^A-Za-z0-9]/', '', $numero);
                $codeSyscohada = substr($codeSyscohada, 0, 12);
                $tiersJava = trim((string) $compteCollectif) . trim((string) $numero) . trim((string) $abrege !== '' ? $abrege : $intitule);

                $stmt = $pdo->prepare(
                    'INSERT INTO plan_tiers (numero_tiers, intitule, abrege, type_tiers, compte_collectif, adresse, telephone, conditions_reglement)
                     VALUES (:numero_tiers, :intitule, :abrege, :type_tiers, :compte_collectif, :adresse, :telephone, :conditions_reglement)
                     ON DUPLICATE KEY UPDATE
                        intitule = VALUES(intitule),
                        abrege = VALUES(abrege),
                        type_tiers = VALUES(type_tiers),
                        compte_collectif = VALUES(compte_collectif),
                        adresse = VALUES(adresse),
                        telephone = VALUES(telephone),
                        conditions_reglement = VALUES(conditions_reglement),
                        updated_at = CURRENT_TIMESTAMP'
                );
                $stmt->execute([
                    ':numero_tiers' => $numero,
                    ':intitule' => $intitule,
                    ':abrege' => $abrege,
                    ':type_tiers' => $type,
                    ':compte_collectif' => $compteCollectif,
                    ':adresse' => $adresse,
                    ':telephone' => $telephone,
                    ':conditions_reglement' => $conditions,
                ]);

                $existingTierRow = $pdo->prepare('SELECT id FROM comptes_syscohada8 WHERE TRIM(code) = :code AND TRIM(intitule_compte) = :intitule_compte LIMIT 1');
                $existingTierRow->execute([
                    ':code' => $codeSyscohada,
                    ':intitule_compte' => $intitule,
                ]);

                $existingTier = $existingTierRow->fetch();
                if ($existingTier) {
                    $pdo->prepare(
                        'UPDATE comptes_syscohada8
                         SET libelle = :libelle,
                             compte = :compte,
                             intitule_compte = :intitule_compte,
                             numero_tiers = :numero_tiers,
                             intitule_tiers = :intitule_tiers,
                             type_tiers = :type_tiers,
                             compte_collectif_tiers = :compte_collectif_tiers,
                             adresse_tiers = :adresse_tiers,
                             telephone_tiers = :telephone_tiers,
                             conditions_reglement_tiers = :conditions_reglement_tiers,
                             tiers_java = :tiers_java
                         WHERE id = :id'
                    )->execute([
                        ':libelle' => $intitule,
                        ':compte' => (int) $codeSyscohada,
                        ':intitule_compte' => $intitule,
                        ':numero_tiers' => $numero,
                        ':intitule_tiers' => $intitule,
                        ':type_tiers' => $type,
                        ':compte_collectif_tiers' => $compteCollectif,
                        ':adresse_tiers' => $adresse,
                        ':telephone_tiers' => $telephone,
                        ':conditions_reglement_tiers' => $conditions,
                        ':tiers_java' => $tiersJava,
                        ':id' => (int) $existingTier['id'],
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO comptes_syscohada8
                         (code, libelle, compte, intitule_compte, numero_tiers, intitule_tiers, type_tiers, compte_collectif_tiers, adresse_tiers, telephone_tiers, conditions_reglement_tiers, tiers_java)
                         VALUES (:code, :libelle, :compte, :intitule_compte, :numero_tiers, :intitule_tiers, :type_tiers, :compte_collectif_tiers, :adresse_tiers, :telephone_tiers, :conditions_reglement_tiers, :tiers_java)'
                    )->execute([
                        ':code' => $codeSyscohada,
                        ':libelle' => $intitule,
                        ':compte' => (int) $codeSyscohada,
                        ':intitule_compte' => $intitule,
                        ':numero_tiers' => $numero,
                        ':intitule_tiers' => $intitule,
                        ':type_tiers' => $type,
                        ':compte_collectif_tiers' => $compteCollectif,
                        ':adresse_tiers' => $adresse,
                        ':telephone_tiers' => $telephone,
                        ':conditions_reglement_tiers' => $conditions,
                        ':tiers_java' => $tiersJava,
                    ]);
                }

                $success = 'Le tiers a bien été enregistré.';
            }
        }

        if ($action === 'delete_tier') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare('DELETE FROM plan_tiers WHERE id = :id')->execute([':id' => $id]);
                $success = 'Le tiers a bien été supprimé.';
            }
        }
    }

    // La page Plan tiers sert uniquement à créer les comptes tiers : aucune liste n'est affichée.
} catch (Throwable $e) {
    $erreur = 'Impossible d’accéder à la base de données. Vérifiez que la base mangue4 et la table plan_tiers sont présentes.';
    $tiers = [];
}

function echapper($valeur) {
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function libelleType($type) {
    $type = trim((string) $type);
    $map = [
        'client' => 'Client',
        'fournisseur' => 'Fournisseur',
        'salarie' => 'Salarié',
        'autre' => 'Autre',
    ];
    return $map[$type] ?? ucfirst($type);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Plan tiers</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f3f3f3; }
        .java1 { min-height: 100vh; }
        .java2 { background: #fff; }
        .java3 { display: flex; }
        .java4 { width: 60px; min-width: 60px; background: #f0f0f0; border-right: 1px solid #d0d0d0; }
        .tableau2 { flex: 1; padding: 18px; }
        .document9 { margin-bottom: 12px; }
        .filtres, .form-box { background: #fff; border: 1px solid #d9d9d9; padding: 12px; border-radius: 5px; box-shadow: 0 3px 6px rgba(0,0,0,0.03); }
        .filtres { display: flex; gap: 12px; align-items: end; flex-wrap: wrap; margin-bottom: 18px; }
        .filtres label, .field label { display: grid; gap: 5px; font-size: 13px; font-weight: normal; }
        .filtres input, .filtres select, .filtres button, .field input, .field select, .field textarea, .field button { min-height: 34px; border: 1px solid #b9b9b9; border-radius: 4px; padding: 6px 10px; font-weight: normal; }
        .filtres button, .field button { background: #666; color: #fff; cursor: pointer; }
        .field input::placeholder, .filtres input::placeholder { font-style: normal; color: #7a7a7a; opacity: 1; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
        .field textarea { min-height: 70px; resize: vertical; }
        table { width: 100%; border-collapse: collapse; background: #fff; margin-top: 18px; }
        th, td { border: 1px solid #d7d7d7; padding: 8px 10px; text-align: left; font-size: 13px; }
        thead th { background: #ededed; text-align: center; }
        .action-btn { display: inline-block; padding: 6px 10px; background: #666; color: #fff; text-decoration: none; border-radius: 4px; font-size: 12px; }
        .danger { background: #a33; color: #fff; border: none; border-radius: 4px; padding: 6px 10px; cursor: pointer; }
        .message { margin: 12px 0; padding: 10px; border-radius: 4px; }
        .message.error { background: #fde8e8; color: #7a1c1c; border: 1px solid #e6b1b1; }
        .message.success { background: #e8f8ee; color: #1d6b39; border: 1px solid #b9dfc0; }
        .muted { color: #666; }
        @media (max-width: 900px) { .java3 { display: block; } .java4 { width: 100%; min-width: 100%; height: 60px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Plan tiers</div>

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
            <?php if ($erreur !== ''): ?>
                <div class="message error"><?php echo echapper($erreur); ?></div>
            <?php endif; ?>
            <?php if ($success !== ''): ?>
                <div class="message success"><?php echo echapper($success); ?></div>
            <?php endif; ?>

            <div class="form-box" style="margin-bottom: 18px;">
                <form method="post" action="plan_tiers.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string) ($_SESSION['csrf_auth'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="save_tier">
                    <div class="grid">
                        <div class="field">
                            <label for="numero_tiers">N° tiers</label>
                            <input id="numero_tiers" type="text" name="numero_tiers" required>
                        </div>
                        <div class="field">
                            <label for="intitule">Intitulé</label>
                            <input id="intitule" type="text" name="intitule" required>
                        </div>
                        <div class="field">
                            <label for="abrege">Abréviation</label>
                            <input id="abrege" type="text" name="abrege" maxlength="50">
                        </div>
                        <div class="field">
                            <label for="type_tiers">Type</label>
                            <select id="type_tiers" name="type_tiers">
                                <option value="client">Client</option>
                                <option value="fournisseur">Fournisseur</option>
                                <option value="salarie">Salarié</option>
                                <option value="autre">Autre</option>
                            </select>
                        </div>
                        <div class="field">
                            <label for="compte_collectif">Compte collectif</label>
                            <input id="compte_collectif" type="text" name="compte_collectif" value="411" list="liste_comptes_collectifs" required autocomplete="off">
                            <datalist id="liste_comptes_collectifs">
                                <?php foreach ($comptesCollectifs as $compte): ?>
                                    <?php $code = trim((string) ($compte['code'] ?? '')); ?>
                                    <?php $libelle = trim((string) ($compte['libelle'] ?? '')); ?>
                                    <?php if ($code !== ''): ?>
                                        <option value="<?php echo echapper($code); ?>"><?php echo echapper($code . ($libelle !== '' ? ' - ' . $libelle : '')); ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="field">
                            <label for="adresse">Adresse</label>
                            <input id="adresse" type="text" name="adresse">
                        </div>
                        <div class="field">
                            <label for="telephone">Téléphone</label>
                            <input id="telephone" type="text" name="telephone">
                        </div>
                        <div class="field">
                            <label for="conditions_reglement">Conditions de règlement</label>
                            <input id="conditions_reglement" type="text" name="conditions_reglement">
                        </div>
                        <div class="field" style="align-self:end;">
                            <label>&nbsp;</label>
                            <button type="submit">Enregistrer</button>
                        </div>
                    </div>
                </form>
                <script>
                    (function () {
                        var type = document.getElementById('type_tiers');
                        var compte = document.getElementById('compte_collectif');
                        type.addEventListener('change', function () {
                            var valeur = compte.value.trim();
                            if (valeur === '' || valeur === '401' || valeur === '411') {
                                if (type.value === 'fournisseur') {
                                    compte.value = '401';
                                } else if (type.value === 'client') {
                                    compte.value = '411';
                                }
                            }
                        });
                    })();
                </script>
            </div>

        </main>
    </div>
</div>
</body>
</html>
