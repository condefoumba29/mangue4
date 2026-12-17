<?php
// Clôture mensuelle des journaux (comme dans Sage) : une clôture ne peut jamais être levée.
//   - partielle : les écritures existantes du journal pour le mois ne peuvent plus être modifiées
//                 ni supprimées ; on peut encore en AJOUTER ;
//   - totale    : plus aucun ajout, aucune modification, aucune suppression.
// Une clôture partielle peut seulement être renforcée en clôture totale.
//
// La règle est appliquée deux fois :
//   1. par des déclencheurs MySQL sur comptes_syscohada8 (impossible à contourner, quelle que soit la page) ;
//   2. par des contrôles dans les pages, pour afficher un message clair avant toute tentative.

require_once __DIR__ . '/lettrage_commun.php';

const CJ_MESSAGE_AJOUT = 'Journal clôturé définitivement (clôture totale) pour ce mois : aucune écriture ne peut y être ajoutée.';
const CJ_MESSAGE_MODIF = 'Journal clôturé pour ce mois : ses écritures ne peuvent plus être modifiées ni supprimées.';

const CJ_MOIS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

// Crée la table des clôtures et les déclencheurs de protection (une seule fois par requête).
// À appeler HORS transaction : la création d'un déclencheur valide la transaction en cours.
function assurerCloturesJournaux(PDO $pdo): void
{
    static $pret = false;
    if ($pret) {
        return;
    }
    $pret = true;

    // Même jeu de caractères que la colonne type_journal, pour comparer sans conflit de collation.
    $colonne = $pdo->query("SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comptes_syscohada8' AND COLUMN_NAME = 'type_journal'")->fetch(PDO::FETCH_ASSOC);
    $jeu = preg_match('/^\w+$/', (string) ($colonne['CHARACTER_SET_NAME'] ?? '')) ? $colonne['CHARACTER_SET_NAME'] : 'utf8mb4';
    $collation = preg_match('/^\w+$/', (string) ($colonne['COLLATION_NAME'] ?? '')) ? $colonne['COLLATION_NAME'] : 'utf8mb4_unicode_ci';

    $pdo->exec("CREATE TABLE IF NOT EXISTS clotures_journaux (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        journal VARCHAR(100) CHARACTER SET $jeu COLLATE $collation NOT NULL,
        annee SMALLINT UNSIGNED NOT NULL,
        mois TINYINT UNSIGNED NOT NULL,
        niveau ENUM('partielle', 'totale') NOT NULL,
        partielle_le DATETIME NULL,
        partielle_par VARCHAR(150) NULL,
        totale_le DATETIME NULL,
        totale_par VARCHAR(150) NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_cloture_journal_mois (journal, annee, mois)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // La table n'accepte ni suppression ni retour de « totale » à « partielle » : une clôture est définitive.
    $existe = static function (PDO $pdo, string $nom): bool {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :nom');
        $stmt->execute([':nom' => $nom]);
        return (int) $stmt->fetchColumn() > 0;
    };
    $cloture = static fn(string $ligne, string $niveaux) => "EXISTS (SELECT 1 FROM clotures_journaux c
        WHERE c.journal = TRIM($ligne.type_journal) AND c.annee = YEAR($ligne.date) AND c.mois = MONTH($ligne.date)
          AND c.niveau IN ($niveaux))";
    $declencheurs = [
        'cloture_journal_insert' => "CREATE TRIGGER cloture_journal_insert BEFORE INSERT ON comptes_syscohada8 FOR EACH ROW
            BEGIN
                IF NEW.date IS NOT NULL AND " . $cloture('NEW', "'totale'") . " THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '" . CJ_MESSAGE_AJOUT . "';
                END IF;
            END",
        'cloture_journal_update' => "CREATE TRIGGER cloture_journal_update BEFORE UPDATE ON comptes_syscohada8 FOR EACH ROW
            BEGIN
                IF (OLD.date IS NOT NULL AND " . $cloture('OLD', "'partielle', 'totale'") . ")
                   OR (NEW.date IS NOT NULL AND " . $cloture('NEW', "'totale'") . ") THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '" . CJ_MESSAGE_MODIF . "';
                END IF;
            END",
        'cloture_journal_delete' => "CREATE TRIGGER cloture_journal_delete BEFORE DELETE ON comptes_syscohada8 FOR EACH ROW
            BEGIN
                IF OLD.date IS NOT NULL AND " . $cloture('OLD', "'partielle', 'totale'") . " THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '" . CJ_MESSAGE_MODIF . "';
                END IF;
            END",
        'cloture_journal_definitive_delete' => "CREATE TRIGGER cloture_journal_definitive_delete BEFORE DELETE ON clotures_journaux FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Une clôture de journal est définitive : elle ne peut pas être levée.';
            END",
        'cloture_journal_definitive_update' => "CREATE TRIGGER cloture_journal_definitive_update BEFORE UPDATE ON clotures_journaux FOR EACH ROW
            BEGIN
                IF OLD.niveau = 'totale' OR NEW.journal <> OLD.journal OR NEW.annee <> OLD.annee OR NEW.mois <> OLD.mois THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Une clôture de journal est définitive : elle ne peut pas être levée.';
                END IF;
            END",
    ];
    foreach ($declencheurs as $nom => $sql) {
        if ($existe($pdo, $nom)) {
            continue;
        }
        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            // Droits insuffisants pour créer un déclencheur : les contrôles des pages restent actifs.
            error_log('Clôture des journaux, déclencheur ' . $nom . ' : ' . $exception->getMessage());
        }
    }
}

