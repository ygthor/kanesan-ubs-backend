@extends('layouts.admin')

@section('title', 'Stock Request #' . $stockRequest->id . ' - Kanesan UBS Backend')

@section('page-title', 'Stock Request #' . $stockRequest->id)

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.stock-requests.index') }}">Stock Requests</a></li>
    <li class="breadcrumb-item active">#{{ $stockRequest->id }}</li>
@endsection

@section('card-title', 'Stock Request #' . $stockRequest->id)

@section('card-tools')
    <a href="{{ route('admin.stock-requests.export.pdf', $stockRequest->id) }}" target="_blank" class="btn btn-danger btn-sm mr-2">
        <i class="fas fa-file-pdf"></i> Print PDF
    </a>
    <a href="{{ route('admin.stock-requests.index') }}" class="btn btn-secondary btn-sm">
        <i class="fas fa-arrow-left"></i> Back
    </a>
@endsection

@section('admin-content')
    @php
        $formatQty = function ($qty) {
            $v = (float) $qty;
            if (abs($v - round($v)) < 0.00001) {
                return (string) (int) round($v);
            }
            return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        };
    @endphp

    {{-- Request Summary --}}
    <div class="row mb-3">
        <div class="col-md-6">
            <table class="table table-sm table-borderless">
                <tr>
                    <th style="width:140px">Agent</th>
                    <td>{{ $stockRequest->user?->name ?? $stockRequest->user?->username ?? 'Unknown' }}</td>
                </tr>
                <tr>
                    <th>Submitted</th>
                    <td>{{ $stockRequest->created_at?->format('d M Y H:i') ?? 'N/A' }}</td>
                </tr>
                <tr>
                    <th>Status</th>
                    <td>
                        @if($stockRequest->status === 'pending')
                            <span class="badge badge-warning">Pending</span>
                        @elseif($stockRequest->status === 'approved')
                            <span class="badge badge-success">Approved</span>
                        @else
                            <span class="badge badge-danger">Rejected</span>
                        @endif
                    </td>
                </tr>
                <tr>
                    <th>Items</th>
                    <td>{{ $stockRequest->items->count() }} item(s)</td>
                </tr>
                @if($stockRequest->notes)
                <tr>
                    <th>Agent Notes</th>
                    <td>{{ $stockRequest->notes }}</td>
                </tr>
                @endif
                @if($stockRequest->admin_notes)
                <tr>
                    <th>Admin Notes</th>
                    <td>{{ $stockRequest->admin_notes }}</td>
                </tr>
                @endif
                @if($stockRequest->approved_at)
                <tr>
                    <th>{{ ucfirst($stockRequest->status) }} At</th>
                    <td>
                        {{ $stockRequest->approved_at->format('d M Y H:i') }}
                        @if($stockRequest->approvedBy)
                            by {{ $stockRequest->approvedBy->name ?? $stockRequest->approvedBy->username }}
                        @endif
                    </td>
                </tr>
                @endif
            </table>
        </div>
    </div>

    {{-- Items Table (read-only if already processed) --}}
    @if($stockRequest->status === 'pending')
        <form method="POST" action="{{ route('admin.stock-requests.approve', $stockRequest->id) }}">
            @csrf
            <h6 class="font-weight-bold mb-2">Requested Items</h6>
            <div class="table-responsive mb-3">
                <table class="table table-sm table-bordered">
                    <thead class="thead-light">
                        <tr>
                            <th style="width:60px" class="text-center">No.</th>
                            <th>Item Code</th>
                            <th>Description</th>
                            <th style="width:90px" class="text-center">Sub</th>
                            <th>Unit</th>
                            <th style="width:130px" class="text-right">Requested Qty</th>
                            <th style="width:150px" class="text-right">Approved Qty <small class="text-muted">(editable)</small></th>
                        </tr>
                    </thead>
                    <tbody>
                        @php
                            $itemIndex = 0;
                            $rowNo = 1;
                            $grandRequested = 0.0;
                            $grandApproved = 0.0;
                        @endphp
                        @foreach($groupedItems as $groupName => $items)
                            <tr>
                                <td colspan="7" class="bg-light font-weight-bold">Group :{{ $groupName }}</td>
                            </tr>
                            @foreach($items as $item)
                                @php
                                    $requestedQty = (float) $item->requested_qty;
                                    $approvedQty = $item->approved_qty !== null ? (float) $item->approved_qty : $requestedQty;
                                    $grandRequested += $requestedQty;
                                    $grandApproved += $approvedQty;
                                @endphp
                                <tr>
                                    <input type="hidden" name="items[{{ $itemIndex }}][id]" value="{{ $item->id }}">
                                    <td class="text-center">{{ $rowNo }}</td>
                                    <td>{{ $item->item_no }}</td>
                                    <td>{{ $item->description ?? '-' }}</td>
                                    <td></td>
                                    <td>{{ $item->unit ?? '-' }}</td>
                                    <td class="text-right font-weight-bold" style="font-size: 1.05rem;">{{ $formatQty($item->requested_qty) }}</td>
                                    <td class="text-right">
                                        <input type="number"
                                               name="items[{{ $itemIndex }}][approved_qty]"
                                               class="form-control form-control-sm text-right"
                                               value="{{ number_format($approvedQty, 1, '.', '') }}"
                                               min="0"
                                               step="0.1"
                                               required>
                                    </td>
                                </tr>
                                @include('admin.stock-requests.partials.item-quantity-notes')
                                @php
                                    $itemIndex++;
                                    $rowNo++;
                                @endphp
                            @endforeach
                        @endforeach
                        {{-- <tr class="font-weight-bold text-dark" style="background-color:#e9ecef;">
                            <td colspan="3" class="text-right">Grand Total</td>
                            <td class="text-right">{{ $formatQty($grandRequested) }}</td>
                            <td class="text-right">{{ $formatQty($grandApproved) }}</td>
                        </tr> --}}
                    </tbody>
                </table>
            </div>

            <div class="form-group">
                <label class="font-weight-bold small">Admin Notes (optional)</label>
                <textarea name="admin_notes" class="form-control" rows="2" maxlength="500"
                          placeholder="Optional notes to the agent...">{{ old('admin_notes') }}</textarea>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-success mr-2">
                    <i class="fas fa-check"></i> Approve Request
                </button>
            </div>
        </form>

        <form method="POST" action="{{ route('admin.stock-requests.reject', $stockRequest->id) }}" class="mt-2">
            @csrf
            <div class="form-group">
                <label class="font-weight-bold small">Rejection Reason (optional)</label>
                <textarea name="admin_notes" class="form-control" rows="2" maxlength="500"
                          placeholder="Reason for rejection..."></textarea>
            </div>
            <button type="submit" class="btn btn-danger"
                    onclick="return confirm('Reject this stock request?')">
                <i class="fas fa-times"></i> Reject Request
            </button>
        </form>

    @else
        {{-- Read-only view for already-processed requests --}}
        <h6 class="font-weight-bold mb-2">Requested Items</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered">
                <thead class="thead-light">
                    <tr>
                        <th style="width:60px" class="text-center">No.</th>
                        <th>Item Code</th>
                        <th>Description</th>
                        <th style="width:90px" class="text-center">Sub</th>
                        <th>Unit</th>
                        <th class="text-right">Requested Qty</th>
                        <th class="text-right">Approved Qty</th>
                    </tr>
                </thead>
                <tbody>
                    @php
                        $rowNo = 1;
                        $grandRequested = 0.0;
                        $grandApproved = 0.0;
                    @endphp
                    @foreach($groupedItems as $groupName => $items)
                        <tr>
                            <td colspan="7" class="bg-light font-weight-bold">Group :{{ $groupName }}</td>
                        </tr>
                        @foreach($items as $item)
                            @php
                                $requestedQty = (float) $item->requested_qty;
                                $approvedQty = $item->approved_qty !== null ? (float) $item->approved_qty : 0.0;
                                $grandRequested += $requestedQty;
                                $grandApproved += $approvedQty;
                            @endphp
                            <tr>
                                <td class="text-center">{{ $rowNo }}</td>
                                <td>{{ $item->item_no }}</td>
                                <td>{{ $item->description ?? '-' }}</td>
                                <td></td>
                                <td>{{ $item->unit ?? '-' }}</td>
                                <td class="text-right font-weight-bold" style="font-size: 1.05rem;">{{ $formatQty($item->requested_qty) }}</td>
                                <td class="text-right">
                                    @if($item->approved_qty !== null)
                                        {{ $formatQty($item->approved_qty) }}
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            </tr>
                            @include('admin.stock-requests.partials.item-quantity-notes')
                            @php $rowNo++; @endphp
                        @endforeach
                    @endforeach
                    {{-- <tr class="font-weight-bold text-dark" style="background-color:#e9ecef;">
                        <td colspan="3" class="text-right">Grand Total</td>
                        <td class="text-right">{{ $formatQty($grandRequested) }}</td>
                        <td class="text-right">{{ $formatQty($grandApproved) }}</td>
                    </tr> --}}
                </tbody>
            </table>
        </div>
    @endif
@endsection
