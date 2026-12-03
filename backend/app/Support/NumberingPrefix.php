<?php

namespace App\Support;

/**
 * Normalisation du préfixe de numérotation (contrats, factures, paiements,
 * clients). L'admin entre librement dans Paramètres — on protège les
 * générateurs d'un préfixe vide, à espaces, en minuscules ou sans séparateur
 * terminal : `generate…Number()` colle le préfixe à la séquence, donc
 * « FAC » et « 0001 » donnent « FAC0001 », pas « FAC-0001 ».
 */
class NumberingPrefix
{
    /**
     * - trim + strtoupper ;
     * - fallback sur le défaut si la saisie est vide ;
     * - ajout d'un tiret final si l'admin n'en a pas mis.
     */
    public static function normalize(?string $input, string $fallback): string
    {
        $value = trim((string) $input);
        if ($value === '') {
            $value = $fallback;
        }
        $value = strtoupper($value);
        // Si le préfixe se termine déjà par un séparateur (/, -, _) on le
        // garde tel quel ; sinon on ajoute le tiret pour la lisibilité.
        $last = substr($value, -1);
        if (!in_array($last, ['-', '/', '_'], true)) {
            $value .= '-';
        }

        return $value;
    }
}
