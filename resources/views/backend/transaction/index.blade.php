@extends('backend.layouts.app')
@section('title')
    {{ __('Transactions') }}
@endsection
@section('content')
    <div class="main-content">
        <div class="page-title">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="title-content">
                            <h2 class="title">{{ __('All Transactions') }}</h2>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="container-fluid">
            <div class="row">

                <div class="col-xl-12">
                    <div class="site-table table-responsive">
                        @include('backend.transaction.include.__filter', [
                            'status' => true,
                            'type' => true,
                        ])
                        <table class="table">
                            <thead>
                                <tr>
                                    @include('backend.filter.th', [
                                        'label' => 'Date',
                                        'field' => 'created_at',
                                    ])
                                    @include('backend.filter.th', ['label' => 'User', 'field' => 'user'])
                                    @include('backend.filter.th', [
                                        'label' => 'Transaction ID',
                                        'field' => 'tnx',
                                    ])
                                    @include('backend.filter.th', ['label' => 'Type', 'field' => 'type'])
                                    @include('backend.filter.th', [
                                        'label' => 'Amount',
                                        'field' => 'final_amount',
                                    ])
                                    @include('backend.filter.th', [
                                        'label' => 'Gateway',
                                        'field' => 'method',
                                    ])
                                    @include('backend.filter.th', [
                                        'label' => 'Account',
                                        'field' => 'wallet_type',
                                    ])
                                    @include('backend.filter.th', [
                                        'label' => 'Status',
                                        'field' => 'status',
                                    ])
                                    <th scope="col">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($transactions as $transaction)
                                    <tr>
                                        <td>
                                            {{ $transaction->created_at }}
                                        </td>
                                        <td>
                                            @include('backend.transaction.include.__user', [
                                                'id' => $transaction->user_id,
                                                'name' => $transaction->user->username,
                                            ])
                                        </td>
                                        <td>{{ safe($transaction->tnx) }}</td>
                                        <td>
                                            @include('backend.transaction.include.__txn_type', [
                                                'txnType' => $transaction->type->value,
                                            ])
                                        </td>
                                        <td>
                                            @include('backend.transaction.include.__txn_amount', [
                                                'txnType' => $transaction->type->value,
                                                'amount' => $transaction->final_amount,
                                                'currency' => $transaction->pay_currency,
                                                'transaction' => $transaction,
                                            ])
                                        </td>
                                        <td>
                                            {{ safe($transaction->method) }}
                                        </td>
                                        <td>
                                            <span class="badge {{ str_starts_with($transaction->wallet_type, 'savings_') ? 'bg-info' : ($transaction->wallet_type == 'default' ? 'bg-primary' : 'bg-secondary') }}">
                                                {{ getAccountName($transaction->wallet_type) }}
                                            </span>
                                        </td>
                                        <td>
                                            @include('backend.transaction.include.__txn_status', [
                                                'txnStatus' => $transaction->status->value,
                                            ])
                                        </td>
                                        <td>
                                            @if($transaction->status->value === 'success')
                                                <div class="d-flex flex-wrap gap-1">
                                                    <form action="{{ route('admin.transactions.revert', $transaction->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Revert transaction {{ safe($transaction->tnx) }} back to Pending?');">
                                                        @csrf
                                                        <input type="hidden" name="target_status" value="pending">
                                                        <button type="submit" class="site-btn-xs orange-btn" title="Revert to Pending">
                                                            <i data-lucide="rotate-ccw"></i> {{ __('Pending') }}
                                                        </button>
                                                    </form>
                                                    <form action="{{ route('admin.transactions.revert', $transaction->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Revert transaction {{ safe($transaction->tnx) }} to Cancelled / Failed?');">
                                                        @csrf
                                                        <input type="hidden" name="target_status" value="failed">
                                                        <button type="submit" class="site-btn-xs red-btn" title="Revert to Cancelled / Failed">
                                                            <i data-lucide="x-circle"></i> {{ __('Cancel/Fail') }}
                                                        </button>
                                                    </form>
                                                </div>
                                            @elseif($transaction->status->value === 'failed')
                                                <form action="{{ route('admin.transactions.revert', $transaction->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Restore failed transaction {{ safe($transaction->tnx) }} back to Pending?');">
                                                    @csrf
                                                    <input type="hidden" name="target_status" value="pending">
                                                    <button type="submit" class="site-btn-xs orange-btn" title="Move back to Pending">
                                                        <i data-lucide="rotate-ccw"></i> {{ __('Set Pending') }}
                                                    </button>
                                                </form>
                                            @else
                                                <span class="text-muted small">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <td colspan="9" class="text-center">{{ __('No Data Found!') }}</td>
                                @endforelse
                            </tbody>
                        </table>

                        {{ $transactions->links('backend.include.__pagination') }}
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
