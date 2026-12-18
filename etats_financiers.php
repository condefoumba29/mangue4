<?php
require_once __DIR__ . '/auth_guard.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
exigerCsrfPost();

// Édition des états financiers SYSCOHADA révisé (système normal) : page de garde, bilan, compte de résultat.
// Méthode : les soldes de bilan sont cumulés depuis l'origine jusqu'à la fin de l'exercice, hors pièces
// d'à-nouveau générées par les clôtures (elles ne font que reprendre ces mêmes soldes) ; les résultats des
// exercices antérieurs sont portés en report à nouveau. Le bilan est ainsi juste, clôture faite ou non.

function efEchapper($valeur): string
{
    return htmlspecialchars((string) $valeur, ENT_QUOTES, 'UTF-8');
}

function efMontant($valeur): string
{
    $valeur = montantArrondi($valeur);
    if (abs($valeur) < 0.0000001) {
        return '-';
    }
    return ($valeur < 0 ? '-' : '') . montantFormate(abs($valeur));
}

function efDate(string $date): string
{
    $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $objet ? $objet->format('d/m/Y') : $date;
}

function efCommence(string $code, array $prefixes): bool
{
    foreach ($prefixes as $prefixe) {
        if (strncmp($code, (string) $prefixe, strlen((string) $prefixe)) === 0) {
            return true;
        }
    }
    return false;
}

// Ligne d'actif immobilisé d'un compte de classe 2 (brut) ou de son équivalent brut (pour les 28/29).
function efRefImmobilisation(string $code): string
{
    $regles = [
        ['AE', ['2181', '211']], ['AF', ['212', '213', '214', '2193']], ['AG', ['215', '216']], ['AH', ['21', '20']],
        ['AJ', ['22']], ['AK', ['231', '232', '233', '237', '2391']], ['AL', ['234', '235', '238', '2392', '2393']],
        ['AN', ['245', '2495']], ['AM', ['24']], ['AP', ['25']], ['AR', ['26']], ['AS', ['27']],
    ];
    foreach ($regles as [$ref, $prefixes]) {
        if (efCommence($code, $prefixes)) {
            return $ref;
        }
    }
    return 'AH';
}

// Classement d'un compte de bilan (classes 1 à 5) selon son solde (débit - crédit).
// Renvoie [côté 'A' ou 'P', référence, colonne 'brut' | 'amort' | 'montant', montant positif dans le sens de la rubrique].
function efClasserBilan(string $code, float $solde): array
{
    $debiteur = $solde >= 0;
    $actif = static fn(string $ref) => ['A', $ref, 'brut', $solde];
    $amort = static fn(string $ref) => ['A', $ref, 'amort', -$solde];
    $passif = static fn(string $ref) => ['P', $ref, 'montant', -$solde];
    $sens = static fn(string $refActif, string $refPassif) => $debiteur ? $actif($refActif) : $passif($refPassif);

    switch ($code[0]) {
        case '1':
            // Comptes 13 : le résultat de l'exercice (CJ) est calculé à partir des classes 6 à 8 ; un solde en 13
            // ne peut donc venir que de l'affectation d'un résultat antérieur : il est présenté en report à nouveau.
            $regles = [
                ['CB', ['109']], ['CA', ['101', '102', '103', '104']], ['CD', ['105']], ['CE', ['106']],
                ['CF', ['111', '112', '113']], ['CG', ['11']], ['CH', ['12', '13']], ['CL', ['14']],
                ['CM', ['15']], ['DA', ['16', '18']], ['DB', ['17']], ['DC', ['19']],
            ];
            foreach ($regles as [$ref, $prefixes]) {
                if (efCommence($code, $prefixes)) {
                    return $passif($ref);
                }
            }
            return $passif('CA');
        case '2':
            if (efCommence($code, ['28', '29'])) {
                return $amort(efRefImmobilisation('2' . substr($code, 2)));
            }
            return $actif(efRefImmobilisation($code));
        case '3':
            return efCommence($code, ['39']) ? $amort('BB') : $actif('BB');
        case '4':
            if (efCommence($code, ['4998'])) return $passif('DH');
            if (efCommence($code, ['499'])) return $passif('DN');
            if (efCommence($code, ['490'])) return $amort('BH');
            if (efCommence($code, ['491'])) return $amort('BI');
            if (efCommence($code, ['49'])) return $amort('BJ');
            if (efCommence($code, ['478'])) return $actif('BU');
            if (efCommence($code, ['479'])) return $passif('DV');
            if (efCommence($code, ['485', '488'])) return $sens('BA', 'DH');
            if (efCommence($code, ['481', '482', '484'])) return $sens('BA', 'DH');
            if (efCommence($code, ['40'])) return $sens('BH', 'DJ');
            if (efCommence($code, ['41'])) return $sens('BI', 'DI');
            if (efCommence($code, ['42', '43', '44'])) return $sens('BJ', 'DK');
            return $sens('BJ', 'DM');
        case '5':
            if (efCommence($code, ['599'])) return $passif('DN');
            if (efCommence($code, ['590'])) return $amort('BQ');
            if (efCommence($code, ['591'])) return $amort('BR');
            if (efCommence($code, ['59'])) return $amort('BS');
            if (efCommence($code, ['50'])) return $actif('BQ');
            if (efCommence($code, ['51'])) return $actif('BR');
            if (efCommence($code, ['564', '565'])) return $sens('BS', 'DQ');
            return $sens('BS', 'DR');
    }
    return $sens('BJ', 'DM');
}

// Ligne du compte de résultat d'un compte de classe 6, 7 ou 8 : [référence, 'charge' | 'produit'].
function efClasserResultat(string $code): array
{
    $regles = [
        ['RB', 'charge', ['6031']], ['RD', 'charge', ['6032']], ['RF', 'charge', ['6033', '603']],
        ['RA', 'charge', ['601']], ['RC', 'charge', ['602']], ['RE', 'charge', ['604', '605', '608', '60']],
        ['RG', 'charge', ['61']], ['RH', 'charge', ['62', '63']], ['RI', 'charge', ['64']], ['RJ', 'charge', ['65']],
        ['RK', 'charge', ['66']], ['RM', 'charge', ['67']], ['RN', 'charge', ['697']], ['RL', 'charge', ['68', '69']],
        ['RJ', 'charge', ['6']],
        ['TA', 'produit', ['701']], ['TB', 'produit', ['702', '703', '704']], ['TC', 'produit', ['705', '706']],
        ['TD', 'produit', ['707', '70']], ['TE', 'produit', ['73']], ['TF', 'produit', ['72']], ['TG', 'produit', ['71']],
        ['TL', 'produit', ['797']], ['TM', 'produit', ['787']], ['TI', 'produit', ['78']], ['TJ', 'produit', ['79']],
        ['TK', 'produit', ['77']], ['TH', 'produit', ['7']],
        ['RO', 'charge', ['81']], ['TN', 'produit', ['82']], ['RP', 'charge', ['83', '85']], ['TO', 'produit', ['84', '86', '88']],
        ['RQ', 'charge', ['87']], ['RS', 'charge', ['89']],
    ];
    foreach ($regles as [$ref, $nature, $prefixes]) {
        if (efCommence($code, $prefixes)) {
            return [$ref, $nature];
        }
    }
    return ['RP', 'charge'];
}

const EF_ACTIF = [
    ['AD', 'Immobilisations incorporelles', 'total', ['AE', 'AF', 'AG', 'AH']],
    ['AE', 'Frais de développement et de prospection', 'ligne'],
    ['AF', 'Brevets, licences, logiciels et droits similaires', 'ligne'],
    ['AG', 'Fonds commercial et droit au bail', 'ligne'],
    ['AH', 'Autres immobilisations incorporelles', 'ligne'],
    ['AI', 'Immobilisations corporelles', 'total', ['AJ', 'AK', 'AL', 'AM', 'AN']],
    ['AJ', 'Terrains', 'ligne'],
    ['AK', 'Bâtiments', 'ligne'],
    ['AL', 'Aménagements, agencements et installations', 'ligne'],
    ['AM', 'Matériel, mobilier et actifs biologiques', 'ligne'],
    ['AN', 'Matériel de transport', 'ligne'],
    ['AP', 'Avances et acomptes versés sur immobilisations', 'ligne'],
    ['AQ', 'Immobilisations financières', 'total', ['AR', 'AS']],
    ['AR', 'Titres de participation', 'ligne'],
    ['AS', 'Autres immobilisations financières', 'ligne'],
    ['AZ', 'TOTAL ACTIF IMMOBILISÉ', 'grand', ['AE', 'AF', 'AG', 'AH', 'AJ', 'AK', 'AL', 'AM', 'AN', 'AP', 'AR', 'AS']],
    ['BA', 'Actif circulant HAO', 'ligne'],
    ['BB', 'Stocks et encours', 'ligne'],
    ['BG', 'Créances et emplois assimilés', 'total', ['BH', 'BI', 'BJ']],
    ['BH', 'Fournisseurs, avances versées', 'ligne'],
    ['BI', 'Clients', 'ligne'],
    ['BJ', 'Autres créances', 'ligne'],
    ['BK', 'TOTAL ACTIF CIRCULANT', 'grand', ['BA', 'BB', 'BH', 'BI', 'BJ']],
    ['BQ', 'Titres de placement', 'ligne'],
    ['BR', 'Valeurs à encaisser', 'ligne'],
    ['BS', 'Banques, chèques postaux, caisse et assimilés', 'ligne'],
    ['BT', 'TOTAL TRÉSORERIE-ACTIF', 'grand', ['BQ', 'BR', 'BS']],
    ['BU', 'Écart de conversion-Actif', 'ligne'],
    ['BZ', 'TOTAL GÉNÉRAL', 'general', ['AE', 'AF', 'AG', 'AH', 'AJ', 'AK', 'AL', 'AM', 'AN', 'AP', 'AR', 'AS', 'BA', 'BB', 'BH', 'BI', 'BJ', 'BQ', 'BR', 'BS', 'BU']],
];

