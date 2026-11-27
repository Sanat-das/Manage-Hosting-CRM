<!doctype html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<title>{{ $appName }} — Daily Operations Report</title>
</head>
<body style="margin:0;padding:0;background:#f1f5f9;color:#0f172a;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;-webkit-text-size-adjust:100%;">
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;background:#f1f5f9;padding:32px 16px;">
<tr><td align="center">
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e8ecf1;box-shadow:0 2px 16px rgba(15,23,42,0.05);">

<!-- ── Header ─────────────────────────────────────────────────── -->
<tr><td style="padding:28px 40px;border-bottom:1px solid #eef2f7;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};margin-bottom:8px;">{{ $appName }}</div>
<div style="font-size:22px;font-weight:800;color:#0f172a;letter-spacing:-0.02em;line-height:1.25;">Daily Operations Report</div>
<div style="margin-top:10px;font-size:13px;color:#475569;">Period: {{ $periodStart }} to {{ $periodEnd }} &nbsp;·&nbsp; {{ $days }} day(s)</div>
<div style="margin-top:4px;font-size:12px;color:#94a3b8;">Generated {{ $generatedAt }}</div>
@if (($showFinancials ?? true) && $reportUrl !== '')
<div style="margin-top:12px;"><a href="{{ $reportUrl }}" style="color:{{ $primaryColor }};text-decoration:none;font-size:13px;font-weight:600;">View full reports &rarr;</a></div>
@endif
</td></tr>

