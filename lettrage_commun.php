<?php
// Lettrage des comptes (à la manière de Sage 100) : des lignes d'un même compte dont les débits
// égalent les crédits reçoivent un même code (AAA, AAB, …).
// Le lettrage est rangé dans une table à part : il reste possible sur un mois dont le journal est clôturé.

if (!function_exists('assurerLettrages')) {
    function assurerLettrages(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS lettrages (
            ligne_id INT UNSIGNED NOT NULL PRIMARY KEY,
            compte INT NOT NULL,
            lettre VARCHAR(6) NOT NULL,
            mode ENUM('manuel', 'automatique') NOT NULL DEFAULT 'manuel',
            lettre_le DATETIME NOT NULL,
            lettre_par VARCHAR(150) NOT NULL DEFAULT '',
            KEY idx_lettrages_compte_lettre (compte, lettre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Lignes d'écriture supprimées depuis : leur lettrage disparaît avec elles.
        $pdo->exec('DELETE l FROM lettrages l LEFT JOIN comptes_syscohada8 e ON e.id = l.ligne_id WHERE e.id IS NULL');
    }

    function lettrageTableExiste(PDO $pdo): bool
    {
        static $existe = null;
        if ($existe === true) {
            return true;
        }
        $existe = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lettrages'")->fetchColumn() > 0;
        return $existe;
    }

    // Code suivant : AAA, AAB, …, AAZ, ABA, …, ZZZ, puis AAAA…
    function lettreSuivante(?string $derniere): string
    {
        if ($derniere === null || $derniere === '') {
            return 'AAA';
        }
        $lettres = str_split(strtoupper($derniere));
        for ($i = count($lettres) - 1; $i >= 0; $i--) {
            if ($lettres[$i] !== 'Z') {
                $lettres[$i] = chr(ord($lettres[$i]) + 1);
                return implode('', $lettres);
            }
            $lettres[$i] = 'A';
        }
        return 'A' . implode('', $lettres);
    }

    function prochaineLettre(PDO $pdo, int $compte): string
    {
        $stmt = $pdo->prepare('SELECT lettre FROM lettrages WHERE compte = :compte ORDER BY LENGTH(lettre) DESC, lettre DESC LIMIT 1 FOR UPDATE');
        $stmt->execute([':compte' => $compte]);
        $derniere = $stmt->fetchColumn();
        return lettreSuivante($derniere === false ? null : (string) $derniere);
    }

    // Une pièce dont une ligne est lettrée ne peut plus être modifiée ni supprimée (il faut d'abord délettrer).
    function refusLettragePiece(PDO $pdo, int $piece): string
    {
        if ($piece <= 0 || !lettrageTableExiste($pdo)) {
            return '';
        }
        $stmt = $pdo->prepare('SELECT l.compte, l.lettre FROM lettrages l
            JOIN comptes_syscohada8 e ON e.id = l.ligne_id
            WHERE e.piece = :piece AND e.date IS NOT NULL LIMIT 1');
        $stmt->execute([':piece' => $piece]);
        $ligne = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ligne) {
            return '';
        }
        return 'La pièce n° ' . $piece . ' contient une ligne lettrée (compte ' . $ligne['compte'] . ', lettre ' . $ligne['lettre']
            . ') : délettrez-la d’abord (Traitement › Lettrage) avant de modifier ou supprimer la pièce.';
    }
}
