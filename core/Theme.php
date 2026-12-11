<?php
/**
 * ClubCMS — Design du site (styles « Holeshot » et « Night Race »)
 * Tous les réglages sont dans cc_config (clés th_*), modifiables dans Admin > Paramètres > Design du site.
 * Aucune table : rien à migrer.
 */
class Theme
{
    /** Valeurs par défaut (une valeur vide en base = on reprend celle-ci) */
    public static function defaults(): array
    {
        $year = date('Y');
        $city = Config::get('club_city', '');
        return [
            'style'         => 'holeshot',          // holeshot | nightrace | classic
            'base'          => '#0e2a3f',           // teinte du fond sombre (Holeshot)
            'fonts'         => 'theme',             // theme | custom (polices choisies dans Design du site)
            'center'        => '',                  // plate | wheel | image | logo | none ('' = selon le style)
            'plate_mode'    => 'emblem',            // emblem | text
            'plate_text'    => '1',
            'plate_sub'     => Config::get('club_name', ''),
            'emblem'        => '',                  // SVG/PNG envoyé dans l'admin (plaque)
            'nav_logo'      => '',                  // logo HD du menu (sinon logo du club)
            'plate_band'    => '',                  // couleur des bandeaux de la plaque ('' = couleur du club)
            'plate_bg'      => '#ffffff',           // fond de la plaque
            'cards'         => $year . " | Saison | Inscriptions ouvertes | /register\nFFM | Licence | Club affilié | /membre",
            'center_image'  => '',
            'hero_bg'       => '',                  // photo de fond facultative
            'hero_bg_opacity' => '30',
            'title'         => '',                  // une ligne par ligne de titre
            'outline_last'  => '1',
            'kicker'        => '',
            'tag'           => 'MX',
            'big'           => $city !== '' ? "Terrain\n" . $city : "Saison\n" . $year, // grand texte en bas à droite (Holeshot)
            'badge_small'   => 'Saison ' . $year,
            'badge_big'     => 'Inscriptions ouvertes',
            'marquee'       => '1',
            'marquee_text'  => "Entraînements\nÉcole de pilotage\nCompétitions\nRoulage libre",
            'events'        => '1',
            'events_count'  => '2',
            'countdown'     => '1',
            'cd_source'     => 'auto',              // auto (planning) | manual
            'cd_type'       => '',                  // type de créneau du planning ('' = tous)
            'cd_date'       => '',
            'cd_label'      => 'Prochain rendez-vous',
            'cd_place'      => '',
            'dust'          => '1',
            'tracks'        => '1',
            'hazard'        => '1',
            'ghost'         => '1',
            'ghost_text'    => '',
            'tag_small'     => '',
            'tag_big'       => '',
            'stats_style'   => '1',
            'nav_numbers'   => '1',
            'nav_name'      => '1',
            'reveal'        => '1',
            'strip_emoji'   => '1',
            'favicon_anim'  => '1',
            'loader'        => '1',
            'city'          => $city,
        ];
    }

    public static function get(string $k): string
    {
        $d = self::defaults();
        $v = Config::get('th_' . $k, null);
        // Jamais enregistré : valeur par défaut. Vidé volontairement : on respecte le vide,
        // sauf pour les réglages qui ne peuvent pas être vides.
        $neverEmpty = ['style','base','center','plate_mode','fonts','cd_source','events_count','hero_bg_opacity','plate_text','marquee_text'];
        if ($v === null || ($v === '' && in_array($k, $neverEmpty, true))) return (string)($d[$k] ?? '');
        return (string)$v;
    }

    public static function style(): string
    {
        $s = self::get('style');
        return in_array($s, ['holeshot', 'nightrace', 'classic'], true) ? $s : 'holeshot';
    }

    public static function on(): bool { return self::style() !== 'classic'; }

    public static function center(): string
    {
        $c = self::get('center');
        if (!in_array($c, ['plate', 'wheel', 'image', 'logo', 'none'], true)) {
            $c = self::style() === 'nightrace' ? 'wheel' : 'plate';
        }
        if ($c === 'image' && !self::get('center_image')) $c = 'none';
        return $c;
    }

