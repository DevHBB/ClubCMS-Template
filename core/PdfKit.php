<?php defined('CC_ROOT') || exit; // accès direct interdit
/**
 * ClubCMS — Outils communs aux PDF (planning, inscriptions, bénévoles, factures, carte membre)
 *
 * - PdfKit::t()    : texte UTF-8 → encodage des polices FPDF (accents, €, symboles gardés ou remplacés proprement)
 * - PdfKit::rgb()  : couleur #rrggbb / #rgb → [r,g,b]
 * - PdfKit::logo() : logo du club utilisable par FPDF (webp/gif convertis en PNG)
 * - ClubPdf        : en-tête aux couleurs du club, pied de page, tableaux à lignes qui passent à la ligne
 */
require_once CC_ROOT . '/pdf/fpdf/fpdf.php';

final class PdfKit
{
    /** Symboles absents des polices PDF de base : remplacés par un équivalent lisible */
    private const SWAP = ['∞' => 'illimité', '→' => '->', '←' => '<-', '✓' => 'oui', '✔' => 'oui', '✗' => 'non', '✕' => 'x',
        '≤' => '<=', '≥' => '>=', "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' '];

    public static function t($s): string
    {
        // Certains textes sont enregistrés échappés pour le HTML (&amp;, &#039;…) : on les remet en clair
        $s = strtr(html_entity_decode((string)$s, ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::SWAP);
        $s = preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $s); // émojis : retirés
        $r = @iconv('UTF-8', 'CP1252//TRANSLIT//IGNORE', $s);
        if ($r === false) $r = @mb_convert_encoding($s, 'CP1252', 'UTF-8');
        return (string)$r;
    }

    public static function rgb(?string $hex, array $default = [29, 78, 216]): array
    {
        $hex = ltrim(trim((string)$hex), '#');
        if (preg_match('/^[0-9a-f]{3}$/i', $hex)) $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        if (!preg_match('/^[0-9a-f]{6}$/i', $hex)) return $default;
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    /** Date en français : « samedi 19 décembre 2026 » */
    public static function frDate(DateTimeInterface $d, bool $withDay = true): string
    {
        $days = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        $months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        return ($withDay ? $days[(int)$d->format('w')] . ' ' : '') . (int)$d->format('j') . ' ' . $months[(int)$d->format('n')] . ' ' . $d->format('Y');
    }

    /** Mois en français : « décembre 2026 » */
    public static function frMonth(DateTimeInterface $d): string
    {
        $months = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        return $months[(int)$d->format('n')] . ' ' . $d->format('Y');
    }

    /** Couleur du club pour les PDF */
    public static function brand(): array
    {
        return self::rgb((string)Config::get('primary_color', '#1d4ed8'));
    }

    /** Texte lisible sur une couleur de fond (noir ou blanc) */
    public static function ink(array $bg): array
    {
        return (0.299 * $bg[0] + 0.587 * $bg[1] + 0.114 * $bg[2]) > 170 ? [15, 23, 42] : [255, 255, 255];
    }

    private static array $tmp = [];

    /** Chemin d'une image utilisable par FPDF (png/jpg), ou null. Les webp/gif sont convertis en PNG temporaire. */
    public static function image(?string $rel): ?string
    {
        $rel = trim((string)$rel);
        if ($rel === '' || str_contains($rel, '..')) return null;
        $path = CC_ROOT . '/' . ltrim(preg_replace('~^https?://[^/]+/~', '', $rel), '/');
        if (!is_file($path)) return null;
        $info = @getimagesize($path);
        if (!$info) return null;
        if (in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            // FPDF ne lit pas les PNG entrelacés ni 16 bits : on les repasse par GD
            if ($info[2] !== IMAGETYPE_PNG || !function_exists('imagecreatefrompng')) return $path;
            $head = (string)@file_get_contents($path, false, null, 0, 33);
            $bits = strlen($head) >= 25 ? ord($head[24]) : 8;
            $inter = strlen($head) >= 29 ? ord($head[28]) : 0;
            if ($bits <= 8 && !$inter) return $path;
            $im = @imagecreatefrompng($path);
        } elseif ($info[2] === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) $im = @imagecreatefromwebp($path);
        elseif ($info[2] === IMAGETYPE_GIF && function_exists('imagecreatefromgif')) $im = @imagecreatefromgif($path);
        else return null;
        if (empty($im)) return null;
        imagealphablending($im, false); imagesavealpha($im, true);
        $out = tempnam(sys_get_temp_dir(), 'ccpdf') . '.png';
        imagepng($im, $out);
        imagedestroy($im);
        self::$tmp[] = $out;
        if (count(self::$tmp) === 1) register_shutdown_function(fn() => array_map(fn($f) => @unlink($f), self::$tmp));
        return $out;
    }

    /** Taille d'une image pour tenir dans une boîte sans être déformée : [largeur, hauteur] en mm */
    public static function fit(string $path, float $bw, float $bh): array
    {
        $i = @getimagesize($path);
        if (!$i || !$i[0] || !$i[1]) return [$bw, $bh];
        $r = min($bw / $i[0], $bh / $i[1]);
        return [$i[0] * $r, $i[1] * $r];
    }

    /** Logo du club pour les PDF */
    public static function logo(): ?string
    {
        return self::image((string)Config::get('logo', ''));
    }

    /** Coordonnées du club (une ligne par élément non vide) */
    public static function clubLines(): array
    {
        $addr = trim((string)(Config::get('contact_address', '') ?: Config::get('club_address', '')));
        $city = trim((string)(Config::get('contact_city', '') ?: trim(Config::get('club_zip', '') . ' ' . Config::get('club_city', ''))));
        $phone = trim((string)(Config::get('contact_phone', '') ?: Config::get('club_phone', '')));
        $mail = trim((string)(Config::get('club_email', '') ?: Config::get('contact_email', '')));
        return array_values(array_filter([$addr, $city, $phone, $mail]));
    }

    /** Envoie le PDF au navigateur (téléchargement) et s'arrête */
    public static function download(FPDF $pdf, string $name): never
    {
        while (ob_get_level()) ob_end_clean();
        $name = preg_replace('/[^\w.\-]+/', '-', $name);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: private, no-cache');
        echo $pdf->Output('S');
        exit;
    }
}

/** PDF aux couleurs du club : bandeau, titre, sous-titre, pied de page avec numéro de page */
class ClubPdf extends FPDF
{
    public string $title = '';
    public string $subtitle = '';
    public string $right = '';
    public array $brand = [29, 78, 216];
    protected ?string $logoPath = null;
    protected array $cols = [];
    protected array $aligns = [];
    protected array $heads = [];

    public function __construct(string $orientation = 'P')
    {
        parent::__construct($orientation, 'mm', 'A4');
        $this->brand = PdfKit::brand();
        $this->logoPath = PdfKit::logo();
        $this->AliasNbPages();
        $this->SetMargins(10, 30, 10);
        $this->SetAutoPageBreak(true, 16);
        $this->SetCreator('ClubCMS');
    }

    public function Header(): void
    {
        if ($this->PageNo() === 1) $this->SetTitle($this->title, true);
        $w = $this->GetPageWidth();
        $this->SetFillColor(...$this->brand);
        $this->Rect(0, 0, $w, 22, 'F');
        $ink = PdfKit::ink($this->brand);
        $x = 10;
        if ($this->logoPath) {
            // Pastille blanche derrière le logo : lisible quelle que soit la couleur du club
            $this->SetFillColor(255, 255, 255);
            $this->RoundedBox(9, 3, 16, 16, 2.5);
            [$lw, $lh] = PdfKit::fit($this->logoPath, 14, 14);
            try { $this->Image($this->logoPath, 10 + (14 - $lw) / 2, 4 + (14 - $lh) / 2, $lw, $lh); $x = 29; } catch (Throwable $e) { $x = 10; }
        }
        $this->SetTextColor(...$ink);
        $this->SetFont('Arial', 'B', 14);
        $this->SetXY($x, 4.5);
        $this->Cell($w - $x - 75, 8, PdfKit::t($this->title), 0, 0, 'L');
        $this->SetFont('Arial', '', 8.5);
        $this->SetXY($x, 12.5);
        $this->Cell($w - $x - 75, 5, PdfKit::t($this->subtitle), 0, 0, 'L');
        if ($this->right !== '') {
            $this->SetFont('Arial', 'B', 9);
            $this->SetXY($w - 85, 4.5);
            $this->MultiCell(75, 4.6, PdfKit::t($this->right), 0, 'R');
        }
        $this->SetTextColor(15, 23, 42);
        $this->SetY(28);
        if ($this->heads && $this->PageNo() > 1) $this->tableHead();
    }

    public function Footer(): void
    {
        $this->SetY(-11);
        $this->SetDrawColor(226, 232, 240);
        $this->Line(10, $this->GetY(), $this->GetPageWidth() - 10, $this->GetY());
        $this->SetFont('Arial', '', 7);
        $this->SetTextColor(148, 163, 184);
        $this->Cell(0, 7, PdfKit::t(Config::get('club_name', '') . '  ·  Page ' . $this->PageNo() . ' / {nb}  ·  Généré le ' . date('d/m/Y à H:i')), 0, 0, 'C');
    }

    /** Rectangle aux coins arrondis (plein) */
    public function RoundedBox(float $x, float $y, float $w, float $h, float $r): void
    {
        $k = $this->k; $hp = $this->h; $c = 0.5523;
        $op = sprintf('%.2F %.2F m ', ($x + $r) * $k, ($hp - $y) * $k);
        $arc = function ($x1, $y1, $x2, $y2, $x3, $y3) use ($k, $hp) {
            return sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x1 * $k, ($hp - $y1) * $k, $x2 * $k, ($hp - $y2) * $k, $x3 * $k, ($hp - $y3) * $k);
        };
        $op .= sprintf('%.2F %.2F l ', ($x + $w - $r) * $k, ($hp - $y) * $k);
        $op .= $arc($x + $w - $r + $r * $c, $y, $x + $w, $y + $r - $r * $c, $x + $w, $y + $r);
        $op .= sprintf('%.2F %.2F l ', ($x + $w) * $k, ($hp - ($y + $h - $r)) * $k);
        $op .= $arc($x + $w, $y + $h - $r + $r * $c, $x + $w - $r + $r * $c, $y + $h, $x + $w - $r, $y + $h);
        $op .= sprintf('%.2F %.2F l ', ($x + $r) * $k, ($hp - ($y + $h)) * $k);
        $op .= $arc($x + $r - $r * $c, $y + $h, $x, $y + $h - $r + $r * $c, $x, $y + $h - $r);
        $op .= sprintf('%.2F %.2F l ', $x * $k, ($hp - ($y + $r)) * $k);
        $op .= $arc($x, $y + $r - $r * $c, $x + $r - $r * $c, $y, $x + $r, $y);
        $this->_out($op . 'f');
    }

    /** Titre de section */
    public function section(string $label, ?string $hint = null): void
    {
        if ($this->GetY() > $this->GetPageHeight() - 40) $this->AddPage();
        $this->Ln(2);
        $this->SetFont('Arial', 'B', 10.5);
        $this->SetTextColor(...$this->brand);
        $this->Cell(0, 6, PdfKit::t($label), 0, 1, 'L');
        if ($hint) { $this->SetFont('Arial', '', 8); $this->SetTextColor(100, 116, 139); $this->MultiCell(0, 4.2, PdfKit::t($hint)); }
        $this->SetTextColor(15, 23, 42);
        $this->Ln(1);
    }

    /** Déclare les colonnes d'un tableau (largeurs en mm, alignements L/C/R, titres) et dessine l'en-tête */
    public function table(array $cols, array $heads, array $aligns = []): void
    {
        $this->cols = $cols; $this->heads = $heads; $this->aligns = $aligns;
        $this->tableHead();
    }

    public function endTable(): void { $this->heads = []; $this->Ln(3); }

    protected function tableHead(): void
    {
        $this->SetFont('Arial', 'B', 7.5);
        $this->SetFillColor(241, 245, 249);
        $this->SetTextColor(71, 85, 105);
        $this->SetDrawColor(226, 232, 240);
        foreach ($this->heads as $i => $h) $this->Cell($this->cols[$i], 7, PdfKit::t($h), 'B', 0, $this->aligns[$i] ?? 'L', true);
        $this->Ln();
        $this->SetTextColor(15, 23, 42);
    }

    /**
     * Ligne de tableau : le texte passe à la ligne dans sa cellule, la hauteur suit la cellule la plus haute.
     * Une cellule est un texte, ou une liste de morceaux [texte, gras?, [r,g,b]?] affichés l'un sous l'autre.
     * $style : ['fill'=>[r,g,b], 'bar'=>[r,g,b], 'cells'=>[i=>['badge'=>[r,g,b],'color'=>[r,g,b],'bold'=>true]]]
     */
    public function row(array $data, array $style = []): void
    {
        $lh = 4.2;
        $parts = [];
        $nb = 1;
        foreach ($data as $i => $cell) {
            $cs = $style['cells'][$i] ?? [];
            $segs = is_array($cell) ? $cell : [[(string)$cell, !empty($cs['bold']), $cs['color'] ?? null]];
            $n = 0;
            foreach ($segs as $k => $sg) {
                $segs[$k] = [PdfKit::t($sg[0] ?? ''), !empty($sg[1]), $sg[2] ?? null];
                $this->SetFont('Arial', $segs[$k][1] ? 'B' : '', 8);
                // même largeur utile que MultiCell (marges internes comprises)
                $segs[$k][3] = $this->nbLines($this->cols[$i] - (!empty($cs['badge']) ? 4 : 2) - 2 * $this->cMargin, $segs[$k][0]);
                $n += $segs[$k][3];
            }
            $parts[$i] = $segs;
            $nb = max($nb, $n);
        }
        $h = $nb * $lh + 2.6;
        if ($this->GetY() + $h > $this->PageBreakTrigger) $this->AddPage($this->CurOrientation);
        $y = $this->GetY(); $x0 = $this->GetX();
        $this->SetFillColor(...($style['fill'] ?? [255, 255, 255]));
        $this->Rect($x0, $y, array_sum($this->cols), $h, 'F');
        if (!empty($style['bar'])) { $this->SetFillColor(...$style['bar']); $this->Rect($x0, $y, 1.2, $h, 'F'); }
        $x = $x0;
        foreach ($parts as $i => $segs) {
            $w = $this->cols[$i];
            $cs = $style['cells'][$i] ?? [];
            $pad = 1;
            if (!empty($cs['badge'])) {
                // Pastille de couleur à la hauteur du texte
                $tl = array_sum(array_column($segs, 3));
                $this->SetFillColor(...$cs['badge']);
                $this->RoundedBox($x + 1, $y + 0.9, $w - 2, $tl * $lh + 1.2, 1.4);
                $pad = 2;
            }
            $cy = $y + 1.3;
            foreach ($segs as [$txt, $bold, $col, $lines]) {
                $this->SetTextColor(...($col ?? ($cs['color'] ?? [15, 23, 42])));
                $this->SetFont('Arial', $bold ? 'B' : '', 8);
                $this->SetXY($x + $pad, $cy);
                $this->MultiCell($w - 2 * $pad, $lh, $txt, 0, $this->aligns[$i] ?? 'L');
                $cy += $lines * $lh;
            }
            $x += $w;
        }
        $this->SetDrawColor(241, 245, 249);
        $this->Line($x0, $y + $h, $x0 + array_sum($this->cols), $y + $h);
        $this->SetXY($x0, $y + $h);
        $this->SetTextColor(15, 23, 42);
    }

    /** Nombre de lignes qu'occupera un texte dans une largeur donnée (méthode classique FPDF) */
    public function nbLines(float $w, string $txt): int
    {
        $cw = $this->CurrentFont['cw'];
        $wmax = $w * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] === "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c === ' ') $sep = $i;
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep === -1) { if ($i === $j) $i++; }
                else $i = $sep + 1;
                $sep = -1; $j = $i; $l = 0; $nl++;
            } else $i++;
        }
        return $nl;
    }

    /** Pastilles de résumé (ex. « 12 confirmés ») */
    public function chips(array $items): void
    {
        $this->SetFont('Arial', 'B', 8);
        $x = $this->lMargin; $y = $this->GetY();
        foreach ($items as [$label, $bg, $fg]) {
            $t = PdfKit::t($label);
            $w = $this->GetStringWidth($t) + 7;
            if ($x + $w > $this->GetPageWidth() - $this->rMargin) { $x = $this->lMargin; $y += 8; }
            $this->SetFillColor(...$bg);
            $this->RoundedBox($x, $y, $w, 6, 3);
            $this->SetTextColor(...$fg);
            $this->SetXY($x, $y);
            $this->Cell($w, 6, $t, 0, 0, 'C');
            $x += $w + 2.5;
        }
        $this->SetXY($this->lMargin, $y + 9);
        $this->SetTextColor(15, 23, 42);
    }
}
