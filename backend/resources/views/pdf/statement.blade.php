{{-- Estado de cuenta del cliente (COB-05, docs/diseno-cob-cobranza.md, regla 4). Informativo: sin valor fiscal. --}}
@extends('pdf.layout')

@section('document-box')
    <h1>ESTADO DE CUENTA</h1>
    <div><span class="strong">Período:</span> {{ $period }}</div>
    <div><span class="strong">Emitido:</span> {{ $generatedAt->format('d/m/Y H:i') }}</div>
@endsection

@section('content')
    @php($client = $statement['client'])
    @php($summary = $statement['summary'])

    <table class="grid" style="margin-top: 10px;">
        <tr><th style="width: 20%;">Cliente</th><td>{{ $client['display_name'] }}</td></tr>
        @if ($client['document_number'])<tr><th>RUC / CI</th><td>{{ $client['document_number'] }}</td></tr>@endif
        @if ($client['address'])<tr><th>Dirección</th><td>{{ $client['address'] }}</td></tr>@endif
        @if ($client['phone'] || $client['email'])
            <tr><th>Contacto</th><td>{{ collect([$client['phone'], $client['email']])->filter()->implode(' · ') }}</td></tr>
        @endif
    </table>

    <h2>Resumen al {{ $date($statement['as_of']) }}</h2>
    <table class="grid">
        <tr>
            <th>Saldo</th><td class="num">{{ $money($summary['balance']) }}</td>
            <th>Vencido</th><td class="num">{{ $money($summary['overdue']) }}</td>
            <th>Facturas pendientes</th><td class="num">{{ $summary['pending_invoices_count'] }}</td>
            <th>Máximo atraso</th><td class="num">{{ $summary['max_days_overdue'] }} días</td>
        </tr>
        @if (bccomp((string) ($summary['credit_available'] ?? '0'), '0', 2) > 0)
            <tr><th>Saldo a favor disponible</th><td class="num" colspan="7">{{ $money($summary['credit_available']) }}</td></tr>
        @endif
    </table>

    <h2>Movimientos</h2>
    <table class="grid">
        <thead>
            <tr>
                <th>Fecha</th><th>Descripción</th><th>Factura</th>
                <th class="num" style="text-align: right;">Debe</th><th class="num" style="text-align: right;">Haber</th><th class="num" style="text-align: right;">Saldo</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td></td><td class="strong">Saldo anterior</td><td></td><td></td><td></td>
                <td class="num">{{ $money($statement['opening_balance']) }}</td>
            </tr>
            @forelse ($statement['movements'] as $movement)
                <tr>
                    <td style="white-space: nowrap;">{{ $date($movement['date']) }}</td>
                    <td>{{ $movement['description'] }}</td>
                    <td style="white-space: nowrap;">{{ $movement['invoice_number'] }}</td>
                    <td class="num">{{ (float) $movement['debit'] ? $money($movement['debit']) : '' }}</td>
                    <td class="num">{{ (float) $movement['credit'] ? $money($movement['credit']) : '' }}</td>
                    <td class="num">{{ $money($movement['balance']) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Sin movimientos en el período.</td></tr>
            @endforelse
            <tr>
                <td></td><td class="strong">Totales</td><td></td>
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
                    <th>Factura</th><th>Emisión</th><th>Condición</th><th>Vencimiento</th>
                    <th class="num" style="text-align: right;">Días de atraso</th><th class="num" style="text-align: right;">Total</th><th class="num" style="text-align: right;">Saldo</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($statement['pending_invoices'] as $invoice)
                    <tr>
                        <td>{{ $invoice['number'] }}</td>
                        <td>{{ $date($invoice['issue_date']) }}</td>
                        <td>{{ $invoice['condition'] }}</td>
                        <td>{{ $date($invoice['due_date']) }}</td>
                        <td class="num">{{ $invoice['days_overdue'] }}</td>
                        <td class="num">{{ $money($invoice['total']) }}</td>
                        <td class="num">{{ $money($invoice['balance']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="legend">Importes en guaraníes, con IVA incluido. Documento informativo, sin valor fiscal.</div>
@endsection
