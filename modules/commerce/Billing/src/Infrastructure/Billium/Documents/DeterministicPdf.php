<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Documents;

use DateTimeImmutable;
use DateTimeZone;

final class DeterministicPdf
{
    private const int WIDTH = 595;

    private const int HEIGHT = 842;

    private const int MARGIN = 36;

    private const int CONTENT_WIDTH = self::WIDTH - 2 * self::MARGIN;

    private readonly PdfTrueTypeFont $font;

    private int $top = self::HEIGHT - self::MARGIN;

    private string $page = '';

    /** @var list<string> */
    private array $pages = [];

    public function __construct()
    {
        $this->font = new PdfTrueTypeFont;
    }

    public function paragraph(string $text, int $size = 10): void
    {
        foreach ($this->wrap($text, self::CONTENT_WIDTH, $size) as $line) {
            $height = $size + 4;
            $this->ensureSpace($height);
            $this->text($line, self::MARGIN, $this->top - $size, $size);
            $this->top -= $height;
        }
    }

    public function space(): void
    {
        $this->top -= 8;
    }

    /** @param list<array{int, string}> $cells Width in points and text for each cell. */
    public function row(array $cells): void
    {
        $columns = [];
        foreach ($cells as [$width, $text]) {
            $columns[] = $this->wrap($text, $width - 12, 10);
        }
        $lines = max(array_map(count(...), $columns));
        for ($offset = 0; $offset < $lines; $offset += $visible) {
            $this->ensureSpace(24);
            $visible = min($lines - $offset, intdiv($this->top - self::MARGIN - 10, 14));
            $height = $visible * 14 + 10;
            $x = self::MARGIN;
            foreach ($cells as $index => [$width]) {
                $this->page .= sprintf("0.65 G 0.5 w %d %d %d %d re S\n", $x, $this->top - $height, $width, $height);
                foreach (array_slice($columns[$index], $offset, $visible) as $line => $text) {
                    $this->text($text, $x + 6, $this->top - 15 - $line * 14, 10);
                }
                $x += $width;
            }
            $this->top -= $height;
        }
    }

    /** @param list<list<bool>> $matrix Includes the QR quiet zone. */
    public function qr(array $matrix): void
    {
        $size = count($matrix);
        $module = max(2, intdiv(120, $size));
        $height = $size * $module;
        $this->ensureSpace($height);
        $this->page .= sprintf("q 0 g %d 0 0 %d %d %d cm\n", $module, $module, self::MARGIN, $this->top - $height);
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $this->page .= sprintf("%d %d 1 1 re\n", $x, $size - $y - 1);
                }
            }
        }
        $this->page .= "f Q\n";
        $this->top -= $height;
    }

    public function bytes(string $title, DateTimeImmutable $issuedAt, string $id): string
    {
        $date = $issuedAt->setTimezone(new DateTimeZone('UTC'))->format('YmdHis')."+00'00'";
        $title = 'feff'.bin2hex(mb_convert_encoding($title, 'UTF-16BE', 'UTF-8'));
        $pages = [...$this->pages, $this->page];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R /Lang (ru-RU) >>',
            2 => '',
            3 => "<< /Title <$title> /Creator (Edufy Billing) /CreationDate (D:$date) /ModDate (D:$date) /DocumentID <$id> >>",
            4 => '<< /Type /Font /Subtype /Type0 /BaseFont /DejaVuSans /Encoding /Identity-H /DescendantFonts [5 0 R] /ToUnicode 9 0 R >>',
            5 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /DejaVuSans'
                .' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >>'
                .' /FontDescriptor 6 0 R /CIDToGIDMap 8 0 R /W ['.$this->font->pdfWidths().'] >>',
            6 => '<< /Type /FontDescriptor /FontName /DejaVuSans /Flags 4 /ItalicAngle 0'
                .' /FontBBox [-1021 -463 1794 1233] /Ascent 928 /Descent -236 /CapHeight 729 /StemV 80 /FontFile2 7 0 R >>',
            7 => self::stream($this->font->bytes, ' /Length1 '.strlen($this->font->bytes)),
            8 => self::stream($this->font->cidToGlyphMap()),
            9 => self::stream($this->font->toUnicode()),
        ];
        $kids = [];
        foreach ($pages as $content) {
            $number = count($objects) + 1;
            $kids[] = "$number 0 R";
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.']'
                .' /Resources << /Font << /F1 4 0 R >> >> /Contents '.($number + 1).' 0 R >>';
            $objects[] = self::stream($content);
        }
        $objects[2] = '<< /Type /Pages /Count '.count($pages).' /Kids ['.implode(' ', $kids).'] >>';

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $number => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$number 0 obj\n$object\nendobj\n";
        }
        $start = strlen($pdf);
        $size = count($objects) + 1;

        return $pdf."xref\n0 $size\n$xref"
            ."trailer\n<< /Size $size /Root 1 0 R /Info 3 0 R /ID [<$id> <$id>] >>\nstartxref\n$start\n%%EOF\n";
    }

    private static function stream(string $bytes, string $entries = ''): string
    {
        return '<< /Length '.strlen($bytes).$entries." >>\nstream\n".$bytes."\nendstream";
    }

    private function text(string $line, int $x, int $y, int $size): void
    {
        if ($line !== '') {
            $this->page .= sprintf("BT /F1 %d Tf %d %d Td <%s> Tj ET\n", $size, $x, $y, $this->font->encode($line));
        }
    }

    private function ensureSpace(int $height): void
    {
        if ($this->top - $height < self::MARGIN) {
            $this->pages[] = $this->page;
            $this->page = '';
            $this->top = self::HEIGHT - self::MARGIN;
        }
    }

    /** @return list<string> */
    private function wrap(string $text, int $width, int $size): array
    {
        $limit = intdiv($width * 1000, $size);
        $lines = [];
        $space = $this->font->width(' ');
        foreach (preg_split('/\R/u', $text) as $paragraph) {
            $line = '';
            $used = 0;
            foreach (preg_split('/\s+/u', $paragraph, flags: PREG_SPLIT_NO_EMPTY) as $word) {
                $characters = mb_str_split($word, 1, 'UTF-8');
                $widths = array_map($this->font->width(...), $characters);
                if ($line !== '' && $used + $space + array_sum($widths) > $limit) {
                    $lines[] = $line;
                    $line = '';
                    $used = 0;
                }
                if ($line !== '') {
                    $line .= ' ';
                    $used += $space;
                }
                foreach ($characters as $index => $character) {
                    $advance = $widths[$index];
                    if ($used + $advance > $limit && $line !== '') {
                        $lines[] = $line;
                        $line = '';
                        $used = 0;
                    }
                    $line .= $character;
                    $used += $advance;
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }
}
