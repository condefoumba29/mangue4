<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/journaux.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

// Création des journaux de saisie (code + libellé). Un journal créé est enregistré comme une ligne « repère »
// sans compte ni montant dans comptes_syscohada8, ce qui le fait apparaître dans « Saisir une pièce » et
// « Saisie du journal ». Les journaux standard sont toujours proposés.

function echapperJournal($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

$erreur = '';
$succes = '';
$saisie = ['code_journal' => '', 'type_journal' => ''];
$journaux = [];
$utilisation = [];
$reperes = [];

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $journaux = journauxSaisie($pdo);

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? 'creer');

        if ($action === 'creer') {
            $saisie = [
                'code_journal' => strtoupper(trim((string) ($_POST['code_journal'] ?? ''))),
                'type_journal' => trim(preg_replace('/\s+/u', ' ', (string) ($_POST['type_journal'] ?? ''))),
            ];
            if (!preg_match('/^[A-Z0-9]{2,5}$/', $saisie['code_journal'])) {
                throw new RuntimeException('Le code journal comporte 2 à 5 lettres ou chiffres, sans espace (ex. : BQ2, SG).');
            }
            $longueur = mb_strlen($saisie['type_journal']);
            if ($longueur < 2 || $longueur > 50) {
                throw new RuntimeException('Le libellé du journal doit comporter entre 2 et 50 caractères.');
            }
            foreach ($journaux as $libelle => $code) {
                if (mb_strtolower($libelle) === mb_strtolower($saisie['type_journal'])) {
                    throw new RuntimeException('Le journal « ' . $libelle . ' » existe déjà.');
                }
                if (strcasecmp($code, $saisie['code_journal']) === 0) {
                    throw new RuntimeException('Le code ' . $saisie['code_journal'] . ' est déjà utilisé par le journal « ' . $libelle . ' ».');
                }
            }
            $pdo->prepare('INSERT INTO comptes_syscohada8 (code_journal, type_journal) VALUES (:code, :libelle)')
                ->execute([':code' => $saisie['code_journal'], ':libelle' => $saisie['type_journal']]);
            $_SESSION['flash_journaux'] = 'Journal « ' . $saisie['type_journal'] . ' » (' . $saisie['code_journal'] . ') créé : il est disponible dans « Saisir une pièce » et « Saisie du journal ».';
        } elseif ($action === 'supprimer') {
            $libelle = trim((string) ($_POST['type_journal'] ?? ''));
            if (array_key_exists($libelle, journauxStandard())) {
                throw new RuntimeException('Le journal « ' . $libelle . ' » est un journal standard : il ne peut pas être supprimé.');
            }
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM comptes_syscohada8 WHERE TRIM(type_journal) = :libelle AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)');
            $stmt->execute([':libelle' => $libelle]);
            $nombre = (int) $stmt->fetchColumn();
            if ($nombre > 0) {
                throw new RuntimeException('Le journal « ' . $libelle . ' » contient ' . $nombre . ' écriture(s) : il ne peut pas être supprimé.');
            }
            $suppression = $pdo->prepare('DELETE FROM comptes_syscohada8 WHERE TRIM(type_journal) = :libelle
                AND COALESCE(compte, 0) = 0 AND date IS NULL AND COALESCE(piece, 0) = 0
                AND COALESCE(debit, 0) = 0 AND COALESCE(credit, 0) = 0');
            $suppression->execute([':libelle' => $libelle]);
            if ($suppression->rowCount() === 0) {
                throw new RuntimeException('Journal introuvable.');
            }
            $_SESSION['flash_journaux'] = 'Journal « ' . $libelle . ' » supprimé.';
        } else {
            throw new RuntimeException('Action non reconnue.');
        }
        header('Location: java4.php', true, 303);
        exit;
    }
} catch (Throwable $exception) {
    $messageMetier = $exception instanceof RuntimeException && !($exception instanceof PDOException);
    if (!$messageMetier) {
        error_log('Créer un journal : ' . $exception->getMessage());
    }
    $erreur = $messageMetier ? $exception->getMessage() : 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}

if (!empty($_SESSION['flash_journaux'])) {
    $succes = (string) $_SESSION['flash_journaux'];
    unset($_SESSION['flash_journaux']);
}

