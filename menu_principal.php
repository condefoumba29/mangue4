<nav class="menu-principal" aria-label="Menu principal">
    <button type="button" class="menu-bascule" aria-expanded="false" aria-controls="menu-principal-liste">
        <span class="menu-bascule-icone" aria-hidden="true"></span>Menu
    </button>
    <ul id="menu-principal-liste">
        <li>
            <a href="#">Traitement</a>
            <ul>
                <li><a href="tableau.php">Tableau de bord</a></li>
                <li><a href="java2.php">Saisir une pièce</a></li>
                <li><a href="saisie_journal.php">Saisie du journal</a></li>
                <li><a href="facturation.php">Facturation</a></li>
                <li><a href="gestion_tva.php">Gestion de la TVA</a></li>
                <li><a href="tri_journal.php">Journaux</a></li>
                <li><a href="lettrage.php">Lettrage</a></li>
                <li><a href="java4.php">Créer un journal</a></li>
                <li><a href="gestion_budgetaire.php">Gestion budgétaire</a></li>
                <li><a href="gestion_analityque.php">Analytique</a></li>
                <li><a href="fin_exercice.php">Fin d’exercice</a></li>
                <li><a href="exercices.php">Créer un exercice</a></li>
            </ul>
        </li>
        <li>
            <a href="#">États</a>
            <ul>
                <li><a href="bilan_java.php">Bilan</a></li>
                <li><a href="goyave4.php">Balance des comptes</a></li>
                <li><a href="balance_auxilliaire.php">Balance auxiliaire</a></li>
                <li><a href="Livre_tiers.php">Livre des tiers</a></li>
                <li><a href="grand_livre.php">Grand livre des comptes</a></li>
                <li><a href="resultat.php">Compte de résultat</a></li>
                <li><a href="regularisation.php">Régularisation</a></li>
                <li><a href="amortissements.php">Amortissements</a></li>
                <li><a href="balance_agee.php">Balance âgée</a></li>
                <li><a href="gestion_tresorerie.php">Gestion de la trésorerie</a></li>
                <li><a href="rapprochement_bancaire.php">Rapprochement bancaire</a></li>
                <li><a href="cloture_journaux.php">Clôture des journaux</a></li>
            </ul>
        </li>
        <li>
            <a href="#">Édition</a>
            <ul>
                <li><a href="etats_financiers.php">États financiers</a></li>
                <li><a href="gestion_stock.php">Gestion des stocks</a></li>
            </ul>
        </li>
        <li>
            <a href="#">Comptes</a>
            <ul>
                <li><a href="sous_comptes.php">Ajouter un sous-compte</a></li>
                <li><a href="comptes_syscohada.php">Plan SYSCOHADA</a></li>
                <li><a href="plan_tiers.php">Plan tiers</a></li>
            </ul>
        </li>
        <li>
            <a href="#">Paramètres</a>
        </li>
    </ul>
</nav>
<script>
(function () {
    var nav = document.currentScript.previousElementSibling;
    if (!nav || !nav.classList.contains('menu-principal')) return;
    var bouton = nav.querySelector('.menu-bascule');
    // Bouton « Menu » (téléphone) : ouvre ou ferme la liste.
    bouton.addEventListener('click', function () {
        var ouvert = nav.classList.toggle('menu-ouvert');
        bouton.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    });
    // Rubriques (Traitement, États…) : au toucher, on ouvre/ferme le sous-menu
    // au lieu de suivre le lien « # ».
    nav.querySelectorAll('#menu-principal-liste > li > a').forEach(function (lien) {
        var sousMenu = lien.nextElementSibling;
        if (!sousMenu || lien.getAttribute('href') !== '#') return;
        lien.setAttribute('aria-haspopup', 'true');
        lien.addEventListener('click', function (e) {
            e.preventDefault();
            var li = lien.parentElement;
            var ouvrir = !li.classList.contains('sous-menu-ouvert');
            nav.querySelectorAll('.sous-menu-ouvert').forEach(function (autre) { autre.classList.remove('sous-menu-ouvert'); });
            if (ouvrir) li.classList.add('sous-menu-ouvert');
        });
    });
    // Toucher en dehors du menu : on referme les sous-menus.
    document.addEventListener('click', function (e) {
        if (!nav.contains(e.target)) {
            nav.querySelectorAll('.sous-menu-ouvert').forEach(function (li) { li.classList.remove('sous-menu-ouvert'); });
        }
    });
})();
</script>
