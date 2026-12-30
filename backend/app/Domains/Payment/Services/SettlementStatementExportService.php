<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Data\ExportedStatementFile;
use App\Domains\Payment\Exceptions\StatementNotFiscalInvoiceException;
use App\Domains\Payment\Exceptions\UnsupportedExportFormatException;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Models\SettlementStatementLine;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Governed PDF and CSV statement export service (Spec 028, F4, OC-F-04).
 *
 * Zero new Composer dependencies:
 *   - PDF via already-installed barryvdh/laravel-dompdf (^3.1).
 *   - CSV via native RFC 4180 writer with formula-injection neutralization.
 *   - XLSX deferred under OC-F-04 (422 UNSUPPORTED_EXPORT_FORMAT).
 */
final class SettlementStatementExportService
{
    public const FORMAT_PDF = 'pdf';

    public const FORMAT_CSV = 'csv';

    /** @var array<string, string> */
    private const DISCLAIMERS = [
        'en' => 'Operational settlement statement — NOT a tax invoice or self-billing fiscal document.',
        'es' => 'Estado de liquidación operativo — NO es una factura fiscal ni un documento de autofacturación.',
        'it' => 'Rendiconto operativo di liquidazione — NON è una fattura fiscale né un documento di autofatturazione.',
    ];

    /** @var array<string, string> */
    private const TITLES = [
        'en' => 'Monthly Settlement Statement (Non-Fiscal)',
        'es' => 'Estado Mensual de Liquidación (No Fiscal)',
        'it' => 'Rendiconto Mensile di Liquidazione (Non Fiscale)',
    ];

    public function __construct(
        private readonly FinanceAuditWriter $auditWriter,
    ) {}

    public static function localizedDisclaimer(string $locale): string
    {
        $normalized = strtolower(substr(trim($locale), 0, 2));

        return self::DISCLAIMERS[$normalized] ?? self::DISCLAIMERS['en'];
    }

    public static function localizedTitle(string $locale): string
    {
        $normalized = strtolower(substr(trim($locale), 0, 2));

        return self::TITLES[$normalized] ?? self::TITLES['en'];
    }

    /**
     * Lossless decimal-shift formatter keyed by ISO 4217 minor_unit_exponent
     * (0, 2, or 3). Strictly zero floating-point arithmetic.
     */
    public static function formatMinorUnits(int|string $amountMinor, int $exponent): string
    {
        $raw = trim((string) $amountMinor);
        $negative = str_starts_with($raw, '-');
        $digits = ltrim($raw, '+-');
        if ($digits === '' || ! ctype_digit($digits)) {
            $digits = '0';
        }

        $digits = ltrim($digits, '0');
        if ($digits === '') {
            $digits = '0';
        }

        if ($exponent <= 0) {
            return ($negative && $digits !== '0' ? '-' : '') . $digits;
        }

        $padded = str_pad($digits, $exponent + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -$exponent);
        $fraction = substr($padded, -$exponent);

        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }

    /**
     * Neutralize spreadsheet formula-injection prefixes in untrusted text cells
     * (=, +, -, @, \t, \r) by prefixing a single quote.
     */
    public static function neutralizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $first = $value[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }

    public function export(
        SettlementStatement $statement,
        string $format,
        ?User $actor = null,
        string $locale = 'en',
    ): ExportedStatementFile {
        $normalizedFormat = strtolower(trim($format));
        if (! in_array($normalizedFormat, [self::FORMAT_PDF, self::FORMAT_CSV], true)) {
            throw new UnsupportedExportFormatException(
                "Unsupported export format [{$format}]. Only pdf and csv are enabled under OC-F-04.",
            );
        }

        if ($statement->document_classification !== SettlementStatement::CLASSIFICATION_NON_FISCAL) {
            throw new StatementNotFiscalInvoiceException;
        }

        /** @var Collection<int, SettlementStatementLine> $lines */
        $lines = SettlementStatementLine::query()
            ->where('statement_id', $statement->id)
            ->orderBy('line_number')
            ->get();

        // Mandatory audit-veto BEFORE streaming/returning file bytes (HTTP 503 on failure).
        $this->auditWriter->withAuditedMutation(
            static fn (): bool => true,
            function () use ($statement, $actor, $normalizedFormat, $locale) {
                $metadata = [
                    'format' => $normalizedFormat,
                    'locale' => strtolower(substr(trim($locale), 0, 2)) ?: 'en',
                    'content_sha256' => $statement->content_sha256,
                ];

                return $actor !== null
                    ? $this->auditWriter->recordForActor($actor, FinanceAuditActions::STATEMENT_EXPORTED, $statement, null, null, $metadata)
                    : $this->auditWriter->recordForSystem(FinanceAuditActions::STATEMENT_EXPORTED, $statement, null, null, $metadata);
            },
        );

        $extension = $normalizedFormat;
        $filename = "{$statement->statement_number}.{$extension}";
        $mimeType = $normalizedFormat === self::FORMAT_PDF
            ? 'application/pdf'
            : 'text/csv; charset=UTF-8';

        $content = $normalizedFormat === self::FORMAT_PDF
            ? $this->renderPdf($statement, $lines, $locale)
            : $this->renderCsv($statement, $lines, $locale);

        return new ExportedStatementFile(
            content: $content,
            mimeType: $mimeType,
            filename: $filename,
            contentSha256: hash('sha256', $content),
            headers: [
                'Cache-Control' => 'private, no-store',
                'Content-Type' => $mimeType,
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'X-Content-Type-Options' => 'nosniff',
                'X-Document-Classification' => SettlementStatement::CLASSIFICATION_NON_FISCAL,
            ],
        );
    }

