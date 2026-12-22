@extends('pdf.layout')

@section('document-box')
    <h1>DEVOLUCIÓN DE DINERO</h1>
    <div><span class="strong">N°:</span> {{ $refund->code }}</div>
    <div><span class="strong">Fecha:</span> {{ $refund->refund_date?->format('d/m/Y') }}</div>
    <div><span class="strong">Importe:</span> {{ \App\Support\Format::money($refund->amount) }}</div>
@endsection

@section('content')
    <div class="box" style="margin-top: 12px; font-size: 11px; line-height: 1.6;">
        Se devuelve a <span class="strong">{{ $client?->display_name }}</span>
        @if ($client?->document_number) (RUC / CI {{ $client->document_number }})@endif
        la suma de <span class="strong">{{ \App\Support\Format::money($refund->amount) }}</span>
        de su saldo a favor <span class="strong">{{ $credit->code }}</span>.
        Esta constancia no es una factura ni una nota de crédito.
    </div>

    <table class="grid" style="margin-top: 10px;">
        <tr><th style="width: 35%;">Saldo a favor</th><td>{{ $credit->code }} del {{ $credit->credit_date?->format('d/m/Y') }}, por {{ \App\Support\Format::money($credit->amount) }}</td></tr>
        <tr>
            <th>Origen del saldo</th>
            <td>
                @if ($credit->creditNote)
                    Nota de crédito {{ $credit->creditNote->number }} de la factura {{ $credit->sourceInvoice?->number }}
                @elseif ($credit->paymentBatch)
                    Remanente del lote de pago {{ $credit->paymentBatch->code }} (referencia {{ $credit->paymentBatch->reference }})
                @else
                    {{ $credit->origin->label() }}
                @endif
            </td>
        </tr>
        <tr><th>Medio</th><td>{{ $refund->method->label() }}</td></tr>
        @if ($refund->bankAccount)<tr><th>Cuenta de origen</th><td>{{ $refund->bankAccount->name }} ({{ $refund->bankAccount->bank_name }} {{ $refund->bankAccount->account_number }})</td></tr>@endif
        @if ($refund->reference)<tr><th>Referencia</th><td>{{ $refund->reference }}</td></tr>@endif
        <tr><th>Motivo</th><td>{{ $refund->reason }}</td></tr>
        <tr><th>Autorizó</th><td>{{ $refund->approver ? trim($refund->approver->first_name.' '.$refund->approver->last_name) : trim(($refund->creator?->first_name ?? '').' '.($refund->creator?->last_name ?? '')) }}</td></tr>
        <tr><th>Ejecutó</th><td>{{ trim(($refund->creator?->first_name ?? '').' '.($refund->creator?->last_name ?? '')) }}</td></tr>
    </table>

    @if ($refund->cancellation_reason)
        <h2>Anulación</h2>
        <div>{{ $refund->cancelled_at?->format('d/m/Y H:i') }} — {{ $refund->cancellation_reason }}</div>
    @endif

    <table style="margin-top: 50px;">
        <tr>
            <td style="width: 45%; text-align: center; border-top: 1px solid #444; padding-top: 4px;">Firma del taller</td>
            <td style="width: 10%;"></td>
            <td style="width: 45%; text-align: center; border-top: 1px solid #444; padding-top: 4px;">Recibí conforme: firma y aclaración del cliente</td>
        </tr>
    </table>
@endsection