const EF_PASSIF = [
    ['CA', 'Capital', 'ligne'],
    ['CB', 'Apporteurs capital non appelé (-)', 'ligne'],
    ['CD', 'Primes liées au capital social', 'ligne'],
    ['CE', 'Écarts de réévaluation', 'ligne'],
    ['CF', 'Réserves indisponibles', 'ligne'],
    ['CG', 'Réserves libres', 'ligne'],
    ['CH', 'Report à nouveau (+ ou -)', 'ligne'],
    ['CJ', 'Résultat net de l’exercice (bénéfice + ou perte -)', 'ligne'],
    ['CL', 'Subventions d’investissement', 'ligne'],
    ['CM', 'Provisions réglementées', 'ligne'],
    ['CP', 'TOTAL CAPITAUX PROPRES ET RESSOURCES ASSIMILÉES', 'grand', ['CA', 'CB', 'CD', 'CE', 'CF', 'CG', 'CH', 'CJ', 'CL', 'CM']],
    ['DA', 'Emprunts et dettes financières diverses', 'ligne'],
    ['DB', 'Dettes de location-acquisition', 'ligne'],
    ['DC', 'Provisions pour risques et charges', 'ligne'],
    ['DD', 'TOTAL DETTES FINANCIÈRES ET RESSOURCES ASSIMILÉES', 'grand', ['DA', 'DB', 'DC']],
    ['DF', 'TOTAL RESSOURCES STABLES', 'grand', ['CA', 'CB', 'CD', 'CE', 'CF', 'CG', 'CH', 'CJ', 'CL', 'CM', 'DA', 'DB', 'DC']],
    ['DH', 'Dettes circulantes HAO', 'ligne'],
    ['DI', 'Clients, avances reçues', 'ligne'],
    ['DJ', 'Fournisseurs d’exploitation', 'ligne'],
    ['DK', 'Dettes fiscales et sociales', 'ligne'],
    ['DM', 'Autres dettes', 'ligne'],
    ['DN', 'Provisions pour risques à court terme', 'ligne'],
    ['DP', 'TOTAL PASSIF CIRCULANT', 'grand', ['DH', 'DI', 'DJ', 'DK', 'DM', 'DN']],
    ['DQ', 'Banques, crédits d’escompte', 'ligne'],
    ['DR', 'Banques, établissements financiers et crédits de trésorerie', 'ligne'],
    ['DT', 'TOTAL TRÉSORERIE-PASSIF', 'grand', ['DQ', 'DR']],
    ['DV', 'Écart de conversion-Passif', 'ligne'],
    ['DZ', 'TOTAL GÉNÉRAL', 'general', ['CA', 'CB', 'CD', 'CE', 'CF', 'CG', 'CH', 'CJ', 'CL', 'CM', 'DA', 'DB', 'DC', 'DH', 'DI', 'DJ', 'DK', 'DM', 'DN', 'DQ', 'DR', 'DV']],
];

// Compte de résultat : [réf, libellé, type, signe ou formule]. Les soldes intermédiaires sont des sommes signées.
const EF_RESULTAT = [
    ['TA', 'Ventes de marchandises', 'ligne', '+'],
    ['RA', 'Achats de marchandises', 'ligne', '-'],
    ['RB', 'Variation de stocks de marchandises', 'ligne', '-/+'],
    ['XA', 'MARGE COMMERCIALE (somme TA à RB)', 'solde', ['TA' => 1, 'RA' => -1, 'RB' => -1]],
    ['TB', 'Ventes de produits fabriqués', 'ligne', '+'],
    ['TC', 'Travaux, services vendus', 'ligne', '+'],
    ['TD', 'Produits accessoires', 'ligne', '+'],
    ['XB', 'CHIFFRE D’AFFAIRES (A + B + C + D)', 'solde', ['TA' => 1, 'TB' => 1, 'TC' => 1, 'TD' => 1]],
    ['TE', 'Production stockée (ou déstockage)', 'ligne', '-/+'],
    ['TF', 'Production immobilisée', 'ligne', '+'],
    ['TG', 'Subventions d’exploitation', 'ligne', '+'],
    ['TH', 'Autres produits', 'ligne', '+'],
    ['TI', 'Transferts de charges d’exploitation', 'ligne', '+'],
    ['RC', 'Achats de matières premières et fournitures liées', 'ligne', '-'],
    ['RD', 'Variation de stocks de matières premières et fournitures liées', 'ligne', '-/+'],
    ['RE', 'Autres achats', 'ligne', '-'],
    ['RF', 'Variation de stocks d’autres approvisionnements', 'ligne', '-/+'],
    ['RG', 'Transports', 'ligne', '-'],
    ['RH', 'Services extérieurs', 'ligne', '-'],
    ['RI', 'Impôts et taxes', 'ligne', '-'],
    ['RJ', 'Autres charges', 'ligne', '-'],
    ['XC', 'VALEUR AJOUTÉE (XB + RA + RB) + (somme TE à RJ)', 'solde', ['TA' => 1, 'TB' => 1, 'TC' => 1, 'TD' => 1, 'RA' => -1, 'RB' => -1, 'TE' => 1, 'TF' => 1, 'TG' => 1, 'TH' => 1, 'TI' => 1, 'RC' => -1, 'RD' => -1, 'RE' => -1, 'RF' => -1, 'RG' => -1, 'RH' => -1, 'RI' => -1, 'RJ' => -1]],
    ['RK', 'Charges de personnel', 'ligne', '-'],
    ['XD', 'EXCÉDENT BRUT D’EXPLOITATION (XC + RK)', 'solde', ['XC' => 1, 'RK' => -1]],
    ['TJ', 'Reprises d’amortissements, provisions et dépréciations', 'ligne', '+'],
    ['RL', 'Dotations aux amortissements, aux provisions et dépréciations', 'ligne', '-'],
    ['XE', 'RÉSULTAT D’EXPLOITATION (XD + TJ + RL)', 'solde', ['XD' => 1, 'TJ' => 1, 'RL' => -1]],
    ['TK', 'Revenus financiers et assimilés', 'ligne', '+'],
    ['TL', 'Reprises de provisions et dépréciations financières', 'ligne', '+'],
    ['TM', 'Transferts de charges financières', 'ligne', '+'],
    ['RM', 'Frais financiers et charges assimilées', 'ligne', '-'],
    ['RN', 'Dotations aux provisions et aux dépréciations financières', 'ligne', '-'],
    ['XF', 'RÉSULTAT FINANCIER (somme TK à RN)', 'solde', ['TK' => 1, 'TL' => 1, 'TM' => 1, 'RM' => -1, 'RN' => -1]],
    ['XG', 'RÉSULTAT DES ACTIVITÉS ORDINAIRES (XE + XF)', 'solde', ['XE' => 1, 'XF' => 1]],
    ['TN', 'Produits des cessions d’immobilisations', 'ligne', '+'],
    ['TO', 'Autres produits HAO', 'ligne', '+'],
    ['RO', 'Valeurs comptables des cessions d’immobilisations', 'ligne', '-'],
    ['RP', 'Autres charges HAO', 'ligne', '-'],
    ['XH', 'RÉSULTAT HORS ACTIVITÉS ORDINAIRES (somme TN à RP)', 'solde', ['TN' => 1, 'TO' => 1, 'RO' => -1, 'RP' => -1]],
    ['RQ', 'Participation des travailleurs', 'ligne', '-'],
    ['RS', 'Impôts sur le résultat', 'ligne', '-'],
    ['XI', 'RÉSULTAT NET (XG + XH + RQ + RS)', 'solde', ['XG' => 1, 'XH' => 1, 'RQ' => -1, 'RS' => -1]],
];

// Calcule les états d'un exercice [début, fin]. Renvoie actif (brut/amort par réf), passif (par réf), résultat (par réf), contrôles.
function efExclusion(array $piecesExclues): string
{
    return $piecesExclues ? ' AND piece NOT IN (' . implode(',', array_map('intval', $piecesExclues)) . ')' : '';
}

