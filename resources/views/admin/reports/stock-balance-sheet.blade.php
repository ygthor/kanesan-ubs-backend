@extends('layouts.admin')

@section('title', 'Stock Balance Sheet - Kanesan UBS Backend')
@section('page-title', 'Stock Balance Sheet')
@section('card-title', 'Stock Balance Sheet')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.reports.index') }}">Reports</a></li>
    <li class="breadcrumb-item active">Stock Balance Sheet</li>
@endsection

@section('admin-content')
    <form method="GET" action="{{ route('admin.reports.stock-balance-sheet') }}" class="mb-4 d-print-none">
        <div class="form-row">
            <div class="form-group col-sm-6 col-lg-4">
                <label for="agent_no">Agent No.</label>
                <select name="agent_no" id="agent_no" class="form-control" required>
                    <option value="">Select an agent</option>
                    @foreach($agents as $option)
                        <option value="{{ $option->username ?: $option->name }}" @selected($agent && $option->id === $agent->id)>
                            {{ $option->username ?: $option->name }}{{ $option->username && $option->name && $option->name !== $option->username ? ' - ' . $option->name : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-sm-6 col-lg-4">
                <label for="group">Item Group</label>
                <select name="group" id="group" class="form-control">
                    <option value="">All groups</option>
                    @foreach($groups as $option)
                        <option value="{{ $option }}" @selected($group === $option)>{{ $option }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary mr-1">View Report</button>
        <button type="submit" formaction="{{ route('admin.reports.stock-balance-sheet.export.excel') }}" class="btn btn-success mr-1">Download Excel</button>
        @if($agent && $rows->isNotEmpty())
            <button type="button" id="print-stock-balance" class="btn btn-outline-secondary">Print</button>
        @endif
    </form>

    @if(!$agent)
        <p class="text-muted mb-0">Select an agent to view the stock balance sheet.</p>
    @else
        <section id="stock-balance-sheet">
            <header class="mb-3">
                <h2 class="h4 mb-1">Stock Balance Sheet</h2>
                <div class="text-muted small">Agent No. <strong>{{ $agent->username ?: $agent->name }}</strong> · {{ $group !== '' ? $group : 'All item groups' }}</div>
            </header>

            <div class="table-responsive">
                <table class="table table-bordered table-sm stock-balance-table mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Item Code</th>
                            <th scope="col">Description</th>
                            <th scope="col">Group</th>
                            <th scope="col" class="text-right">Current Stock</th>
                            <th scope="col" class="text-right">Lorry Stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($previousGroup = null)
                        @forelse($rows as $row)
                            @if($previousGroup !== null && $row['group'] !== $previousGroup)
                                <tr class="group-separator-row" aria-hidden="true">
                                    <td colspan="5">&nbsp;</td>
                                </tr>
                            @endif
                            @php($previousGroup = $row['group'])
                            <tr>
                                <td class="text-nowrap">{{ $row['code'] }}</td>
                                <td>{{ $row['description'] }}</td>
                                <td>{{ $row['group'] }}</td>
                                <td class="text-right text-nowrap">{{ rtrim(rtrim(number_format($row['current_stock'], 4), '0'), '.') }}</td>
                                <td class="lorry-count-cell text-right">
                                    <input type="text" inputmode="decimal" class="form-control form-control-sm text-right lorry-count-input d-print-none"
                                           aria-label="Lorry stock for {{ $row['code'] }}" autocomplete="off">
                                    <span class="lorry-count-value d-none d-print-inline"></span>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-muted">No active items match this item group.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <footer class="text-muted small mt-2">Printed as at <span id="stock-balance-printed-at">{{ $printedAt }}</span></footer>
        </section>
    @endif
@endsection

@push('styles')
    <style>
        table.stock-balance-table th {
            background-color: #334155;
            color: #fff;
            white-space: nowrap;
        }

        .stock-balance-table th,
        .stock-balance-table td {
            vertical-align: middle;
        }

        .stock-balance-table .lorry-count-cell {
            background-color: #fff4cc;
            min-width: 7rem;
            width: 8rem;
        }

        .lorry-count-input {
            background-color: transparent;
            border-color: #d4ba70;
        }

        .stock-balance-table tr.group-separator-row td {
            height: 1.25rem;
            padding: 0;
            background-color: #f8fafc;
        }

        @media print {
            @page { size: A4 portrait; margin: 11mm; }

            .main-header, .main-sidebar, .main-footer, .content-header,
            .content-wrapper .card-header, .content-wrapper .alert { display: none !important; }

            .content-wrapper { margin: 0 !important; background: #fff; }
            .content-wrapper .content, .content-wrapper .container-fluid, .content-wrapper .card-body { padding: 0 !important; }
            .content-wrapper .card { border: 0; box-shadow: none; }
            #stock-balance-sheet .table-responsive { overflow: visible; }
            .stock-balance-table { font-size: 10pt; }
            .stock-balance-table thead { display: table-header-group; }
            .stock-balance-table tr { break-inside: avoid; }
            table.stock-balance-table th { background: #e2e8f0; color: #111; }
            .stock-balance-table .lorry-count-cell { background: #fff; min-width: 5rem; width: 5rem; }
            .stock-balance-table tr.group-separator-row td { background: #fff; height: 10pt; }
        }
    </style>
@endpush

@if($agent && $rows->isNotEmpty())
    @push('scripts')
        <script>
            const stockBalanceTable = document.querySelector('.stock-balance-table');
            document.getElementById('print-stock-balance').addEventListener('click', () => window.print());
            window.addEventListener('beforeprint', () => {
                stockBalanceTable.querySelectorAll('.lorry-count-cell').forEach(cell => {
                    cell.querySelector('.lorry-count-value').textContent = cell.querySelector('.lorry-count-input').value;
                });
                const timestamp = new Intl.DateTimeFormat('en-GB', {
                    dateStyle: 'short', timeStyle: 'medium', timeZone: 'Asia/Kuala_Lumpur', hourCycle: 'h23',
                }).format(new Date()).replace(',', '');
                document.getElementById('stock-balance-printed-at').textContent = `${timestamp} MYT`;
            });
        </script>
    @endpush
@endif
