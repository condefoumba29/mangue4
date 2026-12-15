<?php
// Contrôle des dates d'écriture par rapport aux exercices définis (« Créer un exercice ») et à la date du jour.
//
// - Saisie courante (pièces, journal, factures) : la date doit être comprise entre le début de l'exercice
//   en cours (celui qui contient la date du jour) et aujourd'hui. Pas de pièce antidatée dans un exercice
//   antérieur, pas de pièce postdatée.
// - Travaux d'inventaire (régularisations, amortissements, TVA) : la date doit appartenir à l'exercice en cours
//   ou à l'exercice qui le précède immédiatement s'il n'est pas encore clôturé (écritures au 31/12 passées
//   en début d'année suivante), sans dépasser la fin de l'exercice en cours.

if (!function_exists('exercicesDefinis')) {
    function exercicesDefinis(PDO $pdo): array
    {
        $table = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_periodes'")->fetchColumn();
        if ($table === 0) {
            return [];
        }
        $clotures = [];
        $tableClotures = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exercices_comptables'")->fetchColumn();
        if ($tableClotures > 0) {
            $clotures = array_map('intval', $pdo->query('SELECT exercice FROM exercices_comptables')->fetchAll(PDO::FETCH_COLUMN));
        }
        $exercices = [];
        foreach ($pdo->query('SELECT exercice, libelle, date_debut, date_fin FROM exercices_periodes ORDER BY date_debut')->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $ligne['exercice'] = (int) $ligne['exercice'];
            $ligne['clos'] = in_array($ligne['exercice'], $clotures, true);
            $exercices[] = $ligne;
        }
        return $exercices;
    }

    function dateFrControle(string $date): string
    {
        $objet = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $objet ? $objet->format('d/m/Y') : $date;
    }

    // Renvoie [exercice en cours, index] ou un message d'erreur (string).
    function exerciceEnCoursControle(array $exercices)
    {
        if (!$exercices) {
            return 'Aucun exercice n’est défini : créez d’abord l’exercice en cours (menu Traitement → Créer un exercice).';
        }
        $aujourdhui = date('Y-m-d');
        foreach ($exercices as $index => $exercice) {
            if ($aujourdhui >= $exercice['date_debut'] && $aujourdhui <= $exercice['date_fin']) {
                if ($exercice['clos']) {
                    return 'L’exercice en cours (' . $exercice['exercice'] . ') est clôturé : aucune écriture ne peut y être passée.';
                }
                return [$exercice, $index];
            }
        }
        return 'Aucun exercice ne couvre la date du jour (' . dateFrControle($aujourdhui) . ') : créez-le dans « Créer un exercice ».';
    }

    // Bornes autorisées pour la saisie courante : [min, max] (Y-m-d) ou un message d'erreur.
    function bornesSaisieCourante(PDO $pdo)
    {
        $enCours = exerciceEnCoursControle(exercicesDefinis($pdo));
        if (is_string($enCours)) {
            return $enCours;
        }
        return [$enCours[0]['date_debut'], date('Y-m-d')];
    }

    // Saisie courante : null si la date est acceptée, sinon le message à afficher.
    function controlerDateSaisie(PDO $pdo, string $date): ?string
    {
        $bornes = bornesSaisieCourante($pdo);
        if (is_string($bornes)) {
            return $bornes;
        }
        [$min, $max] = $bornes;
        if ($date > $max) {
            return 'Pièce postdatée refusée : la date (' . dateFrControle($date) . ') ne peut pas dépasser la date du jour (' . dateFrControle($max) . ').';
        }
        if ($date < $min) {
            return 'Pièce antidatée refusée : la date (' . dateFrControle($date) . ') doit être comprise entre le ' . dateFrControle($min)
                . ' (début de l’exercice en cours) et aujourd’hui.';
        }
        return null;
    }

    // Travaux d'inventaire : null si la date est acceptée, sinon le message à afficher.
    function controlerDateInventaire(PDO $pdo, string $date): ?string
    {
        $exercices = exercicesDefinis($pdo);
        $enCours = exerciceEnCoursControle($exercices);
        if (is_string($enCours) && !$exercices) {
            return $enCours;
        }
        // Exercice en cours (s'il existe et n'est pas clos) et exercice précédent non clôturé.
        $autorises = [];
        if (!is_string($enCours)) {
            [$courant, $index] = $enCours;
            $autorises[] = $courant;
            if ($index > 0 && !$exercices[$index - 1]['clos']) {
                $autorises[] = $exercices[$index - 1];
            }
        } else {
            // Aucun exercice ne couvre aujourd'hui : seul le dernier exercice terminé et non clôturé reste accessible.
            $dernier = end($exercices);
            if ($dernier['date_fin'] < date('Y-m-d') && !$dernier['clos']) {
                $autorises[] = $dernier;
            }
        }
        foreach ($autorises as $exercice) {
            if ($date >= $exercice['date_debut'] && $date <= $exercice['date_fin']) {
                return null;
            }
        }
        if (!$autorises) {
            return is_string($enCours) ? $enCours : 'Aucun exercice ouvert pour cette date.';
        }
        $libelles = array_map(static fn($e) => $e['exercice'] . ' (du ' . dateFrControle($e['date_debut']) . ' au ' . dateFrControle($e['date_fin']) . ')', array_reverse($autorises));
        return 'Date refusée (' . dateFrControle($date) . ') : elle doit appartenir à l’exercice ' . implode(' ou ', $libelles) . '.';
    }
}
