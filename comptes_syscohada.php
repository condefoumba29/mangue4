<?php
require_once __DIR__ . '/auth_guard.php';

function echapperPlanSyscohada($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function chargerComptesSyscohada(PDO $pdo, string $terme = '', int $limite = 0): array
{
    $where = "WHERE code IS NOT NULL AND TRIM(code) <> ''
        AND libelle IS NOT NULL AND TRIM(libelle) <> ''";
    $parametres = [];

    if ($terme !== '') {
        $where .= ' AND (code LIKE :code OR libelle LIKE :libelle)';
        $motif = '%' . $terme . '%';
        $parametres[':code'] = $motif;
        $parametres[':libelle'] = $motif;
    }

    $sql = "SELECT code, MAX(libelle) AS libelle, MAX(classe) AS classe
        FROM comptes_syscohada
        $where
        GROUP BY code
        ORDER BY code ASC";
    if ($limite > 0) {
        $sql .= ' LIMIT ' . $limite;
    }

    $requete = $pdo->prepare($sql);
    $requete->execute($parametres);
    return $requete->fetchAll();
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

    if (isset($_GET['ajax'])) {
        header('Content-Type: application/json; charset=utf-8');
        $terme = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($terme, 'UTF-8') > 100) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Recherche trop longue.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $compteTotal = $pdo->query(
            "SELECT COUNT(DISTINCT code) FROM comptes_syscohada
             WHERE code IS NOT NULL AND TRIM(code) <> ''
               AND libelle IS NOT NULL AND TRIM(libelle) <> ''"
        );
        $total = (int) $compteTotal->fetchColumn();

        if ($terme === '') {
            $comptes = chargerComptesSyscohada($pdo);
            $totalCorrespondances = count($comptes);
        } else {
            $requeteTotal = $pdo->prepare(
                "SELECT COUNT(DISTINCT code) FROM comptes_syscohada
                 WHERE code IS NOT NULL AND TRIM(code) <> ''
                   AND libelle IS NOT NULL AND TRIM(libelle) <> ''
                   AND (code LIKE :code OR libelle LIKE :libelle)"
            );
            $motif = '%' . $terme . '%';
            $requeteTotal->execute([':code' => $motif, ':libelle' => $motif]);
            $totalCorrespondances = (int) $requeteTotal->fetchColumn();
            $comptes = chargerComptesSyscohada($pdo, $terme, 100);
        }

        echo json_encode([
            'success' => true,
            'total' => $total,
            'correspondances' => $totalCorrespondances,
            'limite' => 100,
            'comptes' => $comptes,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    $comptes = chargerComptesSyscohada($pdo);
    $erreur = '';
} catch (Throwable $exception) {
    error_log('Plan comptable SYSCOHADA : ' . $exception->getMessage());
    if (isset($_GET['ajax'])) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Impossible de charger le plan comptable.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $comptes = [];
    $erreur = 'Impossible de charger les comptes SYSCOHADA. Vérifiez la connexion à la base mangue4.';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Plan comptable SYSCOHADA</title>
    <link rel="stylesheet" href="chelsea1.css">
    <link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
    <style>
        .plan-wrap { width:min(1200px,calc(100% - 32px)); margin:24px auto 48px; }
        .plan-card { padding:22px; border:1px solid #ccc; border-radius:7px; background:#fff; box-shadow:0 3px 12px #0000000d; }
        .plan-card h1 { margin:0 0 8px; color:#333; }
        .plan-intro { margin:0 0 18px; color:#666; }
        .plan-search { display:flex; flex-wrap:wrap; gap:10px; align-items:center; margin-bottom:14px; }
        .plan-search input { flex:1 1 300px; min-height:40px; padding:8px 11px; border:1px solid #aaa; border-radius:5px; font:inherit; }
        .plan-status { min-height:20px; margin:8px 0; color:#555; font-size:14px; }
        .plan-error { padding:10px 12px; border:1px solid #d8b1b1; border-radius:5px; background:#f8eaea; color:#702020; }
        .plan-table-wrap { max-height:72vh; overflow:auto; border:1px solid #d4d4d4; }
        .plan-table { width:100%; border-collapse:collapse; background:#fff; }
        .plan-table th,.plan-table td { padding:9px 11px; border-bottom:1px solid #ddd; text-align:left; }
        .plan-table th { position:sticky; top:0; z-index:1; background:#e5e5e5; }
        .plan-table tbody tr:nth-child(even) { background:#f7f7f7; }
        .plan-table .code { width:120px; white-space:nowrap; font-weight:700; }
        .plan-table .classe { width:90px; text-align:center; }
        @media(max-width:600px) {
            .plan-wrap { width:calc(100% - 18px); margin-top:12px; }
            .plan-card { padding:13px; }
            .plan-table th,.plan-table td { padding:7px 8px; }
        }
    </style>
</head>
<body>
<div class="java1">
    <?php require __DIR__ . '/menu_principal.php'; ?>
    <main class="plan-wrap">
        <section class="plan-card">
            <h1>Plan comptable SYSCOHADA</h1>
            <p class="plan-intro">Tous les comptes du plan comptable. La recherche instantanée porte sur le numéro et le libellé.</p>
            <label class="plan-search" for="recherche-plan">
                <span>Rechercher</span>
                <input id="recherche-plan" type="search" placeholder="Saisir un numéro ou un libellé…" autocomplete="off">
            </label>
            <div id="statut-plan" class="plan-status" role="status" aria-live="polite">
                <?php echo count($comptes); ?> comptes affichés.
            </div>
            <?php if ($erreur !== ''): ?>
                <div class="plan-error" role="alert"><?php echo echapperPlanSyscohada($erreur); ?></div>
            <?php endif; ?>
            <div class="plan-table-wrap">
                <table class="plan-table">
                    <thead>
                    <tr>
                        <th>Numéro</th>
                        <th>Libellé</th>
                        <th class="classe">Classe</th>
                    </tr>
                    </thead>
                    <tbody id="lignes-plan">
                    <?php foreach ($comptes as $compte): ?>
                        <tr>
                            <td class="code"><?php echo echapperPlanSyscohada($compte['code']); ?></td>
                            <td><?php echo echapperPlanSyscohada($compte['libelle']); ?></td>
                            <td class="classe"><?php echo (int) $compte['classe']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</div>
<script>
(() => {
    const champ = document.getElementById('recherche-plan');
    const lignes = document.getElementById('lignes-plan');
    const statut = document.getElementById('statut-plan');
    let temporisateur;
    let requeteActive;

    function echapperHtml(valeur) {
        return String(valeur ?? '').replace(/[&<>"']/g, caractere => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
        })[caractere]);
    }

    function afficherComptes(comptes) {
        lignes.innerHTML = comptes.map(compte => `
            <tr>
                <td class="code">${echapperHtml(compte.code)}</td>
                <td>${echapperHtml(compte.libelle)}</td>
                <td class="classe">${Number(compte.classe) || 0}</td>
            </tr>`).join('');
    }

    champ.addEventListener('input', () => {
        clearTimeout(temporisateur);
        temporisateur = setTimeout(async () => {
            if (requeteActive) requeteActive.abort();
            requeteActive = new AbortController();
            statut.textContent = 'Recherche en cours…';
            const parametres = new URLSearchParams({ajax: '1', q: champ.value.trim()});
            try {
                const reponse = await fetch(`comptes_syscohada.php?${parametres}`, {
                    headers: {'Accept': 'application/json'},
                    signal: requeteActive.signal
                });
                const donnees = await reponse.json();
                if (!reponse.ok || !donnees.success) throw new Error(donnees.message || 'Recherche impossible.');
                afficherComptes(donnees.comptes);
                const affiche = donnees.comptes.length;
                statut.textContent = donnees.correspondances > affiche
                    ? `${affiche} résultats affichés sur ${donnees.correspondances} correspondances. Affinez votre recherche.`
                    : `${affiche} compte(s) trouvé(s) sur ${donnees.total}.`;
            } catch (erreur) {
                if (erreur.name !== 'AbortError') statut.textContent = 'La recherche est momentanément indisponible.';
            }
        }, 180);
    });
})();
</script>
</body>
</html>