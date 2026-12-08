<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Export\CSV\TransactionExport;
use App\Models\Transaction;
use App\Models\UserWallet;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class TransactionController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function __construct()
    {
        $this->middleware('permission:transaction-list|officer-user-manage|officer-balance-manage');
    }

    /**
     * @return Application|Factory|View|JsonResponse
     *
     * @throws \Exception
     */
    public function transactions(Request $request)
    {
        $transactions = $this->getTransactionData($request, false);
        $queries = $request->query();

        return view('backend.transaction.index', compact('transactions', 'queries'));
    }

    public function getTransactionData(Request $request, $export = false)
    {
        $perPage = $request->perPage ?? 15;

        $status = $request->status ?? 'all';
        $search = $request->search ?? null;
        $type = $request->type ?? 'all';
        $walletType = $request->wallet_type ?? 'all';

        $transactions = Transaction::with('user')
            ->search($search)
            ->status($status)
            ->type($type)
            ->walletType($walletType)
            ->when(in_array(request('sort_field'), ['created_at', 'final_amount', 'type', 'description']), function ($query) {
                $query->orderBy(request('sort_field'), request('sort_dir'));
            })
            ->when(auth('admin')->check() && auth('admin')->user()->hasAnyRole(['Account Officer', 'Account-Officer'], 'admin') && !auth('admin')->user()->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin'), function ($query) {
                $query->whereHas('user', function ($q) {
                    $q->where('staff_id', auth('admin')->id());
                });
            })
            ->when(true, function ($query) {
                admin_institution_scope($query, 'user');
            })
            ->when(request('sort_field') == 'user', function ($query) {
                $query->whereHas('user', function ($userQuery) {
                    $userQuery->orderBy('username', request('sort_dir'));
                });
            })
            ->when(! request()->has('sort_field'), function ($query) {
                $query->latest();
            });

        if ($export) {
            return $transactions->take(request('limit', 15))->get();
        }
        $transactions = $transactions->paginate(request('limit', 15))
            ->withQueryString();

        return $transactions;
    }

    public function revertTransaction(Request $request, $id)
    {
        $validated = $request->validate([
            'target_status' => 'required|in:pending,failed',
            'note'          => 'nullable|string|max:255',
        ]);

        $transaction = Transaction::with('user')->findOrFail($id);
        $admin = auth('admin')->user();

        if ($admin && $admin->hasAnyRole(['Account Officer', 'Account-Officer'], 'admin') && !$admin->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin')) {
            if ((int) ($transaction->user?->staff_id ?? 0) !== (int) $admin->id) {
                notify()->error(__('You do not have permission to revert this member transaction.'), 'Error');
                return back();
            }
        }

        if ($admin && method_exists($admin, 'hasInstitutionAccess') && $transaction->user?->institution_id) {
            if (!$admin->hasInstitutionAccess($transaction->user->institution_id)) {
                notify()->error(__('Institution scope restriction: cannot modify this transaction.'), 'Error');
                return back();
            }
        }

        $note = trim((string) ($validated['note'] ?? ''));
        $adminLabel = $admin ? $admin->name : 'Admin Portal';
        $actionMessage = $note !== '' ? "{$note} (by {$adminLabel})" : "Reverted via Admin Portal by {$adminLabel}";

        $service = new \App\Services\TelegramApprovalService();
        $result = $validated['target_status'] === 'pending'
            ? $service->revertToPending($transaction, $actionMessage)
            : $service->revertToFailed($transaction, $actionMessage);

        if ($result['success']) {
            notify()->success($result['message'], 'Success');
        } else {
            notify()->error($result['message'], 'Error');
        }

        return back();
    }

    public function transactionExportCSV(Request $request)
    {
        $transactions = $this->getTransactionData($request, true);

        return (new TransactionExport($transactions, true))->download('transactions.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    public function wallets()
    {
        $wallets = UserWallet::with('currency', 'user')
            ->when(in_array(request('sort_field'), ['created_at', 'balance']), function ($query) {
                $query->orderBy(request('sort_field'), request('sort_dir'));
            })
            ->when(auth('admin')->check() && auth('admin')->user()->hasAnyRole(['Account Officer', 'Account-Officer'], 'admin') && !auth('admin')->user()->hasAnyRole(['Super-Admin', 'Super Admin'], 'admin'), function ($query) {
                $query->whereHas('user', function ($q) {
                    $q->where('staff_id', auth('admin')->id());
                });
            })
            ->when(true, function ($query) {
                admin_institution_scope($query, 'user');
            })
            ->when(request('sort_field') == 'user', function ($query) {
                $query->whereHas('user', function ($userQuery) {
                    $userQuery->orderBy('username', request('sort_dir'));
                });
            })
            ->when(in_array(request('sort_field'), ['currency_name', 'currency_symbol']), function ($query) {
                $query->whereHas('currency', function ($currencyQuery) {
                    $currencyQuery->orderBy(request('sort_field'), request('sort_dir'));
                });
            })
            ->latest()
            ->paginate();

        return view('backend.wallets.index', compact('wallets'));
    }
}
