<?php
// Numérotation successive des pièces comptables (2, 3, 4, ...), commune à toutes les pages de saisie.
// Le dernier numéro attribué est conservé dans la table compteur_pieces (une seule ligne, id = 1).
// Les numéros déjà présents dans comptes_syscohada8 (anciennes pièces) sont sautés.
// Les plages spéciales (clôture 1 700 000 000+, amortissements 2 000 000 000+) ne sont pas concernées.

function assurerCompteurPieces(PDO $pdo): void
{
    static $pret = false;
    if ($pret) {
        return;
    }
    $existe = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'compteur_pieces'"
    )->fetchColumn();
    if ($existe === 0) {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('Le compteur de pièces doit être créé avant l’ouverture d’une transaction.');
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS compteur_pieces (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            dernier INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB');
        // Les pièces 0 et 1 sont réservées : la première pièce portera le n° 2.
        $pdo->exec('INSERT IGNORE INTO compteur_pieces (id, dernier) VALUES (1, 1)');
    }
    $pret = true;
}

function prochainNumeroPiece(PDO $pdo): int
{
    assurerCompteurPieces($pdo);
    $increment = $pdo->prepare('UPDATE compteur_pieces SET dernier = LAST_INSERT_ID(dernier + 1) WHERE id = 1');
    $verifier = $pdo->prepare('SELECT 1 FROM comptes_syscohada8 WHERE piece = :piece LIMIT 1');
    do {
        $increment->execute();
        $numero = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
        $verifier->execute([':piece' => $numero]);
        $dejaPris = (bool) $verifier->fetchColumn();
        $verifier->closeCursor();
    } while ($dejaPris);
    return $numero;
}

// Numéro que recevra la prochaine pièce, sans le réserver (pour l'affichage).
function apercuProchainNumeroPiece(PDO $pdo): int
{
    assurerCompteurPieces($pdo);
    $numero = (int) $pdo->query('SELECT dernier FROM compteur_pieces WHERE id = 1')->fetchColumn();
    $verifier = $pdo->prepare('SELECT 1 FROM comptes_syscohada8 WHERE piece = :piece LIMIT 1');
    do {
        $numero++;
        $verifier->execute([':piece' => $numero]);
        $dejaPris = (bool) $verifier->fetchColumn();
        $verifier->closeCursor();
    } while ($dejaPris);
    return $numero;
}

// Rend un numéro non utilisé (pièce abandonnée) s'il est le dernier attribué, pour éviter un trou.
function libererNumeroPiece(PDO $pdo, int $numero): void
{
    assurerCompteurPieces($pdo);
    $verifier = $pdo->prepare('SELECT 1 FROM comptes_syscohada8 WHERE piece = :piece LIMIT 1');
    $verifier->execute([':piece' => $numero]);
    if ($verifier->fetchColumn()) {
        return;
    }
    $pdo->prepare('UPDATE compteur_pieces SET dernier = dernier - 1 WHERE id = 1 AND dernier = :numero AND dernier > 1')
        ->execute([':numero' => $numero]);
}
