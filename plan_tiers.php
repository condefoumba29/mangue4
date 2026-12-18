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
$erreur = (string) ($_SESSION['plan_tiers_erreur'] ?? '');
$success = (string) ($_SESSION['plan_tiers_success'] ?? '');
unset($_SESSION['plan_tiers_erreur'], $_SESSION['plan_tiers_success']);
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
           AND TRIM(code) REGEXP '^4[0-9]{3}$'
         GROUP BY TRIM(code)
         ORDER BY CAST(MIN(TRIM(code)) AS UNSIGNED), MIN(TRIM(code))"
    )->fetchAll();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        $action = $_POST['action'];

        if ($action === 'save_tier') {
            $numero = trim((string) ($_POST['numero_tiers'] ?? ''));
            // Modification depuis le tableau : le numéro et le collectif du tiers ne changent pas.
            $idModif = (int) ($_POST['id_modif'] ?? 0);
            if ($idModif > 0) {
                $stmtModif = $pdo->prepare('SELECT numero_tiers FROM plan_tiers WHERE id = :id');
                $stmtModif->execute([':id' => $idModif]);
                $numero = (string) ($stmtModif->fetchColumn() ?: $numero);
            }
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
                    $compteCollectif = ['fournisseur' => '4011', 'salarie' => '4211', 'autre' => '4711'][$type] ?? '4111';
                }

                // Compte du tiers = compte collectif à 4 chiffres + numéro complété par des zéros jusqu'à la
                // longueur des comptes de l'exercice (6 ou 8) : 4111 + 38 → 411138 ou 41110038.
                // Le numéro est enregistré déjà complété, pour que toutes les pages (collectif + numéro) retrouvent le compte.
                $longueurComptes = dossierParametres($pdo)['longueur'];
                $chiffresNumero = $longueurComptes - 4;
                $numeroComplete = ctype_digit($numero) ? str_pad($numero, $chiffresNumero, '0', STR_PAD_LEFT) : $numero;
                $tiersExistant = $pdo->prepare('SELECT numero_tiers, compte_collectif FROM plan_tiers WHERE numero_tiers IN (:brut, :complete) LIMIT 1');
                $tiersExistant->execute([':brut' => $numero, ':complete' => $numeroComplete]);
                $tiersExistant = $tiersExistant->fetch();
                if ($tiersExistant) {
                    // Tiers déjà créé : son compte ne change pas (les écritures existantes y restent rattachées).
                    $numero = (string) $tiersExistant['numero_tiers'];
                    $compteCollectif = (string) $tiersExistant['compte_collectif'];
                } else {
                    $collectifExiste = $pdo->prepare('SELECT 1 FROM comptes_syscohada8 WHERE TRIM(code) = :code LIMIT 1');
                    $collectifExiste->execute([':code' => $compteCollectif]);
                    if (!preg_match('/^4[0-9]{3}$/', $compteCollectif) || !$collectifExiste->fetchColumn()) {
                        $erreur = 'Le compte collectif doit être un compte de tiers à 4 chiffres du plan SYSCOHADA (ex. 4111 clients, 4011 fournisseurs).';
                    } elseif (!preg_match('/^[0-9]{1,' . $chiffresNumero . '}$/', $numero) || (int) $numero === 0) {
                        $erreur = 'Le numéro du tiers doit contenir de 1 à ' . $chiffresNumero . ' chiffres (différent de zéro) : les comptes ont '
                            . $longueurComptes . ' chiffres pour cet exercice.';
                    } else {
                        $numero = $numeroComplete;
                    }
                }
            }
            if ($erreur === '' && $numero !== '' && $intitule !== '') {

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

                $existingTierRow = $pdo->prepare('SELECT id FROM comptes_syscohada8 WHERE TRIM(code) = :code AND COALESCE(piece, 0) = 0 ORDER BY id LIMIT 1');
                $existingTierRow->execute([':code' => $codeSyscohada]);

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

                $success = $tiersExistant ? 'Le tiers ' . $codeSyscohada . ' a bien été modifié.' : 'Le tiers ' . $codeSyscohada . ' a bien été enregistré.';
            }
        }

        if ($action === 'delete_tier') {
            // Suppression refusée si le compte du tiers a des écritures ou des documents commerciaux.
            $id = (int) ($_POST['id'] ?? 0);
            $stmt = $pdo->prepare('SELECT * FROM plan_tiers WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $tiersASupprimer = $stmt->fetch();
            if (!$tiersASupprimer) {
                $erreur = 'Tiers introuvable.';
            } else {
                $compteTiers = trim((string) $tiersASupprimer['compte_collectif']) . trim((string) $tiersASupprimer['numero_tiers']);
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE TRIM(CAST(compte AS CHAR)) = :compte AND COALESCE(piece, 0) <> 0');
                $stmt->execute([':compte' => $compteTiers]);
                $nbEcritures = (int) $stmt->fetchColumn();
                $nbDocuments = 0;
                try {
                    $stmt = $pdo->prepare('SELECT COUNT(*) FROM documents_commerciaux WHERE tiers_id = :id');
                    $stmt->execute([':id' => $id]);
                    $nbDocuments = (int) $stmt->fetchColumn();
                } catch (PDOException $e) {
                    $nbDocuments = 0; // facturation pas encore utilisée
                }
                if ($nbEcritures > 0 || $nbDocuments > 0) {
                    $erreur = 'Le tiers ' . $compteTiers . ' ne peut pas être supprimé : il a ' . $nbEcritures . ' écriture(s) et '
                        . $nbDocuments . ' document(s) commercial(aux). Vous pouvez seulement modifier ses informations.';
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE TRIM(code) = :code AND COALESCE(piece, 0) = 0')->execute([':code' => $compteTiers]);
                    $pdo->prepare('DELETE FROM plan_tiers WHERE id = :id')->execute([':id' => $id]);
                    $pdo->commit();
                    $success = 'Le tiers ' . $compteTiers . ' a bien été supprimé.';
                }
            }
        }
    }

    // Liste des tiers (tableau en bas de page) avec le nombre d'écritures de chaque compte.
    $tiers = $pdo->query("SELECT t.*, CONCAT(TRIM(t.compte_collectif), TRIM(t.numero_tiers)) AS compte,
            (SELECT COUNT(*) FROM comptes_syscohada8 e
              WHERE TRIM(CAST(e.compte AS CHAR)) = CONCAT(TRIM(t.compte_collectif), TRIM(t.numero_tiers)) AND COALESCE(e.piece, 0) <> 0) AS nb_ecritures
        FROM plan_tiers t ORDER BY CONCAT(TRIM(t.compte_collectif), TRIM(t.numero_tiers))")->fetchAll();
} catch (Throwable $e) {
    $erreur = 'Impossible d’accéder à la base de données. Vérifiez que la base mangue4 et la table plan_tiers sont présentes.';
    $tiers = [];
}

