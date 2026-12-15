@extends('layouts.admin')

@section('title', 'DO Management - Kanesan UBS Backend')

@section('page-title', 'DO Management')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item active">DO Mgmt.</li>
@endsection

@section('card-title', 'Delivery Orders (DO)')

@section('card-tools')
    <a href="{{ route('admin.do.create') }}" class="btn btn-sm btn-primary">
        <i class="fas fa-plus"></i> Add DO
    </a>
@endsection

@section('admin-content')
    <!-- Filters -->
    <form method="GET" action="{{ route('admin.do.index') }}" class="mb-4">
        <div class="row">
            <div class="col-md-3">
                <div class="form-group">
                    <label>From Date</label>
                    <input type="date" name="from_date" class="form-control" value="{{ $fromDate ?? '' }}">
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    <label>To Date</label>
                    <input type="date" name="to_date" class="form-control" value="{{ $toDate ?? '' }}">
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    <label>Reference No</label>
                    <input type="text" name="reference_no" class="form-control" value="{{ $referenceNo ?? '' }}" placeholder="Search by reference number">
                </div>
            </div>
            <div class="col-md-3">
                <div class="form-group">
                    <label>Agent No</label>
                    <input type="text" name="agent_no" class="form-control" value="{{ $agentNo ?? '' }}" placeholder="Search by agent">
                </div>
            </div>
        </div>
        <div class="row">
            <div class="col-md-12">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-search"></i> Filter
                </button>
                <a href="{{ route('admin.do.index') }}" class="btn btn-secondary">
                    <i class="fas fa-redo"></i> Reset
                </a>
            </div>
        </div>
    </form>

    <!-- Results Table -->
    <div class="table-responsive">
        <table class="table table-sm table-striped table-bordered table-hover">
            <thead class="thead-dark">
                <tr>
                    @php
                        $sortable = function ($column, $title) use ($sort, $direction) {
                            $isCurrent = $sort === $column;
                            $nextDir = ($isCurrent && $direction === 'asc') ? 'desc' : 'asc';
                            $url = request()->fullUrlWithQuery(['sort' => $column, 'direction' => $nextDir]);
                            if ($isCurrent) {
                                $icon = $direction === 'asc'
                                    ? ' <i class="fas fa-sort-up"></i>'
                                    : ' <i class="fas fa-sort-down"></i>';
                            } else {
                                $icon = ' <i class="fas fa-sort text-muted" style="opacity: 0.5;"></i>';
                            }
                            return '<a href="' . e($url) . '" class="text-white text-decoration-none d-block">' . e($title) . $icon . '</a>';
                        };
                    @endphp
                    <th>{!! $sortable('reference_no', 'Reference No') !!}</th>
                    <th>{!! $sortable('order_date', 'Date') !!}</th>
                    <th>{!! $sortable('agent_no', 'Agent No') !!}</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td>{{ $order->reference_no }}</td>
                        <td>{{ $order->order_date ? \Carbon\Carbon::parse($order->order_date)->format('d/m/Y') : 'N/A' }}</td>
                        <td>{{ $order->agent_no ?? 'N/A' }}</td>
                        <td>
                            <a href="{{ route('admin.do.show', $order->id) }}" class="btn btn-sm btn-link p-0 text-info">
                                View
                            </a>
                            <span class="mx-1">|</span>
                            <a href="{{ route('admin.do.edit', $order->id) }}" class="btn btn-sm btn-link p-0 text-primary">
                                Edit
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-center">No DO records found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    <div class="d-flex justify-content-center mt-3">
        {{ $orders->links() }}
    </div>
@endsection
