// Export CSV des tableaux affichés (journaux, grand livre, balances, bilan, états financiers…),
// au format attendu par Excel et les logiciels comptables (Sage 100…) :
// séparateur « ; », montants sans séparateur de milliers, dates JJ/MM/AAAA, UTF-8 avec BOM.
// Le fichier reprend exactement le tableau affiché (mêmes filtres, même exercice).
(function () {
    'use strict';

    var PAGES = [
        'journal_general.php', 'journal_centralise.php', 'journal4.php', 'journal_java4.php',
        'journal_general4.php', 'mois_journal.php', 'grand_livre.php', 'goyave4.php',
        'balance_auxilliaire.php', 'Livre_tiers.php', 'bilan_java.php', 'resultat.php',
        'etats_financiers.php', 'balance_agee.php', 'gestion_tva.php', 'amortissements.php',
        'journal_audit.php', 'gestion_tresorerie.php', 'rapprochement_bancaire.php'
    ];
    var scriptCourant = document.currentScript;
    var jetonAudit = scriptCourant ? scriptCourant.getAttribute('data-jeton') || '' : '';
    var page = (location.pathname.split('/').pop() || '').toLowerCase();
    var estPageExport = PAGES.some(function (nom) { return nom.toLowerCase() === page; });
    if (!estPageExport) return;

    var ESPACES = /[\s  ]+/g;
    var MONTANT = /^\(?[-−]?\d{1,3}([\s  ]\d{3})+(,\d+)?\)?$|^\(?[-−]?\d+(,\d+)?\)?$/;

    function texteCellule(cellule) {
        var copie = cellule.cloneNode(true);
        copie.querySelectorAll('button, input, select, textarea, script, style, svg, .pas-export').forEach(function (el) { el.remove(); });
        copie.querySelectorAll('br').forEach(function (br) { br.replaceWith(' '); });
        return (copie.textContent || '').replace(ESPACES, ' ').trim();
    }

    // « 1 234 000 » → 1234000 ; « (6 000) » → -6000 ; « 12,50 » reste en décimale française.
    function normaliser(valeur) {
        if (/^[-–—]$/.test(valeur)) return '';   // « - » affiché pour un montant nul
        var iso = /^(\d{4})-(\d{2})-(\d{2})$/.exec(valeur);
        if (iso) {
            return iso[3] + '/' + iso[2] + '/' + iso[1];
        }
        if (MONTANT.test(valeur)) {
            var negatif = /^\(.*\)$/.test(valeur) || /^[-−]/.test(valeur.replace('(', ''));
            var nombre = valeur.replace(/[()\-−]/g, '').replace(ESPACES, '');
            return (negatif && nombre !== '0' ? '-' : '') + nombre;
        }
        return valeur;
    }

    function champ(valeur) {
        return /[";\r\n]/.test(valeur) ? '"' + valeur.replace(/"/g, '""') + '"' : valeur;
    }

    // Grille du tableau en tenant compte des cellules fusionnées (colspan / rowspan).
    function grille(table) {
        var lignes = [];
        var occupees = [];
        Array.prototype.forEach.call(table.rows, function (tr, i) {
            if (tr.closest('table') !== table) return;
            if (getComputedStyle(tr).display === 'none' || tr.classList.contains('pas-export')) return;
            var ligne = occupees[i] || [];
            var col = 0;
            Array.prototype.forEach.call(tr.cells, function (cellule) {
                while (ligne[col] !== undefined) col++;
                var valeur = normaliser(texteCellule(cellule));
                var largeur = Math.max(1, cellule.colSpan || 1);
                var hauteur = Math.max(1, cellule.rowSpan || 1);
                for (var c = 0; c < largeur; c++) {
                    ligne[col + c] = c === 0 ? valeur : '';
                    for (var r = 1; r < hauteur; r++) {
                        occupees[i + r] = occupees[i + r] || [];
                        occupees[i + r][col + c] = '';
                    }
                }
                col += largeur;
            });
            for (var k = 0; k < ligne.length; k++) if (ligne[k] === undefined) ligne[k] = '';
            if (ligne.some(function (v) { return v !== ''; })) lignes.push(ligne);
        });
        var largeurMax = lignes.reduce(function (m, l) { return Math.max(m, l.length); }, 0);
        lignes.forEach(function (l) { while (l.length < largeurMax) l.push(''); });
        return lignes;
    }

    function titreTableau(table) {
        if (table.caption && table.caption.textContent.trim()) return table.caption.textContent.trim();
        // Titre le plus proche au-dessus du tableau, dans la même zone.
        var noeud = table;
        for (var niveau = 0; noeud && niveau < 4; niveau++, noeud = noeud.parentElement) {
            var precedent = noeud.previousElementSibling;
            for (var n = 0; precedent && n < 6; n++, precedent = precedent.previousElementSibling) {
                var titre = /^H[1-4]$/.test(precedent.tagName) ? precedent : precedent.querySelector && precedent.querySelector('h1, h2, h3, h4');
                if (titre && titre.textContent.trim()) return titre.textContent.replace(ESPACES, ' ').trim();
            }
        }
        var bandeau = document.querySelector('.oiseau6, .oiseau6 h1, h1');
        return bandeau ? bandeau.textContent.replace(ESPACES, ' ').trim() : document.title;
    }

    function periode() {
        var champAnnee = document.querySelector('select[name="annee"], input[name="annee"], select[name="exercice"], input[name="exercice"]');
        return champAnnee && champAnnee.value ? String(champAnnee.value).trim() : '';
    }

    function nomFichier(titre) {
        var base = titre.normalize('NFD').replace(/[̀-ͯ]/g, '')
            .replace(/[^A-Za-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 60) || 'export';
        var annee = periode();
        var d = new Date();
        var date = d.getFullYear() + String(d.getMonth() + 1).padStart(2, '0') + String(d.getDate()).padStart(2, '0');
        return base + (annee && base.indexOf(annee) === -1 ? '_' + annee : '') + '_' + date + '.csv';
    }

    function enCsv(lignes) {
        return lignes.map(function (l) { return l.map(champ).join(';'); }).join('\r\n') + '\r\n';
    }

    // Traçabilité : chaque export est enregistré dans le journal d'audit (qui, quand, quel fichier).
    function auditerExport(nom, contenu) {
        if (!jetonAudit) return;
        var donnees = new FormData();
        donnees.append('csrf_token', jetonAudit);
        donnees.append('fichier', nom);
        donnees.append('page', location.pathname.split('/').pop() || '');
        donnees.append('lignes', String(Math.max(0, contenu.split('\r\n').length - 2)));
        try {
            if (!(navigator.sendBeacon && navigator.sendBeacon('audit_export.php', donnees))) {
                fetch('audit_export.php', { method: 'POST', body: donnees, credentials: 'same-origin', keepalive: true });
            }
        } catch (e) { /* l'export reste possible même si l'audit échoue */ }
    }

    function telecharger(contenu, nom) {
        auditerExport(nom, contenu);
        var blob = new Blob(['\ufeff' + contenu], { type: 'text/csv;charset=utf-8' });
        var lien = document.createElement('a');
        lien.href = URL.createObjectURL(blob);
        lien.download = nom;
        document.body.appendChild(lien);
        lien.click();
        setTimeout(function () { URL.revokeObjectURL(lien.href); lien.remove(); }, 1000);
    }

    function exporter(table, titre) {
        telecharger(enCsv(grille(table)), nomFichier(titre));
    }

    function estVisible(el) {
        for (var n = el; n && n !== document.body; n = n.parentElement) {
            if (getComputedStyle(n).display === 'none') return false;
        }
        return true;
    }

    // États financiers : tout le dossier dans un seul fichier (page de garde, puis chaque état
    // avec son titre), dans l'ordre de la liasse. Les états annexes suivent la case « Inclure les états annexes ».
    function exporterTousLesEtats(tables) {
        var lignes = [];
        var garde = document.querySelector('.feuille.garde');
        if (garde) {
            garde.querySelectorAll('h1, .bandeau > *').forEach(function (el) {
                var texte = el.textContent.replace(ESPACES, ' ').trim();
                if (texte) lignes.push([texte]);
            });
            garde.querySelectorAll('dl dt').forEach(function (dt) {
                var dd = dt.nextElementSibling;
                lignes.push([dt.textContent.replace(ESPACES, ' ').trim(), dd ? dd.textContent.replace(ESPACES, ' ').trim() : '']);
            });
        }
        tables.forEach(function (table) {
            if (!estVisible(table)) return;
            if (document.body.classList.contains('sans-annexes') && table.closest('.annexe')) return;
            lignes.push([]);
            lignes.push([titreTableau(table).toUpperCase()]);
            grille(table).forEach(function (l) { lignes.push(l); });
        });
        var largeur = lignes.reduce(function (m, l) { return Math.max(m, l.length); }, 1);
        lignes.forEach(function (l) { while (l.length < largeur) l.push(''); });
        telecharger(enCsv(lignes), nomFichier('Etats_financiers'));
    }

    // Cadre (bloc à fond coloré) qui ne contient que ce tableau, ou null.
    function carteDuTableau(table) {
        var texteTableau = table.textContent.replace(ESPACES, '');
        for (var el = table.parentElement; el && el !== document.body; el = el.parentElement) {
            if (el.classList.contains('java1') || el.classList.contains('java3') || el.tagName === 'MAIN') return null;
            if (el.querySelectorAll('table').length > 1) return null;
            if (el.querySelector('form, input, select, button, h1, h2, h3') || el.textContent.replace(ESPACES, '') !== texteTableau) return null;
            var fond = getComputedStyle(el).backgroundColor;
            if (fond && fond !== 'transparent' && !/rgba\(\s*0,\s*0,\s*0,\s*0\s*\)/.test(fond)) return el;
        }
        return null;
    }

    // Formulaire de filtre placé juste avant le tableau (seul élément entre les deux), ou null.
    function formulaireAvant(table) {
        var precedent = table.previousElementSibling;
        while (precedent && (precedent.classList.contains('export-csv-barre') || /^(BR|HR)$/.test(precedent.tagName))) {
            precedent = precedent.previousElementSibling;
        }
        if (!precedent) return null;
        var formulaire = precedent.tagName === 'FORM' ? precedent : precedent.querySelector('form');
        if (!formulaire || formulaire.method.toLowerCase() !== 'get' || formulaire.querySelectorAll('form').length) return null;
        return formulaire.querySelector('button, input[type="submit"]') ? formulaire : null;
    }

    function installer() {
        var formulaire;
        var tables = Array.prototype.filter.call(document.querySelectorAll('table'), function (table) {
            if (table.closest('.menu-principal, .barre-laterale, form')) return false;
            if (table.querySelector('input, select, textarea')) return false;   // grilles de saisie
            if (table.parentElement && table.parentElement.closest('table')) return false;
            return table.rows.length >= 2;
        });
        tables.forEach(function (table) {
            if (table.previousElementSibling && table.previousElementSibling.classList.contains('export-csv-barre')) return;
            var titre = titreTableau(table);
            var barre = document.createElement('div');
            barre.className = 'export-csv-barre';
            var bouton = document.createElement('button');
            bouton.type = 'button';
            bouton.className = 'export-csv-bouton';
            bouton.title = 'Télécharger ce tableau au format CSV (Excel, Sage…)';
            bouton.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/></svg>Exporter en CSV';
            bouton.addEventListener('click', function () { exporter(table, titreTableau(table) || titre); });
            barre.appendChild(bouton);
            var carte = carteDuTableau(table);
            if (carte) {
                // Tableau seul dans son cadre blanc : le bouton passe au-dessus du cadre (sur le fond),
                // et le cadre prend la largeur de son tableau (groupe centré).
                var groupe = document.createElement('div');
                groupe.className = 'export-csv-groupe';
                carte.parentNode.insertBefore(groupe, carte);
                groupe.appendChild(barre);
                groupe.appendChild(carte);
                carte.classList.add('export-csv-carte');
                // Dates et montants ne sont jamais coupés ; les autres textes passent à la ligne.
                Array.prototype.forEach.call(table.querySelectorAll('td'), function (cellule) {
                    var texte = cellule.textContent.replace(ESPACES, ' ').trim();
                    if (cellule.colSpan > 2) {
                        cellule.classList.add('export-csv-titre-ligne');
                    }
                    if (MONTANT.test(texte) || /^\d{2}\/\d{2}\/\d{4}$|^\d{4}-\d{2}-\d{2}$/.test(texte)) {
                        cellule.classList.add('export-csv-insecable');
                    }
                });
            } else if ((formulaire = formulaireAvant(table))) {
                // Filtre juste au-dessus du tableau (année, vue…) : le bouton se range à côté de
                // « Afficher » au lieu d'ouvrir une bande vide entre le filtre et le tableau.
                barre.classList.add('dans-filtre');
                formulaire.appendChild(barre);
            } else {
                table.parentNode.insertBefore(barre, table);
            }
        });

        var imprimer = page === 'etats_financiers.php' && document.querySelector('button[onclick="window.print()"]');
        if (imprimer && tables.length && !document.querySelector('.export-csv-tout')) {
            var tout = document.createElement('button');
            tout.type = 'button';
            tout.className = imprimer.className + ' export-csv-tout';
            tout.textContent = 'Exporter tous les états (CSV)';
            tout.title = 'Un seul fichier : page de garde, bilan, compte de résultat, flux de trésorerie et notes';
            tout.addEventListener('click', function () { exporterTousLesEtats(tables); });
            imprimer.insertAdjacentElement('afterend', tout);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', installer);
    } else {
        installer();
    }
})();
