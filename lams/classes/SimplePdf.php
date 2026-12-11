<?php
declare(strict_types=1);

/**
 * SimplePdf
 * Zero-dependency native PHP PDF 1.4 tabular report generator using standard Helvetica fonts.
 * Outputs valid multi-page A4 portrait or landscape binary PDF documents offline.
 */
class SimplePdf
{
    private float $pageWidth;
    private float $pageHeight;
    private float $margin = 36.0;
    private string $institution;
    private string $library;
    private string $title;
    private string $subtitle;
    /** @var array<string, string> */
    private array $summary;
    /** @var array<int, string> */
    private array $columns = [];
    /** @var array<int, float> */
    private array $colWidths = [];
    /** @var array<int, string> */
    private array $pages = [];
    private string $currentStream = '';
    private float $cursorY = 0.0;

    /**
     * @param array<string, string> $summary
     */
    public function __construct(
        string $institution,
        string $library,
        string $title,
        string $subtitle,
        array $summary = [],
        bool $landscape = false
    ) {
        $this->pageWidth = $landscape ? 841.89 : 595.28;
        $this->pageHeight = $landscape ? 595.28 : 841.89;
        $this->institution = $institution;
        $this->library = $library;
        $this->title = $title;
        $this->subtitle = $subtitle;
        $this->summary = $summary;
    }

    /**
     * @param array<int, string>            $columns
     * @param array<int, array<int,string>> $rows
     */
    public function renderTable(array $columns, array $rows): string
    {
        $this->columns = $columns;
        $this->colWidths = $this->computeColumnWidths($columns, $rows);

        $this->startPage(true);
        $this->drawTableHeader();

        if (count($rows) === 0) {
            $contentWidth = $this->pageWidth - ($this->margin * 2);
            $this->drawRect($this->margin, $this->cursorY - 26, $contentWidth, 26, [0.97, 0.98, 0.99], [0.85, 0.88, 0.91]);
            $this->drawText('No matching records found for the selected filters.', $this->margin + 10, $this->cursorY - 16, 9.0, 'F1', [0.39, 0.45, 0.55]);
            $this->cursorY -= 26;
        } else {
            $rowHeight = 19.0;
            foreach ($rows as $index => $row) {
                if ($this->cursorY - $rowHeight < ($this->margin + 28)) {
                    $this->finishPage();
                    $this->startPage(false);
                    $this->drawTableHeader();
                }

                $fill = ($index % 2 === 1) ? [0.97, 0.98, 0.99] : [1.0, 1.0, 1.0];
                $contentWidth = $this->pageWidth - ($this->margin * 2);
                $this->drawRect($this->margin, $this->cursorY - $rowHeight, $contentWidth, $rowHeight, $fill, null);
                $this->drawLine($this->margin, $this->cursorY - $rowHeight, $this->margin + $contentWidth, $this->cursorY - $rowHeight, [0.88, 0.91, 0.94], 0.5);

                $x = $this->margin;
                foreach ($this->colWidths as $colIdx => $w) {
                    $raw = isset($row[$colIdx]) ? (string) $row[$colIdx] : '';
                    $clipped = $this->fitText($raw, $w - 8.0, 8.0);
                    $this->drawText($clipped, $x + 4.0, $this->cursorY - 12.5, 8.0, 'F1', [0.12, 0.16, 0.23]);
                    $x += $w;
                }

                $this->cursorY -= $rowHeight;
            }
        }

        $this->finishPage();
        return $this->compileDocument();
    }