    /** @param Collection<int, SettlementStatementLine> $lines */
    public function renderHtml(SettlementStatement $statement, Collection $lines, string $locale = 'en'): string
    {
        $exponent = (int) $statement->minor_unit_exponent;

        return view('finance.settlement-statement', [
            'statement' => $statement,
            'lines' => $lines,
            'title' => self::localizedTitle($locale),
            'disclaimer' => self::localizedDisclaimer($locale),
            'exponent' => $exponent,
            'formatMinor' => static fn (int|string $amount): string => self::formatMinorUnits($amount, $exponent),
            'periodLabel' => sprintf('%04d-%02d (UTC)', (int) $statement->period_year, (int) $statement->period_month),
        ])->render();
    }

    /** @param Collection<int, SettlementStatementLine> $lines */
    private function renderPdf(SettlementStatement $statement, Collection $lines, string $locale): string
    {
        $html = $this->renderHtml($statement, $lines, $locale);
        $tmpDir = sys_get_temp_dir();

        $pdf = Pdf::setOptions([
            'tempDir' => $tmpDir,
            'fontCache' => $tmpDir,
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
        ])->loadHTML($html);

        return $pdf->output();
    }

    /** @param Collection<int, SettlementStatementLine> $lines */
    private function renderCsv(SettlementStatement $statement, Collection $lines, string $locale): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Unable to allocate CSV export buffer.');
        }

        $disclaimer = self::localizedDisclaimer($locale);
        $exponent = (int) $statement->minor_unit_exponent;

        // Metadata preamble rows (all untrusted text neutralized).
        fputcsv($stream, ['document_classification', self::neutralizeCsvCell($statement->document_classification)]);
        fputcsv($stream, ['fiscal_disclaimer', self::neutralizeCsvCell($disclaimer)]);
        fputcsv($stream, ['statement_number', self::neutralizeCsvCell($statement->statement_number)]);
        fputcsv($stream, ['currency', self::neutralizeCsvCell($statement->currency)]);
        fputcsv($stream, ['period_utc', sprintf('%04d-%02d', (int) $statement->period_year, (int) $statement->period_month)]);
        fputcsv($stream, ['status', self::neutralizeCsvCell($statement->effectiveIssuanceState())]);
        fputcsv($stream, ['content_sha256', self::neutralizeCsvCell((string) ($statement->content_sha256 ?? ''))]);
        fputcsv($stream, []);

        // Itemized line header and rows.
        fputcsv($stream, [
            'line_number',
            'effective_at_utc',
            'booking_reference',
            'line_type',
            'direction',
            'amount_minor',
            'amount_formatted',
            'currency',
            'provenance',
            'description',
        ]);

        foreach ($lines as $line) {
            fputcsv($stream, [
                (string) (int) $line->line_number,
                CarbonImmutable::instance($line->effective_at)->utc()->toIso8601String(),
                self::neutralizeCsvCell((string) ($line->booking_reference ?? '')),
                self::neutralizeCsvCell($line->line_type),
                self::neutralizeCsvCell($line->direction),
                (string) (int) $line->amount_minor,
                self::formatMinorUnits((int) $line->amount_minor, $exponent),
                self::neutralizeCsvCell($line->currency),
                self::neutralizeCsvCell($line->provenance),
                self::neutralizeCsvCell($line->description),
            ]);
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
