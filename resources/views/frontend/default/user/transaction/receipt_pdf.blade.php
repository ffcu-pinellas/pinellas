<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Transaction Receipt - {{ $siteTitle }}</title>
    @php
        $isZelle = str_contains(strtolower((string) $transaction->description . ' ' . (string) $transaction->method), 'zelle');
        $accentColor = $isZelle ? '#6d1ed4' : ($primaryColor ?? '#00549b');
        $statusVal = is_object($transaction->status) ? $transaction->status->value : (string) $transaction->status;
        $statusLabel = match($statusVal) {
            'success' => 'Completed',
            'pending' => 'Pending',
            'failed'  => 'Cancelled / Returned',
            default   => ucfirst($statusVal),
        };
        $manualData = is_array($transaction->manual_field_data)
            ? $transaction->manual_field_data
            : (json_decode((string) $transaction->manual_field_data, true) ?: []);
        $currency = setting('currency_symbol', 'global') ?? '$';
        $totalAmount = (float) $transaction->final_amount > 0 ? (float) $transaction->final_amount : ((float) $transaction->amount + (float) $transaction->charge);
    @endphp
    <style>
        @page {
            margin: 36pt 40pt;
            size: letter;
        }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #1e293b;
            margin: 0;
            padding: 0;
            line-height: 1.45;
            background: #ffffff;
            font-size: 10pt;
        }
        .top-bar {
            height: 5pt;
            background: {{ $accentColor }};
            margin-bottom: 18pt;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18pt;
            padding-bottom: 14pt;
            border-bottom: 1pt solid #e2e8f0;
        }
        .logo {
            height: 36pt;
            max-width: 190pt;
        }
        .zelle-badge-img {
            height: 20pt;
            vertical-align: middle;
        }
        .meta-right {
            text-align: right;
            vertical-align: top;
        }
        .doc-tag {
            font-size: 8.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: {{ $accentColor }};
            margin-bottom: 3pt;
        }
        .doc-ref {
            font-family: monospace;
            font-size: 9.5pt;
            color: #0f172a;
            font-weight: bold;
        }
        .title-block {
            margin-bottom: 16pt;
        }
        .receipt-title {
            font-size: 18pt;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 3pt 0;
        }
        .receipt-subtitle {
            font-size: 9.5pt;
            color: #64748b;
        }
        .amount-card {
            background: #f8fafc;
            border: 1pt solid #e2e8f0;
            border-left: 4pt solid {{ $accentColor }};
            border-radius: 6pt;
            padding: 16pt 18pt;
            margin-bottom: 20pt;
        }
        .amount-table {
            width: 100%;
            border-collapse: collapse;
        }
        .amount-label {
            font-size: 8.5pt;
            color: #64748b;
            text-transform: uppercase;
            font-weight: bold;
            letter-spacing: 0.07em;
            margin-bottom: 4pt;
        }
        .amount-value {
            font-size: 26pt;
            font-weight: bold;
            color: #0f172a;
            margin: 0;
        }
        .status-pill {
            display: inline-block;
            padding: 4pt 10pt;
            border-radius: 999pt;
            font-size: 8.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
        .status-success { background: #dcfce7; color: #166534; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-failed  { background: #fee2e2; color: #991b1b; }
        .section-heading {
            font-size: 8.5pt;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #64748b;
            margin-bottom: 6pt;
        }
        .details-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 22pt;
            table-layout: fixed;
            border: 1pt solid #e2e8f0;
        }
        .details-table td {
            padding: 9pt 12pt;
            border-bottom: 0.75pt solid #f1f5f9;
        }
        .details-table tr:last-child td {
            border-bottom: none;
        }
        .label {
            width: 38%;
            font-size: 9.5pt;
            color: #475569;
            font-weight: bold;
            background: #f8fafc;
            vertical-align: top;
        }
        .value {
            width: 62%;
            font-size: 10pt;
            color: #0f172a;
            font-weight: bold;
            text-align: right;
            word-wrap: break-word;
        }
        .advisory {
            background: #f8fafc;
            border: 0.75pt solid #e2e8f0;
            padding: 10pt 12pt;
            border-radius: 4pt;
            font-size: 8.5pt;
            color: #475569;
            line-height: 1.45;
            margin-bottom: 18pt;
        }
        .zelle-disclaimer {
            margin-top: 8pt;
            margin-bottom: 12pt;
            font-size: 8pt;
            color: #64748b;
            text-align: center;
        }
        .footer {
            margin-top: 22pt;
            padding-top: 12pt;
            border-top: 1pt solid #cbd5e1;
            text-align: center;
        }
        .footer-text {
            font-size: 8.5pt;
            color: #64748b;
            line-height: 1.5;
        }
    </style>
</head>
<body>
    <div class="top-bar"></div>

    <table class="header-table">
        <tr>
            <td style="vertical-align: middle;">
                @if(isset($logoBase64))
                    <img src="{{ $logoBase64 }}" class="logo" alt="{{ $siteTitle }}">
                @else
                    <div style="font-size: 18pt; font-weight: bold; color: {{ $accentColor }};">{{ strtoupper($siteTitle) }}</div>
                @endif
                @if($isZelle && !empty($zelleLogoBase64))
                    &nbsp;&nbsp;<span style="color:#cbd5e1;font-size:14pt;">|</span>&nbsp;&nbsp;
                    <img src="{{ $zelleLogoBase64 }}" class="zelle-badge-img" alt="Zelle">
                @endif
            </td>
            <td class="meta-right">
                <div class="doc-tag">{{ $isZelle ? 'Zelle® Payment Confirmation' : 'Official Transaction Receipt' }}</div>
                <div class="doc-ref">REF # {{ $transaction->tnx }}</div>
                <div style="font-size: 8.5pt; color: #64748b; margin-top: 2pt;">{{ $transaction->created_at->format('M d, Y \a\t g:i A') }}</div>
            </td>
        </tr>
    </table>

    <div class="title-block">
        <h1 class="receipt-title">{{ $isZelle ? 'Zelle® Payment Details' : 'Transaction Confirmation' }}</h1>
        <div class="receipt-subtitle">Issued for account holder <strong>{{ strtoupper($user->full_name) }}</strong> &bull; {{ $siteTitle }}</div>
    </div>

    <div class="amount-card">
        <table class="amount-table">
            <tr>
                <td style="vertical-align: middle;">
                    <div class="amount-label">{{ $isZelle ? 'Payment Amount' : 'Transaction Amount' }}</div>
                    <div class="amount-value">{{ $currency }}{{ number_format($transaction->amount, 2) }}</div>
                </td>
                <td style="text-align: right; vertical-align: middle;">
                    <span class="status-pill status-{{ $statusVal }}">{{ $statusLabel }}</span>
                </td>
            </tr>
        </table>
    </div>

    <div class="section-heading">Transaction Summary</div>
    <table class="details-table">
        <tr>
            <td class="label">Status</td>
            <td class="value">{{ $statusLabel }}@if($isZelle) (Zelle® payment)@endif</td>
        </tr>
        <tr>
            <td class="label">Confirmation #</td>
            <td class="value" style="font-family: monospace;">{{ $transaction->tnx }}</td>
        </tr>
        <tr>
            <td class="label">Date &amp; Time</td>
            <td class="value">{{ $transaction->created_at->format('M d, Y • g:i A') }}</td>
        </tr>
        <tr>
            <td class="label">Description</td>
            <td class="value">{{ $transaction->description }}</td>
        </tr>
        <tr>
            <td class="label">Funding / Account</td>
            <td class="value">
                @if($transaction->wallet_type == 'primary_savings' || $transaction->wallet_type == 'savings')
                    {{ $user->getAccountDisplayName('savings') }} (...{{ substr($user->savings_account_number ?? $user->account_number, -4) }})
                @elseif($transaction->wallet_type == 'ira')
                    {{ $user->getAccountDisplayName('ira') }} (...{{ substr($user->ira_account_number ?? $user->account_number, -4) }})
                @elseif($transaction->wallet_type == 'heloc')
                    {{ $user->getAccountDisplayName('heloc') }} (...{{ substr($user->heloc_account_number ?? $user->account_number, -4) }})
                @elseif($transaction->wallet_type == 'cc')
                    {{ $user->getAccountDisplayName('cc') }} (...{{ substr($user->cc_account_number ?? $user->account_number, -4) }})
                @elseif($transaction->wallet_type == 'loan')
                    {{ $user->getAccountDisplayName('loan') }} (...{{ substr($user->loan_account_number ?? $user->account_number, -4) }})
                @else
                    {{ $user->getAccountDisplayName('checking') }} (...{{ substr($user->account_number, -4) }})
                @endif
            </td>
        </tr>
        @if(!empty($manualData['account_name']) || !empty($manualData['zelle_contact']))
        <tr>
            <td class="label">Recipient / Counterparty</td>
            <td class="value">
                {{ $manualData['account_name'] ?? '' }}
                @if(!empty($manualData['zelle_contact']))
                    ({{ $manualData['zelle_contact'] }})
                @elseif(!empty($manualData['account_number']))
                    (...{{ substr(preg_replace('/\D/', '', (string) $manualData['account_number']), -4) ?: $manualData['account_number'] }})
                @endif
            </td>
        </tr>
        @endif
        @if(!empty($manualData['bank_name']))
        <tr>
            <td class="label">Receiving Financial Institution</td>
            <td class="value">{{ $manualData['bank_name'] }}</td>
        </tr>
        @endif
        @if(!empty($manualData['routing_number']))
        <tr>
            <td class="label">ABA Routing Number</td>
            <td class="value" style="font-family: monospace;">{{ $manualData['routing_number'] }}</td>
        </tr>
        @endif
        @if(!empty($transaction->action_message))
        <tr>
            <td class="label">Memo / Notice</td>
            <td class="value" style="font-weight: normal;">{{ $transaction->action_message }}</td>
        </tr>
        @endif
        <tr>
            <td class="label">Fee</td>
            <td class="value">{{ $currency }}{{ number_format((float) $transaction->charge, 2) }}</td>
        </tr>
        <tr>
            <td class="label">Total Amount</td>
            <td class="value" style="color: {{ $accentColor }};">{{ $currency }}{{ number_format($totalAmount, 2) }}</td>
        </tr>
    </table>

    @if($statusVal === 'pending')
    <div class="advisory">
        <strong>Security &amp; Clearing Notice:</strong> This item is currently marked as <strong>Pending</strong> while undergoing standard institution processing and verification. Please allow standard clearing timeframes before final settlement is posted.
    </div>
    @endif

    @if($isZelle)
        <div class="zelle-disclaimer">
            Zelle® and the Zelle® related marks are wholly owned by Early Warning Services, LLC and are used herein under license.
        </div>
    @endif

    <div class="footer">
        <div class="footer-text">
            <strong>{{ $siteTitle }}</strong> &bull; {{ $contactAddress ?? 'Corporate Offices' }} &bull; {{ $contactCityStateZip ?? '' }}@if(!empty($supportPhone)) &bull; {{ $supportPhone }}@endif<br>
            @if(!empty($routingNumber))Routing #{{ $routingNumber }} &bull; @endif{{ $regulatorBadge ?? 'Equal Housing Lender.' }} &copy; {{ date('Y') }} All Rights Reserved.
        </div>
    </div>
</body>
</html>