// Après un enregistrement ou une suppression : retour sur la page (un rechargement ne renvoie pas le formulaire).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), ['save_tier', 'delete_tier'], true)) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['plan_tiers_erreur'] = $erreur;
    $_SESSION['plan_tiers_success'] = $success;
    header('Location: plan_tiers.php', true, 303);
    exit;
}

// Nombre de chiffres du numéro de tiers (longueur des comptes de l'exercice moins les 4 chiffres du collectif).
$chiffresNumeroPage = dossierParametres()['longueur'] - 4;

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
        .liste-section { margin-top: 22px; background: #fff; border: 1px solid #d9d9d9; border-radius: 5px; padding: 14px; }
        .liste-entete { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; }
        .liste-entete h2 { margin: 0; font-size: 18px; color: #333; }
        .liste-entete input { min-width: 260px; min-height: 34px; border: 1px solid #b9b9b9; border-radius: 4px; padding: 6px 10px; }
        .table-scroll { overflow-x: auto; }
        td.code { font-weight: bold; white-space: nowrap; }
        td.actions { white-space: nowrap; }
        .form-suppr { display: inline; margin: 0 0 0 6px; }
        button.action-btn { border: none; cursor: pointer; }
        .bandeau-modif { grid-column: 1 / -1; margin: 0 0 12px; padding: 8px 12px; background: #fff6ec; border: 1px solid #f6d3ad; border-radius: 4px; color: #8a4b08; }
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
                    <input type="hidden" name="id_modif" id="id_modif" value="">
                    <p id="bandeau-modif" class="bandeau-modif" hidden>Modification du tiers <strong id="modif-compte"></strong> : le numéro et le compte collectif ne changent pas.
                        <button type="button" id="annuler-modif" class="action-btn">Annuler</button></p>
                    <div class="grid">
                        <div class="field">
                            <label for="numero_tiers">N° tiers (1 à <?php echo $chiffresNumeroPage; ?> chiffres)</label>
                            <input id="numero_tiers" type="text" name="numero_tiers" required inputmode="numeric" maxlength="<?php echo $chiffresNumeroPage; ?>" data-longueur="<?php echo $chiffresNumeroPage; ?>" placeholder="Ex. 1">
                            <small id="apercu-compte-tiers" style="color:#555"></small>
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
                            <label for="compte_collectif">Compte collectif (4 chiffres)</label>
                            <input id="compte_collectif" type="text" name="compte_collectif" value="4111" list="liste_comptes_collectifs" required autocomplete="off" inputmode="numeric" maxlength="4" pattern="4[0-9]{3}" title="Compte de tiers à 4 chiffres (ex. 4111 clients, 4011 fournisseurs)">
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
                        var defauts = { client: '4111', fournisseur: '4011', salarie: '4211', autre: '4711' };
                        var numero = document.getElementById('numero_tiers');
                        var apercu = document.getElementById('apercu-compte-tiers');
                        var longueur = parseInt(numero.getAttribute('data-longueur'), 10) || 4;
                        function majApercu() {
                            var c = compte.value.trim(), n = numero.value.trim();
                            apercu.textContent = (/^4\d{3}$/.test(c) && /^\d+$/.test(n) && n.length <= longueur && parseInt(n, 10) > 0)
                                ? 'Compte du tiers : ' + c + ('0'.repeat(longueur) + n).slice(-longueur) : '';
                        }
                        type.addEventListener('change', function () {
                            var valeur = compte.value.trim();
                            if (valeur === '' || Object.keys(defauts).some(function (k) { return defauts[k] === valeur; })) {
                                compte.value = defauts[type.value] || '4111';
                            }
                            majApercu();
                        });
                        compte.addEventListener('input', majApercu);
                        numero.addEventListener('input', majApercu);
                    })();
                </script>
            </div>

            <section class="liste-section" aria-labelledby="titre-tiers">
                <div class="liste-entete">
                    <h2 id="titre-tiers">Tiers enregistrés (<?php echo count($tiers); ?>)</h2>
                    <input type="search" id="recherche-tiers" placeholder="Rechercher : compte, nom, type, téléphone…" aria-label="Rechercher un tiers">
                </div>
                <?php if ($tiers): ?>
                    <div class="table-scroll">
                    <table id="table-tiers">
                        <thead>
                            <tr><th>Compte</th><th>Intitulé</th><th>Abrégé</th><th>Type</th><th>Adresse</th><th>Téléphone</th><th>Écritures</th><th>Actions</th></tr>
                        </thead>
                        <tbody>
                            <?php $typesLibelles = ['client' => 'Client', 'fournisseur' => 'Fournisseur', 'salarie' => 'Salarié', 'autre' => 'Autre']; ?>
                            <?php foreach ($tiers as $t): ?>
                                <tr>
                                    <td class="code"><?php echo echapper($t['compte']); ?></td>
                                    <td><?php echo echapper($t['intitule']); ?></td>
                                    <td><?php echo echapper($t['abrege']); ?></td>
                                    <td><?php echo echapper($typesLibelles[$t['type_tiers']] ?? $t['type_tiers']); ?></td>
                                    <td><?php echo echapper($t['adresse']); ?></td>
                                    <td><?php echo echapper($t['telephone']); ?></td>
                                    <td style="text-align:center"><?php echo (int) $t['nb_ecritures']; ?></td>
                                    <td class="actions">
                                        <button type="button" class="action-btn bouton-modifier"
                                            data-id="<?php echo (int) $t['id']; ?>"
                                            data-compte="<?php echo echapper($t['compte']); ?>"
                                            data-numero="<?php echo echapper($t['numero_tiers']); ?>"
                                            data-collectif="<?php echo echapper($t['compte_collectif']); ?>"
                                            data-intitule="<?php echo echapper($t['intitule']); ?>"
                                            data-abrege="<?php echo echapper($t['abrege']); ?>"
                                            data-type="<?php echo echapper($t['type_tiers']); ?>"
                                            data-adresse="<?php echo echapper($t['adresse']); ?>"
                                            data-telephone="<?php echo echapper($t['telephone']); ?>"
                                            data-conditions="<?php echo echapper($t['conditions_reglement']); ?>">Modifier</button>
                                        <?php if ((int) $t['nb_ecritures'] === 0): ?>
                                            <form method="post" action="plan_tiers.php" class="form-suppr" onsubmit="return confirm('Supprimer le tiers <?php echo echapper($t['compte']); ?> ?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo echapper($_SESSION['csrf_auth'] ?? ''); ?>">
                                                <input type="hidden" name="action" value="delete_tier">
                                                <input type="hidden" name="id" value="<?php echo (int) $t['id']; ?>">
                                                <button type="submit" class="danger">Supprimer</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="muted" title="Un compte qui a des écritures ne peut pas être supprimé">Utilisé</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <p id="aucun-resultat-tiers" class="muted" hidden>Aucun tiers ne correspond à la recherche.</p>
                <?php else: ?>
                    <p class="muted">Aucun tiers enregistré pour le moment.</p>
                <?php endif; ?>
            </section>
            <script>
            (function () {
                // Recherche instantanée dans le tableau.
                var recherche = document.getElementById('recherche-tiers');
                var table = document.getElementById('table-tiers');
                if (recherche && table) {
                    recherche.addEventListener('input', function () {
                        var terme = recherche.value.trim().toLowerCase(), visibles = 0;
                        table.querySelectorAll('tbody tr').forEach(function (tr) {
                            var ok = terme === '' || tr.textContent.toLowerCase().indexOf(terme) !== -1;
                            tr.hidden = !ok;
                            if (ok) visibles++;
                        });
                        document.getElementById('aucun-resultat-tiers').hidden = visibles > 0;
                    });
                }
                // « Modifier » : remplit le formulaire du haut ; numéro et collectif restent fixes.
                var form = document.getElementById('numero_tiers').form;
                var bandeau = document.getElementById('bandeau-modif');
                var idModif = document.getElementById('id_modif');
                function champ(nom) { return form.querySelector('[name="' + nom + '"]'); }
                document.querySelectorAll('.bouton-modifier').forEach(function (bouton) {
                    bouton.addEventListener('click', function () {
                        var d = bouton.dataset;
                        idModif.value = d.id;
                        champ('numero_tiers').value = d.numero;
                        champ('compte_collectif').value = d.collectif;
                        champ('numero_tiers').readOnly = true;
                        champ('compte_collectif').readOnly = true;
                        champ('numero_tiers').removeAttribute('maxlength');
                        champ('compte_collectif').removeAttribute('pattern');
                        champ('intitule').value = d.intitule;
                        champ('abrege').value = d.abrege;
                        champ('type_tiers').value = d.type;
                        champ('adresse').value = d.adresse;
                        champ('telephone').value = d.telephone;
                        champ('conditions_reglement').value = d.conditions;
                        document.getElementById('modif-compte').textContent = d.compte;
                        bandeau.hidden = false;
                        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        champ('intitule').focus();
                    });
                });
                document.getElementById('annuler-modif').addEventListener('click', function () { window.location.href = 'plan_tiers.php'; });
            })();
            </script>

        </main>
    </div>
</div>
</body>
</html>