// Utilisation de chaque journal (écritures avec montant) et journaux créés via cette page (lignes repères).
if (isset($pdo)) {
    try {
        foreach ($pdo->query("SELECT TRIM(type_journal) AS libelle,
                SUM(CASE WHEN COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0 THEN 1 ELSE 0 END) AS lignes,
                COUNT(DISTINCT CASE WHEN COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0 THEN piece END) AS pieces,
                SUM(CASE WHEN COALESCE(compte, 0) = 0 AND date IS NULL AND COALESCE(piece, 0) = 0 THEN 1 ELSE 0 END) AS reperes
            FROM comptes_syscohada8
            WHERE type_journal IS NOT NULL AND TRIM(type_journal) <> ''
            GROUP BY TRIM(type_journal)") as $ligne) {
            $utilisation[$ligne['libelle']] = ['lignes' => (int) $ligne['lignes'], 'pieces' => (int) $ligne['pieces']];
            $reperes[$ligne['libelle']] = (int) $ligne['reperes'] > 0;
        }
    } catch (Throwable $exception) {
        error_log('Créer un journal (liste) : ' . $exception->getMessage());
    }
}
$standard = journauxStandard();
$jeton = (string) ($_SESSION['csrf_auth'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Créer un journal</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .jr-wrap { width: min(1000px, calc(100% - 32px)); margin: 28px auto 60px; }
  .jr-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .jr-card h1, .jr-card h2 { margin: 0 0 10px; color: #333; }
  .jr-card p { margin: 0 0 6px; color: #555; line-height: 1.55; }
  .jr-form { display: grid; grid-template-columns: 160px 1fr auto; gap: 14px; align-items: end; margin-top: 16px; }
  .jr-form label { display: grid; gap: 6px; font-weight: 600; color: #444; }
  .jr-form small { font-weight: 400; color: #777; }
  .jr-form input { box-sizing: border-box; width: 100%; min-height: 40px; padding: 8px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .jr-form input:focus { outline: 2px solid #f8c48b; border-color: #d9690b; }
  .jr-form input[name="code_journal"] { text-transform: uppercase; letter-spacing: 1px; font-weight: 700; }
  .apercu { grid-column: 1 / -1; display: flex; align-items: center; gap: 10px; color: #555; font-size: 14px; }
  .bouton { min-height: 40px; padding: 9px 20px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .bouton-outline { min-height: 30px; padding: 4px 11px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font-weight: 600; cursor: pointer; }
  .bouton-outline:hover { background: #fdf0e3; }
  .notice { margin: 14px 0 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .jr-table { width: 100%; border-collapse: collapse; background: #fff; }
  .jr-table th, .jr-table td { padding: 9px 11px; border: 1px solid #d2d2d2; text-align: left; }
  .jr-table th { background: #686868; color: #fff; }
  .jr-table td.num { text-align: right; white-space: nowrap; }
  .jr-table td.actions { width: 1%; white-space: nowrap; }
  .code { display: inline-block; min-width: 38px; padding: 3px 8px; border-radius: 4px; background: #fdf0e3; border: 1px solid #f2b77a; color: #a14d00; font-weight: 700; text-align: center; letter-spacing: 1px; }
  .badge { display: inline-block; padding: 3px 8px; border-radius: 3px; font-size: 12px; font-weight: 700; }
  .badge.standard { background: #e9e9f3; color: #45456c; }
  .badge.cree { background: #e5eee5; color: #284d28; }
  .badge.historique { background: #e7e7e7; color: #555; }
  .muet { color: #888; font-size: 13px; }
  .table-scroll { overflow-x: auto; }
  .liens { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 14px; }
  .liens a { color: #c25a00; font-weight: 600; text-decoration: none; }
  .liens a:hover { text-decoration: underline; }
  @media (max-width: 760px) { .jr-wrap { width: calc(100% - 20px); margin-top: 16px; } .jr-card { padding: 17px; } .jr-form { grid-template-columns: 1fr; } }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Créer un journal</div>
<main class="jr-wrap">
  <section class="jr-card">
    <h1>Nouveau journal</h1>
    <p>Un journal regroupe les pièces de même nature (achats, ventes, banque, caisse…). Donnez-lui un code court et un libellé :
      il sera ensuite proposé dans <strong>Saisir une pièce</strong> et <strong>Saisie du journal</strong>.</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapperJournal($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapperJournal($erreur); ?></div><?php endif; ?>
    <form method="post" class="jr-form" autocomplete="off">
      <input type="hidden" name="csrf_token" value="<?php echo echapperJournal($jeton); ?>">
      <input type="hidden" name="action" value="creer">
      <label>Code journal <small>2 à 5 caractères</small>
        <input type="text" name="code_journal" id="code_journal" maxlength="5" pattern="[A-Za-z0-9]{2,5}" placeholder="Ex. BQ2" value="<?php echo echapperJournal($saisie['code_journal']); ?>" required>
      </label>
      <label>Libellé du journal <small>tel qu’il apparaîtra dans les listes</small>
        <input type="text" name="type_journal" id="type_journal" maxlength="50" placeholder="Ex. Banque Société Générale" value="<?php echo echapperJournal($saisie['type_journal']); ?>" required>
      </label>
      <button class="bouton" type="submit">Créer le journal</button>
      <div class="apercu" id="apercu" hidden>Aperçu : <span class="code" id="apercu-code"></span> <strong id="apercu-libelle"></strong></div>
    </form>
  </section>

  <section class="jr-card">
    <h2>Journaux disponibles (<?php echo count($journaux); ?>)</h2>
    <div class="table-scroll">
      <table class="jr-table">
        <thead><tr><th>Code</th><th>Libellé</th><th>Origine</th><th>Pièces</th><th>Lignes</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($journaux as $libelle => $code): ?>
            <?php
              $usage = $utilisation[$libelle] ?? ['lignes' => 0, 'pieces' => 0];
              $estStandard = array_key_exists($libelle, $standard);
              $estCree = !$estStandard && !empty($reperes[$libelle]);
            ?>
            <tr>
              <td><?php echo $code !== '' ? '<span class="code">' . echapperJournal($code) . '</span>' : '<span class="muet">—</span>'; ?></td>
              <td><?php echo echapperJournal($libelle); ?></td>
              <td>
                <?php if ($estStandard): ?><span class="badge standard">Standard</span>
                <?php elseif ($estCree): ?><span class="badge cree">Créé</span>
                <?php else: ?><span class="badge historique">Issu des écritures</span><?php endif; ?>
              </td>
              <td class="num"><?php echo (int) $usage['pieces']; ?></td>
              <td class="num"><?php echo (int) $usage['lignes']; ?></td>
              <td class="actions">
                <?php if ($estCree && $usage['lignes'] === 0): ?>
                  <form method="post" onsubmit="return confirm('Supprimer le journal « <?php echo echapperJournal(addslashes($libelle)); ?> » ?');">
                    <input type="hidden" name="csrf_token" value="<?php echo echapperJournal($jeton); ?>">
                    <input type="hidden" name="action" value="supprimer">
                    <input type="hidden" name="type_journal" value="<?php echo echapperJournal($libelle); ?>">
                    <button class="bouton-outline" type="submit">Supprimer</button>
                  </form>
                <?php elseif ($usage['lignes'] > 0): ?><span class="muet">Utilisé</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="muet" style="margin-top:10px">Les journaux standard ne peuvent pas être supprimés. Un journal créé ne peut être supprimé que tant qu’il ne contient aucune écriture.</p>
    <div class="liens">
      <a href="java2.php">→ Saisir une pièce</a>
      <a href="saisie_journal.php">→ Saisie du journal</a>
    </div>
  </section>
</main>
</div>
<script>
(function () {
  const code = document.getElementById('code_journal');
  const libelle = document.getElementById('type_journal');
  const apercu = document.getElementById('apercu');
  function maj() {
    code.value = code.value.toUpperCase().replace(/[^A-Z0-9]/g, '');
    const visible = code.value !== '' || libelle.value.trim() !== '';
    apercu.hidden = !visible;
    document.getElementById('apercu-code').textContent = code.value || '??';
    document.getElementById('apercu-libelle').textContent = libelle.value.trim() || 'Libellé du journal';
  }
  code.addEventListener('input', maj);
  libelle.addEventListener('input', maj);
  maj();
})();
</script>
</body>
</html>
