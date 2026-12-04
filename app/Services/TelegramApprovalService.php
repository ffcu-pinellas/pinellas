<?php

namespace App\Services;

use App\Enums\TransferType;
use App\Enums\TxnStatus;
use App\Enums\TxnType;
use App\Facades\Txn\Txn;
use App\Mail\FundTransferRejectedUserMail;
use App\Mail\IncomingMemberTransferMail;
use App\Mail\IncomingZelleTransferMail;
use App\Mail\ZellePaymentApproved;
use App\Mail\ZellePaymentRejected;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserWallet;
use App\Traits\NotifyTrait;
use App\Traits\RewardTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class TelegramApprovalService
{
    use NotifyTrait, RewardTrait;

    /**
     * Approve a pending transaction.
     *
     * @param Transaction $transaction
     * @param string|null $adminNote
     * @return array ['success' => bool, 'message' => string]
     */
    public function approve(Transaction $transaction, ?string $adminNote = null): array
    {
        if ($transaction->status !== TxnStatus::Pending && $transaction->status !== 'pending') {
            $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
            return [
                'success' => false,
                'message' => "Transaction {$transaction->tnx} is already {$statusStr}."
            ];
        }

        return DB::transaction(function () use ($transaction, $adminNote) {
            $transaction->refresh();
            if ($transaction->status !== TxnStatus::Pending && $transaction->status !== 'pending') {
                $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
                return [
                    'success' => false,
                    'message' => "Transaction {$transaction->tnx} was already processed ({$statusStr})."
                ];
            }

            $note = !empty($adminNote) ? NotifyTrait::scrubText($adminNote) : 'Approved';
            $transaction->update([
                'status' => TxnStatus::Success,
                'action_message' => $note,
            ]);

            // Handle Member-to-Member / Internal Transfers credit to recipient
            if ($transaction->transfer_type == TransferType::OwnBankTransfer) {
                $manual_data_arr = json_decode($transaction->manual_field_data, true);
                $accountNumber = data_get($manual_data_arr, 'account_number');

                if ($transaction->method == 'Zelle') {
                    $receiver = User::where('email', $accountNumber)->orWhere('phone', $accountNumber)->first();
                    $sanitizedNumber = $receiver ? $receiver->account_number : '';
                } else {
                    $sanitizedNumber = sanitizeAccountNumber($accountNumber);
                    $receiver = User::where('account_number', $sanitizedNumber)
                        ->orWhere('savings_account_number', $sanitizedNumber)
                        ->first();
                }

                if ($receiver) {
                    $creditAmount = $transaction->amount;
                    $receiverWalletType = 'default';

                    if ($transaction->method != 'Zelle' && $receiver->savings_account_number == $sanitizedNumber) {
                        $receiver->increment('savings_balance', $creditAmount);
                        $receiverWalletType = 'primary_savings';
                    } else {
                        $receiver->increment('balance', $creditAmount);
                        $receiverWalletType = 'default';
                    }

                    // Create ReceiveMoney transaction record
                    $txn = new \App\Facades\Txn\Txn;
                    $txn->new(
                        $creditAmount,
                        0,
                        $creditAmount,
                        'system',
                        "Transfer received from {$transaction->user->full_name} (" . substr($transaction->user->account_number, -4) . ")",
                        TxnType::ReceiveMoney,
                        TxnStatus::Success,
                        $receiverWalletType == 'primary_savings' ? 'Primary Savings' : 'Checking',
                        $receiver->id,
                        $transaction->user_id,
                        'User',
                        $receiverWalletType
                    );

                    // Notify recipient of incoming transfer approval
                    if ($receiver->id !== $transaction->user_id) {
                        $memo = data_get($manual_data_arr, 'memo') ?? data_get($manual_data_arr, 'purpose') ?? $transaction->purpose;
                        if ($transaction->method == 'Zelle') {
                            try {
                                \App\Services\BrevoMailService::sendMailable($receiver->email, new IncomingZelleTransferMail(
                                    $receiver,
                                    $transaction->user,
                                    $transaction,
                                    'success',
                                    $memo,
                                    $receiverWalletType,
                                    $receiver->account_number
                                ));
                            } catch (\Throwable $e) {
                                Log::warning('Telegram recipient Zelle approval email warning: ' . $e->getMessage());
                            }
                        } else {
                            try {
                                \App\Services\BrevoMailService::sendMailable($receiver->email, new IncomingMemberTransferMail(
                                    $receiver,
                                    $transaction->user,
                                    $transaction,
                                    'success',
                                    $memo,
                                    $receiverWalletType,
                                    $sanitizedNumber
                                ));
                            } catch (\Throwable $e) {
                                Log::warning('Telegram recipient member transfer approval email warning: ' . $e->getMessage());
                            }
                        }
                    }
                }
            }

            // Fire rewards if applicable
            try {
                $this->rewardToUser($transaction->user_id, $transaction->id);
            } catch (\Throwable $e) {
                Log::warning("Telegram approval reward dispatch skipped: " . $e->getMessage());
            }

            // Send standard approval email & push notifications to member
            $this->sendMemberApprovalAlert($transaction);

            return [
                'success' => true,
                'message' => "Transaction {$transaction->tnx} has been successfully APPROVED!"
            ];
        });
    }

    /**
     * Reject a pending transaction and refund debited funds.
     *
     * @param Transaction $transaction
     * @param string|null $rejectionReason
     * @return array ['success' => bool, 'message' => string]
     */
    public function reject(Transaction $transaction, ?string $rejectionReason = null): array
    {
        if ($transaction->status !== TxnStatus::Pending && $transaction->status !== 'pending') {
            $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
            return [
                'success' => false,
                'message' => "Transaction {$transaction->tnx} is already {$statusStr}."
            ];
        }

        return DB::transaction(function () use ($transaction, $rejectionReason) {
            $transaction->refresh();
            if ($transaction->status !== TxnStatus::Pending && $transaction->status !== 'pending') {
                $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
                return [
                    'success' => false,
                    'message' => "Transaction {$transaction->tnx} was already processed ({$statusStr})."
                ];
            }

            $reason = !empty($rejectionReason) ? NotifyTrait::scrubText($rejectionReason) : 'Declined and refunded';
            $transaction->update([
                'status' => TxnStatus::Failed,
                'action_message' => $reason,
            ]);

            // Refund debited funds back to sender
            $refundAmount = $transaction->final_amount;
            $user = $transaction->user;

            if ($transaction->wallet_type == 'default') {
                $user?->increment('balance', $refundAmount);
            } elseif ($transaction->wallet_type == 'primary_savings') {
                $user?->increment('savings_balance', $refundAmount);
            } elseif ($transaction->wallet_type == 'ira') {
                $user?->increment('ira_balance', $refundAmount);
            } elseif ($transaction->wallet_type == 'heloc') {
                $user?->decrement('heloc_balance', $refundAmount);
            } else {
                $user_wallet = UserWallet::find($transaction->wallet_type);
                if ($user_wallet) {
                    $user_wallet->increment('balance', $refundAmount);
                }
            }

            // Send standard rejection email & push notifications to member
            $this->sendMemberRejectionAlert($transaction, $reason);

            return [
                'success' => true,
                'message' => "Transaction {$transaction->tnx} has been REJECTED and \${$refundAmount} refunded to member."
            ];
        });
    }

    /**
     * Dispatch approval notification to member (identical to Admin Portal).
     */
    protected function sendMemberApprovalAlert(Transaction $transaction): void
    {
        try {
            $user = $transaction->user;
            if (!$user) return;

            $inst = $user->institution ?? null;
            $isCustom = $inst && !$inst->is_default;
            $siteTitle = $inst ? $inst->name : (setting('site_title', 'global') ?? 'FrontField Credit Union');
            $siteUrl = $inst ? (method_exists($inst, 'baseUrl') ? $inst->baseUrl() : route('home')) : route('home');

            // Parse manual fields for beneficiary, destination bank, and memo
            $manualData = [];
            if (!empty($transaction->manual_field_data)) {
                $manualData = is_array($transaction->manual_field_data) 
                    ? $transaction->manual_field_data 
                    : (json_decode($transaction->manual_field_data, true) ?: []);
            }

            $fromAccountName = ($transaction->wallet_type === 'primary_savings') ? 'Primary Savings' : 'Checking Account';
            $fromAccountNum = ($transaction->wallet_type === 'primary_savings') ? ($user->savings_account_number ?? $user->account_number) : $user->account_number;
            $fromAccountDisplay = $fromAccountName . ' (***' . substr((string)$fromAccountNum, -4) . ')';

            $toAccountDisplay = data_get($manualData, 'account_number') 
                ?? data_get($manualData, 'recipient_account') 
                ?? data_get($manualData, 'beneficiary_account') 
                ?? data_get($manualData, 'account') 
                ?? ($transaction->receiver ? ($transaction->receiver->full_name . ' (***' . substr((string)$transaction->receiver->account_number, -4) . ')') : 'Designated Beneficiary');

            $destBank = data_get($manualData, 'bank_name') 
                ?? data_get($manualData, 'bank') 
                ?? data_get($manualData, 'receiving_bank') 
                ?? ($transaction->transfer_type == TransferType::OwnBankTransfer ? $siteTitle : 'Federal Reserve ACH / Wire Network');

            $routingNum = data_get($manualData, 'routing_number') 
                ?? data_get($manualData, 'aba_routing') 
                ?? data_get($manualData, 'swift_bic') 
                ?? 'N/A';

            $memoText = $transaction->purpose 
                ?? data_get($manualData, 'memo') 
                ?? data_get($manualData, 'purpose') 
                ?? $transaction->description 
                ?? 'Electronic Funds Transfer';

            $currency = setting('currency_symbol', '$') ?: '$';
            $amountFormatted = $currency . number_format((float) $transaction->amount, 2);
            $chargeFormatted = $currency . number_format((float) $transaction->charge, 2);
            $totalFormatted = $currency . number_format((float) $transaction->final_amount, 2);

            $shortcodes = [
                '[[full_name]]' => $user->full_name,
                '[[email]]' => $user->email,
                '[[charge]]' => $chargeFormatted,
                '[[amount]]' => $amountFormatted,
                '[[total_amount]]' => $totalFormatted,
                '[[status]]' => 'Completed / Approved',
                '[[date]]' => $transaction->created_at->format('M d, Y h:i A'),
                '[[site_title]]' => $siteTitle,
                '[[site_url]]' => $siteUrl,
                '[[tnx]]' => $transaction->tnx,
                '[[txn]]' => $transaction->tnx,
                '[[action_message]]' => $transaction->action_message ?? 'Approved',
                '[[from_account]]' => $fromAccountDisplay,
                '[[to_account]]' => $toAccountDisplay,
                '[[bank_name]]' => $destBank,
                '[[routing_number]]' => $routingNum,
                '[[memo]]' => $memoText,
                '[[check_amount]]' => $amountFormatted,
                '[[capture_date]]' => $transaction->created_at->format('M d, Y'),
            ];

            // 1. Zelle Transfer (Untouched as requested)
            if ($transaction->method == 'Zelle') {
                try {
                    \App\Services\BrevoMailService::sendMailable($user->email, new ZellePaymentApproved($user, $transaction));
                } catch (\Throwable $e) {
                    Log::warning('Telegram Zelle approval email warning: ' . $e->getMessage());
                }
            } 
            // 2. Wire Transfer
            elseif ($transaction->type == TxnType::WireTransfer || stripos((string)$transaction->method, 'wire') !== false) {
                $this->mailNotify($user->email, 'wire_transfer_approved', $shortcodes);
            } 
            // 3. Member to Member / Internal Transfer
            elseif ($transaction->transfer_type == TransferType::OwnBankTransfer) {
                $this->mailNotify($user->email, 'member_transfer_approved', $shortcodes);
            } 
            // 4. Remote Check Deposit
            elseif ($transaction->type == TxnType::ManualDeposit || stripos((string)$transaction->method, 'deposit') !== false) {
                $this->mailNotify($user->email, 'remote_deposit_approved', $shortcodes);
            } 
            // 5. External ACH / Standard Transfer
            else {
                $this->mailNotify($user->email, 'external_transfer_approved', $shortcodes);
            }

            $this->pushNotify('fund_transfer_user', $shortcodes, route('user.fund_transfer.transfer.log'), $user->id);
        } catch (\Throwable $e) {
            Log::warning("Telegram approval member email alert notice: " . $e->getMessage());
        }
    }

    /**
     * Dispatch rejection notification to member (identical to Admin Portal).
     */
    protected function sendMemberRejectionAlert(Transaction $transaction, string $reason): void
    {
        try {
            $user = $transaction->user;
            if (!$user) return;

            $inst = $user->institution ?? null;
            $isCustom = $inst && !$inst->is_default;
            $siteTitle = $inst ? $inst->name : (setting('site_title', 'global') ?? 'FrontField Credit Union');
            $siteUrl = $inst ? (method_exists($inst, 'baseUrl') ? $inst->baseUrl() : route('home')) : route('home');

            $shortcodes = [
                '[[full_name]]' => $user->full_name,
                '[[email]]' => $user->email,
                '[[charge]]' => $transaction->charge,
                '[[amount]]' => setting('currency_symbol', '$') . number_format($transaction->amount, 2),
                '[[total_amount]]' => setting('currency_symbol', '$') . number_format($transaction->final_amount, 2),
                '[[status]]' => 'Declined',
                '[[message]]' => $reason,
                '[[reason]]' => $reason,
                '[[action_message]]' => $reason,
                '[[date]]' => $transaction->created_at->format('M d, Y h:i A'),
                '[[site_title]]' => $siteTitle,
                '[[site_url]]' => $siteUrl,
                '[[tnx]]' => $transaction->tnx,
                '[[txn]]' => $transaction->tnx,
            ];

            if ($transaction->method == 'Zelle') {
                try {
                    \App\Services\BrevoMailService::sendMailable($user->email, new ZellePaymentRejected($user, $transaction, $reason));
                } catch (\Throwable $e) {
                    Log::warning('Telegram Zelle rejection email warning: ' . $e->getMessage());
                }
            } else {
                try {
                    $transferCategory = ($transaction->transfer_type == TransferType::OwnBankTransfer) ? 'member' : 'external';
                    \App\Services\BrevoMailService::sendMailable($user->email, new FundTransferRejectedUserMail(
                        $user,
                        $transaction,
                        $transferCategory,
                        $reason
                    ));
                } catch (\Throwable $e) {
                    Log::warning('Telegram FundTransferRejectedUserMail warning: ' . $e->getMessage());
                    $this->mailNotify($user->email, 'fund_transfer_reject_user', $shortcodes);
                }
            }

            $this->pushNotify('fund_transfer_reject_user', $shortcodes, route('user.fund_transfer.transfer.log'), $user->id);
        } catch (\Throwable $e) {
            Log::warning("Telegram rejection member email alert notice: " . $e->getMessage());
        }
    }

    public function revertToPending(Transaction $transaction, ?string $adminNote = null): array
    {
        $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
        if ($statusStr === 'pending') {
            return ['success' => false, 'message' => "Transaction {$transaction->tnx} is already pending."];
        }

        $transaction->update([
            'status' => TxnStatus::Pending,
            'action_message' => $adminNote ?: 'Reverted to pending by admin',
        ]);

        return ['success' => true, 'message' => "Transaction {$transaction->tnx} reverted to Pending."];
    }

    public function revertToFailed(Transaction $transaction, ?string $adminNote = null): array
    {
        $statusStr = is_object($transaction->status) ? $transaction->status->value : $transaction->status;
        if ($statusStr === 'failed') {
            return ['success' => false, 'message' => "Transaction {$transaction->tnx} is already failed."];
        }

        $transaction->update([
            'status' => TxnStatus::Failed,
            'action_message' => $adminNote ?: 'Reverted to failed by admin',
        ]);

        return ['success' => true, 'message' => "Transaction {$transaction->tnx} reverted to Failed."];
    }
}
