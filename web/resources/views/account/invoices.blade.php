@extends('layouts.account')

@section('page-title', __('Invoices'))
@section('section', 'invoices')

@section('page')
    @if ($invoices->isEmpty())
        <div class="panel">
            <p>{{ __('Invoices appear here once an order is paid.') }}</p>
        </div>
    @else
        <div class="table-wrap">
            <table class="rows" role="table">
                <caption class="visually-hidden">{{ __('Invoices') }}</caption>
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">{{ __('Invoice') }}</th>
                        <th scope="col" role="columnheader">{{ __('Date') }}</th>
                        <th scope="col" role="columnheader">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($invoices as $invoice)
                        <tr role="row">
                            <td role="cell">
                                <a href="{{ route('account.invoices.download', $invoice) }}">{{ $invoice->full_number }}</a> <span class="muted">(PDF)</span>
                                @if ($invoice->creditNotes->isNotEmpty())
                                    <br><small class="muted">{{ __('Credited: :notes', ['notes' => $invoice->creditNotes->pluck('full_number')->implode(', ')]) }}</small>
                                @endif
                            </td>
                            <td role="cell">@date($invoice->issued_at)</td>
                            <td role="cell">@money($invoice->total_cents)</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @include('account.partials.pager', ['paginator' => $invoices])
    @endif
@endsection
