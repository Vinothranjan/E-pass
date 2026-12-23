<?php
declare(strict_types=1);

namespace Cvms\Pass;

/**
 * Pure-PHP zero-dependency PDF 1.4 Generator for Institutional Campus Visitor Passes (M-6).
 * Emits a valid single-page A4 document with standard Helvetica typography and crisp vector QR modules.
 */
final class PassPdfRenderer
{
    public function __construct(private QrMatrixEncoder $qrEncoder)
    {
    }

    public function renderPdfBinary(array $passData): string
    {
        $courtName  = (string) ($passData['court_name'] ?? 'Court Campus');
        $passNo     = (string) ($passData['pass_number'] ?? '');
        $appRef     = (string) ($passData['reference_number'] ?? '');
        $holderName = (string) ($passData['pass_holder_name'] ?? '');
        $catName    = (string) ($passData['category_name'] ?? '');
        $purpose    = (string) ($passData['purpose_name'] ?? '');
        $maskedId   = (string) ($passData['masked_gov_id'] ?? 'On Record');
        $validFrom  = (string) ($passData['valid_from_date'] ?? '');
        $validUntil = (string) ($passData['valid_until_date'] ?? '');
        $timeFrom   = substr((string) ($passData['valid_from_time'] ?? '09:30'), 0, 5);
        $timeUntil  = substr((string) ($passData['valid_until_time'] ?? '17:30'), 0, 5);
        $status     = strtoupper((string) ($passData['effective_status'] ?? 'ACTIVE'));
        $caseLabel  = (string) ($passData['case_summary_line'] ?? 'Not Applicable');
        $qrPayload  = (string) ($passData['qr_payload'] ?? '');
        $dateDisplay = ($validFrom === $validUntil) ? $validFrom : ($validFrom . ' to ' . $validUntil);

        $s = [];
        // A4 institutional pass panel with restrained navy and brass detailing.
        $s[] = '0.86 0.89 0.93 RG 1.1 w 36 300 523 500 re S';
        $s[] = '0.043 0.090 0.165 rg 36 712 523 88 re f';
        $s[] = '0.706 0.482 0.106 rg 36 708 523 4 re f';
        $s[] = $this->pdfText('F1', 9, 0.98, 0.83, 0.56, 54, 777, strtoupper($courtName));
        $s[] = $this->pdfText('F2', 17, 1, 1, 1, 54, 750, 'CAMPUS VISITOR ENTRY PASS');
        $s[] = $this->pdfText('F1', 8.5, 0.82, 0.88, 0.96, 54, 729, 'APPLICATION REF: ' . $appRef);
        $s[] = $this->pdfText('F2', 10, 1, 1, 1, 390, 773, $passNo);
        $s[] = $this->pdfText('F2', 8, 0.98, 0.83, 0.56, 390, 753, 'STATUS: ' . $status);

        // Metadata is intentionally limited to the fields already approved for pass display.
        $rows = [
            ['PASS HOLDER NAME', $holderName],
            ['VISITOR CATEGORY', $catName],
            ['VISIT PURPOSE', $purpose],
            ['MASKED GOVERNMENT ID', $maskedId !== '' ? $maskedId : 'Provided at Registration'],
            ['VALID VISIT DATE(S)', $dateDisplay],
            ['CAMPUS VALIDITY WINDOW', $timeFrom . ' - ' . $timeUntil],
            ['CASE / APPLICATION REFERENCE', $caseLabel],
        ];
        $y = 674;
        foreach ($rows as [$label, $value]) {
            $s[] = '0.86 0.89 0.93 RG 0.55 w 54 ' . ($y - 23) . ' m 354 ' . ($y - 23) . ' l S';
            $s[] = $this->pdfText('F2', 7.2, 0.35, 0.41, 0.50, 54, $y, $label);
            $s[] = $this->pdfText('F1', 10, 0.05, 0.09, 0.16, 54, $y - 14, $this->shortPdfText($value, 43));
            $y -= 43;
        }

        // QR remains the existing cryptographically signed token; no personal data is added.
        $s[] = '0.94 0.96 0.98 rg 372 452 168 222 re f';
        $s[] = '0.82 0.86 0.91 RG 0.8 w 372 452 168 222 re S';
        if ($status === 'ACTIVE' && $qrPayload !== '') {
            $matrix = $this->qrEncoder->encode($qrPayload);
            $dim = count($matrix);
            $boxSize = 136.0;
            $modSize = $boxSize / max(1, $dim);
            $qrOriginX = 388.0;
            $qrOriginY = 636.0;
            $s[] = '0.043 0.090 0.165 rg';
            for ($my = 0; $my < $dim; $my++) {
                for ($mx = 0; $mx < $dim; $mx++) {
                    if ($matrix[$my][$mx]) {
                        $rx = $qrOriginX + ($mx * $modSize);
                        $ry = $qrOriginY - (($my + 1) * $modSize);
                        $s[] = sprintf('%.2F %.2F %.2F %.2F re f', $rx, $ry, $modSize + 0.04, $modSize + 0.04);
                    }
                }
            }
            $s[] = $this->pdfText('F2', 7.2, 0.04, 0.09, 0.16, 385, 482, 'SINGLE QR FOR CAMPUS IN / OUT');
            $s[] = $this->pdfText('F1', 6.8, 0.30, 0.36, 0.44, 397, 468, 'Signed token · No personal data');
        } else {
            $s[] = $this->pdfText('F2', 10, 0.72, 0.11, 0.11, 395, 570, 'PASS NOT ACTIVE');
            $s[] = $this->pdfText('F1', 8.5, 0.30, 0.36, 0.44, 395, 552, 'Status: ' . $status);
        }

        // Gate instructions and security notice.
        $s[] = '0.94 0.96 0.98 rg 37 302 521 76 re f';
        $s[] = '0.706 0.482 0.106 rg 37 376 521 2 re f';
        $s[] = $this->pdfText('F2', 8.2, 0.04, 0.09, 0.16, 54, 357, 'MANDATORY CAMPUS GATE INSTRUCTIONS');
        $s[] = $this->pdfText('F1', 7.8, 0.20, 0.25, 0.33, 54, 341, 'Present this pass and your original government photo ID to Gate Police.');
        $s[] = $this->pdfText('F1', 7.8, 0.20, 0.25, 0.33, 54, 327, 'This pass is for campus perimeter entry / exit only and is subject to its validity window.');
        $s[] = $this->pdfText('F1', 7, 0.38, 0.43, 0.50, 54, 313, 'Verification at the gate is mandatory. Possession of a pass does not override security checks.');

        return $this->buildSinglePagePdf(implode("\n", $s));
    }

