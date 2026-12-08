<?php

/*
 * Thèmes de contrat par agence.
 *
 * Même wizard pour tous : les 6 étapes Client → Véhicule → Type → Conditions
 * → Annexes → Validation ne changent pas. Ce qui change, c'est le PDF qu'on
 * imprime pour le dossier ou qu'on envoie au client — chaque agence peut
 * avoir son propre formulaire pré-imprimé et donc ses coordonnées d'impression.
 *
 * Résolution : Contract → branch_id → branches.contract_theme (slug)
 * → thème ci-dessous. Si le thème est vide / inconnu / le contrat n'a pas
 * de branch, on retombe sur `default`, qui hérite de config/contract_form.php
 * (comportement historique).
 *
 * Chaque thème peut surcharger :
 *   - facsimile_view : Blade utilisé pour le fac-similé complet (par défaut
 *     `pdf.contract_facsimile`).
 *   - overlay_view   : Blade pour l'impression sur formulaire pré-imprimé
 *     (par défaut `pdf.contract_overlay`).
 *   - font_size, offset_x, offset_y : comme dans contract_form.php, par thème.
 *   - fields : coordonnées mm, fusionnées (deep-merge) avec celles du défaut
 *     — on ne redonne que les champs qui bougent.
 *
 * Ajout d'un nouveau thème : copier `default`, renommer la clé, corriger
 * les coordonnées depuis le scan du nouveau formulaire. L'admin choisit
 * ensuite le slug par agence dans /settings/parameters?tab=branches.
 */

return [
    'default' => [
        // Hérite intégralement de config/contract_form.php au moment du rendu.
        // Rien à déclarer ici : un thème vide signifie « formulaire Malysia
        // historique » — c'est ce que tout contrat obtient tant qu'aucune
        // agence n'a été migrée.
    ],

    // Exemple à adapter une fois le scan du formulaire B disponible.
    'malysia_casa' => [
        'facsimile_view' => 'pdf.contract_facsimile',
        'overlay_view' => 'pdf.contract_overlay',
        // Décalage global propre à l'imprimante / au stock papier Casablanca.
        'offset_x' => 0,
        'offset_y' => 0,
        // Seules les coordonnées qui diffèrent du default.
        'fields' => [
            // 'contract_number' => ['x' => 152, 'y' => 32, 'size' => 11, 'bold' => true],
        ],
    ],
];
