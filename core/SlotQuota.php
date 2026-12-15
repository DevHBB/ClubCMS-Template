<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Places limitées par critère (option d'un créneau)
 *
 * Exemple : critère « Catégorie » (Pro / Confirmé) → 60 places Pro et 60 Confirmé sur le même créneau.
 * Stocké dans cc_planning_slots.criteria_quotas : {"<id critère>": {"Pro": 60, "Confirmé": 60}}
 * Choix sans nombre = pas de limite pour ce choix. Une place est prise par une réservation confirmée
 * ou à valider (pas la liste d'attente, pas les annulées).
 */
final class SlotQuota
{
    /** Limites du créneau : [id critère => [choix => max]] (max > 0) */
    public static function of(array $slot): array
    {
        $q = json_decode((string)($slot['criteria_quotas'] ?? ''), true);
        if (!is_array($q)) return [];
        $out = [];
        foreach ($q as $cid => $opts) {
            if (!is_array($opts)) continue;
            foreach ($opts as $label => $max) if ((int)$max > 0 && trim((string)$label) !== '') $out[(int)$cid][(string)$label] = (int)$max;
        }
        return $out;
    }

    /** Forme comparable d'un choix */
    public static function key(string $v): string
    {
        return mb_strtolower(trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 'UTF-8');
    }

    /** Places prises par choix : [id critère => [clé choix => nombre]] */
    public static function counts(int $slotId, array $quotas, int $exceptBooking = 0): array
    {
        $out = [];
        if (!$quotas) return $out;
        $rows = Database::all("SELECT id, form_data FROM cc_planning_bookings WHERE slot_id=? AND status IN ('confirmed','pending') AND is_waitlist=0 AND id<>?", [$slotId, $exceptBooking]);
        foreach ($rows as $r) {
            $cd = json_decode((string)$r['form_data'], true)['_criteria'] ?? [];
            foreach ($quotas as $cid => $_) {
                $v = $cd[$cid]['value'] ?? ($cd[(string)$cid]['value'] ?? '');
                if ($v === '') continue;
                $k = self::key((string)$v);
                $out[$cid][$k] = ($out[$cid][$k] ?? 0) + 1;
            }
        }
        return $out;
    }

    /** État des choix limités : [id critère => [choix => ['max'=>n,'taken'=>n,'left'=>n]]] */
    public static function state(array $slot): array
    {
        $q = self::of($slot);
        if (!$q) return [];
        $c = self::counts((int)$slot['id'], $q);
        $out = [];
        foreach ($q as $cid => $opts) foreach ($opts as $label => $max) {
            $t = $c[$cid][self::key($label)] ?? 0;
            $out[$cid][$label] = ['max' => $max, 'taken' => $t, 'left' => max(0, $max - $t)];
        }
        return $out;
    }

    /**
     * Vérifie une réservation. $criteriaData : [id => ['label'=>…, 'value'=>…]]
     * Retourne null si c'est bon, sinon ['type'=>'missing'|'full', 'crit'=>nom, 'choice'=>choix, 'max'=>n]
     */
    public static function check(array $slot, array $criteriaData, array $names = []): ?array
    {
        $q = self::of($slot);
        if (!$q) return null;
        $c = self::counts((int)$slot['id'], $q);
        foreach ($q as $cid => $opts) {
            $v = trim((string)($criteriaData[$cid]['value'] ?? ''));
            $name = $criteriaData[$cid]['label'] ?? ($names[$cid] ?? 'Critère');
            if ($v === '') return ['type' => 'missing', 'crit' => $name, 'choice' => '', 'max' => 0];
            foreach ($opts as $label => $max) {
                if (self::key($label) !== self::key($v)) continue;
                if (($c[$cid][self::key($label)] ?? 0) >= $max) return ['type' => 'full', 'crit' => $name, 'choice' => $label, 'max' => $max];
            }
        }
        return null;
    }
}
