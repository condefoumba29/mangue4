<?php
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/numerotation_pieces.php';
require_once __DIR__ . '/controle_dates.php';
require_once __DIR__ . '/cloture_journaux_commun.php';

// Immobilisations et amortissements linéaires (prorata temporis au jour).
// Les dotations sont imputées automatiquement (journal OD, type « Amortissement ») pour chaque exercice
// écoulé ou en cours non clôturé ; les exercices futurs le seront à leur tour, à l'ouverture de la page.

$pdo = null;
$erreur = '';
$succes = '';
$avertissements = [];
$immobilisations = [];
$dotationsParImmo = [];
$comptes = [];
$anneeCourante = anneeComptableParDefaut();
$exerciceDemande = trim((string) ($_POST['exercice'] ?? $_GET['exercice'] ?? ''));
if (preg_match('/^\d{4}$/', $exerciceDemande) && (int) $exerciceDemande >= 1900 && (int) $exerciceDemande <= 2200) {
    $anneeCourante = (int) $exerciceDemande;
}
$saisie = [
    'designation' => '',
    'compte_immobilisation' => '2441',
    'date_mise_service' => date('Y-m-d'),
    'valeur_origine' => '',
    'valeur_residuelle' => '0',
    'duree_annees' => '5',
    'compte_dotation' => '6813',
    'compte_amortissement' => '2844',
];

function echapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function montant($valeur): string
{
    return montantFormate((float) $valeur);
}

function dateFr(string $date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $objet ? $objet->format('d/m/Y') : $date;
}

function exerciceClos(PDO $pdo, int $annee): bool
{
    static $cache = [];
    if (!array_key_exists($annee, $cache)) {
        $stmt = $pdo->prepare('SELECT 1 FROM exercices_comptables WHERE exercice = :annee LIMIT 1');
        $stmt->execute([':annee' => $annee]);
        $cache[$annee] = (bool) $stmt->fetchColumn();
    }
    return $cache[$annee];
}

// Exercices comptables (« Créer un exercice »), chargés une fois la base ouverte.
$GLOBALS['amortExercices'] = [];

// Périodes d'exercice couvrant [$debut, $finExclusive[ : les exercices définis ; avant le premier,
// des années civiles (numérotées à rebours) ; après le dernier, des périodes de 12 mois.
// Sans exercice défini : années civiles. Chaque période : [numero, debut, finExclusive].
function periodesExercices(DateTimeImmutable $debut, DateTimeImmutable $finExclusive): array
{
    $definis = $GLOBALS['amortExercices'] ?? [];
    $periodes = [];
    if (!$definis) {
        for ($annee = (int) $debut->format('Y'); $annee <= (int) $finExclusive->modify('-1 day')->format('Y'); $annee++) {
            $periodes[] = [$annee, new DateTimeImmutable($annee . '-01-01'), new DateTimeImmutable(($annee + 1) . '-01-01')];
        }
        return $periodes;
    }
    $premier = $definis[0];
    $premierDebut = new DateTimeImmutable($premier['date_debut']);
    // Avant le premier exercice défini : années civiles, la dernière s'arrêtant la veille du premier exercice.
    $avant = [];
    $borne = $premierDebut;
    $numero = (int) $premier['exercice'];
    while ($borne > $debut) {
        $numero--;
        $debutCivil = new DateTimeImmutable($borne->modify('-1 day')->format('Y') . '-01-01');
        $avant[] = [$numero, $debutCivil, $borne];
        $borne = $debutCivil;
    }
    $periodes = array_reverse($avant);
    foreach ($definis as $exercice) {
        $periodes[] = [(int) $exercice['exercice'], new DateTimeImmutable($exercice['date_debut']), (new DateTimeImmutable($exercice['date_fin']))->modify('+1 day')];
    }
    // Après le dernier exercice défini : périodes de 12 mois.
    [$numero, , $borne] = end($periodes);
    while ($borne < $finExclusive) {
        $numero++;
        $periodes[] = [$numero, $borne, $borne->modify('+1 year')];
        $borne = $borne->modify('+1 year');
    }
    return $periodes;
}

// Période (dates) d'un exercice donné par son numéro, ou null.
function periodeExerciceAmort(int $numero): ?array
{
    $debut = new DateTimeImmutable(max(1901, $numero - 3) . '-01-01');
    foreach (periodesExercices($debut, new DateTimeImmutable(($numero + 3) . '-01-01')) as [$n, $d, $f]) {
        if ($n === $numero) {
            return ['debut' => $d->format('Y-m-d'), 'fin' => $f->modify('-1 day')->format('Y-m-d')];
        }
    }
    return null;
}

