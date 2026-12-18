<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

$pdo = null;
$erreur = (string) ($_SESSION['sous_comptes_erreur'] ?? '');
$success = (string) ($_SESSION['sous_comptes_success'] ?? '');
unset($_SESSION['sous_comptes_erreur'], $_SESSION['sous_comptes_success']);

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

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        $action = $_POST['action'];

        if ($action === 'save_sous_compte') {
            $compteParent = trim((string) ($_POST['compte_parent'] ?? ''));
            $sousCompte = trim((string) ($_POST['compte'] ?? ''));
            $intitule = trim((string) ($_POST['intitule'] ?? ''));

            if ($compteParent === '' || $sousCompte === '' || !preg_match('/^[0-9]{1,12}$/', $sousCompte)) {
                $erreur = 'Le compte parent et le sous-compte sont obligatoires. Le sous-compte doit contenir uniquement des chiffres.';
            } else {
                $parentExists = $pdo->prepare(
                    'SELECT TRIM(code) AS code, classe, niveau
                     FROM comptes_syscohada8
                     WHERE TRIM(code) = :code
                     ORDER BY id ASC
                     LIMIT 1'
                );
                $parentExists->execute([
                    ':code' => $compteParent,
                ]);
                $parent = $parentExists->fetch();

                if (!$parent) {
                    $erreur = 'Le compte parent n’existe pas dans le plan comptable.';
                } else {
                    $compteFinal = $sousCompte;
                    if (!str_starts_with($compteFinal, $compteParent)) {
                        $compteFinal = $compteParent . $sousCompte;
                    }

                    $existingCompte = $pdo->prepare(
                        'SELECT id
                         FROM comptes_syscohada8
                         WHERE sous_comptes = 1 AND TRIM(code) = :code
                         UNION ALL
                         SELECT id
                         FROM comptes_syscohada
                         WHERE TRIM(code) = :code
                         LIMIT 1'
                    );
                    $existingCompte->execute([
                        ':code' => $compteFinal,
                    ]);

                    if ($existingCompte->fetch()) {
                        $erreur = 'Veuillez choisir un autre numéro de sous-compte.';
                    } else {
                        $libelleFinal = $intitule !== '' ? $intitule : '';

                        $stmt = $pdo->prepare(
                            'INSERT INTO comptes_syscohada8
                                (code, libelle, classe, niveau, parent_code, compte_mouvement,
                                 date, compte, intitule_compte, libelle_piece, piece, debit, credit,
                                 type_journal, code_journal, annee, mois, exo_annee, exo_mois,
                                 exo_jour, fichier_annee, fichier_mois, fichier_jour, exercice8,
                                 tiers_java, tiers_java4, sous_comptes)
                             VALUES
                                (:code, :libelle, :classe, :niveau, :parent_code, 1,
                                 :date, :compte, :intitule_compte, \'\', 0, 0, 0,
                                 \'\', \'\', 0, 0, 0, 0, 0, 0, 0, 0, \'\', \'\', \'\', 1)'
                        );
                        $stmt->execute([
                            ':code' => $compteFinal,
                            ':libelle' => $libelleFinal,
                            ':classe' => (int) $parent['classe'],
                            ':niveau' => (int) $parent['niveau'] + 1,
                            ':date' => date('Y-m-d'),
                            ':compte' => $compteFinal,
                            ':intitule_compte' => $libelleFinal,
                            ':parent_code' => $compteParent,
                        ]);

                        $success = 'Le sous-compte a bien été enregistré dans le plan SYSCOHADA.';
                    }
                }
            }
        }

        if ($action === 'delete_sous_compte') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE id = :id AND sous_comptes = 1')->execute([':id' => $id]);
                $success = 'Le sous-compte a bien été supprimé du plan SYSCOHADA.';
            }
        }
    }

    $comptesParents = $pdo->query(
        "SELECT TRIM(code) AS code,
                MAX(TRIM(libelle)) AS libelle
         FROM comptes_syscohada8
         WHERE code IS NOT NULL AND TRIM(code) <> ''
           AND LENGTH(TRIM(code)) BETWEEN 2 AND 6
         GROUP BY TRIM(code)
         ORDER BY CAST(MIN(TRIM(code)) AS UNSIGNED), MIN(TRIM(code))"
    )->fetchAll();

    $sousComptes = $pdo->query(
        "SELECT id,
                COALESCE(
                    NULLIF(TRIM(c.parent_code), ''),
                    (
                        SELECT TRIM(parent.code)
                        FROM comptes_syscohada8 AS parent
                        WHERE TRIM(parent.code) <> ''
                          AND TRIM(c.code) LIKE CONCAT(TRIM(parent.code), '%')
                          AND TRIM(c.code) <> TRIM(parent.code)
                        ORDER BY LENGTH(TRIM(parent.code)) DESC, parent.id ASC
                        LIMIT 1
                    )
                ) AS parent_code,
                (
                    SELECT TRIM(parent.libelle)
                    FROM comptes_syscohada8 AS parent
                    WHERE TRIM(parent.code) = COALESCE(
                        NULLIF(TRIM(c.parent_code), ''),
                        (
                            SELECT TRIM(parent_code_match.code)
                            FROM comptes_syscohada8 AS parent_code_match
                            WHERE TRIM(parent_code_match.code) <> ''
                              AND TRIM(c.code) LIKE CONCAT(TRIM(parent_code_match.code), '%')
                              AND TRIM(c.code) <> TRIM(parent_code_match.code)
                            ORDER BY LENGTH(TRIM(parent_code_match.code)) DESC, parent_code_match.id ASC
                            LIMIT 1
                        )
                    )
                    ORDER BY parent.id ASC
                    LIMIT 1
                ) AS parent_libelle,
                TRIM(code) AS code,
                TRIM(libelle) AS libelle,
                TRIM(intitule_compte) AS intitule_compte
         FROM comptes_syscohada8 AS c
         WHERE c.sous_comptes = 1
         ORDER BY CAST(TRIM(c.code) AS UNSIGNED), TRIM(c.code)"
    )->fetchAll();
} catch (Throwable $e) {
    error_log('Erreur dans sous_comptes.php : ' . $e->getMessage());
    $erreur = 'Une erreur est survenue pendant le traitement du sous-compte. Vérifiez les données saisies et la structure de la base.';
    $comptesParents = [];
    $sousComptes = [];
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array((string) ($_POST['action'] ?? ''), ['save_sous_compte', 'delete_sous_compte'], true)
) {
    $_SESSION['sous_comptes_erreur'] = $erreur;
    $_SESSION['sous_comptes_success'] = $success;
    header('Location: sous_comptes.php', true, 303);
    exit;
}

