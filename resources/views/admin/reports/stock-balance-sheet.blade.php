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
        <button type="submit" formaction="{{ route('admin.reports.stock-balance-sheet.export.pdf') }}" formtarget="_blank" class="btn btn-danger mr-1">
            <i class="fas fa-file-pdf"></i> Print PDF
        </button>
        <button type="submit" formaction="{{ route('admin.reports.stock-balance-sheet.export.excel') }}" class="btn btn-success mr-1">Download Excel</button>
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
                            <th scope="col" class="col-tight">Item Code</th>
                            <th scope="col" class="col-description">Description</th>
                            <th scope="col" class="col-tight">Group</th>
                            <th scope="col" class="col-tight text-center">Current Stock</th>
                            <th scope="col" class="col-tight col-lorry text-center">Lorry Stock</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($previousGroup = null)
                        @forelse($rows as $row)
                            @if($previousGroup !== null && $row['group'] !== $previousGroup)
                                <tr class="group-separator-row" aria-hidden="true">
                                    <td>&nbsp;</td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                </tr>
                            @endif
                            @php($previousGroup = $row['group'])
                            <tr>
                                <td class="col-tight">{{ $row['code'] }}</td>
                                <td class="col-description">{{ $row['description'] }}</td>
                                <td class="col-tight">{{ $row['group'] }}</td>
                                <td class="col-tight text-center">{{ rtrim(rtrim(number_format($row['current_stock'], 4), '0'), '.') }}</td>
                                <td class="lorry-count-cell col-tight col-lorry text-center">
                                    <input type="text" inputmode="decimal" class="form-control form-control-sm text-center lorry-count-input d-print-none"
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
        table.stock-balance-table {
            width: 100%;
            border-color: #475569;
        }

        table.stock-balance-table th {
            background-color: #2b8ae2;
            color: #fff;
            white-space: nowrap;
            border-color: #475569;
        }

        .stock-balance-table th,
        .stock-balance-table td {
            vertical-align: middle;
            border-color: #475569;
            padding: 0.25rem 0.45rem;
        }

        .stock-balance-table .col-tight {
            width: 1%;
            white-space: nowrap;
        }

        .stock-balance-table .col-description {
            width: auto;
        }

        .stock-balance-table .lorry-count-cell {
            background-color: #fff4cc;
            min-width: 6rem;
        }

        .lorry-count-input {
            background-color: transparent;
            border-color: #d4ba70;
        }

        .stock-balance-table tr.group-separator-row td {
            height: 1.25rem;
            padding: 0;
            background-color: #fff;
        }

        @media print {
            @page { size: A4 portrait; margin: 7mm; }

            .main-header, .main-sidebar, .main-footer, .content-header,
            .content-wrapper .card-header, .content-wrapper .alert { display: none !important; }

            .content-wrapper { margin: 0 !important; background: #fff; }
            .content-wrapper .content, .content-wrapper .container-fluid, .content-wrapper .card-body { padding: 0 !important; }
            .content-wrapper .card { border: 0; box-shadow: none; }
            #stock-balance-sheet header { margin-bottom: 3mm !important; }
            #stock-balance-sheet header h2 { font-size: 13pt; margin-bottom: 1mm !important; }
            #stock-balance-sheet .table-responsive { overflow: visible; }
            .stock-balance-table {
                width: 100%;
                font-size: 9pt;
                line-height: 1.25;
                border-collapse: collapse;
            }
            .stock-balance-table th,
            .stock-balance-table td {
                padding: 1.5pt 4pt;
                border: 0.75pt solid #475569 !important;
            }
            .stock-balance-table thead { display: table-header-group; }
            .stock-balance-table tr { break-inside: avoid; }
            table.stock-balance-table th {
                background-color: #2b8ae2 !important;
                color: #fff !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .stock-balance-table .col-lorry { min-width: 24mm; }
            .stock-balance-table .lorry-count-cell { background: #fff !important; }
            .stock-balance-table tr.group-separator-row td { background: #fff !important; height: 11pt; padding: 0; }
        }
    </style>
@endpush
