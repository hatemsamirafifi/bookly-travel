<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $statement->statement_number }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; margin: 24px; }
        h1 { font-size: 16px; margin: 0 0 6px 0; }
        .disclaimer { background: #fef3c7; border: 1px solid #d97706; padding: 8px 10px; font-size: 10px; margin: 10px 0 16px 0; }
        .superseded { background: #fee2e2; border: 1px solid #b91c1c; padding: 6px 10px; font-size: 10px; margin-bottom: 12px; font-weight: bold; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .meta td { padding: 3px 6px; vertical-align: top; }
        .summary, .lines { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        .summary th, .summary td, .lines th, .lines td { border: 1px solid #d1d5db; padding: 5px 6px; text-align: left; }
        .summary th, .lines th { background: #f3f4f6; font-weight: bold; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; }
        .hash { font-size: 8px; color: #6b7280; word-break: break-all; margin-top: 12px; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>

    <div class="disclaimer">
        <strong>{{ $statement->document_classification }}:</strong> {{ $disclaimer }}
    </div>

    @if ($statement->status === 'superseded')
        <div class="superseded">SUPERSEDED — Replaced by statement version {{ (int) $statement->version + 1 }}</div>
    @endif

    <table class="meta">
        <tr>
            <td><strong>Statement #:</strong> {{ $statement->statement_number }}</td>
            <td><strong>Period:</strong> {{ $periodLabel }}</td>
        </tr>
        <tr>
            <td><strong>Partner ID:</strong> {{ (int) $statement->partner_id }}</td>
            <td><strong>Currency:</strong> {{ $statement->currency }} (exp {{ $exponent }})</td>
        </tr>
        <tr>
            <td><strong>Version:</strong> v{{ (int) $statement->version }} ({{ $statement->document_type }})</td>
            <td><strong>Status:</strong> {{ $statement->effectiveIssuanceState() }}</td>
        </tr>
    </table>

    <table class="summary">
        <thead>
            <tr>
                <th>Component</th>
                <th class="num">Amount ({{ $statement->currency }})</th>
                <th class="num">Minor Units</th>
            </tr>
        </thead>
        <tbody>
            <tr><td>Opening Balance</td><td class="num">{{ $formatMinor($statement->opening_balance_minor) }}</td><td class="num">{{ (int) $statement->opening_balance_minor }}</td></tr>
            <tr><td>Gross Sales</td><td class="num">{{ $formatMinor($statement->gross_sales_minor) }}</td><td class="num">{{ (int) $statement->gross_sales_minor }}</td></tr>
            <tr><td>Supplier Discounts</td><td class="num">-{{ $formatMinor($statement->supplier_discounts_minor) }}</td><td class="num">{{ (int) $statement->supplier_discounts_minor }}</td></tr>
            <tr><td>Platform Commission</td><td class="num">-{{ $formatMinor($statement->commission_minor) }}</td><td class="num">{{ (int) $statement->commission_minor }}</td></tr>
            <tr><td>Tax Withheld</td><td class="num">-{{ $formatMinor($statement->tax_withheld_minor) }}</td><td class="num">{{ (int) $statement->tax_withheld_minor }}</td></tr>
            <tr><td>Refund Principal</td><td class="num">-{{ $formatMinor($statement->refund_principal_minor) }}</td><td class="num">{{ (int) $statement->refund_principal_minor }}</td></tr>
            <tr><td>Refund Commission Reversal</td><td class="num">{{ $formatMinor($statement->refund_commission_reversal_minor) }}</td><td class="num">{{ (int) $statement->refund_commission_reversal_minor }}</td></tr>
            <tr><td>Dispute Loss</td><td class="num">-{{ $formatMinor($statement->dispute_loss_minor) }}</td><td class="num">{{ (int) $statement->dispute_loss_minor }}</td></tr>
            <tr><td>Dispute Fee</td><td class="num">-{{ $formatMinor($statement->dispute_fee_minor) }}</td><td class="num">{{ (int) $statement->dispute_fee_minor }}</td></tr>
            <tr><td>Manual Adjustments</td><td class="num">{{ $formatMinor($statement->manual_adjustments_minor) }}</td><td class="num">{{ (int) $statement->manual_adjustments_minor }}</td></tr>
            <tr><td>Settled Bank Payout</td><td class="num">-{{ $formatMinor($statement->settled_bank_payout_minor) }}</td><td class="num">{{ (int) $statement->settled_bank_payout_minor }}</td></tr>
            <tr><th>Closing Balance</th><th class="num">{{ $formatMinor($statement->closing_balance_minor) }}</th><th class="num">{{ (int) $statement->closing_balance_minor }}</th></tr>
            <tr><td>Memo: Transferred to Connect (not bank payout)</td><td class="num">{{ $formatMinor($statement->transferred_to_connect_minor) }}</td><td class="num">{{ (int) $statement->transferred_to_connect_minor }}</td></tr>
            <tr><td>Memo: Held in Dispute</td><td class="num">{{ $formatMinor($statement->held_dispute_minor) }}</td><td class="num">{{ (int) $statement->held_dispute_minor }}</td></tr>
        </tbody>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>#</th>
                <th>Recorded (UTC)</th>
                <th>Booking Ref</th>
                <th>Type</th>
                <th>Dir</th>
                <th class="num">Amount ({{ $statement->currency }})</th>
                <th>Provenance</th>
                <th>Description</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($lines as $line)
                <tr>
                    <td>{{ (int) $line->line_number }}</td>
                    <td>{{ \Carbon\CarbonImmutable::instance($line->effective_at)->utc()->toDateTimeString() }}</td>
                    <td>{{ $line->booking_reference ?? '—' }}</td>
                    <td>{{ $line->line_type }}</td>
                    <td>{{ $line->direction }}</td>
                    <td class="num">{{ $formatMinor($line->amount_minor) }}</td>
                    <td>{{ $line->provenance }}</td>
                    <td>{{ $line->description }}</td>
                </tr>
            @empty
                <tr><td colspan="8">No ledger entries in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($statement->content_sha256)
        <div class="hash">Integrity SHA-256: {{ $statement->content_sha256 }}</div>
    @endif
</body>
</html>
