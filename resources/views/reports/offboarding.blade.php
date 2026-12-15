@extends('reports.layout')

@section('title', 'Offboarding & Separation Report')
@section('report_title', 'Employee Separation & Offboarding Analytics Report')

@section('content')
    @if(!empty($summary))
    <div class="summary-box">
        <div class="summary-title">Offboarding Summary ({{ $year ?? date('Y') }})</div>
        <table class="summary-grid">
            <tr>
                <td class="summary-item">
                    <span class="label">Total Separations:</span>
                    <span class="value">{{ $summary['total'] ?? 0 }}</span>
                </td>
                <td class="summary-item">
                    <span class="label">Completed:</span>
                    <span class="value bg-emerald">{{ $summary['completed'] ?? 0 }}</span>
                </td>
                <td class="summary-item">
                    <span class="label">In Progress:</span>
                    <span class="value bg-sky">{{ $summary['in_progress'] ?? 0 }}</span>
                </td>
                <td class="summary-item">
                    <span class="label">Pending Approval:</span>
                    <span class="value">{{ $summary['pending_approval'] ?? 0 }}</span>
                </td>
                <td class="summary-item">
                    <span class="label">Exit Interviews:</span>
                    <span class="value">{{ $summary['exit_interviews'] ?? 0 }}</span>
                </td>
            </tr>
        </table>
    </div>
    @endif

    <table class="table">
        <thead>
            <tr>
                <th>Employee</th>
                <th>Branch / Dept</th>
                <th>Reason</th>
                <th>Last Working Day</th>
                <th>Clearance</th>
                <th>Exit Interview</th>
                <th class="text-right">Net Settlement ({{ $currencyCode }})</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse($requests as $req)
            <tr>
                <td>
                    <strong>{{ $req->employee?->name ?? 'Unknown' }}</strong><br>
                    <span style="color: #64748b; font-size: 8px;">{{ $req->employee?->employee_code ?? '-' }}</span>
                </td>
                <td>
                    {{ $req->employee?->company?->name ?? '-' }}<br>
                    <span style="color: #64748b; font-size: 8px;">{{ $req->employee?->department?->name ?? '-' }}</span>
                </td>
                <td>{{ ucfirst(str_replace('_', ' ', $req->separation_reason ?? '-')) }}</td>
                <td>{{ $req->proposed_last_working_day ? $req->proposed_last_working_day->format('d M Y') : '-' }}</td>
                <td>{{ $req->clearance_completed_at ? 'Done (' . $req->clearance_completed_at->format('d M Y') . ')' : 'Pending' }}</td>
                <td>{{ $req->exitInterview ? 'Completed' : 'Pending' }}</td>
                <td class="text-right">
                    {{ $req->net_settlement_amount !== null ? \App\Services\CurrencyService::format($req->net_settlement_amount, $req->employee?->company_id) : '-' }}
                </td>
                <td>
                    <span class="{{ $req->status === 'completed' ? 'bg-emerald' : ($req->status === 'cancelled' ? 'bg-rose' : 'bg-sky') }}">
                        {{ ucfirst(str_replace('_', ' ', $req->status ?? '-')) }}
                    </span>
                </td>
            </tr>
            @empty
            <tr>
                <td colspan="8" class="text-center" style="padding: 16px; color: #64748b;">
                    No offboarding records found matching the selected filters.
                </td>
            </tr>
            @endforelse
        </tbody>
    </table>
@endsection