    /** Lignes du grand titre de l'accueil */
    public static function titleLines(): array
    {
        $t = trim(self::get('title'));
        if ($t === '') $t = self::style() === 'nightrace' ? "Le club\nqui fait\ndu bruit." : "Plein\nGaz";
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $t)), 'strlen'));
    }

    public static function lines(string $k): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r?\n|,/', self::get($k))), 'strlen'));
    }

    /** Emblème de la plaque : SVG/PNG dédié, sinon logo du club */
    public static function emblemUrl(): string
    {
        $e = self::get('emblem') ?: (self::get('nav_logo') ?: Config::get('logo', ''));
        return $e ? asset($e) : '';
    }

    /** Logo du menu : logo HD dédié, sinon logo du club, sinon emblème */
    public static function navLogoUrl(): string
    {
        $l = self::get('nav_logo') ?: (Config::get('logo', '') ?: self::get('emblem'));
        return $l ? asset($l) : '';
    }

    /** Cartes personnalisées (« grand | petit | texte | lien » par ligne), utilisées si le planning est vide */
    public static function customCards(): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', self::get('cards')) as $l) {
            $p = array_map('trim', explode('|', $l));
            if (($p[0] ?? '') === '') continue;
            $out[] = ['big' => $p[0], 'small' => $p[1] ?? '', 'text' => $p[2] ?? '', 'link' => $p[3] ?? ''];
        }
        return array_slice($out, 0, 6);
    }

    /** Luminosité perçue d'une couleur (0 = noir, 255 = blanc) */
    public static function luma(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        if (strlen($hex) !== 6) return 128;
        return 0.299 * hexdec(substr($hex, 0, 2)) + 0.587 * hexdec(substr($hex, 2, 2)) + 0.114 * hexdec(substr($hex, 4, 2));
    }

    /** Couleur de texte lisible sur la couleur d'accent */
    public static function inkOn(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        if (strlen($hex) !== 6) return '#ffffff';
        [$r, $g, $b] = [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
        return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 150 ? '#0b0f14' : '#ffffff';
    }

    /** Prochains créneaux publiés du planning */
    public static function nextSlots(int $n): array
    {
        try {
            $rows = Database::all("SELECT id,title,date_start,date_end,max_participants,members_only FROM cc_planning_slots
                                   WHERE published=1 AND date_start>=NOW() ORDER BY date_start ASC LIMIT " . max(1, min(6, $n)));
            foreach ($rows as &$r) {
                $r['booked'] = 0;
                if ((int)$r['max_participants'] > 0) {
                    try {
                        $r['booked'] = (int)Database::scalar("SELECT COUNT(*) FROM cc_planning_bookings WHERE slot_id=? AND status<>'cancelled' AND is_waitlist=0", [$r['id']]);
                    } catch (Throwable $e) {}
                }
            }
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }

    /** Compte à rebours : ['ts'=>int,'label'=>..,'place'=>..] ou null */
    public static function countdown(): ?array
    {
        if (self::get('countdown') !== '1') return null;
        if (self::get('cd_source') === 'manual') {
            $ts = strtotime(self::get('cd_date'));
            if (!$ts || $ts < time()) return null;
            return ['ts' => $ts, 'label' => self::get('cd_label'), 'place' => self::get('cd_place')];
        }
        try {
            $type = self::get('cd_type');
            $sql  = "SELECT title,date_start FROM cc_planning_slots WHERE published=1 AND date_start>NOW()";
            $args = [];
            if ($type !== '') { $sql .= " AND type=?"; $args[] = $type; }
            $row = Database::one($sql . " ORDER BY date_start ASC LIMIT 1", $args);
            if (!$row) return null;
            return ['ts' => strtotime($row['date_start']), 'label' => self::get('cd_label'), 'place' => $row['title']];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Retire les emoji (pictogrammes) d'un HTML — les symboles d'interface (✓ ✕ ← →) sont conservés */
    public static function stripEmoji(string $html): string
    {
        if (self::get('strip_emoji') !== '1') return $html;
        return self::removeEmoji($html);
    }

    /** Retire les emoji sans condition (utilisé aussi pour les titres et menus de l'admin) */
    public static function removeEmoji(string $html): string
    {
        $html = preg_replace('/[\x{1F000}-\x{1FAFF}][\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]*/u', '', $html) ?? $html;
        $html = preg_replace('/[\x{2600}-\x{27BF}\x{2B50}\x{2B55}\x{231A}\x{231B}\x{23F0}-\x{23F3}]\x{FE0F}/u', '', $html) ?? $html;
        $html = preg_replace('/[\x{2705}\x{274C}\x{2728}\x{2757}\x{2753}\x{2B50}\x{26A1}\x{23F0}\x{23F3}\x{231B}\x{26D4}\x{2614}\x{26BD}\x{26BE}\x{26F3}\x{26FA}\x{2615}]/u', '', $html) ?? $html;
        return str_replace(["\u{FE0F}", "\u{200D}"], '', $html);
    }

    /** Icônes SVG (trait) — remplacent les emoji */
    public static function icon(string $name, int $size = 18): string
    {
        $p = [
            'share'    => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 10.5l6.8-4M8.6 13.5l6.8 4"/>',
            'pay'      => '<rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19M6 15h4"/>',
            'edit'     => '<path d="M4 20h4L19 9l-4-4L4 16v4zM14 6l4 4"/>',
            'lock'     => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
            'unlock'   => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/>',
            'save'     => '<path d="M5 4h11l3 3v13H5zM8 4v5h7V4M8 20v-6h8v6"/>',
            'folder'   => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
            'star'     => '<path d="M12 3l2.7 5.6 6.1.8-4.5 4.2 1.1 6.1L12 16.8 6.6 19.7l1.1-6.1L3.2 9.4l6.1-.8z"/>',
            'upload'   => '<path d="M12 16V5M7 9l5-5 5 5M5 20h14"/>',
            'key'      => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M17 6l3 3M15 8l2 2"/>',
            'search'   => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
            'bulb'     => '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-4 10.5c.7.7 1 1.5 1 2.5h6c0-1 .3-1.8 1-2.5A6 6 0 0 0 12 3z"/>',
            'dot'      => '<circle cx="12" cy="12" r="4" fill="currentColor" stroke="none"/>',
            'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
            'ban'      => '<circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/>',
            'bolt'     => '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>',
            'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7.5v.5"/>',
            'bell'     => '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4zM10 21h4"/>',
            'stop'     => '<rect x="6" y="6" width="12" height="12" rx="2"/>',
            'heart'    => '<path d="M12 20s-7-4.4-9-9a4.5 4.5 0 0 1 9-3 4.5 4.5 0 0 1 9 3c-2 4.6-9 9-9 9z"/>',
            'gift'     => '<rect x="3" y="8" width="18" height="5" rx="1"/><path d="M5 13v8h14v-8M12 8v13M12 8c-2-4-6-4-6-1s4 1 6 1c2 0 6 2 6-1s-4-3-6 1"/>',
            'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1.5-4 4.5-6 8-6s6.5 2 8 6"/>',
            'card'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c.6-1.4 1.7-2 3-2s2.4.6 3 2M14 10h4M14 13h3"/>',
            'download' => '<path d="M12 4v11M7 10l5 5 5-5M5 20h14"/>',
            'box'      => '<path d="M3 7l9-4 9 4-9 4-9-4z"/><path d="M3 7v10l9 4 9-4V7M12 11v10"/>',
            'hands'    => '<path d="M7 11l3-3a2 2 0 013 0l4 4M4 13l4 4c1 1 2.5 1 3.5 0L18 11M2 12l3-3M22 12l-3-3"/>',
            'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
            'file'     => '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 13h6M9 17h6"/>',
            'settings' => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
            'logout'   => '<path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/>',
            'cart'     => '<path d="M3 4h2l2.5 11h11L21 7H7"/><circle cx="9" cy="19" r="1.5"/><circle cx="17" cy="19" r="1.5"/>',
            'tag'      => '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.5"/>',
            'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
            'phone'    => '<path d="M5 4h4l2 5-3 2a11 11 0 005 5l2-3 5 2v4a2 2 0 01-2 2A17 17 0 013 6a2 2 0 012-2z"/>',
            'pin'      => '<path d="M12 21s7-6.2 7-12a7 7 0 10-14 0c0 5.8 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
            'globe'    => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18"/>',
            'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
            'plus'     => '<path d="M12 5v14M5 12h14"/>',
            'chevron'  => '<path d="M6 9l6 6 6-6"/>',
            'left'     => '<path d="M15 6l-6 6 6 6"/>',
            'right'    => '<path d="M9 6l6 6-6 6"/>',
            'close'    => '<path d="M6 6l12 12M18 6L6 18"/>',
            'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'users'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c1-3.5 3.5-5 6.5-5s5.5 1.5 6.5 5M16 4.5a3.5 3.5 0 010 7M18 15c2 .6 3.2 2.2 3.8 5"/>',
            'play'     => '<path d="M8 5l11 7-11 7z" fill="currentColor"/>',
            'shield'   => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>',
            'flag'     => '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/>',
            'send'     => '<path d="M4 12l16-8-6 16-3-7z"/>',
            'home'     => '<path d="M3 11l9-7 9 7v9a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1z"/>',
            'page'     => '<path d="M5 3h14v18H5z"/><path d="M9 7h6M9 11h6M9 15h4"/>',
            'news'     => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 8h6v5H7zM15 8h2M15 12h2M7 16h10"/>',
            'link'     => '<path d="M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1 1"/><path d="M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1-1"/>',
            'scale'    => '<path d="M12 3v18M7 21h10M4 7h16M7 7l-3 7a3 3 0 006 0zM17 7l-3 7a3 3 0 006 0z"/>',
            'chat'     => '<path d="M4 5h16v11H9l-5 4z"/>',
            'receipt'  => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
            'trophy'   => '<path d="M8 4h8v5a4 4 0 01-8 0z"/><path d="M8 6H5a3 3 0 003 4M16 6h3a3 3 0 01-3 4M12 13v4M8 21h8M10 17h4"/>',
            'video'    => '<rect x="3" y="6" width="13" height="12" rx="2"/><path d="M16 10l5-3v10l-5-3z"/>',
            'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 16l-5-5-9 9"/>',
            'ticket'   => '<path d="M3 8a2 2 0 002-2h14a2 2 0 002 2v2a2 2 0 000 4v2a2 2 0 01-2 2H5a2 2 0 01-2-2v-2a2 2 0 000-4z"/><path d="M13 6v12" stroke-dasharray="2 2"/>',
            'template' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 9v11"/>',
            'megaphone'=> '<path d="M3 10v4h4l7 4V6L7 10z"/><path d="M17 9a4 4 0 010 6"/>',
            'palette'  => '<path d="M12 3a9 9 0 100 18c1.2 0 2-.8 2-2 0-.6-.3-1-.6-1.4-.3-.4-.5-.8-.5-1.3 0-1 .8-1.8 1.8-1.8H17a4 4 0 004-4c0-4.2-4-7.5-9-7.5z"/><circle cx="7.5" cy="11" r="1" fill="currentColor"/><circle cx="10" cy="7" r="1" fill="currentColor"/><circle cx="15" cy="7.5" r="1" fill="currentColor"/>',
            'refresh'  => '<path d="M20 11a8 8 0 00-14-5L4 8M4 4v4h4M4 13a8 8 0 0014 5l2-2M20 20v-4h-4"/>',
            'list'     => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
            'external' => '<path d="M14 4h6v6M20 4l-9 9M18 14v6H4V6h6"/>',
            'chart'    => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
            'alert'    => '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18h.01"/>',
            'eye'      => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
            'eye-off'  => '<path d="M17.9 17.9A10.4 10.4 0 0 1 12 19c-6 0-10-7-10-7a18 18 0 0 1 4.1-5M9.9 5.2A9.6 9.6 0 0 1 12 5c6 0 10 7 10 7a18 18 0 0 1-2.2 3.2M14.1 14.2a3 3 0 0 1-4.2-4.2"/><path d="M2 2l20 20"/>',
            'check'    => '<path d="M5 13l4 4L19 7"/>',
            'trash'    => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
            'cookie'   => '<path d="M12 3a9 9 0 109 9 3 3 0 01-3-3 3 3 0 01-3-3 3 3 0 01-3-3z"/><circle cx="9" cy="12" r="1" fill="currentColor"/><circle cx="14" cy="15" r="1" fill="currentColor"/><circle cx="10" cy="16.5" r="1" fill="currentColor"/>',
        ];
        $d = $p[$name] ?? $p['arrow'];
        return '<svg class="ic" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
    }

    /** Polices Google du style choisi */
    /** Écran de chargement entre les pages : blason + reflet + barre (affiché si la page suivante tarde) */
    public static function loaderHtml(): string {
        if (self::get('loader') !== '1') return '';
        $img = self::emblemUrl();
        $acc = Config::get('primary_color', '#e3122d');
        $base = self::get('base') ?: '#1b2f44';
        $name = trim((string)Config::get('club_name', ''));
        $parts = preg_split('/\s+/', $name, 2);
        $lbl = Helpers::e($parts[0] ?? '') . (isset($parts[1]) ? ' <b>' . Helpers::e($parts[1]) . '</b>' : '');
        $logo = $img
            ? '<div class="ccl-b"><img src="' . Helpers::e($img) . '" alt=""><i style="-webkit-mask-image:url(\'' . Helpers::e($img) . '\');mask-image:url(\'' . Helpers::e($img) . '\')"></i></div>'
            : '';
        return '<div id="cc-loader" aria-hidden="true" style="--ccl-acc:' . Helpers::e($acc) . ';--ccl-base:' . Helpers::e($base) . '">'
            . '<style>'
            . '#cc-loader{position:fixed;inset:0;z-index:99999;display:grid;place-items:center;opacity:0;visibility:hidden;transition:opacity .25s,visibility 0s .25s;'
            . 'background:radial-gradient(60% 70% at 50% 45%,color-mix(in srgb,var(--ccl-base) 70%,#3c8bb8) 0%,var(--ccl-base) 45%,color-mix(in srgb,var(--ccl-base) 40%,#02060a) 100%)}'
            . '#cc-loader.on{opacity:1;visibility:visible;transition:opacity .25s}'
            . '#cc-loader .ccl{display:flex;flex-direction:column;align-items:center;gap:20px}'
            . '#cc-loader .ccl-b{position:relative;width:150px;height:150px;animation:cclPop 2.4s cubic-bezier(.3,1.4,.5,1) infinite}'
            . '#cc-loader .ccl-b img{width:100%;height:100%;object-fit:contain;filter:drop-shadow(0 14px 24px rgba(0,0,0,.45))}'
            . '#cc-loader .ccl-b i{position:absolute;inset:0;overflow:hidden;-webkit-mask-size:contain;mask-size:contain;-webkit-mask-repeat:no-repeat;mask-repeat:no-repeat;-webkit-mask-position:center;mask-position:center}'
            . '#cc-loader .ccl-b i::after{content:"";position:absolute;top:-30%;left:-60%;width:40%;height:160%;transform:rotate(25deg);background:linear-gradient(90deg,transparent,rgba(255,255,255,.75),transparent);animation:cclSweep 2.4s ease-in-out infinite}'
            . '#cc-loader .ccl-bar{width:170px;height:4px;border-radius:4px;background:rgba(255,255,255,.12);overflow:hidden}'
            . '#cc-loader .ccl-bar i{display:block;height:100%;width:40%;border-radius:4px;background:linear-gradient(90deg,var(--ccl-acc),color-mix(in srgb,var(--ccl-acc) 55%,#fff));animation:cclLoad 1.2s ease-in-out infinite}'
            . '#cc-loader .ccl-t{color:#fff;font:800 .72rem/1 system-ui,sans-serif;letter-spacing:.32em;text-transform:uppercase;opacity:.85}'
            . '#cc-loader .ccl-t b{color:color-mix(in srgb,var(--ccl-acc) 60%,#fff)}'
            . '@keyframes cclPop{0%{transform:scale(.9)}12%{transform:scale(1.04)}22%,100%{transform:scale(1)}}'
            . '@keyframes cclSweep{0%,35%{left:-60%}75%,100%{left:130%}}'
            . '@keyframes cclLoad{0%{transform:translateX(-110%)}100%{transform:translateX(280%)}}'
            . '@media(prefers-reduced-motion:reduce){#cc-loader{display:none!important}}'
            . '</style>'
            . '<div class="ccl">' . $logo . '<div class="ccl-bar"><i></i></div>' . ($lbl ? '<div class="ccl-t">' . $lbl . '</div>' : '') . '</div>'
            . '<script>(function(){var L=document.getElementById("cc-loader"),t=null;if(!L)return;'
            . 'function show(){clearTimeout(t);t=setTimeout(function(){L.classList.add("on");t=setTimeout(hide,12000)},200)}'
            . 'function hide(){clearTimeout(t);L.classList.remove("on")}'
            . 'document.addEventListener("click",function(e){if(e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;'
            . 'var a=e.target.closest&&e.target.closest("a[href]");if(!a||a.target&&a.target!=="_self"||a.hasAttribute("download")||a.dataset.noLoader!==undefined)return;'
            . 'var h=a.getAttribute("href");if(!h||h.charAt(0)==="#"||/^(javascript|mailto|tel):/i.test(h))return;'
            . 'var u;try{u=new URL(a.href,location.href)}catch(x){return}if(u.origin!==location.origin)return;'
            . 'if(u.pathname===location.pathname&&u.search===location.search&&u.hash)return;'
            . 'if(/\.(pdf|zip|jpe?g|png|gif|webp|mp4|docx?|xlsx?|csv|ics)(\?|$)/i.test(u.pathname+u.search)||/telecharger|download|pdf=|export|logout/i.test(u.search+u.pathname))return;'
            . 'show()});'
            . 'document.addEventListener("submit",function(e){setTimeout(function(){if(!e.defaultPrevented&&(!e.target.target||e.target.target==="_self"))show()},0)});'
            . 'window.addEventListener("pageshow",hide);window.addEventListener("pagehide",function(){clearTimeout(t)});'
            . '})();</script></div>';
    }

    /** Icône d'onglet (favicon) : ICO multi-tailles + icône iPhone/Android + animation optionnelle */
    public static function faviconTags(bool $animate = true): string {
        $v = '?v=' . (defined('CC_VERSION') ? CC_VERSION : '1');
        $h = '<link rel="icon" href="' . asset('assets/img/favicon/favicon.ico') . $v . '" sizes="any" data-cc-fav>'
           . '<link rel="apple-touch-icon" href="' . asset('assets/img/favicon/apple-touch-icon.png') . $v . '">'
           . '<link rel="icon" type="image/png" sizes="192x192" href="' . asset('assets/img/favicon/icon-192.png') . $v . '">';
        if ($animate && self::get('favicon_anim') === '1') {
            // 18 images de 64 px : un reflet traverse le blason, puis pause
            $h .= '<script>(function(){if(!window.matchMedia||matchMedia("(prefers-reduced-motion: reduce)").matches)return;'
                . 'var l=document.querySelector("link[data-cc-fav]"),im=new Image(),c=document.createElement("canvas"),x,i=0,N=18;if(!l||!c.getContext)return;'
                . 'c.width=c.height=64;x=c.getContext("2d");l.removeAttribute("sizes");'
                . 'im.onload=function(){function s(){x.clearRect(0,0,64,64);x.drawImage(im,i*64,0,64,64,0,0,64,64);try{l.href=c.toDataURL("image/png")}catch(e){return}'
                . 'i++;if(i>=N){i=0;setTimeout(s,2600)}else setTimeout(s,60)}setTimeout(s,1200)};'
                . 'im.src=' . json_encode(asset('assets/img/favicon/favicon-anim.png') . $v) . ';})();</script>';
        }
        return $h;
    }

    public static function fontsUrl(): string
    {
        if (self::get('fonts') === 'custom') return '';
        return self::style() === 'nightrace'
            ? 'https://fonts.googleapis.com/css2?family=Anton&family=Space+Grotesk:wght@400;500;600;700&display=swap'
            : 'https://fonts.googleapis.com/css2?family=Big+Shoulders+Display:wght@700;800;900&family=Inter:wght@400;500;600;700&display=swap';
    }
}
