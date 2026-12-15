<?php
// Journaux proposés à la saisie : journaux standard + ceux créés (page « Créer un journal ») ou déjà utilisés.
// (Sans liste standard, un grand livre vide n'offrirait aucun journal et toute saisie serait impossible.)

if (!function_exists('journauxSaisie')) {
    /** @return array<string,string> libellé du journal => code journal */
    function journauxStandard(): array
    {
        return [
            'Achats' => 'AC',
            'Vente' => 'VT',
            'Banque' => 'BQ',
            'Caisse' => 'CA',
            'Opérations diverses' => 'OD',
        ];
    }

    /** @return array<string,string> libellé du journal => code journal */
    function journauxSaisie(PDO $pdo): array
    {
        $journaux = journauxStandard();
        foreach ($pdo->query(
            "SELECT TRIM(type_journal) AS libelle, MAX(TRIM(COALESCE(code_journal, ''))) AS code
             FROM comptes_syscohada8
             WHERE type_journal IS NOT NULL AND TRIM(type_journal) <> ''
             GROUP BY TRIM(type_journal)"
        )->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $code = (string) $ligne['code'];
            $journaux[$ligne['libelle']] = $code !== '' ? $code : ($journaux[$ligne['libelle']] ?? '');
        }
        ksort($journaux, SORT_STRING | SORT_FLAG_CASE);
        return $journaux;
    }
}
