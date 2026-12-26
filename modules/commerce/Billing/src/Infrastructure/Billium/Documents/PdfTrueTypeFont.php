<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use RuntimeException;

/** Character and advance-width mapping for the bundled DejaVu Sans font. */
final class PdfTrueTypeFont
{
    public readonly string $bytes;

    private int $unitsPerEm;

    private int $metricsOffset;

    private int $metricCount;

    private int $cmapOffset;

    private int $cmapGroups;

    /** @var array<array-key, int> */
    private array $characters = [];

    /** @var list<int> The first CID is reserved for .notdef. */
    private array $glyphs = [0];

    /** @var list<int> */
    private array $widths = [];

    public function __construct()
    {
        $bytes = file_get_contents(dirname(__DIR__, 4).'/resources/fonts/DejaVuSans.ttf');
        if ($bytes === false) {
            throw new RuntimeException('Cannot read Billing PDF font');
        }
        $this->bytes = $bytes;

        $tables = [];
        for ($i = 0, $count = $this->uint16(4); $i < $count; $i++) {
            $entry = unpack('a4tag/Nchecksum/Noffset', $bytes, 12 + 16 * $i);
            $tables[$entry['tag']] = $entry['offset'];
        }
        $this->unitsPerEm = $this->uint16($tables['head'] + 18);
        $this->metricsOffset = $tables['hmtx'];
        $this->metricCount = $this->uint16($tables['hhea'] + 34);
        $cmap = $tables['cmap'];
        for ($i = 0, $count = $this->uint16($cmap + 2); $i < $count; $i++) {
            $entry = unpack('nplatform/nencoding/Noffset', $bytes, $cmap + 4 + 8 * $i);
            $subtable = $cmap + $entry['offset'];
            // Windows Unicode full repertoire, with format 12 range records.
            if ($entry['platform'] === 3 && $entry['encoding'] === 10 && $this->uint16($subtable) === 12) {
                $this->cmapGroups = unpack('N', $bytes, $subtable + 12)[1];
                $this->cmapOffset = $subtable + 16;

                return;
            }
        }
        throw new RuntimeException('Billing PDF font has no full Unicode character map');
    }

    public function width(string $character): int
    {
        return $this->widths[$this->cid($character) - 1];
    }

    public function encode(string $text): string
    {
        $codes = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $character) {
            $codes .= pack('n', $this->cid($character));
        }

        return bin2hex($codes);
    }

    public function cidToGlyphMap(): string
    {
        return pack('n*', ...$this->glyphs);
    }

    public function pdfWidths(): string
    {
        return '1 ['.implode(' ', $this->widths).']';
    }

    public function toUnicode(): string
    {
        $map = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n"
            ."/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."/CMapName /Edufy-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
        $entries = [];
        foreach ($this->characters as $character => $cid) {
            $unicode = mb_convert_encoding((string) $character, 'UTF-16BE', 'UTF-8');
            $entries[] = sprintf('<%04x> <%s>', $cid, bin2hex($unicode));
        }
        foreach (array_chunk($entries, 100) as $chunk) {
            $map .= count($chunk)." beginbfchar\n".implode("\n", $chunk)."\nendbfchar\n";
        }

        return $map."endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";
    }

    private function cid(string $character): int
    {
        if (isset($this->characters[$character])) {
            return $this->characters[$character];
        }
        $glyph = $this->glyph(mb_ord($character, 'UTF-8'));
        $cid = count($this->glyphs);
        if ($cid > 0xFFFF) {
            throw new RuntimeException('Too many characters in Billing PDF');
        }
        $this->glyphs[] = $glyph;
        $advance = $this->uint16($this->metricsOffset + 4 * min($glyph, $this->metricCount - 1));
        $this->widths[] = intdiv($advance * 1000 + intdiv($this->unitsPerEm, 2), $this->unitsPerEm);

        return $this->characters[$character] = $cid;
    }

    private function glyph(int $codepoint): int
    {
        $low = 0;
        $high = $this->cmapGroups - 1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $range = unpack('Nfirst/Nlast/Nglyph', $this->bytes, $this->cmapOffset + 12 * $mid);
            if ($codepoint < $range['first']) {
                $high = $mid - 1;
            } elseif ($codepoint > $range['last']) {
                $low = $mid + 1;
            } else {
                return $range['glyph'] + $codepoint - $range['first'];
            }
        }

        return 0;
    }

    private function uint16(int $offset): int
    {
        return unpack('n', $this->bytes, $offset)[1];
    }
}