// Plan linéaire au prorata des jours, par exercice comptable, arrondi à la précision de la monnaie : la dernière dotation
// absorbe les arrondis, de sorte que le total des dotations est exactement égal à la base amortissable.
// Chaque dotation est passée à la date de fin de son exercice.
function calculerPlanAmortissement(array $immobilisation): array
{
    $dateDebut = new DateTimeImmutable((string) $immobilisation['date_mise_service']);
    $duree = max(1, (int) $immobilisation['duree_annees']);
    $dateFinExclusive = $dateDebut->modify('+' . $duree . ' years');
    $origine = montantArrondi((float) $immobilisation['valeur_origine']);
    $base = $origine - montantArrondi((float) $immobilisation['valeur_residuelle']);
    $joursTotal = max(1, (int) $dateDebut->diff($dateFinExclusive)->days);
    $lignes = [];
    foreach (periodesExercices($dateDebut, $dateFinExclusive) as [$numero, $debutPeriode, $finPeriodeExclusive]) {
        $debut = $dateDebut > $debutPeriode ? $dateDebut : $debutPeriode;
        $finExclusive = $dateFinExclusive < $finPeriodeExclusive ? $dateFinExclusive : $finPeriodeExclusive;
        if ($debut >= $finExclusive) {
            continue;
        }
        $lignes[] = [$numero, $debut, $finExclusive, $debutPeriode, $finPeriodeExclusive];
    }
    $cumul = 0;
    $plan = [];
    foreach ($lignes as $index => [$numero, $debut, $finExclusive, $debutPeriode, $finPeriodeExclusive]) {
        $jours = (int) $debut->diff($finExclusive)->days;
        $dotation = $index === count($lignes) - 1 ? montantArrondi($base - $cumul) : montantArrondi($base * $jours / $joursTotal);
        $dotation = max(0, min($dotation, montantArrondi($base - $cumul)));
        $cumul = montantArrondi($cumul + $dotation);
        $plan[$numero] = [
            'annee' => $numero,
            'debut' => $debut->format('d/m/Y'),
            'fin' => $finExclusive->modify('-1 day')->format('d/m/Y'),
            'date_debut_exercice' => $debutPeriode->format('Y-m-d'),
            'date_fin_exercice' => $finPeriodeExclusive->modify('-1 day')->format('Y-m-d'),
            'jours' => $jours,
            'dotation' => $dotation,
            'cumule' => $cumul,
            'vnc' => montantArrondi($origine - $cumul),
        ];
    }
    return $plan;
}