    private function shortPdfText(string $value, int $limit): string
    {
        $clean = trim(preg_replace('/\\s+/', ' ', $value) ?? $value);
        if (function_exists('mb_strlen') && mb_strlen($clean) > $limit) {
            return mb_substr($clean, 0, max(1, $limit - 3)) . '...';
        }
        return strlen($clean) > $limit ? substr($clean, 0, max(1, $limit - 3)) . '...' : $clean;
    }

    private function pdfText(
        string $font,
        float $size,
        float $r,
        float $g,
        float $b,
        float $x,
        float $y,
        string $text
    ): string {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $clean = $ascii !== false ? $ascii : $text;
        $clean = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
        return sprintf(
            'BT /%s %.1F Tf %.3F %.3F %.3F rg 1 0 0 1 %.1F %.1F Tm (%s) Tj ET',
            $font,
            $size,
            $r,
            $g,
            $b,
            $x,
            $y,
            $clean
        );
    }

    private function buildSinglePagePdf(string $streamData): string
    {
        $objects = [
            1 => "<< /Type /Catalog /Pages 2 0 R >>",
            2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
            4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
            5 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
            6 => "<< /Length " . strlen($streamData) . " >>\nstream\n" . $streamData . "\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];

        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        foreach ($objects as $num => $_) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$num]);
        }

        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