    private function startPage(bool $includeHeaderMeta): void
    {
        $this->currentStream = '';
        $contentWidth = $this->pageWidth - ($this->margin * 2);
        $top = $this->pageHeight - $this->margin;

        if ($includeHeaderMeta) {
            $this->drawText(strtoupper($this->institution . '  /  ' . $this->library), $this->margin, $top - 10, 8.0, 'F2', [0.28, 0.33, 0.41]);
            $this->drawText($this->fitText($this->title, $contentWidth, 16.0), $this->margin, $top - 29, 16.0, 'F2', [0.06, 0.09, 0.16]);
            $this->drawText($this->fitText($this->subtitle, $contentWidth, 9.0), $this->margin, $top - 44, 9.0, 'F1', [0.39, 0.45, 0.55]);
            $this->drawLine($this->margin, $top - 52, $this->margin + $contentWidth, $top - 52, [0.15, 0.39, 0.92], 1.2);

            $this->cursorY = $top - 64;

            if (count($this->summary) > 0) {
                $boxCount = count($this->summary);
                $boxW = $contentWidth / $boxCount;
                $boxH = 34.0;
                $this->drawRect($this->margin, $this->cursorY - $boxH, $contentWidth, $boxH, [0.97, 0.98, 0.99], [0.85, 0.88, 0.91]);
                $i = 0;
                foreach ($this->summary as $label => $value) {
                    $bx = $this->margin + ($i * $boxW);
                    if ($i > 0) {
                        $this->drawLine($bx, $this->cursorY - $boxH, $bx, $this->cursorY, [0.85, 0.88, 0.91], 0.5);
                    }
                    $this->drawText($this->fitText((string) $label, $boxW - 12, 7.5), $bx + 8, $this->cursorY - 12, 7.5, 'F1', [0.39, 0.45, 0.55]);
                    $this->drawText($this->fitText((string) $value, $boxW - 12, 11.0), $bx + 8, $this->cursorY - 26, 11.0, 'F2', [0.06, 0.09, 0.16]);
                    $i++;
                }
                $this->cursorY -= ($boxH + 14.0);
            }
        } else {
            $this->drawText($this->fitText($this->title . ' (continued)', $contentWidth, 10.0), $this->margin, $top - 12, 10.0, 'F2', [0.12, 0.16, 0.23]);
            $this->drawLine($this->margin, $top - 19, $this->margin + $contentWidth, $top - 19, [0.82, 0.85, 0.89], 0.7);
            $this->cursorY = $top - 28;
        }
    }

    private function drawTableHeader(): void
    {
        $headerH = 22.0;
        $contentWidth = $this->pageWidth - ($this->margin * 2);
        $this->drawRect($this->margin, $this->cursorY - $headerH, $contentWidth, $headerH, [0.09, 0.15, 0.26], null);

        $x = $this->margin;
        foreach ($this->columns as $idx => $col) {
            $w = $this->colWidths[$idx] ?? 60.0;
            $this->drawText($this->fitText($col, $w - 8.0, 8.0), $x + 4.0, $this->cursorY - 14.0, 8.0, 'F2', [1.0, 1.0, 1.0]);
            $x += $w;
        }

        $this->cursorY -= $headerH;
    }

    private function finishPage(): void
    {
        $this->pages[] = $this->currentStream;
        $this->currentStream = '';
    }

    /**
     * @param array<int, string>            $columns
     * @param array<int, array<int,string>> $rows
     * @return array<int, float>
     */
    private function computeColumnWidths(array $columns, array $rows): array
    {
        $count = max(1, count($columns));
        $contentWidth = $this->pageWidth - ($this->margin * 2);
        $weights = [];

        foreach ($columns as $i => $col) {
            $maxLen = max(6, strlen($this->toAscii($col)) + 2);
            $sampleLimit = min(count($rows), 50);
            for ($r = 0; $r < $sampleLimit; $r++) {
                $cellLen = strlen($this->toAscii((string) ($rows[$r][$i] ?? '')));
                if ($cellLen > $maxLen) {
                    $maxLen = min(40, $cellLen);
                }
            }
            $weights[$i] = (float) $maxLen;
        }

        $sum = array_sum($weights);
        if ($sum <= 0.0) {
            return array_fill(0, $count, $contentWidth / $count);
        }

        $widths = [];
        foreach ($weights as $w) {
            $widths[] = ($w / $sum) * $contentWidth;
        }
        return $widths;
    }

