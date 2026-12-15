<?php
// Outils communs à la gestion de la trésorerie et au rapprochement bancaire (à inclure avec require_once).

    // Catégories SYSCOHADA de la classe 5 (préfixe à deux chiffres).
    const TRESO_CATEGORIES = [
        '50' => 'Titres de placement',
        '51' => 'Valeurs à encaisser',
        '52' => 'Banques',
        '53' => 'Établissements financiers et assimilés',
        '54' => 'Instruments de trésorerie',
        '56' => 'Banques, crédits de trésorerie et d’escompte',
        '57' => 'Caisse',
        '58' => 'Régies d’avances, accréditifs et virements internes',
        '59' => 'Dépréciations des comptes de trésorerie',
    ];

    // Comptes concernés par le rapprochement bancaire (ils reçoivent un relevé de la banque).
    const TRESO_COMPTES_BANCAIRES = ['52', '53', '56'];

    // Journaux qui ne sont pas des mouvements réels : clôture et à-nouveau.
    const TRESO_FILTRE_MOUVEMENTS = "LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('clôture', 'cloture', 'à nouveau', 'a nouveau')";

    function tresoEchapper($valeur): string
    {
        return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
    }

    function tresoMontant($valeur): string
    {
        return number_format((float) $valeur, 0, ',', ' ');
    }

    function tresoDateFr(string $date): string
    {
        $objet = DateTimeImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10));
        return $objet ? $objet->format('d/m/Y') : $date;
    }

    function tresoDateValide(string $date): bool
    {
        $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $objet !== false && $objet->format('Y-m-d') === $date;
    }

    // Préfixe à deux chiffres d'un compte de trésorerie (ex. 5211 -> 52), ou null hors classe 5.
    function tresoPrefixe(string $compte): ?string
    {
        if (strlen($compte) < 2 || !ctype_digit($compte) || $compte[0] !== '5') {
            return null;
        }
        $prefixe = substr($compte, 0, 2);
        return isset(TRESO_CATEGORIES[$prefixe]) ? $prefixe : null;
    }

    function tresoTableExiste(PDO $pdo, string $table): bool
    {
        $requete = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
        $requete->execute([':table' => $table]);
        return (bool) $requete->fetchColumn();
    }

    // Date de départ du solde d'un compte de bilan au $date : la date du dernier à-nouveau généré
    // par une clôture (même règle que fin_exercice.php). null si aucun exercice n'a été clôturé avant.
    function tresoDateDepartSolde(PDO $pdo, string $date): ?string
    {
        if (!tresoTableExiste($pdo, 'exercices_comptables')) {
            return null;
        }
        $requete = $pdo->prepare('SELECT MAX(date_ouverture) FROM exercices_comptables WHERE date_ouverture <= :date');
        $requete->execute([':date' => $date]);
        $depart = $requete->fetchColumn();
        return $depart ? (string) $depart : null;
    }

    // Solde comptable (débit − crédit) des comptes de classe 5 au $date inclus, compte par compte.
    // Après une clôture, le solde repart de l'à-nouveau : les écritures antérieures ne sont pas recomptées.
    function tresoSoldesAu(PDO $pdo, string $date, ?string $compte = null): array
    {
        $sql = "SELECT TRIM(CAST(compte AS CHAR)) AS compte, SUM(COALESCE(debit, 0) - COALESCE(credit, 0)) AS solde
                FROM comptes_syscohada8
                WHERE date IS NOT NULL AND date <= :date AND compte <> 0
                  AND LEFT(TRIM(CAST(compte AS CHAR)), 1) = '5'
                  AND LOWER(TRIM(COALESCE(type_journal, ''))) NOT IN ('clôture', 'cloture')";
        $parametres = [':date' => $date];
        $depart = tresoDateDepartSolde($pdo, $date);
        if ($depart !== null) {
            $sql .= ' AND date >= :depart';
            $parametres[':depart'] = $depart;
        }
        if ($compte !== null) {
            $sql .= ' AND compte = :compte';
            $parametres[':compte'] = $compte;
        }
        $sql .= ' GROUP BY TRIM(CAST(compte AS CHAR))';
        $requete = $pdo->prepare($sql);
        $requete->execute($parametres);
        $soldes = [];
        foreach ($requete->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $soldes[(string) $ligne['compte']] = (float) $ligne['solde'];
        }
        return $soldes;
    }