// Vrai si la table des clôtures existe. Simple lecture (aucune création) : utilisable dans une transaction.
function cjTableExiste(PDO $pdo): bool
{
    static $existe = null;
    if ($existe === true) {
        return true;
    }
    $existe = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clotures_journaux'")->fetchColumn() > 0;
    return $existe;
}

// Niveau de clôture d'un journal pour le mois d'une date : '' (ouvert), 'partielle' ou 'totale'.
function statutClotureJournal(PDO $pdo, string $journal, string $date): string
{
    if (!preg_match('/^(\d{4})-(\d{2})-\d{2}/', $date, $m) || !cjTableExiste($pdo)) {
        return '';
    }
    $stmt = $pdo->prepare('SELECT niveau FROM clotures_journaux WHERE journal = :journal AND annee = :annee AND mois = :mois');
    $stmt->execute([':journal' => trim($journal), ':annee' => (int) $m[1], ':mois' => (int) $m[2]]);
    return (string) ($stmt->fetchColumn() ?: '');
}

// Message de refus si on ne peut pas AJOUTER d'écriture dans ce journal à cette date, sinon ''.
function refusAjoutJournal(PDO $pdo, string $journal, string $date): string
{
    if (statutClotureJournal($pdo, $journal, $date) !== 'totale') {
        return '';
    }
    return 'Le journal « ' . trim($journal) . ' » est clôturé définitivement pour ' . cjLibelleMois($date)
        . ' : aucune écriture ne peut y être ajoutée.';
}

// Message de refus si une pièce contient au moins une ligne dans un journal-mois clôturé
// (partiel ou total) : elle ne peut alors plus être modifiée ni supprimée. Sinon ''.
function refusModificationPiece(PDO $pdo, int $piece, ?string $journal = null): string
{
    $refusLettrage = refusLettragePiece($pdo, $piece);
    if ($refusLettrage !== '') {
        return $refusLettrage;
    }
    if ($piece <= 0 || !cjTableExiste($pdo)) {
        return '';
    }
    $sql = 'SELECT TRIM(e.type_journal) AS journal, e.date, c.niveau
        FROM comptes_syscohada8 e
        JOIN clotures_journaux c ON c.journal = TRIM(e.type_journal) AND c.annee = YEAR(e.date) AND c.mois = MONTH(e.date)
        WHERE e.piece = :piece AND e.date IS NOT NULL';
    $parametres = [':piece' => $piece];
    if ($journal !== null) {
        $sql .= ' AND TRIM(e.type_journal) = :journal';
        $parametres[':journal'] = trim($journal);
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($parametres);
    $ligne = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ligne) {
        return '';
    }
    return 'La pièce n° ' . $piece . ' appartient au journal « ' . $ligne['journal'] . ' » de ' . cjLibelleMois((string) $ligne['date'])
        . ', clôturé (' . ($ligne['niveau'] === 'totale' ? 'clôture totale' : 'clôture partielle')
        . ') : elle ne peut plus être modifiée ni supprimée.';
}

// Message lisible si l'erreur vient d'un déclencheur de clôture des journaux, sinon null.
function messageClotureJournal(Throwable $exception): ?string
{
    $texte = $exception->getMessage();
    foreach ([CJ_MESSAGE_AJOUT, CJ_MESSAGE_MODIF, 'Une clôture de journal est définitive'] as $message) {
        if (str_contains($texte, $message)) {
            return str_starts_with($message, 'Une clôture') ? 'Une clôture de journal est définitive : elle ne peut pas être levée.' : $message;
        }
    }
    return null;
}

function cjLibelleMois(string $date): string
{
    return CJ_MOIS[(int) substr($date, 5, 2)] . ' ' . substr($date, 0, 4);
}