    private function compileDocument(): string
    {
        $totalPages = count($this->pages);
        $generated = 'Generated on ' . date('Y-m-d H:i') . '  |  ' . $this->library;
        $contentWidth = $this->pageWidth - ($this->margin * 2);

        // Append footer text to each finalized page stream
        for ($i = 0; $i < $totalPages; $i++) {
            $footerY = $this->margin - 12.0;
            $lineY = $this->margin - 2.0;
            $footer = sprintf(
                "0.85 0.88 0.91 RG 0.5 w %.2F %.2F m %.2F %.2F l S\n",
                $this->margin,
                $lineY,
                $this->margin + $contentWidth,
                $lineY
            );
            $footer .= sprintf(
                "BT /F1 7.5 Tf 0.42 0.48 0.57 rg %.2F %.2F Td (%s) Tj ET\n",
                $this->margin,
                $footerY,
                $this->escapePdfText($generated)
            );
            $pageLabel = 'Page ' . ($i + 1) . ' of ' . $totalPages;
            $labelW = strlen($pageLabel) * 4.1;
            $footer .= sprintf(
                "BT /F1 7.5 Tf 0.42 0.48 0.57 rg %.2F %.2F Td (%s) Tj ET\n",
                $this->margin + $contentWidth - $labelW,
                $footerY,
                $this->escapePdfText($pageLabel)
            );
            $this->pages[$i] .= $footer;
        }

        // Object layout:
        // 1 = Catalog, 2 = Pages, 3 = Font Helvetica, 4 = Font Helvetica-Bold,
        // For each page i: (5 + 2*i) = Page object, (6 + 2*i) = Content stream
        $objects = [];
        $pageRefs = [];
        for ($i = 0; $i < $totalPages; $i++) {
            $pageRefs[] = (5 + ($i * 2)) . ' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageRefs) . '] /Count ' . $totalPages . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        for ($i = 0; $i < $totalPages; $i++) {
            $pageObjNum = 5 + ($i * 2);
            $streamObjNum = $pageObjNum + 1;
            $stream = $this->pages[$i];
            $objects[$pageObjNum] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                $this->pageWidth,
                $this->pageHeight,
                $streamObjNum
            );
            $objects[$streamObjNum] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        $maxObj = count($objects);

        for ($n = 1; $n <= $maxObj; $n++) {
            $offsets[$n] = strlen($pdf);
            $pdf .= $n . " 0 obj\n" . $objects[$n] . "\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . ($maxObj + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($n = 1; $n <= $maxObj; $n++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$n]);
        }

        $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n" . $xrefPos . "\n%%EOF";

        return $pdf;
    }

    /**
     * @param array{0:float,1:float,2:float} $rgb
     */
    private function drawText(string $text, float $x, float $y, float $size, string $fontKey, array $rgb): void
    {
        $this->currentStream .= sprintf(
            "BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET\n",
            $fontKey,
            $size,
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $x,
            $y,
            $this->escapePdfText($text)
        );
    }

    /**
     * @param array{0:float,1:float,2:float}|null $fill
     * @param array{0:float,1:float,2:float}|null $stroke
     */
    private function drawRect(float $x, float $y, float $w, float $h, ?array $fill, ?array $stroke): void
    {
        $op = '';
        if ($fill !== null) {
            $this->currentStream .= sprintf("%.3F %.3F %.3F rg ", $fill[0], $fill[1], $fill[2]);
            $op .= 'f';
        }
        if ($stroke !== null) {
            $this->currentStream .= sprintf("%.3F %.3F %.3F RG 0.5 w ", $stroke[0], $stroke[1], $stroke[2]);
            $op = $fill !== null ? 'B' : 'S';
        }
        if ($op !== '') {
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re %s\n", $x, $y, $w, $h, $op);
        }
    }

    /**
     * @param array{0:float,1:float,2:float} $rgb
     */
    private function drawLine(float $x1, float $y1, float $x2, float $y2, array $rgb, float $width): void
    {
        $this->currentStream .= sprintf(
            "%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n",
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $width,
            $x1,
            $y1,
            $x2,
            $y2
        );
    }

    private function fitText(string $text, float $maxWidth, float $fontSize): string
    {
        $clean = $this->toAscii(preg_replace('/\s+/', ' ', trim($text)) ?? '');
        $avgCharWidth = $fontSize * 0.53;
        $maxChars = max(3, (int) floor($maxWidth / $avgCharWidth));
        if (strlen($clean) <= $maxChars) {
            return $clean;
        }
        return substr($clean, 0, max(1, $maxChars - 2)) . '..';
    }

    private function toAscii(string $text): string
    {
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
            if ($converted !== false) {
                return preg_replace('/[^\x20-\x7E]/', ' ', $converted) ?? '';
            }
        }
        return preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
    }

    private function escapePdfText(string $text): string
    {
        $ascii = $this->toAscii($text);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    }
}