function echapper($valeur) {
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sous-comptes</title>
    <link rel="stylesheet" href="chelsea1.css">
    <style>
        body { margin: 0; font-family: Arial, sans-serif; background: #f3f3f3; }
        .java1 { min-height: 100vh; }
        .java2 { background: #fff; }
        .java3 { display: flex; }
        .java4 { width: 60px; min-width: 60px; background: #f0f0f0; border-right: 1px solid #d0d0d0; }
        .tableau2 { flex: 1; padding: 18px; }
        .document9 { margin-bottom: 12px; }
        .form-box { background: #fff; border: 1px solid #d7d7d7; padding: 16px; margin-bottom: 18px; box-shadow: 0 3px 8px rgba(0,0,0,0.04); }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
        .field { display: grid; gap: 6px; }
        .field label { font-size: 13px; color: #333; }
        .field input, .field select, .field button { min-height: 34px; border: 1px solid #c7c7c7; border-radius: 4px; padding: 6px 10px; }
        .field button { background: #636363; color: #fff; cursor: pointer; }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        th, td { border: 1px solid #d7d7d7; padding: 8px 10px; text-align: left; font-size: 13px; }
        thead th { background: #ededed; text-align: center; }
        .sous-comptes-section { margin-top: 20px; overflow-x: auto; }
        .sous-comptes-section h2 { margin: 0 0 10px; }
        .sous-comptes-section table { min-width: 420px; }
        .sous-comptes-section .code { width: 150px; font-weight: 700; }
        .delete-form { display: inline; }
        .delete-form button { background: #a33; color: #fff; border: none; border-radius: 4px; padding: 5px 10px; cursor: pointer; }
        .message { margin: 12px 0; padding: 10px; border-radius: 4px; }
        .message.error { background: #fde8e8; color: #7a1c1c; border: 1px solid #e6b1b1; }
        .message.success { background: #e8f8ee; color: #1d6b39; border: 1px solid #b9dfc0; }
        @media (max-width: 900px) { .java3 { display: block; } .java4 { width: 100%; min-width: 100%; height: 60px; } }
    </style>
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>

    <div class="oiseau6">Sous-comptes</div>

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

            <div class="form-box">
                <form method="post" action="sous_comptes.php">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars((string) ($_SESSION['csrf_auth'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="save_sous_compte">
                    <div class="grid">
                        <div class="field">
                            <label for="compte_parent">Compte parent</label>
                            <input id="compte_parent" type="text" name="compte_parent" list="liste_comptes_parents" required autocomplete="off">
                            <datalist id="liste_comptes_parents">
                                <?php foreach ($comptesParents as $parent): ?>
                                    <?php $code = trim((string) ($parent['code'] ?? '')); ?>
                                    <?php $libelle = trim((string) ($parent['libelle'] ?? '')); ?>
                                    <?php if ($code !== ''): ?>
                                        <option value="<?php echo echapper($code); ?>"><?php echo echapper($code . ($libelle !== '' ? ' - ' . $libelle : '')); ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="field">
                            <label for="compte">Sous-compte</label>
                            <input id="compte" type="text" name="compte" placeholder="Ex. 1" required pattern="[0-9]+" autocomplete="off">
                        </div>
                        <div class="field">
                            <label for="intitule">Libellé</label>
                            <input id="intitule" type="text" name="intitule" placeholder="Ex. Fournitures administratives" maxlength="255">
                        </div>
                        <div class="field" style="justify-content:end;">
                            <label>&nbsp;</label>
                            <button type="submit">Enregistrer</button>
                        </div>
                    </div>
                </form>
            </div>

            <section class="sous-comptes-section" aria-labelledby="titre-sous-comptes">
                <h2 id="titre-sous-comptes">Sous-comptes ajoutés </h2>
                <?php if ($sousComptes): ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Compte parent</th>
                                <th>Sous-compte</th>
                                <th>Libellé</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sousComptes as $sousCompte): ?>
                                <?php
                                $libelleSousCompte = trim((string) ($sousCompte['intitule_compte'] ?? ''));
                                if ($libelleSousCompte === '') {
                                    $libelleSousCompte = trim((string) ($sousCompte['libelle'] ?? ''));
                                }
                                ?>
                                <tr>
                                    <td>
                                        <?php
                                        $compteParentAffiche = trim((string) ($sousCompte['parent_code'] ?? ''));
                                        $libelleParentAffiche = trim((string) ($sousCompte['parent_libelle'] ?? ''));
                                        echo echapper(
                                            $compteParentAffiche === ''
                                                ? '—'
                                                : $compteParentAffiche . ($libelleParentAffiche !== '' ? ' - ' . $libelleParentAffiche : '')
                                        );
                                        ?>
                                    </td>
                                    <td class="code"><?php echo echapper($sousCompte['code']); ?></td>
                                    <td><?php echo echapper($libelleSousCompte); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else: ?>
                    <p>Aucun sous-compte enregistré pour le moment.</p>
                <?php endif; ?>
            </section>

        </main>
    </div>
</div>
</body>
</html>