<!-- ── Summary: revenue and growth ────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Summary</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;">
@if ($showFinancials ?? true)
<tr><td style="padding:9px 0;font-size:13px;color:#475569;width:55%;border-bottom:1px solid #f1f5f9;">Revenue collected</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $revenue['collected'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">{{ $revenue['delta'] }}</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Invoices settled</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $revenue['settledInvoices'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Average order value</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $revenue['averageOrderValue'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Refunds issued</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $revenue['refunds'] }}</td></tr>
@endif
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">New customers</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $growth['newCustomers'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">{{ $growth['newCustomersDelta'] }}</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">New orders</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $growth['newOrders'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">{{ $growth['newOrdersDelta'] }}</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;">New tickets</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;">{{ $growth['newTickets'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">{{ $growth['newTicketsDelta'] }}</span></td></tr>
</table>
</td></tr>

<!-- ── Renewals ───────────────────────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Renewals</div>
@if ($renewals['hostingUpcomingCount'] + $renewals['domainUpcomingCount'] + $renewals['hostingOverdueCount'] + $renewals['domainOverdueCount'] === 0)
<p style="margin:12px 0 0;font-size:13px;color:#94a3b8;">No items — no renewals due in the next {{ $renewals['upcomingWindowDays'] }} days and none overdue.</p>
@else
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;">
<tr><td style="padding:9px 0;font-size:13px;color:#475569;width:55%;border-bottom:1px solid #f1f5f9;">Hosting renewing in {{ $renewals['upcomingWindowDays'] }} days</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $renewals['hostingUpcomingCount'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Domains renewing in {{ $renewals['upcomingWindowDays'] }} days</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $renewals['domainUpcomingCount'] }}</td></tr>
@if ($showFinancials ?? true)
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Projected renewal value</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $renewals['projectedValue'] }}</td></tr>
@endif
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Overdue hosting</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $renewals['hostingOverdueCount'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;">Overdue domains</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;">{{ $renewals['domainOverdueCount'] }}</td></tr>
</table>
@endif
</td></tr>

@if ($showFinancials ?? true)
<!-- ── Billing ────────────────────────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Billing</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;">
<tr><td style="padding:9px 0;font-size:13px;color:#475569;width:55%;border-bottom:1px solid #f1f5f9;">Outstanding</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $billing['outstanding'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Current</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $billing['current'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Overdue</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#dc2626;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $billing['overdue'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">({{ $billing['overdueCount'] }} invoices)</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;">Oldest overdue</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;">{{ $billing['oldestOverdueDays'] }} day(s)</td></tr>
</table>
</td></tr>
@endif

<!-- ── Tasks: cron health ─────────────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Tasks (cron health)</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;">
<tr><td style="padding:9px 0;font-size:13px;color:#475569;width:55%;border-bottom:1px solid #f1f5f9;">Enabled tasks</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $cronHealth['enabledCount'] }}</td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;">Failed runs (24h)</td><td style="padding:9px 0;font-size:14px;font-weight:700;text-align:right;color:{{ $cronHealth['hasFailures'] ? '#dc2626' : '#166534' }};">{{ $cronHealth['failedCount24h'] }}</td></tr>
</table>
<div style="margin-top:12px;font-size:12px;font-weight:600;color:{{ $cronHealth['hasFailures'] ? '#dc2626' : '#166534' }};">{{ $cronHealth['hasFailures'] ? 'Failures detected in the last 24 hours.' : 'No failures in the last 24 hours.' }}</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin-top:10px;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;">
@forelse ($cronHealth['lastRuns'] as $run)
<tr style="background:#f8fafc;"><td style="padding:10px 14px;font-size:12px;font-weight:700;color:#334155;border-bottom:1px solid #e2e8f0;">{{ $run['description'] }}</td><td style="padding:10px 14px;font-size:12px;font-weight:700;text-align:right;color:{{ $run['status'] === 'failed' ? '#dc2626' : '#475569' }};border-bottom:1px solid #e2e8f0;">{{ strtoupper($run['status']) }}</td></tr>
<tr><td style="padding:8px 14px;font-size:11px;color:#94a3b8;border-bottom:1px solid #f1f5f9;">{{ $run['key'] }}</td><td style="padding:8px 14px;font-size:11px;color:#94a3b8;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $run['startedAt'] }}</td></tr>
@empty
<tr><td style="padding:14px;font-size:13px;color:#94a3b8;text-align:center;">No items — no task runs recorded yet.</td></tr>
@endforelse
</table>
</td></tr>

<!-- ── Tickets ────────────────────────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Tickets</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;">
<tr><td style="padding:9px 0;font-size:13px;color:#475569;width:55%;border-bottom:1px solid #f1f5f9;">Open tickets</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $support['open'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">(urgent {{ $support['urgent'] }})</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;border-bottom:1px solid #f1f5f9;">Unassigned</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $support['unassigned'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">(urgent {{ $support['unassignedUrgent'] }}, oldest {{ $support['oldestUnassignedDays'] }} day(s))</span></td></tr>
<tr><td style="padding:9px 0;font-size:13px;color:#475569;">Awaiting reply</td><td style="padding:9px 0;font-size:14px;font-weight:700;color:#0f172a;text-align:right;">{{ $support['awaitingReply'] }} <span style="font-size:11px;font-weight:600;color:#64748b;">(urgent {{ $support['awaitingReplyUrgent'] }})</span></td></tr>
</table>
</td></tr>

@if ($showFinancials ?? true)
<!-- ── Daily revenue ──────────────────────────────────────────── -->
<tr><td style="padding:26px 40px 0;">
<div style="font-size:11px;font-weight:700;letter-spacing:0.14em;text-transform:uppercase;color:{{ $primaryColor }};border-bottom:1px solid #eef2f7;padding-bottom:10px;margin-bottom:6px;">Daily revenue</div>
<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;">
@forelse ($dailyRevenue as $day)
<tr @if ($loop->odd) style="background:#f8fafc;" @endif><td style="padding:8px 14px;font-size:12px;color:#334155;border-bottom:1px solid #f1f5f9;">{{ $day['date'] }}</td><td style="padding:8px 14px;font-size:12px;font-weight:700;color:#0f172a;text-align:right;border-bottom:1px solid #f1f5f9;">{{ $day['amount'] }}</td></tr>
@empty
<tr><td style="padding:14px;font-size:13px;color:#94a3b8;text-align:center;">No items — no revenue collected in this period.</td></tr>
@endforelse
<tr style="background:#f1f5f9;"><td style="padding:12px 14px;font-size:13px;font-weight:800;color:#0f172a;">Total</td><td style="padding:12px 14px;font-size:14px;font-weight:900;color:#0f172a;text-align:right;">{{ $revenue['collected'] }}</td></tr>
</table>
</td></tr>
@endif

<!-- ── Footer ─────────────────────────────────────────────────── -->
<tr><td style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:24px 40px;margin-top:26px;">
<div style="font-size:12px;color:#64748b;line-height:1.6;">Generated automatically for {{ $appName }} on {{ $generatedAt }}.</div>
@if (($showFinancials ?? true) && $reportUrl !== '')
<div style="margin-top:8px;font-size:12px;"><a href="{{ $reportUrl }}" style="color:{{ $primaryColor }};text-decoration:none;font-weight:600;">View full reports &rarr;</a></div>
@endif
</td></tr>

</table>
</td></tr>
</table>
</body>
</html>
