<?php
// Journal d'audit complet : « qui a fait quoi, quand, depuis où ».
//
// 1. Toute modification des données (ajout, modification, suppression) est enregistrée par des
//    déclencheurs MySQL/MariaDB sur les tables de l'application, avec les valeurs avant et après.
//    Rien ne peut y échapper, quelle que soit la page (et même un accès direct à la base apparaît,
//    comme « Hors application »).
// 2. L'identité de l'utilisateur est transmise à la base à chaque connexion PDO (classe PdoAudite) :
//    @audit_uid, @audit_nom, @audit_ip, @audit_page.
// 3. Les événements sans modification de données (connexions, déconnexions, exports) sont
//    enregistrés par auditerEvenement().
// 4. Le journal est en ajout seul : des déclencheurs refusent toute modification ou suppression.

if (!defined('AUDIT_VERSION')) {
    define('AUDIT_VERSION', '2');

    // Tables suivies. Les tables techniques (tentatives de connexion, compteur de pièces) ne le sont pas.
    define('AUDIT_TABLES', [
        'comptes_syscohada8', 'comptes_syscohada', 'plan_tiers',
        'documents_commerciaux', 'documents_commerciaux_lignes', 'documents_reglements',
        'declarations_tva', 'exercices_comptables', 'exercices_periodes', 'clotures_journaux',
        'utilisateurs_application', 'immobilisations', 'amortissement_dotations', 'lettrages',
        'rapprochements_bancaires', 'rapprochement_pointages', 'regularisation_documents', 'regularisation_lignes',
        'stock_articles', 'stock_mouvements', 'budget_compte', 'axes_analytiques', 'sections_analytiques',
        'ecritures_analytique', 'ventilations_analytiques', 'gestion_analytique',
        'entite_identification', 'facturation_parametres',
    ]);

    // Colonnes jamais recopiées en clair dans le journal.
    define('AUDIT_COLONNES_SECRETES', ['mot_de_passe', 'password', 'mdp', 'secret', 'token', 'jeton']);

    class PdoAudite extends PDO
    {
        public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null)
        {
            parent::__construct($dsn, $username, $password, $options ?? []);
            auditPreparerConnexion($this);
            // Lit une fois par requête la monnaie, les décimales et la longueur des comptes (monnaie.php).
            if (function_exists('dossierParametres')) {
                dossierParametres($this);
            }
        }
    }

    function auditUtilisateur(): array
    {
        $id = (int) ($_SESSION['utilisateur_id'] ?? 0);
        return [
            'id' => $id > 0 ? $id : null,
            'nom' => $id > 0 ? mb_substr((string) ($_SESSION['utilisateur_nom'] ?? ('Utilisateur ' . $id)), 0, 150) : null,
            'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'page' => mb_substr(basename((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? '')), PHP_URL_PATH)), 0, 190),
        ];
    }

    // Transmet l'identité à la base (lue par les déclencheurs) et installe l'audit si besoin.
    function auditPreparerConnexion(PDO $pdo): void
    {
        try {
            $u = auditUtilisateur();
            $pdo->prepare('SET @audit_uid = :id, @audit_nom = :nom, @audit_ip = :ip, @audit_page = :page')
                ->execute([':id' => $u['id'], ':nom' => $u['nom'] ?? 'Visiteur non connecté', ':ip' => $u['ip'], ':page' => $u['page']]);
            auditInstaller($pdo);
        } catch (Throwable $exception) {
            error_log('Audit : ' . $exception->getMessage());
        }
    }

    function auditColonneSecrete(string $colonne): bool
    {
        foreach (AUDIT_COLONNES_SECRETES as $motif) {
            if (stripos($colonne, $motif) !== false) {
                return true;
            }
        }
        return false;
    }

    function auditCreerTable(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS journal_audit (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            evenement VARCHAR(100) NOT NULL,
            utilisateur_id BIGINT UNSIGNED NULL,
            utilisateur_nom VARCHAR(150) NULL,
            exercice INT NULL,
            piece INT NULL,
            ancien_type VARCHAR(100) NULL,
            ancien_compte VARCHAR(100) NULL,
            detail TEXT NULL,
            adresse_ip VARCHAR(45) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_audit_evenement_date (evenement, created_at),
            KEY idx_audit_exercice (exercice)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $existantes = $pdo->query("SELECT column_name FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'journal_audit'")->fetchAll(PDO::FETCH_COLUMN);
        $existantes = array_map('strtolower', $existantes);
        $ajouts = [
            'page' => 'VARCHAR(190) NULL',
            'table_cible' => 'VARCHAR(64) NULL',
            'operation' => 'VARCHAR(20) NULL',
            'cle_ligne' => 'VARCHAR(64) NULL',
            'avant' => 'LONGTEXT NULL',
            'apres' => 'LONGTEXT NULL',
        ];
        foreach ($ajouts as $colonne => $definition) {
            if (!in_array($colonne, $existantes, true)) {
                $pdo->exec('ALTER TABLE journal_audit ADD COLUMN ' . $colonne . ' ' . $definition);
            }
        }
        $index = $pdo->query("SELECT COUNT(*) FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = 'journal_audit' AND index_name = 'idx_audit_date'")->fetchColumn();
        if ((int) $index === 0) {
            $pdo->exec('ALTER TABLE journal_audit ADD KEY idx_audit_date (created_at), ADD KEY idx_audit_table (table_cible, cle_ligne), ADD KEY idx_audit_piece (piece)');
        }
    }

    // Installe (ou met à jour) les déclencheurs. Vérifié une fois par session : la signature
    // (version + colonnes des tables suivies) est comparée à celle enregistrée dans la base.
    function auditInstaller(PDO $pdo, bool $forcer = false): void
    {
        $session = session_status() === PHP_SESSION_ACTIVE;
        if (!$forcer && $session && ($_SESSION['audit_installe'] ?? '') === AUDIT_VERSION . '|' . BDD_NOM) {
            return;
        }

        $colonnes = [];
        $requete = $pdo->query("SELECT table_name AS t, column_name AS c, column_key AS k
            FROM information_schema.columns WHERE table_schema = DATABASE()
            ORDER BY table_name, ordinal_position");
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $ligne = array_change_key_case($ligne, CASE_LOWER);
            if (in_array($ligne['t'], AUDIT_TABLES, true)) {
                $colonnes[$ligne['t']][] = ['nom' => $ligne['c'], 'cle' => $ligne['k'] === 'PRI'];
            }
        }
        $signature = hash('sha256', AUDIT_VERSION . json_encode($colonnes));

        $pdo->exec("CREATE TABLE IF NOT EXISTS audit_parametres (
            cle VARCHAR(50) NOT NULL PRIMARY KEY,
            valeur VARCHAR(255) NOT NULL,
            modifie_le TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $actuelle = $pdo->query("SELECT valeur FROM audit_parametres WHERE cle = 'signature'")->fetchColumn();

        if ($forcer || $actuelle !== $signature) {
            if ((int) $pdo->query("SELECT GET_LOCK('audit_installation', 10)")->fetchColumn() !== 1) {
                return;
            }
            try {
                auditCreerTable($pdo);
                foreach ($colonnes as $table => $liste) {
                    auditCreerDeclencheurs($pdo, $table, $liste);
                }
                // Journal en ajout seul.
                $pdo->exec('DROP TRIGGER IF EXISTS audit_journal_interdire_modification');
                $pdo->exec("CREATE TRIGGER audit_journal_interdire_modification BEFORE UPDATE ON journal_audit FOR EACH ROW
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Le journal d''audit ne peut pas être modifié.'");
                $pdo->exec('DROP TRIGGER IF EXISTS audit_journal_interdire_suppression');
                $pdo->exec("CREATE TRIGGER audit_journal_interdire_suppression BEFORE DELETE ON journal_audit FOR EACH ROW
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Le journal d''audit ne peut pas être supprimé.'");
                $pdo->prepare("INSERT INTO audit_parametres (cle, valeur) VALUES ('signature', :s)
                    ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)")->execute([':s' => $signature]);
            } finally {
                $pdo->query("SELECT RELEASE_LOCK('audit_installation')");
            }
        }
        if ($session) {
            $_SESSION['audit_installe'] = AUDIT_VERSION . '|' . BDD_NOM;
        }
    }

    function auditCreerDeclencheurs(PDO $pdo, string $table, array $colonnes): void
    {
        $q = static fn(string $nom): string => '`' . str_replace('`', '``', $nom) . '`';
        $texte = static fn(string $valeur): string => "'" . str_replace("'", "''", $valeur) . "'";
        $cle = null;
        $aPiece = false;
        foreach ($colonnes as $colonne) {
            if ($colonne['cle'] && $cle === null) {
                $cle = $colonne['nom'];
            }
            if ($colonne['nom'] === 'piece') {
                $aPiece = true;
            }
        }

        $json = static function (string $ligne, bool $modification = false) use ($colonnes, $q, $texte): string {
            $paires = [];
            foreach ($colonnes as $colonne) {
                $valeur = $ligne . '.' . $q($colonne['nom']);
                if (auditColonneSecrete($colonne['nom'])) {
                    // Jamais la valeur : seulement « *** », et « *** (modifié) » si elle a changé.
                    $valeur = $modification
                        ? "IF(OLD." . $q($colonne['nom']) . " <=> NEW." . $q($colonne['nom']) . ", '***', '*** (modifié)')"
                        : "IF($valeur IS NULL, NULL, '***')";
                }
                $paires[] = $texte($colonne['nom']) . ', ' . $valeur;
            }
            return 'JSON_OBJECT(' . implode(', ', $paires) . ')';
        };
        $differences = [];
        foreach ($colonnes as $colonne) {
            $differences[] = 'NOT (OLD.' . $q($colonne['nom']) . ' <=> NEW.' . $q($colonne['nom']) . ')';
        }

        $insertion = static function (string $operation, string $ligneCle, ?string $avant, ?string $apres) use ($table, $cle, $aPiece, $q, $texte): string {
            $evenement = ['AJOUT' => 'DONNEES_AJOUT', 'MODIFICATION' => 'DONNEES_MODIFICATION', 'SUPPRESSION' => 'DONNEES_SUPPRESSION'][$operation];
            return 'INSERT INTO journal_audit (evenement, utilisateur_id, utilisateur_nom, adresse_ip, page, table_cible, operation, cle_ligne, piece, avant, apres)
                VALUES (' . $texte($evenement) . ", @audit_uid, COALESCE(@audit_nom, 'Hors application (accès direct à la base)'),
                    @audit_ip, @audit_page, " . $texte($table) . ', ' . $texte($operation) . ', '
                . ($cle !== null ? 'CAST(' . $ligneCle . '.' . $q($cle) . ' AS CHAR)' : 'NULL') . ', '
                . ($aPiece ? $ligneCle . '.`piece`' : 'NULL') . ', '
                . ($avant ?? 'NULL') . ', ' . ($apres ?? 'NULL') . ')';
        };

        $base = 'audit_' . substr($table, 0, 50);
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $q($base . '_ajout'));
        $pdo->exec('CREATE TRIGGER ' . $q($base . '_ajout') . ' AFTER INSERT ON ' . $q($table) . ' FOR EACH ROW '
            . $insertion('AJOUT', 'NEW', null, $json('NEW')));
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $q($base . '_modif'));
        $pdo->exec('CREATE TRIGGER ' . $q($base . '_modif') . ' AFTER UPDATE ON ' . $q($table) . ' FOR EACH ROW BEGIN IF '
            . implode(' OR ', $differences) . ' THEN ' . $insertion('MODIFICATION', 'NEW', $json('OLD'), $json('NEW', true)) . '; END IF; END');
        $pdo->exec('DROP TRIGGER IF EXISTS ' . $q($base . '_suppr'));
        $pdo->exec('CREATE TRIGGER ' . $q($base . '_suppr') . ' AFTER DELETE ON ' . $q($table) . ' FOR EACH ROW '
            . $insertion('SUPPRESSION', 'OLD', $json('OLD'), null));
    }

    // Événement applicatif (connexion, déconnexion, export…). Ne bloque jamais la page.
    function auditerEvenement(PDO $pdo, string $evenement, string $detail, array $options = []): void
    {
        try {
            $u = auditUtilisateur();
            $pdo->prepare('INSERT INTO journal_audit (evenement, utilisateur_id, utilisateur_nom, adresse_ip, page, detail, piece, exercice)
                           VALUES (:evenement, :id, :nom, :ip, :page, :detail, :piece, :exercice)')
                ->execute([
                    ':evenement' => $evenement,
                    ':id' => $options['utilisateur_id'] ?? $u['id'],
                    ':nom' => mb_substr((string) ($options['utilisateur_nom'] ?? $u['nom'] ?? 'Visiteur non connecté'), 0, 150),
                    ':ip' => $u['ip'],
                    ':page' => $options['page'] ?? $u['page'],
                    ':detail' => mb_substr($detail, 0, 2000),
                    ':piece' => $options['piece'] ?? null,
                    ':exercice' => $options['exercice'] ?? null,
                ]);
        } catch (Throwable $exception) {
            error_log('Audit (' . $evenement . ') : ' . $exception->getMessage());
        }
    }

    function auditConnexionBase(): PDO
    {
        return new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
