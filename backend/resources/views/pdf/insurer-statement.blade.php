{{-- Estado de cuenta por aseguradora (ASE-01, docs/diseno-ase.md, regla 6). Informativo: sin valor fiscal. --}}
@extends('pdf.layout')

@section('document-box')
    <h1>ESTADO DE CUENTA</h1>
    <div><span class="strong">Período:</span> {{ $period }}</div>
    <div><span class="strong">Emitido:</span> {{ $generatedAt->format('d/m/Y H:i') }}</div>
@endsection

@section('content')
    @php($client = $statement['client'])
    @php($insurer = $statement['insurer'])
    @php($summary = $statement['summary'])
    @php($aging = $summary['aging'])
    @php($claimLabel = fn (?array $claim) => $claim ? ($claim['claim_number'] ?: $claim['code']) : '')

    <table class="grid" style="margin-top: 10px;">
        <tr><th style="width: 20%;">Aseguradora</th><td>{{ $client['display_name'] }} ({{ $insurer['code'] }})</td></tr>
        @if ($client['document_number'])<tr><th>RUC</th><td>{{ $client['document_number'] }}</td></tr>@endif
        @if ($client['address'])<tr><th>Dirección</th><td>{{ $client['address'] }}</td></tr>@endif
        @if ($insurer['billing_recipient'])
            <tr><th>Facturación</th><td>{{ $insurer['billing_recipient']['name'] }} · {{ $insurer['billing_recipient']['email'] }}</td></tr>
        @endif
        @if ($insurer['payment_term_days'] !== null)<tr><th>Plazo de pago</th><td>{{ $insurer['payment_term_days'] }} días</td></tr>@endif
    </table>

    <h2>Resumen al {{ $date($statement['as_of']) }}</h2>
    <table class="grid">
        <tr>
            <th>Saldo</th><td class="num">{{ $money($summary['balance']) }}</td>
            <th>Vencido</th><td class="num">{{ $money($summary['overdue']) }}</td>
            <th>Facturas pendientes</th><td class="num">{{ $summary['pending_invoices_count'] }}</td>
            <th>Máximo atraso</th><td class="num">{{ $summary['max_days_overdue'] }} días</td>
        </tr>
        <tr>
            <th>Al día</th><td class="num">{{ $money($aging['not_overdue']) }}</td>
            <th>1 a 30 días</th><td class="num">{{ $money($aging['days_1_30']) }}</td>
            <th>31 a 60 días</th><td class="num">{{ $money($aging['days_31_60']) }}</td>
            <th>61 a 90 días</th><td class="num">{{ $money($aging['days_61_90']) }}</td>
        </tr>
        <tr>
            <th>Más de 90 días</th><td class="num">{{ $money($aging['days_over_90']) }}</td>
            @if (bccomp((string) ($summary['credit_available'] ?? '0'), '0', 2) > 0)
                <th>Saldo a favor disponible</th><td class="num" colspan="5">{{ $money($summary['credit_available']) }}</td>
            @else
                <td colspan="6"></td>
            @endif
        </tr>
    </table>

    <h2>Movimientos</h2>
    <table class="grid">
        <thead>
            <tr>
                <th>Fecha</th><th>Descripción</th><th>Factura</th><th>Siniestro</th><th>Chapa</th>
                <th class="num" style="text-align: right;">Debe</th><th class="num" style="text-align: right;">Haber</th><th class="num" style="text-align: right;">Saldo</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td></td><td class="strong">Saldo anterior</td><td></td><td></td><td></td><td></td><td></td>
                <td class="num">{{ $money($statement['opening_balance']) }}</td>
            </tr>
            @forelse ($statement['movements'] as $movement)
                <tr>
                    <td style="white-space: nowrap;">{{ $date($movement['date']) }}</td>
                    <td>{{ $movement['description'] }}</td>
                    <td style="white-space: nowrap;">{{ $movement['invoice_number'] }}</td>
                    <td>{{ $claimLabel($movement['claim']) }}</td>
                    <td style="white-space: nowrap;">{{ $movement['claim']['plate'] ?? '' }}</td>
                    <td class="num">{{ (float) $movement['debit'] ? $money($movement['debit']) : '' }}</td>
                    <td class="num">{{ (float) $movement['credit'] ? $money($movement['credit']) : '' }}</td>
                    <td class="num">{{ $money($movement['balance']) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Sin movimientos en el período.</td></tr>
            @endforelse
            <tr>
                <td></td><td class="strong">Totales</td><td></td><td></td><td></td>
                <td class="num strong">{{ $money($statement['total_debit']) }}</td>
                <td class="num strong">{{ $money($statement['total_credit']) }}</td>
                <td class="num strong">{{ $money($statement['closing_balance']) }}</td>
            </tr>
        </tbody>
    </table>

    <h2>Facturas pendientes al {{ $date($statement['as_of']) }}</h2>
    @if (count($statement['pending_invoices']) === 0)
        <div class="muted">Sin facturas pendientes.</div>
    @else
        <table class="grid">
            <thead>
                <tr>
                    <th>Factura</th><th>Vencimiento</th><th class="num" style="text-align: right;">Atraso</th>
                    <th>Siniestro</th><th>Póliza</th><th>Chapa</th><th>Asegurado</th>
                    <th class="num" style="text-align: right;">Total</th><th class="num" style="text-align: right;">Saldo</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['pending_invoices'] as $invoice)
                    <tr>
                        <td style="white-space: nowrap;">{{ $invoice['number'] }}</td>
                        <td>{{ $date($invoice['due_date']) }}</td>
                        <td class="num">{{ $invoice['days_overdue'] }}</td>
                        <td>{{ $claimLabel($invoice['claim']) }}</td>
                        <td>{{ $invoice['claim']['policy_number'] ?? '' }}</td>
                        <td style="white-space: nowrap;">{{ $invoice['claim']['plate'] ?? '' }}</td>
                        <td>{{ $invoice['claim']['insured_name'] ?? '' }}</td>
                        <td class="num">{{ $money($invoice['total']) }}</td>
                        <td class="num">{{ $money($invoice['balance']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <h2>Saldo por siniestro</h2>
        <table class="grid">
            <thead>
                <tr>
                    <th>Siniestro</th><th>Chapa</th><th class="num" style="text-align: right;">Facturas</th>
                    <th class="num" style="text-align: right;">Saldo</th><th class="num" style="text-align: right;">Vencido</th>
                    <th class="num" style="text-align: right;">Máximo atraso</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['by_claim'] as $row)
                    <tr>
                        <td>{{ $row['claim'] ? $claimLabel($row['claim']) : 'Sin siniestro' }}</td>
                        <td>{{ $row['claim']['plate'] ?? '' }}</td>
                        <td class="num">{{ $row['invoices_count'] }}</td>
                        <td class="num">{{ $money($row['balance']) }}</td>
                        <td class="num">{{ $money($row['overdue']) }}</td>
                        <td class="num">{{ $row['max_days_overdue'] }} días</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="legend">Importes en guaraníes, con IVA incluido. Documento informativo, sin valor fiscal.</div>
@endsection