// Passe la dotation d'un exercice pour une immobilisation (dans une transaction ouverte). Renvoie le n° de pièce.
function comptabiliserDotation(PDO $pdo, array $immobilisation, int $annee, float $dotation, array $libelles, string $date): int
{
    // Passée à la date de fin de l'exercice ($date).
    $piece = prochainNumeroPiece($pdo);
    $libelle = mb_substr('Dotation amortissement exercice ' . $annee . ' — ' . $immobilisation['designation'], 0, 255);
    $insertion = $pdo->prepare("INSERT INTO comptes_syscohada8
        (date, compte, libelle_piece, piece, intitule_compte, debit, credit, type_journal, code_journal, annee, mois)
        VALUES (:date, :compte, :libelle, :piece, :intitule, :debit, :credit, 'Amortissement', 'OD', :annee, :mois)");
    foreach ([[$immobilisation['compte_dotation'], $dotation, 0], [$immobilisation['compte_amortissement'], 0, $dotation]] as [$compte, $debit, $credit]) {
        $insertion->execute([
            ':date' => $date,
            ':compte' => (int) $compte,
            ':libelle' => $libelle,
            ':piece' => $piece,
            ':intitule' => mb_substr((string) ($libelles[$compte] ?? ('Compte ' . $compte)), 0, 255),
            ':debit' => $debit,
            ':credit' => $credit,
            ':annee' => (int) substr($date, 0, 4),
            ':mois' => (int) substr($date, 5, 2),
        ]);
    }
    $pdo->prepare("INSERT INTO amortissement_dotations (immobilisation_id, exercice, montant, piece, statut)
        VALUES (:immo, :annee, :montant, :piece, 'comptabilisee')
        ON DUPLICATE KEY UPDATE montant = VALUES(montant), piece = VALUES(piece), statut = 'comptabilisee'")
        ->execute([':immo' => (int) $immobilisation['id'], ':annee' => $annee, ':montant' => $dotation, ':piece' => $piece]);
    return $piece;
}

// Imputation automatique : dotations des exercices commencés (en cours ou écoulés), non clôturés et non
// annulées à la main ; avec $seulement, uniquement celle de cet exercice.
function imputerDotationsDues(PDO $pdo, array $immobilisations, array $libelles, ?int $seulement = null): array
{
    $suivi = [];
    foreach ($pdo->query('SELECT immobilisation_id, exercice, statut FROM amortissement_dotations')->fetchAll() as $ligne) {
        $suivi[(int) $ligne['immobilisation_id']][(int) $ligne['exercice']] = $ligne['statut'];
    }
    $passees = 0;
    $closIgnores = [];
    $autorisee = [];
    foreach ($immobilisations as $immobilisation) {
        foreach (calculerPlanAmortissement($immobilisation) as $annee => $ligne) {
            if ($ligne['dotation'] <= 0 || ($seulement !== null ? $annee !== $seulement : $ligne['date_debut_exercice'] > date('Y-m-d'))) {
                continue;
            }
            $statut = $suivi[(int) $immobilisation['id']][$annee] ?? null;
            if ($statut === 'comptabilisee' || ($statut === 'annulee' && $seulement === null)) {
                continue;
            }
            // Exercice clôturé, non défini ou déjà dépassé (antidatage) : la dotation n'est pas passée.
            // Journal Amortissement clôturé totalement pour décembre : la dotation ne peut plus y être passée.
            if (!isset($autorisee[$annee])) {
                $autorisee[$annee] = !exerciceClos($pdo, $annee)
                    && controlerDateInventaire($pdo, $ligne['date_fin_exercice']) === null
                    && refusAjoutJournal($pdo, 'Amortissement', $ligne['date_fin_exercice']) === '';
            }
            if (!$autorisee[$annee]) {
                $closIgnores[$annee] = true;
                continue;
            }
            comptabiliserDotation($pdo, $immobilisation, $annee, (float) $ligne['dotation'], $libelles, $ligne['date_fin_exercice']);
            $passees++;
        }
    }
    ksort($closIgnores);
    return [$passees, array_keys($closIgnores)];
}

function supprimerDotation(PDO $pdo, array $dotation): void
{
    if (!empty($dotation['piece'])) {
        $refusCloture = refusModificationPiece($pdo, (int) $dotation['piece'], 'Amortissement');
        if ($refusCloture !== '') {
            throw new RuntimeException($refusCloture);
        }
        $pdo->prepare("DELETE FROM comptes_syscohada8 WHERE piece = :piece AND type_journal = 'Amortissement'")
            ->execute([':piece' => (int) $dotation['piece']]);
    }
}

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS immobilisations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        designation VARCHAR(180) NOT NULL,
        compte_immobilisation VARCHAR(12) NOT NULL,
        date_mise_service DATE NOT NULL,
        valeur_origine DECIMAL(15,2) NOT NULL,
        valeur_residuelle DECIMAL(15,2) NOT NULL DEFAULT 0,
        duree_annees SMALLINT UNSIGNED NOT NULL,
        compte_dotation VARCHAR(12) NOT NULL DEFAULT '6813',
        compte_amortissement VARCHAR(12) NOT NULL DEFAULT '2844',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY ix_immobilisations_date (date_mise_service)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS amortissement_dotations (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        immobilisation_id INT UNSIGNED NOT NULL,
        exercice SMALLINT UNSIGNED NOT NULL,
        montant DECIMAL(18,2) NOT NULL DEFAULT 0,
        piece INT NULL,
        statut VARCHAR(20) NOT NULL DEFAULT 'comptabilisee',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_dotation_exercice (immobilisation_id, exercice)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS exercices_comptables (
        exercice SMALLINT UNSIGNED NOT NULL, date_cloture DATE NOT NULL, date_ouverture DATE NOT NULL,
        resultat_net DECIMAL(15,2) NOT NULL DEFAULT 0, piece_cloture INT NULL, piece_ouverture INT NOT NULL,
        utilisateur_id BIGINT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (exercice)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!isset($_SESSION['csrf_amortissements'])) {
        $_SESSION['csrf_amortissements'] = bin2hex(random_bytes(32));
    }

    $comptes = $pdo->query("SELECT TRIM(code) AS code, MAX(TRIM(libelle)) AS libelle FROM comptes_syscohada8
        WHERE TRIM(code) REGEXP '^[0-9]{2,12}$' AND compte_mouvement = 1 GROUP BY TRIM(code) ORDER BY TRIM(code)")->fetchAll();
    $libelles = array_column($comptes, 'libelle', 'code');
    $chargerImmobilisations = static fn() => $pdo->query('SELECT * FROM immobilisations ORDER BY date_mise_service DESC, id DESC')->fetchAll();
    $immobilisations = $chargerImmobilisations();

    // Exercices définis : les dotations suivent leurs périodes ; par défaut, l'exercice qui contient aujourd'hui.
    $GLOBALS['amortExercices'] = exercicesDefinis($pdo);
    if ($exerciceDemande === '') {
        foreach ($GLOBALS['amortExercices'] as $exerciceDefini) {
            if (date('Y-m-d') >= $exerciceDefini['date_debut'] && date('Y-m-d') <= $exerciceDefini['date_fin']) {
                $anneeCourante = (int) $exerciceDefini['exercice'];
            }
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf = $_POST['csrf_token'] ?? '';
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf_amortissements'], $csrf)) {
            throw new RuntimeException('La session du formulaire a expiré. Rechargez la page puis réessayez.');
        }
        $action = (string) ($_POST['action'] ?? '');
        $message = '';

        if ($action === 'ajouter') {
            foreach (array_keys($saisie) as $champ) {
                $saisie[$champ] = trim((string) ($_POST[$champ] ?? ''));
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $saisie['date_mise_service']);
            $origine = montantSaisi($saisie['valeur_origine']);
            $residuelle = $saisie['valeur_residuelle'] === '' ? 0.0 : montantSaisi($saisie['valeur_residuelle']);
            $duree = filter_var($saisie['duree_annees'], FILTER_VALIDATE_INT);
            if ($saisie['designation'] === '' || mb_strlen($saisie['designation']) > 180) {
                throw new RuntimeException('La désignation est obligatoire (180 caractères au plus).');
            }
            if (!$date || $date->format('Y-m-d') !== $saisie['date_mise_service']) {
                throw new RuntimeException('Saisissez une date de mise en service valide.');
            }
            if ($origine === null || $origine <= 0 || $residuelle === null || $residuelle >= $origine) {
                throw new RuntimeException('La valeur d’origine doit être un montant positif, et la valeur résiduelle lui être inférieure.');
            }
            if ($duree === false || $duree < 1 || $duree > 100) {
                throw new RuntimeException('La durée d’utilisation doit être comprise entre 1 et 100 ans.');
            }
            foreach ([
                'compte_immobilisation' => ['2', 'Le compte d’immobilisation doit être un compte de classe 2 (hors 28 et 29)'],
                'compte_dotation' => ['68', 'Le compte de dotation doit être un compte 68'],
                'compte_amortissement' => ['28', 'Le compte d’amortissement doit être un compte 28'],
            ] as $champ => [$prefixe, $message]) {
                $code = $saisie[$champ];
                $prefixeInterdit = $champ === 'compte_immobilisation' && (str_starts_with($code, '28') || str_starts_with($code, '29'));
                if (!isset($libelles[$code]) || !str_starts_with($code, $prefixe) || $prefixeInterdit) {
                    throw new RuntimeException($message . ' existant et imputable (« ' . $code . ' » refusé).');
                }
            }

            assurerCompteurPieces($pdo);
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO immobilisations
                    (designation, compte_immobilisation, date_mise_service, valeur_origine, valeur_residuelle, duree_annees, compte_dotation, compte_amortissement)
                    VALUES (:designation, :compte, :date, :origine, :residuelle, :duree, :dotation, :amortissement)')
                    ->execute([
                        ':designation' => $saisie['designation'],
                        ':compte' => $saisie['compte_immobilisation'],
                        ':date' => $saisie['date_mise_service'],
                        ':origine' => $origine,
                        ':residuelle' => $residuelle,
                        ':duree' => $duree,
                        ':dotation' => $saisie['compte_dotation'],
                        ':amortissement' => $saisie['compte_amortissement'],
                    ]);
                $id = (int) $pdo->lastInsertId();
                $stmt = $pdo->prepare('SELECT * FROM immobilisations WHERE id = :id');
                $stmt->execute([':id' => $id]);
                [$passees, $clos] = imputerDotationsDues($pdo, [$stmt->fetch()], $libelles);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            $message = 'Immobilisation « ' . $saisie['designation'] . ' » enregistrée. '
                . ($passees > 0 ? $passees . ' dotation(s) imputée(s) automatiquement jusqu’à l’exercice en cours.' : 'Aucune dotation due pour l’instant.')
                . ($clos ? ' Exercice(s) non imputé(s) car clôturé(s), non défini(s), déjà dépassé(s) ou journal Amortissement clôturé en décembre : ' . implode(', ', $clos) . '.' : '');
        } elseif ($action === 'comptabiliser') {
            if (exerciceClos($pdo, $anneeCourante)) {
                throw new RuntimeException('L’exercice ' . $anneeCourante . ' est clôturé : aucune dotation ne peut y être passée.');
            }
            $periodeAffichee = periodeExerciceAmort($anneeCourante);
            $erreurDate = $periodeAffichee === null ? 'exercice inconnu.' : controlerDateInventaire($pdo, $periodeAffichee['fin']);
            if ($erreurDate !== null) {
                throw new RuntimeException('Dotations ' . $anneeCourante . ' : ' . $erreurDate);
            }
            assurerCompteurPieces($pdo);
            $pdo->beginTransaction();
            try {
                [$passees] = imputerDotationsDues($pdo, $immobilisations, $libelles, $anneeCourante);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
            $message = $passees > 0 ? $passees . ' dotation(s) de ' . $anneeCourante . ' comptabilisée(s).' : 'Toutes les dotations de ' . $anneeCourante . ' sont déjà comptabilisées.';
        } elseif ($action === 'annuler_dotation' || $action === 'supprimer_immobilisation') {
            $id = (int) ($_POST['immobilisation_id'] ?? 0);
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT * FROM immobilisations WHERE id = :id FOR UPDATE');
                $stmt->execute([':id' => $id]);
                $immobilisation = $stmt->fetch();
                if (!$immobilisation) {
                    throw new RuntimeException('Immobilisation introuvable.');
                }
                $stmt = $pdo->prepare("SELECT * FROM amortissement_dotations WHERE immobilisation_id = :id AND statut = 'comptabilisee'");
                $stmt->execute([':id' => $id]);
                $dotations = $stmt->fetchAll();
                if ($action === 'annuler_dotation') {
                    $dotations = array_values(array_filter($dotations, static fn($d) => (int) $d['exercice'] === $anneeCourante));
                    if (!$dotations) {
                        throw new RuntimeException('Aucune dotation comptabilisée pour cet exercice.');
                    }
                }
                foreach ($dotations as $dotation) {
                    if (exerciceClos($pdo, (int) $dotation['exercice'])) {
                        throw new RuntimeException('L’exercice ' . $dotation['exercice'] . ' est clôturé : ses écritures d’amortissement ne peuvent plus être supprimées.');
                    }
                }
                foreach ($dotations as $dotation) {
                    supprimerDotation($pdo, $dotation);
                }
                if ($action === 'annuler_dotation') {
                    // Gardée « annulée » : elle ne sera pas réimputée automatiquement (bouton « Comptabiliser » pour la repasser).
                    $pdo->prepare("UPDATE amortissement_dotations SET statut = 'annulee', piece = NULL WHERE immobilisation_id = :id AND exercice = :annee")
                        ->execute([':id' => $id, ':annee' => $anneeCourante]);
                    $message = 'Dotation ' . $anneeCourante . ' de « ' . $immobilisation['designation'] . ' » annulée (écriture supprimée).';
                } else {
                    $pdo->prepare('DELETE FROM amortissement_dotations WHERE immobilisation_id = :id')->execute([':id' => $id]);
                    $pdo->prepare('DELETE FROM immobilisations WHERE id = :id')->execute([':id' => $id]);
                    $message = 'Immobilisation « ' . $immobilisation['designation'] . ' » supprimée avec ses ' . count($dotations) . ' écriture(s) d’amortissement.';
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $exception;
            }
        } else {
            throw new RuntimeException('Action non reconnue.');
        }
        $_SESSION['flash_amortissements'] = $message;
        header('Location: amortissements.php?exercice=' . $anneeCourante, true, 303);
        exit;
    }

    // Imputation automatique des dotations échues (jusqu'à l'année en cours) à l'ouverture de la page.
    if ($immobilisations) {
        assurerCompteurPieces($pdo);
        $pdo->beginTransaction();
        try {
            [$passees, $nonImputees] = imputerDotationsDues($pdo, $immobilisations, $libelles);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        if ($passees > 0) {
            $avertissements[] = $passees . ' dotation(s) échue(s) imputée(s) automatiquement.';
        }
        if ($nonImputees) {
            $avertissements[] = 'Dotation(s) non imputée(s) pour ' . implode(', ', $nonImputees)
                . ' : exercice clôturé, non défini dans « Créer un exercice », antérieur à l’exercice en cours (pas d’écriture antidatée) ou journal Amortissement clôturé définitivement en décembre.';
        }
    }
    foreach ($pdo->query('SELECT * FROM amortissement_dotations')->fetchAll() as $dotation) {
        $dotationsParImmo[(int) $dotation['immobilisation_id']][(int) $dotation['exercice']] = $dotation;
    }
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $messageMetier = $exception instanceof RuntimeException && !($exception instanceof PDOException);
    if (!$messageMetier) {
        error_log('Amortissements : ' . $exception->getMessage());
    }
    $erreur = $messageMetier ? $exception->getMessage() : 'Opération impossible. Vérifiez la connexion à la base et réessayez.';
}

if (!empty($_SESSION['flash_amortissements'])) {
    $succes = (string) $_SESSION['flash_amortissements'];
    unset($_SESSION['flash_amortissements']);
}
$exerciceFerme = $pdo instanceof PDO && exerciceClos($pdo, $anneeCourante);

// Tableau des dotations de l'exercice affiché.
$dotationsExercice = [];
$totalExercice = 0;
$resteAComptabiliser = 0;
foreach ($immobilisations as $immobilisation) {
    $plan = calculerPlanAmortissement($immobilisation);
    if (!isset($plan[$anneeCourante])) {
        continue;
    }
    $suivi = $dotationsParImmo[(int) $immobilisation['id']][$anneeCourante] ?? null;
    $dotationsExercice[] = ['immo' => $immobilisation, 'ligne' => $plan[$anneeCourante], 'suivi' => $suivi];
    $totalExercice += $plan[$anneeCourante]['dotation'];
    if (($suivi['statut'] ?? '') !== 'comptabilisee') {
        $resteAComptabiliser += $plan[$anneeCourante]['dotation'];
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Immobilisations et amortissements</title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .amort-wrap { width: min(1250px, calc(100% - 32px)); margin: 28px auto 60px; }
  .amort-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .amort-card h1, .amort-card h2 { margin: 0 0 10px; color: #333; }
  .amort-card p { color: #666; line-height: 1.55; }
  .amort-form { display: grid; grid-template-columns: repeat(4, minmax(170px, 1fr)); gap: 15px; margin-top: 18px; }
  .amort-form label { display: flex; flex-direction: column; gap: 6px; color: #444; font-weight: 600; }
  .amort-form label small { color: #777; font-weight: 400; min-height: 1.2em; }
  .amort-form input { box-sizing: border-box; width: 100%; min-height: 40px; padding: 9px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .amort-form .wide { grid-column: span 2; }
  .bouton { align-self: end; min-height: 40px; padding: 9px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .bouton:hover { background: #d9690b; }
  .bouton-outline { min-height: 32px; padding: 5px 11px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font-weight: 600; cursor: pointer; }
  .bouton-outline:hover { background: #fdf0e3; }
  .filtre { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin: 6px 0 14px; }
  .filtre label { display: grid; gap: 5px; font-weight: 600; color: #444; }
  .filtre input { min-height: 38px; padding: 6px 10px; border: 1px solid #aaa; border-radius: 4px; width: 120px; }
  .filtre button { min-height: 40px; padding: 8px 16px; border: 1px solid #555; border-radius: 4px; background: #686868; color: #fff; font-weight: 700; cursor: pointer; }
  .notice { margin: 14px 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .notice.warn { background: #fdf5e4; color: #6b4b07; }
  .table-scroll { overflow-x: auto; }
  .amort-table { width: 100%; border-collapse: collapse; background: #fff; }
  .amort-table th, .amort-table td { padding: 9px 11px; border: 1px solid #d2d2d2; text-align: left; white-space: nowrap; }
  .amort-table th { background: #686868; color: #fff; }
  .amort-table td.num, .amort-table th.num { text-align: right; font-variant-numeric: tabular-nums; }
  .amort-table tfoot td { font-weight: 700; background: #eee; }
  .amort-table tr.exercice-affiche td { background: #fdf0e3; font-weight: 700; }
  .actions form { display: inline-block; margin: 0 4px 0 0; }
  .statut { display: inline-block; padding: 3px 7px; border-radius: 3px; font-size: 12px; font-weight: 700; }
  .statut.ok { background: #e5eee5; color: #284d28; }
  .statut.attente { background: #fdf5e4; color: #6b4b07; }
  .statut.annulee { background: #f6e5e5; color: #832d2d; }
  .statut.clos { background: #e7e7e7; color: #555; }
  .plan-entete { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 10px; margin: 26px 0 8px; }
  .plan-entete h3 { margin: 0; font-size: 17px; }
  .empty { padding: 20px; border: 1px dashed #aaa; background: #fff; color: #666; text-align: center; }
  @media (max-width: 900px) { .amort-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
  @media (max-width: 600px) { .amort-wrap { width: calc(100% - 20px); margin-top: 16px; } .amort-card { padding: 17px; } .amort-form { grid-template-columns: 1fr; } .amort-form .wide { grid-column: auto; } }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">Immobilisations et amortissements</div>
<main class="amort-wrap">
  <section class="amort-card">
    <h1>Enregistrer une immobilisation</h1>
    <p>Le plan est calculé en linéaire, par exercice comptable (« Créer un exercice »), au prorata des jours. Les dotations sont imputées automatiquement à la date de fin de chaque exercice (journal OD : débit 68 / crédit 28) dès l’enregistrement pour les exercices écoulés et l’exercice en cours, puis chaque nouvel exercice à l’ouverture de cette page. L’acquisition elle-même (débit 2 / crédit fournisseur ou banque) se saisit dans « Saisir une pièce ».</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo echapper($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo echapper($erreur); ?></div><?php endif; ?>
    <?php foreach ($avertissements as $avertissement): ?><div class="notice warn"><?php echo echapper($avertissement); ?></div><?php endforeach; ?>
    <form method="post" class="amort-form" action="amortissements.php?exercice=<?php echo (int) $anneeCourante; ?>">
      <input type="hidden" name="csrf_token" value="<?php echo echapper($_SESSION['csrf_amortissements'] ?? ''); ?>">
      <input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
      <input type="hidden" name="action" value="ajouter">
      <label class="wide">Désignation
        <input type="text" name="designation" maxlength="180" required value="<?php echo echapper($saisie['designation']); ?>" placeholder="Ex. Ordinateur portable">
      </label>
      <label>Date de mise en service
        <input type="date" name="date_mise_service" required value="<?php echo echapper($saisie['date_mise_service']); ?>">
      </label>
      <label>Durée d’utilisation (années)
        <input type="number" name="duree_annees" min="1" max="100" step="1" required value="<?php echo echapper($saisie['duree_annees']); ?>">
      </label>
      <label>Valeur d’origine
        <input type="number" name="valeur_origine" min="0" step="<?php echo montantPas(); ?>" required value="<?php echo echapper($saisie['valeur_origine']); ?>" placeholder="<?php echo echapper(monnaieDevise()); ?>">
      </label>
      <label>Valeur résiduelle
        <input type="number" name="valeur_residuelle" min="0" step="<?php echo montantPas(); ?>" value="<?php echo echapper($saisie['valeur_residuelle']); ?>">
      </label>
      <label>Compte d’immobilisation
        <input type="text" name="compte_immobilisation" id="compte_immobilisation" list="comptes-immo" inputmode="numeric" pattern="[0-9]{2,12}" required value="<?php echo echapper($saisie['compte_immobilisation']); ?>">
        <small class="amort-intitule"></small>
      </label>
      <label>Compte de dotation (68)
        <input type="text" name="compte_dotation" id="compte_dotation" list="comptes-dotation" inputmode="numeric" pattern="[0-9]{2,12}" required value="<?php echo echapper($saisie['compte_dotation']); ?>">
        <small class="amort-intitule"></small>
      </label>
      <label>Compte d’amortissement (28)
        <input type="text" name="compte_amortissement" id="compte_amortissement" list="comptes-amort" inputmode="numeric" pattern="[0-9]{2,12}" required value="<?php echo echapper($saisie['compte_amortissement']); ?>">
        <small class="amort-intitule"></small>
      </label>
      <button class="bouton" type="submit">Enregistrer et imputer</button>
    </form>
    <datalist id="comptes-immo"><?php foreach ($comptes as $c): if ($c['code'][0] === '2' && !preg_match('/^2[89]/', $c['code'])): ?><option value="<?php echo echapper($c['code']); ?>"><?php echo echapper($c['libelle']); ?></option><?php endif; endforeach; ?></datalist>
    <datalist id="comptes-dotation"><?php foreach ($comptes as $c): if (str_starts_with($c['code'], '68')): ?><option value="<?php echo echapper($c['code']); ?>"><?php echo echapper($c['libelle']); ?></option><?php endif; endforeach; ?></datalist>
    <datalist id="comptes-amort"><?php foreach ($comptes as $c): if (str_starts_with($c['code'], '28')): ?><option value="<?php echo echapper($c['code']); ?>"><?php echo echapper($c['libelle']); ?></option><?php endif; endforeach; ?></datalist>
  </section>

  <section class="amort-card">
    <h2>Dotations de l’exercice <?php echo (int) $anneeCourante; ?></h2>
    <form method="get" class="filtre">
      <label>Exercice<input type="number" name="exercice" min="1900" max="2200" value="<?php echo (int) $anneeCourante; ?>" required></label>
      <button type="submit">Afficher</button>
    </form>
    <?php if ($exerciceFerme): ?><div class="notice warn">L’exercice <?php echo (int) $anneeCourante; ?> est clôturé : ses dotations ne peuvent plus être modifiées.</div><?php endif; ?>
    <?php if (!$dotationsExercice): ?>
      <div class="empty">Aucune immobilisation à amortir sur l’exercice <?php echo (int) $anneeCourante; ?>.</div>
    <?php else: ?>
      <div class="table-scroll">
        <table class="amort-table">
          <thead><tr><th>Immobilisation</th><th>Comptes</th><th>Période</th><th class="num">Dotation</th><th>Écriture</th><th class="actions">Action</th></tr></thead>
          <tbody>
          <?php foreach ($dotationsExercice as $ligne): $suivi = $ligne['suivi']; $statut = $suivi['statut'] ?? ''; ?>
            <tr>
              <td><?php echo echapper($ligne['immo']['designation']); ?></td>
              <td><?php echo echapper($ligne['immo']['compte_dotation']); ?> / <?php echo echapper($ligne['immo']['compte_amortissement']); ?></td>
              <td><?php echo echapper($ligne['ligne']['debut']); ?> au <?php echo echapper($ligne['ligne']['fin']); ?></td>
              <td class="num"><?php echo montant($ligne['ligne']['dotation']); ?></td>
              <td>
                <?php if ($statut === 'comptabilisee'): ?><span class="statut ok">Comptabilisée — pièce <?php echo (int) $suivi['piece']; ?></span>
                <?php elseif ($statut === 'annulee'): ?><span class="statut annulee">Annulée</span>
                <?php elseif ($exerciceFerme): ?><span class="statut clos">Non passée (exercice clôturé)</span>
                <?php else: ?><span class="statut attente">À comptabiliser</span><?php endif; ?>
              </td>
              <td class="actions">
                <?php if ($statut === 'comptabilisee' && !$exerciceFerme): ?>
                  <form method="post" action="amortissements.php?exercice=<?php echo (int) $anneeCourante; ?>" onsubmit="return confirm('Annuler la dotation <?php echo (int) $anneeCourante; ?> de cette immobilisation ? Son écriture sera supprimée et ne sera pas réimputée automatiquement.');">
                    <input type="hidden" name="csrf_token" value="<?php echo echapper($_SESSION['csrf_amortissements'] ?? ''); ?>">
                    <input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
                    <input type="hidden" name="action" value="annuler_dotation">
                    <input type="hidden" name="immobilisation_id" value="<?php echo (int) $ligne['immo']['id']; ?>">
                    <button class="bouton-outline" type="submit">Annuler</button>
                  </form>
                <?php else: ?>—<?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
          <tfoot><tr><td colspan="3">Total des dotations <?php echo (int) $anneeCourante; ?></td><td class="num"><?php echo montant($totalExercice); ?></td><td colspan="2"><?php echo $resteAComptabiliser > 0 ? 'Reste à comptabiliser : ' . montant($resteAComptabiliser) : 'Tout est comptabilisé'; ?></td></tr></tfoot>
        </table>
      </div>
      <?php if ($resteAComptabiliser > 0 && !$exerciceFerme): ?>
        <form method="post" action="amortissements.php?exercice=<?php echo (int) $anneeCourante; ?>" style="margin-top:14px;">
          <input type="hidden" name="csrf_token" value="<?php echo echapper($_SESSION['csrf_amortissements'] ?? ''); ?>">
          <input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
          <input type="hidden" name="action" value="comptabiliser">
          <button class="bouton" type="submit">Comptabiliser les dotations <?php echo (int) $anneeCourante; ?></button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </section>

  <section class="amort-card">
    <h2>Immobilisations et plans d’amortissement</h2>
    <?php if (!$immobilisations): ?>
      <div class="empty">Aucune immobilisation enregistrée.</div>
    <?php else: ?>
      <?php foreach ($immobilisations as $immobilisation): $plan = calculerPlanAmortissement($immobilisation); $id = (int) $immobilisation['id']; ?>
        <div class="plan-entete">
          <h3><?php echo echapper($immobilisation['designation']); ?> — compte <?php echo echapper($immobilisation['compte_immobilisation']); ?> <?php echo echapper($libelles[$immobilisation['compte_immobilisation']] ?? ''); ?></h3>
          <form method="post" action="amortissements.php?exercice=<?php echo (int) $anneeCourante; ?>" onsubmit="return confirm('Supprimer cette immobilisation et toutes ses écritures d’amortissement ?');">
            <input type="hidden" name="csrf_token" value="<?php echo echapper($_SESSION['csrf_amortissements'] ?? ''); ?>">
            <input type="hidden" name="exercice" value="<?php echo (int) $anneeCourante; ?>">
            <input type="hidden" name="action" value="supprimer_immobilisation">
            <input type="hidden" name="immobilisation_id" value="<?php echo $id; ?>">
            <button class="bouton-outline" type="submit">Supprimer l’immobilisation</button>
          </form>
        </div>
        <p>Mise en service le <?php echo echapper(dateFr((string) $immobilisation['date_mise_service'])); ?> · Valeur d’origine <?php echo montant($immobilisation['valeur_origine']); ?> · Valeur résiduelle <?php echo montant($immobilisation['valeur_residuelle']); ?> · Durée <?php echo (int) $immobilisation['duree_annees']; ?> ans · Dotation <?php echo echapper($immobilisation['compte_dotation']); ?> / amortissement <?php echo echapper($immobilisation['compte_amortissement']); ?></p>
        <div class="table-scroll">
          <table class="amort-table">
            <thead><tr><th>Exercice</th><th>Période amortie</th><th class="num">Jours</th><th class="num">Dotation</th><th class="num">Cumul</th><th class="num">Valeur nette</th><th>Écriture</th></tr></thead>
            <tbody>
              <?php foreach ($plan as $annee => $ligne): $suivi = $dotationsParImmo[$id][$annee] ?? null; ?>
              <tr class="<?php echo $annee === $anneeCourante ? 'exercice-affiche' : ''; ?>">
                <td><?php echo (int) $annee; ?></td>
                <td><?php echo echapper($ligne['debut']); ?> au <?php echo echapper($ligne['fin']); ?></td>
                <td class="num"><?php echo (int) $ligne['jours']; ?></td>
                <td class="num"><?php echo montant($ligne['dotation']); ?></td>
                <td class="num"><?php echo montant($ligne['cumule']); ?></td>
                <td class="num"><?php echo montant($ligne['vnc']); ?></td>
                <td>
                  <?php if (($suivi['statut'] ?? '') === 'comptabilisee'): ?><span class="statut ok">Pièce <?php echo (int) $suivi['piece']; ?></span>
                  <?php elseif (($suivi['statut'] ?? '') === 'annulee'): ?><span class="statut annulee">Annulée</span>
                  <?php elseif ($pdo instanceof PDO && exerciceClos($pdo, $annee)): ?><span class="statut clos">Exercice clôturé</span>
                  <?php elseif ($ligne['date_debut_exercice'] > date('Y-m-d')): ?><span class="statut attente">Prévue</span>
                  <?php else: ?><span class="statut attente">À comptabiliser</span><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>
</main>
</div>
<script>
(function () {
  const libelles = {};
  document.querySelectorAll('datalist option').forEach(function (o) { libelles[o.value] = o.textContent; });
  const immo = document.getElementById('compte_immobilisation');
  const dotation = document.getElementById('compte_dotation');
  const amort = document.getElementById('compte_amortissement');
  if (!immo) return;
  function afficher(champ) {
    const v = champ.value.trim();
    champ.parentNode.querySelector('.amort-intitule').textContent = v === '' ? '' : (libelles[v] || 'Compte inconnu ou non imputable');
  }
  // Propose les comptes liés : 2441 → amortissement 2844 ; incorporelles (21) → dotation 6812, sinon 6813.
  immo.addEventListener('change', function () {
    const v = immo.value.trim();
    if (/^2[0-7]\d{2,}$/.test(v)) {
      const proposition = '28' + v.substring(1, 3);
      if (libelles[proposition]) amort.value = proposition;
      dotation.value = v.substring(0, 2) === '21' ? '6812' : '6813';
    }
    [immo, dotation, amort].forEach(afficher);
  });
  [immo, dotation, amort].forEach(function (champ) { champ.addEventListener('input', function () { afficher(champ); }); afficher(champ); });
})();
</script>
</body>
</html>
