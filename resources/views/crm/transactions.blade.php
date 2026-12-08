@extends('layouts.app')

@section('title', 'DTFTA CRM - Transactions')
@section('page-title', 'Transactions')

@push('styles')
    <style>
        .transactions-page {
            display: grid;
            gap: 14px;
        }

        .transactions-panel {
            background:
                radial-gradient(circle at top right, rgba(56, 189, 248, 0.08), transparent 44%),
                linear-gradient(165deg, rgba(30, 41, 59, 0.92), rgba(15, 23, 42, 0.94));
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-radius: 14px;
            box-shadow: 0 14px 30px rgba(2, 6, 23, 0.28);
            overflow: hidden;
            padding: 18px;
        }

        .transactions-filter {
            align-items: end;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 16px;
        }

        .transactions-filter-field {
            flex: 1 1 340px;
        }

        .transactions-filter label {
            color: #a9bddf;
            display: block;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.06em;
            margin-bottom: 6px;
            text-transform: uppercase;
        }

        .transactions-filter input {
            background: rgba(15, 23, 42, 0.7);
            border: 1px solid rgba(148, 163, 184, 0.3);
            border-radius: 8px;
            color: #f8fafc;
            font: inherit;
            min-height: 42px;
            padding: 9px 12px;
            width: 100%;
        }

        .transactions-filter input::placeholder {
            color: #94a3b8;
        }

        .transactions-filter input:focus {
            border-color: #60a5fa;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.18);
            outline: none;
        }

        .transactions-filter .btn-primary,
        .transactions-filter .btn-secondary {
            align-items: center;
            display: inline-flex;
            justify-content: center;
            min-height: 42px;
            white-space: nowrap;
        }

        .transactions-table-wrap {
            overflow-x: auto;
            width: 100%;
        }

        .transactions-table {
            min-width: 1050px;
            width: 100%;
        }

        .transactions-table th {
            background: rgba(15, 23, 42, 0.52);
            border-bottom-color: rgba(148, 163, 184, 0.2);
            color: #a9bddf;
            font-size: 11px;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .transactions-table td {
            border-bottom-color: rgba(148, 163, 184, 0.15);
            vertical-align: middle;
        }

        .transactions-table tbody tr:hover {
            background: linear-gradient(120deg, rgba(59, 130, 246, 0.1), rgba(15, 23, 42, 0.16));
        }

        .transactions-table a {
            color: #93c5fd;
            text-decoration: none;
        }

        .transactions-table a:hover {
            color: #dbeafe;
            text-decoration: underline;
        }

        .transaction-secondary-text {
            color: #94a3b8;
            display: block;
            font-size: 11px;
            margin-top: 2px;
        }

        .transaction-payment-id {
            display: block;
            max-width: 210px;
            overflow-wrap: anywhere;
        }

        .transaction-status {
            background: rgba(16, 185, 129, 0.16);
            border: 1px solid rgba(52, 211, 153, 0.4);
            border-radius: 999px;
            color: #6ee7b7;
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            padding: 4px 9px;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .transactions-empty {
            color: #a9bddf;
            padding: 36px 12px;
            text-align: center;
        }

        .transactions-pagination {
            align-items: center;
            display: flex;
            gap: 12px;
            justify-content: flex-end;
            margin-top: 16px;
        }

        .transactions-pagination .page-info {
            color: #a9bddf;
            font-size: 13px;
        }

        @media (max-width: 600px) {
            .transactions-panel {
                padding: 12px;
            }

            .transactions-pagination {
                flex-wrap: wrap;
                justify-content: center;
            }
        }
    </style>
@endpush

@section('content')
    @php
        $formatAmount = static function ($amount, $currency) {
            return strtoupper($currency) . ' ' . number_format((float) $amount, 2);
        };
    @endphp

    <div class="transactions-page">
        <section class="transactions-panel">
            <form method="GET" action="{{ route('crm.transactions') }}" class="transactions-filter">
                <div class="transactions-filter-field">
                    <label for="transaction-search">Filter transactions</label>
                    <input
                        id="transaction-search"
                        type="search"
                        name="search"
                        value="{{ $search }}"
                        placeholder="Transaction ID, order ID, job card ID, or Square payment ID"
                    >
                </div>
                <button type="submit" class="btn-primary">Search</button>
                @if($search !== '')
                    <a href="{{ route('crm.transactions') }}" class="btn-secondary">Clear</a>
                @endif
            </form>

            <div class="transactions-table-wrap">
                <table class="jobs-table transactions-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Order ID</th>
                            <th>Job Card ID</th>
                            <th>Square Payment ID</th>
                            <th>Amount</th>
                            <th>Variant</th>
                            <th>Print Areas</th>
                            <th>Date</th>
                            <th>Payment Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($squareTransactions as $charge)
                            @php
                                $breakdown = (array) data_get($charge->meta, 'breakdown', []);
                                $currency = strtoupper((string) ($charge->currency ?: 'USD'));
                                $paymentId = data_get($charge->meta, 'square_payment_id');
                                $jobs = $charge->order ? $charge->order->jobs : collect();
                            @endphp
                            <tr>
                                <td>#{{ $charge->id }}</td>
                                <td>
                                    @if($charge->order_id)
                                        #{{ $charge->order_id }}
                                        @if($charge->order && $charge->order->order_number)
                                            <span class="transaction-secondary-text">Order {{ $charge->order->order_number }}</span>
                                        @endif
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @forelse($jobs as $job)
                                        <a href="{{ route('crm.job-detail', $job->id) }}">Job #{{ $job->id }}</a>{{ $loop->last ? '' : ', ' }}
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                <td><span class="transaction-payment-id">{{ $paymentId }}</span></td>
                                <td>{{ $formatAmount($charge->amount, $currency) }}</td>
                                <td>{{ array_key_exists('subtotal', $breakdown) ? $formatAmount($breakdown['subtotal'], $currency) : '—' }}</td>
                                <td>{{ array_key_exists('print_areas', $breakdown) ? $formatAmount($breakdown['print_areas'], $currency) : '—' }}</td>
                                <td>{{ optional($charge->created_at)->format('M j, Y g:i A') ?? '—' }}</td>
                                <td><span class="transaction-status">{{ str_replace('_', ' ', $charge->status) }}</span></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="transactions-empty">No matching Square transactions found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if($squareTransactions->total() > 0)
                <div class="transactions-pagination">
                    @if($squareTransactions->onFirstPage())
                        <button class="btn-pagination" disabled>Previous</button>
                    @else
                        <a href="{{ $squareTransactions->previousPageUrl() }}" class="btn-pagination">Previous</a>
                    @endif
                    <span class="page-info">
                        Page {{ $squareTransactions->currentPage() }} of {{ $squareTransactions->lastPage() }}
                        ({{ number_format($squareTransactions->total()) }} transactions)
                    </span>
                    @if($squareTransactions->hasMorePages())
                        <a href="{{ $squareTransactions->nextPageUrl() }}" class="btn-pagination">Next</a>
                    @else
                        <button class="btn-pagination" disabled>Next</button>
                    @endif
                </div>
            @endif
        </section>
    </div>
@endsection