// Libellé d'un compte : plan comptable, sinon intitulé saisi dans les écritures (comptes de tiers).
function efLibelle(array $libelles, string $code, string $intitule): string
{
    return $libelles[$code] ?? ($intitule !== '' ? $intitule : 'Compte ' . $code);
}

function efCalculer(PDO $pdo, string $debut, string $fin, array $piecesExclues, array $libelles = []): array
{
    $exclusion = efExclusion($piecesExclues);
    $actif = [];
    $passif = [];
    $resultat = [];
    $details = ['actif' => [], 'passif' => [], 'resultat' => []];

    // Bilan : comptes 1 à 5, cumul depuis l'origine jusqu'à la fin de l'exercice.
    $stmt = $pdo->prepare("SELECT CAST(compte AS CHAR) AS code, SUM(COALESCE(debit, 0)) AS d, SUM(COALESCE(credit, 0)) AS c,
            MAX(TRIM(COALESCE(intitule_compte, ''))) AS intitule
        FROM comptes_syscohada8
        WHERE date IS NOT NULL AND date <= :fin AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('1', '2', '3', '4', '5') $exclusion
        GROUP BY compte");
    $stmt->execute([':fin' => $fin]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $solde = montantArrondi((float) $ligne['d'] - (float) $ligne['c']);
        if ($solde == 0) {
            continue;
        }
        $code = (string) $ligne['code'];
        [$cote, $ref, $colonne, $montant] = efClasserBilan($code, $solde);
        $libelle = efLibelle($libelles, $code, (string) $ligne['intitule']);
        if ($cote === 'A') {
            $actif[$ref][$colonne] = ($actif[$ref][$colonne] ?? 0) + $montant;
            // Contribution au net : brut en positif, amortissements et dépréciations en négatif.
            $details['actif'][$ref][$code] = [$libelle, $colonne === 'amort' ? -$montant : $montant];
        } else {
            $passif[$ref] = ($passif[$ref] ?? 0) + $montant;
            $details['passif'][$ref][$code] = [$libelle, $montant];
        }
    }

    // Compte de résultat de l'exercice : comptes 6, 7 et 8 entre le début et la fin.
    $stmt = $pdo->prepare("SELECT CAST(compte AS CHAR) AS code, SUM(COALESCE(debit, 0)) AS d, SUM(COALESCE(credit, 0)) AS c,
            MAX(TRIM(COALESCE(intitule_compte, ''))) AS intitule
        FROM comptes_syscohada8
        WHERE date BETWEEN :debut AND :fin AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('6', '7', '8') $exclusion
        GROUP BY compte");
    $stmt->execute([':debut' => $debut, ':fin' => $fin]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $code = (string) $ligne['code'];
        [$ref, $nature] = efClasserResultat($code);
        $montant = montantArrondi($nature === 'charge' ? (float) $ligne['d'] - (float) $ligne['c'] : (float) $ligne['c'] - (float) $ligne['d']);
        $resultat[$ref] = ($resultat[$ref] ?? 0) + $montant;
        if ($montant != 0) {
            $details['resultat'][$ref][$code] = [efLibelle($libelles, $code, (string) $ligne['intitule']), $montant];
        }
    }
    foreach (EF_RESULTAT as $definition) {
        if ($definition[2] === 'solde') {
            $total = 0;
            foreach ($definition[3] as $ref => $coefficient) {
                $total += $coefficient * ($resultat[$ref] ?? 0);
            }
            $resultat[$definition[0]] = $total;
        }
    }

    // Résultats des exercices antérieurs (comptes 6 à 8 avant le début) : report à nouveau.
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(COALESCE(credit, 0) - COALESCE(debit, 0)), 0)
        FROM comptes_syscohada8
        WHERE date < :debut AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('6', '7', '8') $exclusion");
    $stmt->execute([':debut' => $debut]);
    $resultatsAnterieurs = montantArrondi((float) $stmt->fetchColumn());
    if ($resultatsAnterieurs != 0) {
        $passif['CH'] = ($passif['CH'] ?? 0) + $resultatsAnterieurs;
    }
    $passif['CJ'] = ($passif['CJ'] ?? 0) + (float) $resultat['XI'];

    // Totaux.
    $totalActif = 0;
    foreach ($actif as $ref => $valeurs) {
        $actif[$ref]['net'] = ($valeurs['brut'] ?? 0) - ($valeurs['amort'] ?? 0);
        $totalActif += $actif[$ref]['net'];
    }
    $totalPassif = array_sum($passif);

    // Écritures sans date : non prises en compte.
    $sansDate = (int) $pdo->query('SELECT COUNT(*) FROM comptes_syscohada8 WHERE date IS NULL AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)')->fetchColumn();

    return [
        'actif' => $actif,
        'passif' => $passif,
        'resultat' => $resultat,
        'details' => $details,
        'total_actif' => $totalActif,
        'total_passif' => $totalPassif,
        'sans_date' => $sansDate,
    ];
}

// Mouvements de l'exercice (débits et crédits) des comptes de classes 1 et 2, par compte.
function efMouvements(PDO $pdo, string $debut, string $fin, array $piecesExclues): array
{
    $stmt = $pdo->prepare("SELECT CAST(compte AS CHAR) AS code, SUM(COALESCE(debit, 0)) AS d, SUM(COALESCE(credit, 0)) AS c
        FROM comptes_syscohada8
        WHERE date BETWEEN :debut AND :fin AND compte > 0 AND LEFT(CAST(compte AS CHAR), 1) IN ('1', '2') " . efExclusion($piecesExclues) . "
        GROUP BY compte");
    $stmt->execute([':debut' => $debut, ':fin' => $fin]);
    $mouvements = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $mouvements[(string) $ligne['code']] = ['d' => montantArrondi((float) $ligne['d']), 'c' => montantArrondi((float) $ligne['c'])];
    }
    return $mouvements;
}

function efSommeMouvements(array $mouvements, array $prefixes, string $sens, array $exclus = []): int
{
    $total = 0;
    foreach ($mouvements as $code => $valeurs) {
        if (efCommence((string) $code, $prefixes) && !efCommence((string) $code, $exclus)) {
            $total += $valeurs[$sens];
        }
    }
    return $total;
}

function efBrut(array $etats, array $refs, string $colonne = 'brut'): int
{
    $total = 0;
    foreach ($refs as $ref) {
        $total += (int) ($etats['actif'][$ref][$colonne] ?? 0);
    }
    return $total;
}

function efPassif(array $etats, array $refs): int
{
    $total = 0;
    foreach ($refs as $ref) {
        $total += (int) ($etats['passif'][$ref] ?? 0);
    }
    return $total;
}

const EF_REFS_IMMO = ['AE', 'AF', 'AG', 'AH', 'AJ', 'AK', 'AL', 'AM', 'AN', 'AP', 'AR', 'AS'];
const EF_REFS_CIRCULANT = ['BA', 'BB', 'BH', 'BI', 'BJ', 'BU'];

// Tableau des flux de trésorerie (méthode indirecte), construit pour que ZH égale la trésorerie nette du bilan.
function efTft(array $n, array $n1, array $mouvements): array
{
    $tresorerie = static fn(array $e) => efBrut($e, ['BQ', 'BR', 'BS'], 'net') - efPassif($e, ['DQ', 'DR']);
    $delta = static fn(callable $f) => $f($n) - $f($n1);
    $xi = (int) $n['resultat']['XI'];
    $tn = (int) ($n['resultat']['TN'] ?? 0);

    // Variation des amortissements, dépréciations et provisions (hors trésorerie) : dotations nettes des reprises.
    $variationProvisions = $delta(static fn($e) => efBrut($e, array_merge(EF_REFS_IMMO, EF_REFS_CIRCULANT), 'amort') + efPassif($e, ['CM', 'DC', 'DN']));
    // Valeur brute des immobilisations corporelles et incorporelles sorties (cessions, mises au rebut).
    $sortiesBrutes = efSommeMouvements($mouvements, ['20', '21', '22', '23', '24', '25'], 'c');

    $f = [];
    $f['ZA'] = $tresorerie($n1);
    $f['FA'] = $xi + $variationProvisions + $sortiesBrutes - $tn;
    $f['FB'] = $delta(static fn($e) => efBrut($e, ['BA']));
    $f['FC'] = $delta(static fn($e) => efBrut($e, ['BB']));
    $f['FD'] = $delta(static fn($e) => efBrut($e, ['BH', 'BI', 'BJ', 'BU']));
    $f['FE'] = $delta(static fn($e) => efPassif($e, ['DH', 'DI', 'DJ', 'DK', 'DM', 'DV']));
    $f['ZB'] = $f['FA'] - $f['FB'] - $f['FC'] - $f['FD'] + $f['FE'];
    $f['FF'] = efSommeMouvements($mouvements, ['20', '21'], 'd');
    $f['FG'] = efSommeMouvements($mouvements, ['22', '23', '24', '25'], 'd');
    $f['FH'] = efSommeMouvements($mouvements, ['26', '27'], 'd');
    $f['FI'] = $tn;
    $f['FJ'] = efSommeMouvements($mouvements, ['26', '27'], 'c');
    $f['ZC'] = -$f['FF'] - $f['FG'] - $f['FH'] + $f['FI'] + $f['FJ'];
    $f['FK'] = $delta(static fn($e) => efPassif($e, ['CA', 'CB', 'CD', 'CE']));
    $f['FL'] = $delta(static fn($e) => efPassif($e, ['CL']));
    $f['FM'] = 0;
    $f['FN'] = -($delta(static fn($e) => efPassif($e, ['CF', 'CG', 'CH', 'CJ'])) - $xi);
    $f['ZD'] = $f['FK'] + $f['FL'] - $f['FM'] - $f['FN'];
    $f['FO'] = efSommeMouvements($mouvements, ['16', '18'], 'c');
    $f['FP'] = efSommeMouvements($mouvements, ['17'], 'c');
    $f['FQ'] = efSommeMouvements($mouvements, ['16', '17', '18'], 'd');
    $f['ZE'] = $f['FO'] + $f['FP'] - $f['FQ'];
    $f['ZF'] = $f['ZD'] + $f['ZE'];
    $f['ZG'] = $f['ZB'] + $f['ZC'] + $f['ZF'];
    $f['ZH'] = $f['ZA'] + $f['ZG'];
    $f['controle'] = $tresorerie($n);
    return $f;
}

// [réf, libellé, type ('ligne' | 'solde' | 'final'), signe affiché]
const EF_TFT = [
    ['ZA', 'Trésorerie nette à l’ouverture de l’exercice (trésorerie actif N-1 - trésorerie passif N-1)  A', 'final', ''],
    ['', 'Flux de trésorerie provenant des activités opérationnelles', 'titre', ''],
    ['FA', 'Capacité d’autofinancement globale (CAFG)', 'ligne', ''],
    ['FB', '- Variation d’actif circulant HAO', 'ligne', '-'],
    ['FC', '- Variation des stocks', 'ligne', '-'],
    ['FD', '- Variation des créances', 'ligne', '-'],
    ['FE', '+ Variation du passif circulant', 'ligne', '+'],
    ['ZB', 'Flux de trésorerie provenant des activités opérationnelles (somme FA à FE)  B', 'solde', ''],
    ['', 'Flux de trésorerie provenant des activités d’investissement', 'titre', ''],
    ['FF', '- Décaissements liés aux acquisitions d’immobilisations incorporelles', 'ligne', '-'],
    ['FG', '- Décaissements liés aux acquisitions d’immobilisations corporelles', 'ligne', '-'],
    ['FH', '- Décaissements liés aux acquisitions d’immobilisations financières', 'ligne', '-'],
    ['FI', '+ Encaissements liés aux cessions d’immobilisations incorporelles et corporelles', 'ligne', '+'],
    ['FJ', '+ Encaissements liés aux cessions d’immobilisations financières', 'ligne', '+'],
    ['ZC', 'Flux de trésorerie provenant des activités d’investissement (somme FF à FJ)  C', 'solde', ''],
    ['', 'Flux de trésorerie provenant du financement par les capitaux propres', 'titre', ''],
    ['FK', '+ Augmentations de capital par apports nouveaux', 'ligne', '+'],
    ['FL', '+ Subventions d’investissement reçues', 'ligne', '+'],
    ['FM', '- Prélèvements sur le capital', 'ligne', '-'],
    ['FN', '- Dividendes versés', 'ligne', '-'],
    ['ZD', 'Flux de trésorerie provenant des capitaux propres (somme FK à FN)  D', 'solde', ''],
    ['', 'Trésorerie provenant du financement par les capitaux étrangers', 'titre', ''],
    ['FO', '+ Emprunts', 'ligne', '+'],
    ['FP', '+ Autres dettes financières', 'ligne', '+'],
    ['FQ', '- Remboursements des emprunts et autres dettes financières', 'ligne', '-'],
    ['ZE', 'Flux de trésorerie provenant des capitaux étrangers (somme FO à FQ)  E', 'solde', ''],
    ['ZF', 'Flux de trésorerie provenant des activités de financement (D + E)  F', 'solde', ''],
    ['ZG', 'VARIATION DE LA TRÉSORERIE NETTE DE LA PÉRIODE (B + C + F)  G', 'solde', ''],
    ['ZH', 'Trésorerie nette à la clôture de l’exercice (G + A)  H', 'final', ''],
];

// Vrai si la période [début, fin] chevauche un exercice déjà connu (ex. année civile 2026
// alors que l'exercice 2027 va du 11/12/2026 au 31/12/2027).
function efChevaucheExercice(array $exercices, string $debut, string $fin): bool
{
    foreach ($exercices as $periode) {
        if ($debut <= $periode['fin'] && $fin >= $periode['debut']) {
            return true;
        }
    }
    return false;
}

// Note 3 : tableau des immobilisations (brut) et des amortissements par rubrique d'actif immobilisé.
function efNoteImmobilisations(array $n, array $n1, array $mouvements): array
{
    $lignes = [];
    foreach (EF_REFS_IMMO as $ref) {
        $lignes[$ref] = ['brut_debut' => efBrut($n1, [$ref]), 'acquisitions' => 0, 'sorties' => 0, 'brut_fin' => efBrut($n, [$ref]),
            'amort_debut' => efBrut($n1, [$ref], 'amort'), 'dotations' => 0, 'reprises' => 0, 'amort_fin' => efBrut($n, [$ref], 'amort')];
    }
    foreach ($mouvements as $code => $valeurs) {
        $code = (string) $code;
        if ($code[0] !== '2') {
            continue;
        }
        if (efCommence($code, ['28', '29'])) {
            $ref = efRefImmobilisation('2' . substr($code, 2));
            $lignes[$ref]['dotations'] += $valeurs['c'];
            $lignes[$ref]['reprises'] += $valeurs['d'];
        } else {
            $ref = efRefImmobilisation($code);
            $lignes[$ref]['acquisitions'] += $valeurs['d'];
            $lignes[$ref]['sorties'] += $valeurs['c'];
        }
    }
    return $lignes;
}

$erreur = '';
$succes = '';
$exercices = [];
$exerciceChoisi = 0;
$etatsN = null;
$etatsN1 = null;
$tft = null;
$noteImmo = [];
$periodeN = null;
$periodeN1 = null;
$identite = ['denomination' => '', 'sigle' => '', 'adresse' => '', 'identifiant_fiscal' => '', 'rccm' => '', 'activite' => '', 'devise' => 'GNF'];
$exerciceClos = false;

try {
    $pdo = new PdoAudite('mysql:host=' . BDD_HOTE . ';dbname=' . BDD_NOM . ';charset=utf8mb4', BDD_UTILISATEUR, BDD_MOT_DE_PASSE, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS entite_identification (
        id TINYINT UNSIGNED NOT NULL,
        denomination VARCHAR(150) NOT NULL DEFAULT '',
        sigle VARCHAR(50) NOT NULL DEFAULT '',
        adresse VARCHAR(255) NOT NULL DEFAULT '',
        identifiant_fiscal VARCHAR(60) NOT NULL DEFAULT '',
        rccm VARCHAR(60) NOT NULL DEFAULT '',
        activite VARCHAR(150) NOT NULL DEFAULT '',
        devise VARCHAR(10) NOT NULL DEFAULT 'GNF',
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Monnaie : franc guinéen (une ancienne identification en FCFA est convertie).
    $pdo->exec("UPDATE entite_identification SET devise = 'GNF' WHERE devise IN ('FCFA', 'F CFA', 'XOF')");

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'identite') {
        $valeurs = [];
        $limites = ['denomination' => 150, 'sigle' => 50, 'adresse' => 255, 'identifiant_fiscal' => 60, 'rccm' => 60, 'activite' => 150, 'devise' => 10];
        foreach ($limites as $champ => $max) {
            $valeurs[$champ] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST[$champ] ?? ''))), 0, $max);
        }
        if ($valeurs['denomination'] === '') {
            $_SESSION['flash_etats'] = ['erreur', 'La dénomination de l’entité est obligatoire.'];
        } else {
            $valeurs['devise'] = $valeurs['devise'] !== '' ? $valeurs['devise'] : 'GNF';
            $pdo->prepare('INSERT INTO entite_identification (id, denomination, sigle, adresse, identifiant_fiscal, rccm, activite, devise)
                VALUES (1, :denomination, :sigle, :adresse, :identifiant_fiscal, :rccm, :activite, :devise)
                ON DUPLICATE KEY UPDATE denomination = VALUES(denomination), sigle = VALUES(sigle), adresse = VALUES(adresse),
                    identifiant_fiscal = VALUES(identifiant_fiscal), rccm = VALUES(rccm), activite = VALUES(activite), devise = VALUES(devise)')
                ->execute(array_combine(array_map(static fn($c) => ':' . $c, array_keys($valeurs)), array_values($valeurs)));
            $_SESSION['flash_etats'] = ['succes', 'Identification de l’entité enregistrée.'];
        }
        $retour = (int) ($_POST['exercice'] ?? 0);
        header('Location: etats_financiers.php' . ($retour > 0 ? '?exercice=' . $retour : ''), true, 303);
        exit;
    }

    $ligneIdentite = $pdo->query('SELECT * FROM entite_identification WHERE id = 1')->fetch();
    if ($ligneIdentite) {
        $identite = array_intersect_key($ligneIdentite, $identite) + $identite;
    }

    // Exercices proposés : ceux définis (« Créer un exercice ») et les années qui contiennent des écritures.
    $tableExiste = static fn(string $table) => (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table))->fetchColumn() > 0;
    if ($tableExiste('exercices_periodes')) {
        foreach ($pdo->query('SELECT exercice, date_debut, date_fin FROM exercices_periodes') as $ligne) {
            $exercices[(int) $ligne['exercice']] = ['debut' => $ligne['date_debut'], 'fin' => $ligne['date_fin']];
        }
    }
    foreach ($pdo->query('SELECT DISTINCT YEAR(date) AS annee FROM comptes_syscohada8 WHERE date IS NOT NULL AND (COALESCE(debit, 0) <> 0 OR COALESCE(credit, 0) <> 0)') as $ligne) {
        $annee = (int) $ligne['annee'];
        if ($annee >= 2000 && $annee <= 2100 && !isset($exercices[$annee])
            && !efChevaucheExercice($exercices, $annee . '-01-01', $annee . '-12-31')) {
            $exercices[$annee] = ['debut' => $annee . '-01-01', 'fin' => $annee . '-12-31'];
        }
    }
    $parDefaut = anneeComptableParDefaut();
    // Une année par défaut comprise dans un exercice défini (ex. 2026 dans l'exercice 2027 du 11/12/2026 au
    // 31/12/2027) : on propose cet exercice, sans créer une année civile qui le chevauche.
    if (!isset($exercices[$parDefaut])) {
        foreach ($exercices as $numeroExercice => $periodeExercice) {
            if ($parDefaut . '-01-01' <= $periodeExercice['fin'] && $parDefaut . '-12-31' >= $periodeExercice['debut']) {
                $parDefaut = (int) $numeroExercice;
                break;
            }
        }
    }
    if (!isset($exercices[$parDefaut])) {
        $exercices[$parDefaut] = ['debut' => $parDefaut . '-01-01', 'fin' => $parDefaut . '-12-31'];
    }
    krsort($exercices);

    $exerciceChoisi = (int) ($_GET['exercice'] ?? $parDefaut);
    if (!isset($exercices[$exerciceChoisi])) {
        $exerciceChoisi = $parDefaut;
    }
    $periodeN = $exercices[$exerciceChoisi];
    // Exercice N-1 : celui qui se termine la veille du début de N. À défaut (premier exercice),
    // une période qui s'arrête la veille du début de N : la trésorerie d'ouverture (ZA) vaut alors 0
    // s'il n'existe aucune écriture antérieure.
    $finN1 = (new DateTimeImmutable($periodeN['debut']))->modify('-1 day')->format('Y-m-d');
    $periodeN1 = null;
    foreach ($exercices as $periode) {
        if ($periode['fin'] === $finN1) {
            $periodeN1 = $periode;
            break;
        }
    }
    if ($periodeN1 === null) {
        $periodeN1 = ['debut' => substr($finN1, 0, 4) . '-01-01', 'fin' => $finN1];
    }

    // Pièces d'à-nouveau et de clôture générées par « Fin d'exercice » : exclues (elles reprennent des soldes déjà comptés).
    $piecesExclues = [];
    if ($tableExiste('exercices_comptables')) {
        foreach ($pdo->query('SELECT exercice, piece_cloture, piece_ouverture FROM exercices_comptables') as $ligne) {
            foreach (['piece_cloture', 'piece_ouverture'] as $colonne) {
                if (!empty($ligne[$colonne])) {
                    $piecesExclues[] = (int) $ligne[$colonne];
                }
            }
            if ((int) $ligne['exercice'] === $exerciceChoisi) {
                $exerciceClos = true;
            }
        }
    }

    $libelles = [];
    foreach ($pdo->query("SELECT TRIM(code) AS code, MAX(TRIM(libelle)) AS libelle FROM comptes_syscohada8
        WHERE code IS NOT NULL AND TRIM(code) <> '' AND libelle IS NOT NULL AND TRIM(libelle) <> '' GROUP BY TRIM(code)") as $ligne) {
        $libelles[(string) $ligne['code']] = (string) $ligne['libelle'];
    }
    $etatsN = efCalculer($pdo, $periodeN['debut'], $periodeN['fin'], $piecesExclues, $libelles);
    $etatsN1 = efCalculer($pdo, $periodeN1['debut'], $periodeN1['fin'], $piecesExclues, $libelles);
    // Mouvements de l'exercice N : du lendemain de la fin de N-1 à la fin de N (périodes contiguës).
    $debutMouvements = (new DateTimeImmutable($periodeN1['fin']))->modify('+1 day')->format('Y-m-d');
    $mouvementsN = efMouvements($pdo, $debutMouvements, $periodeN['fin'], $piecesExclues);
    $tft = efTft($etatsN, $etatsN1, $mouvementsN);
    $noteImmo = efNoteImmobilisations($etatsN, $etatsN1, $mouvementsN);
} catch (Throwable $exception) {
    error_log('États financiers : ' . $exception->getMessage());
    $erreur = 'Les états financiers n’ont pas pu être calculés. Vérifiez que la base est démarrée et réessayez.';
}

