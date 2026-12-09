<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Auto Withdrawal Report</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
        h2 { margin: 0 0 6px; font-size: 16px; }
        .meta { margin-bottom: 12px; }
        .meta span { margin-right: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ccc; padding: 5px 6px; text-align: left; vertical-align: top; }
        th { background: #f3f3f3; }
        .num { text-align: right; }
        .totals { margin-top: 12px; font-weight: bold; }
    </style>
</head>
<body>
    <h2>Auto Withdrawal — {{ $incomeTypeLabel }}</h2>
    <div class="meta">
        @if($from || $to)
            <span>Income Period:
                {{ $from ?: '…' }} to {{ $to ?: '…' }}
            </span>
        @endif
        <span>Generated: {{ now()->format('d-m-Y H:i') }}</span>
        <span>Rows: {{ count($rows) }}</span>
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>User</th>
                @if($showPeriod)
                    <th class="num">Period Income</th>
                @endif
                <th class="num">Withdrawal</th>
                <th class="num">Charge</th>
                <th class="num">Payable</th>
                <th>Method</th>
                <th>Account</th>
                <th>Date</th>
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row['user'] }}</td>
                    @if($showPeriod)
                        <td class="num">{{ $currency }} {{ number_format($row['period_income'] ?? 0, 2) }}</td>
                    @endif
                    <td class="num">{{ $currency }} {{ number_format($row['amount'], 2) }}</td>
                    <td class="num">{{ number_format($row['charge'], 2) }}</td>
                    <td class="num">{{ $currency }} {{ number_format($row['payable'], 2) }}</td>
                    <td>{{ $row['method'] }}</td>
                    <td>{{ $row['account'] }}</td>
                    <td>{{ $row['date'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $showPeriod ? 9 : 8 }}">No pending withdrawals for this filter.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="totals">
        @if($showPeriod)
            Total Period Income: {{ $currency }} {{ number_format($totalPeriod, 2) }} &nbsp;|&nbsp;
        @endif
        Total Payable: {{ $currency }} {{ number_format($totalPayable, 2) }}
    </div>
</body>
</html>