if (!empty($_SESSION['flash_etats']) && is_array($_SESSION['flash_etats'])) {
    [$typeFlash, $texteFlash] = $_SESSION['flash_etats'];
    if ($typeFlash === 'succes') {
        $succes = (string) $texteFlash;
    } else {
        $erreur = (string) $texteFlash;
    }
    unset($_SESSION['flash_etats']);
}

// Valeur d'une ligne du bilan (ligne simple ou total) pour une colonne.
function efValeurActif(array $etats, array $definition, string $colonne): int
{
    $refs = $definition[2] === 'ligne' ? [$definition[0]] : $definition[3];
    $total = 0;
    foreach ($refs as $ref) {
        $total += (int) ($etats['actif'][$ref][$colonne] ?? 0);
    }
    return $total;
}

function efValeurPassif(array $etats, array $definition): int
{
    $refs = $definition[2] === 'ligne' ? [$definition[0]] : $definition[3];
    $total = 0;
    foreach ($refs as $ref) {
        $total += (int) ($etats['passif'][$ref] ?? 0);
    }
    return $total;
}

$devise = monnaieDevise(); // monnaie de l'exercice (page Paramètres → Monnaie et comptes)
$nomEntite = $identite['denomination'] !== '' ? $identite['denomination'] : 'Entité non identifiée';
$jeton = (string) ($_SESSION['csrf_auth'] ?? '');
$ecartN = $etatsN ? montantArrondi($etatsN['total_actif'] - $etatsN['total_passif']) : 0;
$ecartN1 = $etatsN1 ? $etatsN1['total_actif'] - $etatsN1['total_passif'] : 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>États financiers <?php echo (int) $exerciceChoisi; ?></title>
<link rel="stylesheet" href="chelsea1.css">
<style>
  body { background: #e1e1e1; color: #222; font-family: Arial, sans-serif; }
  .java1 { min-height: 100vh; height: auto; background: #e1e1e1; }
  .ef-wrap { width: min(1100px, calc(100% - 32px)); margin: 28px auto 60px; }
  .ef-card { margin-bottom: 22px; padding: 24px; border: 1px solid #c9c9c9; border-radius: 7px; background: #f8f8f8; box-shadow: 0 3px 10px #00000012; }
  .ef-card h1, .ef-card h2 { margin: 0 0 10px; color: #333; }
  .ef-card p { margin: 0 0 6px; color: #555; line-height: 1.55; }
  .ef-barre { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; margin-top: 14px; }
  .ef-barre label, .ef-identite label { display: grid; gap: 6px; font-weight: 600; color: #444; }
  .ef-barre select, .ef-identite input { box-sizing: border-box; min-height: 40px; padding: 8px 10px; border: 1px solid #aaa; border-radius: 4px; background: #fff; font: inherit; }
  .ef-identite { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px 16px; margin-top: 14px; }
  .ef-identite .large { grid-column: span 2; }
  .ef-identite .actions { grid-column: 1 / -1; }
  .bouton { min-height: 40px; padding: 9px 18px; border: 1px solid #d9690b; border-radius: 4px; background: #f28c1b; color: #fff; font: inherit; font-weight: 700; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
  .bouton:hover { background: #d9690b; }
  .bouton-outline { min-height: 40px; padding: 9px 16px; border: 1px solid #c25a00; border-radius: 4px; background: #fff; color: #c25a00; font: inherit; font-weight: 600; cursor: pointer; }
  .bouton-outline:hover { background: #fdf0e3; }
  details summary { cursor: pointer; font-weight: 700; color: #c25a00; }
  .notice { margin: 12px 0 0; padding: 12px 15px; border-radius: 4px; background: #e5eee5; color: #284d28; }
  .notice.error { background: #f6e5e5; color: #832d2d; }
  .notice.warn { background: #fdf5e4; color: #6b4b07; }
  .controles { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 12px; }
  .controle { padding: 8px 12px; border-radius: 4px; font-size: 14px; font-weight: 600; }
  .controle.ok { background: #e5eee5; color: #284d28; }
  .controle.ko { background: #f6e5e5; color: #832d2d; }

  /* Feuilles imprimables (A4) */
  .feuille { box-sizing: border-box; margin: 0 auto 26px; padding: 28px 30px; background: #fff; border: 1px solid #c9c9c9; box-shadow: 0 3px 10px #00000018; }
  .entete { display: grid; grid-template-columns: 1fr auto; gap: 10px; padding-bottom: 10px; margin-bottom: 14px; border-bottom: 3px solid #f28c1b; font-size: 12px; color: #444; }
  .entete strong { font-size: 14px; color: #222; }
  .entete .droite { text-align: right; }
  .titre-etat { margin: 0 0 4px; font-size: 19px; text-align: center; letter-spacing: .5px; text-transform: uppercase; }
  .sous-titre { margin: 0 0 14px; text-align: center; color: #555; font-size: 13px; }
  .etat { width: 100%; border-collapse: collapse; font-size: 12.5px; }
  .etat th, .etat td { padding: 5px 7px; border: 1px solid #cfcfcf; }
  .etat th { background: #686868; color: #fff; font-weight: 700; text-align: center; }
  .etat td.ref { width: 34px; text-align: center; font-weight: 700; color: #7a3d00; }
  .etat td.num { text-align: right; white-space: nowrap; width: 110px; font-variant-numeric: tabular-nums; }
  .etat td.signe { width: 36px; text-align: center; color: #777; }
  .etat tr.total td { background: #fdf0e3; font-weight: 700; }
  .etat tr.grand td { background: #f9dfc4; font-weight: 700; }
  .etat tr.general td { background: #f28c1b; color: #fff; font-weight: 700; font-size: 13.5px; }
  .etat tr.general td.ref { color: #fff; }
  .etat tr.solde td { background: #fdf0e3; font-weight: 700; }
  .etat tr.solde-final td { background: #f28c1b; color: #fff; font-weight: 700; font-size: 13.5px; }
  .etat tr.solde-final td.ref, .etat tr.solde-final td.signe { color: #fff; }
  .etat tr.ligne td.libelle { padding-left: 16px; }
  .etat tr.titre-groupe td { background: #efefef; font-weight: 700; color: #444; text-transform: uppercase; font-size: 11.5px; letter-spacing: .3px; }
  .etat td.compte { width: 80px; font-variant-numeric: tabular-nums; color: #555; }
  .note-bas { margin: 10px 0 0; font-size: 12.5px; color: #444; }
  .choix-annexes { display: inline-flex; align-items: center; gap: 8px; font-weight: 600; color: #444; min-height: 40px; }
  .pied { margin-top: 10px; font-size: 11px; color: #777; display: flex; justify-content: space-between; }
  .garde { min-height: 720px; display: flex; flex-direction: column; justify-content: center; text-align: center; }
  .garde h1 { margin: 0 0 6px; font-size: 30px; color: #222; }
  .garde .sigle { color: #c25a00; font-weight: 700; font-size: 18px; }
  .garde .bandeau { margin: 34px auto; padding: 18px 26px; border: 3px solid #f28c1b; border-radius: 6px; display: inline-block; }
  .garde .bandeau h2 { margin: 0 0 6px; font-size: 24px; text-transform: uppercase; letter-spacing: 1px; }
  .garde dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 14px; width: min(520px, 100%); margin: 10px auto 0; text-align: left; font-size: 14px; }
  .garde dt { color: #666; }
  .garde dd { margin: 0; font-weight: 600; }
  .garde .sommaire { margin-top: 30px; color: #555; font-size: 14px; }

  @media (max-width: 800px) { .ef-identite { grid-template-columns: 1fr; } .ef-identite .large { grid-column: auto; } .feuille { padding: 18px 12px; } }
  @media print {
    @page { size: A4; margin: 12mm; }
    body, .java1 { background: #fff !important; }
    .menu-principal, .oiseau6, .ecran { display: none !important; }
    body.sans-annexes .annexe { display: none !important; }
    .ef-wrap { width: 100%; margin: 0; }
    .feuille { border: none; box-shadow: none; margin: 0; padding: 0; page-break-after: always; break-after: page; }
    .feuille:last-child { page-break-after: auto; break-after: auto; }
    .etat th, .etat tr.general td, .etat tr.solde-final td, .etat tr.total td, .etat tr.grand td, .etat tr.solde td { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .garde { min-height: 250mm; }
  }
</style>
<link rel="stylesheet" href="menu_principal.css?v=<?= filemtime(__DIR__ . '/menu_principal.css') ?>">
</head>
<body>
<div class="java1">
<?php require __DIR__ . '/menu_principal.php'; ?>
<div class="oiseau6">États financiers</div>
<main class="ef-wrap">
  <section class="ef-card ecran">
    <h1>Édition des états financiers</h1>
    <p>États financiers annuels au format SYSCOHADA révisé (système normal) : page de garde, bilan et compte de résultat, avec comparaison sur l’exercice précédent,
      puis les états annexes (tableau des flux de trésorerie, note 3 sur les immobilisations, détail des postes du bilan et du compte de résultat). Montants en <?php echo efEchapper($devise); ?>.</p>
    <?php if ($succes !== ''): ?><div class="notice" role="status"><?php echo efEchapper($succes); ?></div><?php endif; ?>
    <?php if ($erreur !== ''): ?><div class="notice error" role="alert"><?php echo efEchapper($erreur); ?></div><?php endif; ?>
    <form method="get" class="ef-barre">
      <label>Exercice
        <select name="exercice" onchange="this.form.submit()">
          <?php foreach ($exercices as $annee => $periode): ?>
            <option value="<?php echo (int) $annee; ?>" <?php echo $annee === $exerciceChoisi ? 'selected' : ''; ?>><?php echo (int) $annee; ?> (du <?php echo efDate($periode['debut']); ?> au <?php echo efDate($periode['fin']); ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <noscript><button class="bouton-outline" type="submit">Afficher</button></noscript>
      <label class="choix-annexes"><input type="checkbox" checked onchange="document.body.classList.toggle('sans-annexes', !this.checked)"> Inclure les états annexes</label>
      <button class="bouton" type="button" onclick="window.print()">Imprimer / enregistrer en PDF</button>
    </form>
    <?php if ($etatsN): ?>
      <div class="controles">
        <span class="controle <?php echo $ecartN == 0 ? 'ok' : 'ko'; ?>"><?php echo $ecartN == 0 ? '✓ Bilan ' . $exerciceChoisi . ' équilibré (actif = passif)' : '✗ Écart actif / passif ' . $exerciceChoisi . ' : ' . efMontant($ecartN); ?></span>
        <?php $resultatConcorde = (int) ($etatsN['passif']['CJ'] ?? 0) === (int) $etatsN['resultat']['XI']; ?>
        <span class="controle <?php echo $resultatConcorde ? 'ok' : 'ko'; ?>"><?php echo $resultatConcorde
            ? '✓ Résultat du bilan = résultat net du compte de résultat (' . efMontant($etatsN['resultat']['XI']) . ')'
            : '✗ Résultat du bilan (' . efMontant($etatsN['passif']['CJ'] ?? 0) . ') différent du résultat net (' . efMontant($etatsN['resultat']['XI']) . ') : vérifiez le compte 13'; ?></span>
        <?php $tftConcorde = $tft && (int) $tft['ZH'] === (int) $tft['controle']; ?>
        <span class="controle <?php echo $tftConcorde ? 'ok' : 'ko'; ?>"><?php echo $tftConcorde
            ? '✓ Flux de trésorerie concordants avec la trésorerie du bilan'
            : '✗ Écart TFT / trésorerie du bilan : ' . efMontant(($tft['ZH'] ?? 0) - ($tft['controle'] ?? 0)); ?></span>
        <span class="controle <?php echo $exerciceClos ? 'ok' : 'ko'; ?>" style="<?php echo $exerciceClos ? '' : 'background:#fdf5e4;color:#6b4b07'; ?>"><?php echo $exerciceClos ? 'Exercice clôturé : états définitifs' : 'Exercice non clôturé : états provisoires'; ?></span>
      </div>
      <?php if ($etatsN['sans_date'] > 0): ?>
        <div class="notice warn"><?php echo (int) $etatsN['sans_date']; ?> ligne(s) d’écriture sans date ne sont pas prises en compte.</div>
      <?php endif; ?>
    <?php endif; ?>
    <details style="margin-top:16px" <?php echo $identite['denomination'] === '' ? 'open' : ''; ?>>
      <summary>Identification de l’entité (page de garde et en-têtes)</summary>
      <form method="post" class="ef-identite">
        <input type="hidden" name="csrf_token" value="<?php echo efEchapper($jeton); ?>">
        <input type="hidden" name="action" value="identite">
        <input type="hidden" name="exercice" value="<?php echo (int) $exerciceChoisi; ?>">
        <label class="large">Dénomination sociale<input type="text" name="denomination" maxlength="150" value="<?php echo efEchapper($identite['denomination']); ?>" required></label>
        <label>Sigle<input type="text" name="sigle" maxlength="50" value="<?php echo efEchapper($identite['sigle']); ?>"></label>
        <label class="large">Adresse<input type="text" name="adresse" maxlength="255" value="<?php echo efEchapper($identite['adresse']); ?>"></label>
        <label>Activité principale<input type="text" name="activite" maxlength="150" value="<?php echo efEchapper($identite['activite']); ?>"></label>
        <label>N° d’identification fiscale<input type="text" name="identifiant_fiscal" maxlength="60" value="<?php echo efEchapper($identite['identifiant_fiscal']); ?>"></label>
        <label>N° RCCM<input type="text" name="rccm" maxlength="60" value="<?php echo efEchapper($identite['rccm']); ?>"></label>
        <label>Monnaie<input type="text" value="<?php echo efEchapper($devise); ?>" readonly title="Monnaie de l’exercice : modifiable dans Paramètres → Monnaie et comptes"><input type="hidden" name="devise" value="<?php echo efEchapper($devise); ?>"></label>
        <div class="actions"><button class="bouton" type="submit">Enregistrer l’identification</button></div>
      </form>
    </details>
  </section>

  <?php if ($etatsN): ?>
  <?php
    $entete = '<div class="entete"><div><strong>' . efEchapper($nomEntite) . '</strong>' . ($identite['sigle'] !== '' ? ' (' . efEchapper($identite['sigle']) . ')' : '')
      . ($identite['adresse'] !== '' ? '<br>' . efEchapper($identite['adresse']) : '')
      . ($identite['identifiant_fiscal'] !== '' ? '<br>N° IF : ' . efEchapper($identite['identifiant_fiscal']) : '') . '</div>'
      . '<div class="droite">Exercice clos le <strong>' . efDate($periodeN['fin']) . '</strong><br>Durée : du ' . efDate($periodeN['debut']) . ' au ' . efDate($periodeN['fin'])
      . '<br>Montants en ' . efEchapper($devise) . '</div></div>';
    $pied = '<div class="pied"><span>SYSCOHADA révisé — système normal</span><span>Édité le ' . date('d/m/Y') . ($exerciceClos ? '' : ' — états provisoires') . '</span></div>';
  ?>

  <!-- Page de garde -->
  <section class="feuille garde">
    <div>
      <h1><?php echo efEchapper($nomEntite); ?></h1>
      <?php if ($identite['sigle'] !== ''): ?><div class="sigle"><?php echo efEchapper($identite['sigle']); ?></div><?php endif; ?>
      <div class="bandeau">
        <h2>États financiers annuels</h2>
        <div>Exercice <?php echo (int) $exerciceChoisi; ?> — du <?php echo efDate($periodeN['debut']); ?> au <?php echo efDate($periodeN['fin']); ?></div>
        <div style="color:#777;margin-top:4px">SYSCOHADA révisé — système normal<?php echo $exerciceClos ? '' : ' — états provisoires'; ?></div>
      </div>
      <dl>
        <dt>Dénomination</dt><dd><?php echo efEchapper($nomEntite); ?></dd>
        <?php if ($identite['adresse'] !== ''): ?><dt>Adresse</dt><dd><?php echo efEchapper($identite['adresse']); ?></dd><?php endif; ?>
        <?php if ($identite['activite'] !== ''): ?><dt>Activité principale</dt><dd><?php echo efEchapper($identite['activite']); ?></dd><?php endif; ?>
        <?php if ($identite['identifiant_fiscal'] !== ''): ?><dt>N° d’identification fiscale</dt><dd><?php echo efEchapper($identite['identifiant_fiscal']); ?></dd><?php endif; ?>
        <?php if ($identite['rccm'] !== ''): ?><dt>N° RCCM</dt><dd><?php echo efEchapper($identite['rccm']); ?></dd><?php endif; ?>
        <dt>Monnaie</dt><dd><?php echo efEchapper($devise); ?></dd>
      </dl>
      <div class="sommaire">Sommaire : 1. Bilan — actif &nbsp;·&nbsp; 2. Bilan — passif &nbsp;·&nbsp; 3. Compte de résultat
        <span class="annexe"><br>États annexes : 4. Tableau des flux de trésorerie &nbsp;·&nbsp; 5. Note 3 — Immobilisations et amortissements &nbsp;·&nbsp; 6. Détail des postes du bilan &nbsp;·&nbsp; 7. Détail du compte de résultat</span></div>
    </div>
  </section>

  <!-- Bilan actif -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Bilan — Actif</h2>
    <p class="sous-titre">au <?php echo efDate($periodeN['fin']); ?></p>
    <table class="etat">
      <thead>
        <tr><th rowspan="2">Réf.</th><th rowspan="2">Actif</th><th colspan="3">Exercice <?php echo (int) $exerciceChoisi; ?></th><th>Exercice <?php echo (int) $exerciceChoisi - 1; ?></th></tr>
        <tr><th>Brut</th><th>Amort. et dépréc.</th><th>Net</th><th>Net</th></tr>
      </thead>
      <tbody>
        <?php foreach (EF_ACTIF as $definition): ?>
          <tr class="<?php echo $definition[2]; ?>">
            <td class="ref"><?php echo $definition[0]; ?></td>
            <td class="libelle"><?php echo efEchapper($definition[1]); ?></td>
            <td class="num"><?php echo efMontant(efValeurActif($etatsN, $definition, 'brut')); ?></td>
            <td class="num"><?php echo efMontant(efValeurActif($etatsN, $definition, 'amort')); ?></td>
            <td class="num"><?php echo efMontant(efValeurActif($etatsN, $definition, 'net')); ?></td>
            <td class="num"><?php echo efMontant(efValeurActif($etatsN1, $definition, 'net')); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Bilan passif -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Bilan — Passif</h2>
    <p class="sous-titre">au <?php echo efDate($periodeN['fin']); ?></p>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Passif</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th>Exercice <?php echo (int) $exerciceChoisi - 1; ?></th></tr></thead>
      <tbody>
        <?php foreach (EF_PASSIF as $definition): ?>
          <tr class="<?php echo $definition[2]; ?>">
            <td class="ref"><?php echo $definition[0]; ?></td>
            <td class="libelle"><?php echo efEchapper($definition[1]); ?></td>
            <td class="num"><?php echo efMontant(efValeurPassif($etatsN, $definition)); ?></td>
            <td class="num"><?php echo efMontant(efValeurPassif($etatsN1, $definition)); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Compte de résultat -->
  <section class="feuille">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Compte de résultat</h2>
    <p class="sous-titre">du <?php echo efDate($periodeN['debut']); ?> au <?php echo efDate($periodeN['fin']); ?></p>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Libellés</th><th>+/-</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th>Exercice <?php echo (int) $exerciceChoisi - 1; ?></th></tr></thead>
      <tbody>
        <?php foreach (EF_RESULTAT as $definition): ?>
          <?php $classe = $definition[2] === 'solde' ? ($definition[0] === 'XI' ? 'solde-final' : 'solde') : 'ligne'; ?>
          <?php
            // Les charges sont présentées en négatif, comme dans le modèle SYSCOHADA (signe « - »).
            $signe = $definition[2] === 'ligne' ? $definition[3] : '';
            $coefficient = ($signe === '-' || $signe === '-/+') ? -1 : 1;
            $valeurN = $coefficient * (int) ($etatsN['resultat'][$definition[0]] ?? 0);
            $valeurN1 = $coefficient * (int) ($etatsN1['resultat'][$definition[0]] ?? 0);
          ?>
          <tr class="<?php echo $classe; ?>">
            <td class="ref"><?php echo $definition[0]; ?></td>
            <td class="libelle"><?php echo efEchapper($definition[1]); ?></td>
            <td class="signe"><?php echo efEchapper($signe); ?></td>
            <td class="num"><?php echo efMontant($valeurN); ?></td>
            <td class="num"><?php echo efMontant($valeurN1); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <?php
    $libellesRefs = [];
    foreach (array_merge(EF_ACTIF, EF_PASSIF, EF_RESULTAT) as $definition) {
        $libellesRefs[$definition[0]] = $definition[1];
    }
  ?>

  <!-- Tableau des flux de trésorerie -->
  <section class="feuille annexe">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Tableau des flux de trésorerie</h2>
    <p class="sous-titre">Exercice du <?php echo efDate($periodeN['debut']); ?> au <?php echo efDate($periodeN['fin']); ?> — méthode indirecte</p>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Libellés</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th></tr></thead>
      <tbody>
        <?php foreach (EF_TFT as [$ref, $libelle, $type, $signe]): ?>
          <?php if ($type === 'titre'): ?>
            <tr class="titre-groupe"><td></td><td colspan="2"><?php echo efEchapper($libelle); ?></td></tr>
          <?php else: ?>
            <?php $valeur = (int) $tft[$ref] * ($signe === '-' ? -1 : 1); ?>
            <tr class="<?php echo $type === 'final' ? 'solde-final' : ($type === 'solde' ? 'solde' : 'ligne'); ?>">
              <td class="ref"><?php echo $ref; ?></td>
              <?php $lettre = preg_match('/\s{2}([A-H])$/u', $libelle, $m) ? $m[1] : ''; ?>
              <td class="libelle"><?php echo efEchapper($lettre !== '' ? substr($libelle, 0, -3) : $libelle); ?><?php if ($lettre !== ''): ?><strong style="float:right;padding-left:12px"><?php echo $lettre; ?></strong><?php endif; ?></td>
              <td class="num"><?php echo efMontant($valeur); ?></td>
            </tr>
          <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="note-bas">Contrôle : trésorerie nette du bilan au <?php echo efDate($periodeN['fin']); ?> (BT - DT) = <strong><?php echo efMontant($tft['controle']); ?></strong>
      <?php echo (int) $tft['ZH'] === (int) $tft['controle'] ? '✓ concordante avec ZH' : '✗ écart de ' . efMontant($tft['ZH'] - $tft['controle']) . ' avec ZH'; ?></p>
    <?php echo $pied; ?>
  </section>

  <!-- Note 3 : immobilisations et amortissements -->
  <section class="feuille annexe">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Note 3A — Immobilisations brutes</h2>
    <p class="sous-titre">Mouvements de l’exercice <?php echo (int) $exerciceChoisi; ?></p>
    <?php $totaux = ['brut_debut' => 0, 'acquisitions' => 0, 'sorties' => 0, 'brut_fin' => 0, 'amort_debut' => 0, 'dotations' => 0, 'reprises' => 0, 'amort_fin' => 0]; ?>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Rubriques</th><th>Montant brut à l’ouverture</th><th>Augmentations (acquisitions)</th><th>Diminutions (cessions, sorties)</th><th>Montant brut à la clôture</th></tr></thead>
      <tbody>
        <?php foreach ($noteImmo as $ref => $valeurs): ?>
          <?php foreach ($totaux as $cle => $v) { $totaux[$cle] += $valeurs[$cle]; } ?>
          <tr class="ligne">
            <td class="ref"><?php echo $ref; ?></td>
            <td class="libelle"><?php echo efEchapper($libellesRefs[$ref]); ?></td>
            <td class="num"><?php echo efMontant($valeurs['brut_debut']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['acquisitions']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['sorties']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['brut_fin']); ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="general"><td class="ref"></td><td>TOTAL</td><td class="num"><?php echo efMontant($totaux['brut_debut']); ?></td><td class="num"><?php echo efMontant($totaux['acquisitions']); ?></td><td class="num"><?php echo efMontant($totaux['sorties']); ?></td><td class="num"><?php echo efMontant($totaux['brut_fin']); ?></td></tr>
      </tbody>
    </table>

    <h2 class="titre-etat" style="margin-top:26px">Note 3C — Amortissements et dépréciations</h2>
    <p class="sous-titre">Mouvements de l’exercice <?php echo (int) $exerciceChoisi; ?></p>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Rubriques</th><th>Cumul à l’ouverture</th><th>Dotations de l’exercice</th><th>Reprises et sorties</th><th>Cumul à la clôture</th></tr></thead>
      <tbody>
        <?php foreach ($noteImmo as $ref => $valeurs): ?>
          <tr class="ligne">
            <td class="ref"><?php echo $ref; ?></td>
            <td class="libelle"><?php echo efEchapper($libellesRefs[$ref]); ?></td>
            <td class="num"><?php echo efMontant($valeurs['amort_debut']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['dotations']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['reprises']); ?></td>
            <td class="num"><?php echo efMontant($valeurs['amort_fin']); ?></td>
          </tr>
        <?php endforeach; ?>
        <tr class="general"><td class="ref"></td><td>TOTAL</td><td class="num"><?php echo efMontant($totaux['amort_debut']); ?></td><td class="num"><?php echo efMontant($totaux['dotations']); ?></td><td class="num"><?php echo efMontant($totaux['reprises']); ?></td><td class="num"><?php echo efMontant($totaux['amort_fin']); ?></td></tr>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Notes : détail des postes du bilan -->
  <section class="feuille annexe">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Notes — Détail des postes du bilan</h2>
    <p class="sous-titre">Comptes composant chaque rubrique (montants nets ; amortissements et dépréciations en négatif)</p>
    <?php $aucunDetail = true; ?>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Compte</th><th>Libellé</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th>Exercice <?php echo (int) $exerciceChoisi - 1; ?></th></tr></thead>
      <tbody>
        <?php foreach (['actif' => EF_ACTIF, 'passif' => EF_PASSIF] as $cote => $definitions): ?>
          <tr class="titre-groupe"><td></td><td colspan="4"><?php echo $cote === 'actif' ? 'ACTIF' : 'PASSIF'; ?></td></tr>
          <?php foreach ($definitions as $definition): ?>
            <?php
              if ($definition[2] !== 'ligne') { continue; }
              $comptesN = $etatsN['details'][$cote][$definition[0]] ?? [];
              $comptesN1 = $etatsN1['details'][$cote][$definition[0]] ?? [];
              $codes = array_unique(array_merge(array_keys($comptesN), array_keys($comptesN1)));
              if (!$codes) { continue; }
              sort($codes, SORT_STRING);
              $aucunDetail = false;
              $totalN = array_sum(array_map(static fn($c) => $c[1], $comptesN));
              $totalN1 = array_sum(array_map(static fn($c) => $c[1], $comptesN1));
            ?>
            <tr class="total"><td class="ref"><?php echo $definition[0]; ?></td><td colspan="2"><?php echo efEchapper($definition[1]); ?></td><td class="num"><?php echo efMontant($totalN); ?></td><td class="num"><?php echo efMontant($totalN1); ?></td></tr>
            <?php foreach ($codes as $code): ?>
              <tr class="ligne">
                <td></td>
                <td class="compte"><?php echo efEchapper($code); ?></td>
                <td class="libelle"><?php echo efEchapper($comptesN[$code][0] ?? $comptesN1[$code][0]); ?></td>
                <td class="num"><?php echo efMontant($comptesN[$code][1] ?? 0); ?></td>
                <td class="num"><?php echo efMontant($comptesN1[$code][1] ?? 0); ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if ($aucunDetail): ?><tr><td colspan="5" style="text-align:center;color:#777">Aucun solde de bilan pour ces exercices.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>

  <!-- Notes : détail du compte de résultat -->
  <section class="feuille annexe">
    <?php echo $entete; ?>
    <h2 class="titre-etat">Notes — Détail du compte de résultat</h2>
    <p class="sous-titre">Comptes composant chaque rubrique (charges et produits en valeur positive)</p>
    <?php $aucunDetail = true; ?>
    <table class="etat">
      <thead><tr><th>Réf.</th><th>Compte</th><th>Libellé</th><th>Exercice <?php echo (int) $exerciceChoisi; ?></th><th>Exercice <?php echo (int) $exerciceChoisi - 1; ?></th></tr></thead>
      <tbody>
        <?php foreach (EF_RESULTAT as $definition): ?>
          <?php
            if ($definition[2] !== 'ligne') { continue; }
            $comptesN = $etatsN['details']['resultat'][$definition[0]] ?? [];
            $comptesN1 = $etatsN1['details']['resultat'][$definition[0]] ?? [];
            $codes = array_unique(array_merge(array_keys($comptesN), array_keys($comptesN1)));
            if (!$codes) { continue; }
            sort($codes, SORT_STRING);
            $aucunDetail = false;
          ?>
          <tr class="total"><td class="ref"><?php echo $definition[0]; ?></td><td colspan="2"><?php echo efEchapper($definition[1]); ?></td><td class="num"><?php echo efMontant($etatsN['resultat'][$definition[0]] ?? 0); ?></td><td class="num"><?php echo efMontant($etatsN1['resultat'][$definition[0]] ?? 0); ?></td></tr>
          <?php foreach ($codes as $code): ?>
            <tr class="ligne">
              <td></td>
              <td class="compte"><?php echo efEchapper($code); ?></td>
              <td class="libelle"><?php echo efEchapper($comptesN[$code][0] ?? $comptesN1[$code][0]); ?></td>
              <td class="num"><?php echo efMontant($comptesN[$code][1] ?? 0); ?></td>
              <td class="num"><?php echo efMontant($comptesN1[$code][1] ?? 0); ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if ($aucunDetail): ?><tr><td colspan="5" style="text-align:center;color:#777">Aucune charge ni aucun produit pour ces exercices.</td></tr><?php endif; ?>
      </tbody>
    </table>
    <?php echo $pied; ?>
  </section>
  <?php endif; ?>
</main>
</div>
</body>
</html>
