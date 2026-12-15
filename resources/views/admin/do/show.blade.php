@extends('layouts.admin')

@section('title', 'DO Details - Kanesan UBS Backend')

@section('page-title', 'DO Details')

@section('breadcrumbs')
    <li class="breadcrumb-item"><a href="/dashboard">Home</a></li>
    <li class="breadcrumb-item"><a href="{{ route('admin.do.index') }}">DO Mgmt.</a></li>
    <li class="breadcrumb-item active">{{ $order->reference_no }}</li>
@endsection

@section('card-title', 'DO Details - ' . $order->reference_no)

@section('admin-content')
    <div class="row">
        <!-- DO Information -->
        <div class="col-md-12">
            <div class="card mb-4">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0"><i class="fas fa-truck"></i> DO Information</h5>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm">
                            <tbody>
                                <tr>
                                    <td style="width: 30%; font-weight: 600; background-color: #f8f9fa;">Reference No</td>
                                    <td><strong>{{ $order->reference_no }}</strong></td>
                                </tr>
                                <tr>
                                    <td style="font-weight: 600; background-color: #f8f9fa;">Type</td>
                                    <td><span class="badge badge-info">{{ $order->type }}</span></td>
                                </tr>
                                <tr>
                                    <td style="font-weight: 600; background-color: #f8f9fa;">Date</td>
                                    <td>{{ $order->order_date ? \Carbon\Carbon::parse($order->order_date)->format('d/m/Y H:i:s') : 'N/A' }}</td>
                                </tr>
                                <tr>
                                    <td style="font-weight: 600; background-color: #f8f9fa;">Agent No</td>
                                    <td>{{ $order->agent_no ?? 'N/A' }}</td>
                                </tr>
                                @if($order->remarks)
                                    <tr>
                                        <td style="font-weight: 600; background-color: #f8f9fa;">Remarks</td>
                                        <td>{{ $order->remarks }}</td>
                                    </tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- DO Items -->
        <div class="col-md-12">
            <div class="card mb-4">
                <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="fas fa-list"></i> DO Items ({{ $order->items->count() }})</h5>
                    <button type="button" id="openAddItemModalBtn" class="btn btn-sm btn-light text-success font-weight-bold">
                        <i class="fas fa-plus"></i> Add Item
                    </button>
                </div>
                <div class="card-body">
                    @if($order->items && $order->items->count() > 0)
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm table-hover">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width: 40px;" class="text-center">
                                            <input type="checkbox" id="selectAllItems" title="Select All">
                                        </th>
                                        <th>#</th>
                                        <th>Product No</th>
                                        <th>Product Name</th>
                                        <th>Unit</th>
                                        <th class="text-right">Quantity</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($order->items as $index => $item)
                                        @php
                                            $displayProductName = $item->product_name ?: ($item->description ?: ($item->item->DESP ?? 'N/A'));
                                        @endphp
                                        <tr>
                                            <td class="text-center">
                                                <input type="checkbox"
                                                    class="item-checkbox"
                                                    value="{{ $item->id }}"
                                                    data-product-no="{{ $item->product_no ?? 'N/A' }}"
                                                    data-product-name="{{ $displayProductName }}"
                                                    data-unit="{{ $item->unit ?? 'N/A' }}"
                                                    data-quantity="{{ number_format($item->quantity ?? 0, 2) }}">
                                            </td>
                                            <td>{{ $index + 1 }}</td>
                                            <td>{{ $item->product_no ?? 'N/A' }}</td>
                                            <td>{{ $displayProductName }}</td>
                                            <td>{{ $item->unit ?? 'N/A' }}</td>
                                            <td class="text-right">{{ number_format($item->quantity ?? 0, 2) }}</td>
                                            <td>
                                                <button type="button"
                                                    class="btn btn-sm btn-link p-0 text-primary edit-item-btn"
                                                    data-update-url="{{ route('admin.do.items.update', [$order->id, $item->id]) }}"
                                                    data-product-no="{{ $item->product_no }}"
                                                    data-quantity="{{ number_format((float) ($item->quantity ?? 0), 2, '.', '') }}">
                                                    Edit
                                                </button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="text-muted mb-0">No items found for this DO.</p>
                    @endif
                </div>
            </div>
        </div>

        <!-- Change Remarks History -->
        <div class="col-md-12">
            <div class="card mb-4">
                <div class="card-header bg-secondary text-white">
                    <h5 class="mb-0"><i class="fas fa-history"></i> Change Remarks ({{ $order->changeLogs->count() }})</h5>
                </div>
                <div class="card-body">
                    @if($order->changeLogs && $order->changeLogs->count() > 0)
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width: 16%;">Date / Time</th>
                                        <th style="width: 14%;">Action</th>
                                        <th>Remark</th>
                                        <th style="width: 24%;">Old Data</th>
                                        <th style="width: 16%;">Updated By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($order->changeLogs as $log)
                                        <tr>
                                            <td>{{ $log->created_at ? $log->created_at->format('d/m/Y H:i:s') : 'N/A' }}</td>
                                            <td>
                                                <span class="badge badge-info">{{ strtoupper(str_replace('_', ' ', $log->action)) }}</span>
                                            </td>
                                            <td>{{ $log->remark }}</td>
                                            <td>
                                                @if(!empty($log->old_data))
                                                    <button type="button"
                                                        class="btn btn-sm btn-link p-0 text-primary view-old-data-btn"
                                                        data-old-data='@json($log->old_data)'
                                                        data-action="{{ strtoupper(str_replace('_', ' ', $log->action)) }}"
                                                        data-date="{{ $log->created_at ? $log->created_at->format('d/m/Y H:i:s') : 'N/A' }}">
                                                        View
                                                    </button>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </td>
                                            <td>{{ $log->created_by_name ?? 'Admin' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="text-muted mb-0">No change remarks recorded yet.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="mt-3">
        <a href="{{ route('admin.do.index') }}" class="btn btn-secondary">
            <i class="fas fa-arrow-left"></i> Back to DO Mgmt.
        </a>
    </div>

    @if($order->items && $order->items->count() > 0)
        <button type="button"
            id="openDeleteItemsModalBtn"
            class="btn btn-danger shadow-lg d-none"
            style="position: fixed; bottom: 24px; right: 24px; z-index: 1050; border-radius: 50px; padding: 12px 22px; font-weight: 600;">
            <i class="fas fa-trash mr-1"></i> Delete Selected (<span id="selectedItemsCount">0</span>)
        </button>
    @endif

    <!-- Add Item Modal -->
    <div class="modal fade" id="addItemModal" tabindex="-1" aria-labelledby="addItemModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form action="{{ route('admin.do.items.store', $order->id) }}" method="POST" id="addItemForm">
                @csrf
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title" id="addItemModalLabel">
                            <i class="fas fa-plus"></i> Add DO Item
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label for="addItemProductNo">Product <span class="text-danger">*</span></label>
                            <select name="product_no" id="addItemProductNo" class="form-control select2-modal" style="width: 100%;" required>
                                <option value="">-- Select Product --</option>
                                @foreach($icitems as $icitem)
                                    <option value="{{ $icitem->ITEMNO }}" data-unit="{{ $icitem->UNIT ?? '' }}">
                                        {{ $icitem->ITEMNO }} - {{ $icitem->DESP ?? $icitem->ITEMNO }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="addItemQuantity">Quantity <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" min="0.01" name="quantity" id="addItemQuantity" class="form-control" value="1" required>
                        </div>
                        <div class="form-group mb-0">
                            <label for="addItemRemark">Remark <small class="text-muted">(Record what changed)</small></label>
                            <textarea name="remark" id="addItemRemark" rows="2" class="form-control" placeholder="Optional remark for this change"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-plus"></i> Add Item
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Item Modal -->
    <div class="modal fade" id="editItemModal" tabindex="-1" aria-labelledby="editItemModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" id="editItemForm">
                @csrf
                @method('PUT')
                <div class="modal-content">
                    <div class="modal-header bg-primary text-white">
                        <h5 class="modal-title" id="editItemModalLabel">
                            <i class="fas fa-edit"></i> Edit DO Item
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group">
                            <label for="editItemProductNo">Product <span class="text-danger">*</span></label>
                            <select name="product_no" id="editItemProductNo" class="form-control select2-modal" style="width: 100%;" required>
                                <option value="">-- Select Product --</option>
                                @foreach($icitems as $icitem)
                                    <option value="{{ $icitem->ITEMNO }}" data-unit="{{ $icitem->UNIT ?? '' }}">
                                        {{ $icitem->ITEMNO }} - {{ $icitem->DESP ?? $icitem->ITEMNO }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="editItemQuantity">Quantity <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" min="0.01" name="quantity" id="editItemQuantity" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label for="editItemRemark">Remark <small class="text-muted">(Record what changed)</small></label>
                            <textarea name="remark" id="editItemRemark" rows="2" class="form-control" placeholder="Optional remark for this change"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save"></i> Save Changes
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Old Data Modal -->
    <div class="modal fade" id="oldDataModal" tabindex="-1" aria-labelledby="oldDataModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title" id="oldDataModalLabel">
                        <i class="fas fa-history"></i> Old Data Snapshot
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-2 text-muted small" id="oldDataMeta"></div>
                    <div id="oldDataContent"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Confirm Bulk Delete Modal -->
    <div class="modal fade" id="deleteItemsModal" tabindex="-1" aria-labelledby="deleteItemsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg">
            <form action="{{ route('admin.do.items.bulk-destroy', $order->id) }}" method="POST" id="bulkDeleteItemsForm">
                @csrf
                @method('DELETE')
                <div class="modal-content">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title" id="deleteItemsModalLabel">
                            <i class="fas fa-exclamation-triangle"></i> Confirm Delete Selected Items
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p>Are you sure you want to delete the following item(s) from DO <strong>{{ $order->reference_no }}</strong>?</p>
                        <div class="table-responsive mb-3">
                            <table class="table table-bordered table-sm mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th>#</th>
                                        <th>Product No</th>
                                        <th>Product Name</th>
                                        <th>Unit</th>
                                        <th class="text-right">Quantity</th>
                                    </tr>
                                </thead>
                                <tbody id="confirmDeleteItemsList"></tbody>
                            </table>
                        </div>
                        <div class="form-group mb-0">
                            <label for="deleteItemsRemark">Remark <small class="text-muted">(Record why items were deleted)</small></label>
                            <textarea name="remark" id="deleteItemsRemark" rows="2" class="form-control" placeholder="Optional remark for this change"></textarea>
                        </div>
                        <div id="bulkDeleteHiddenInputs"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">
                            <i class="fas fa-trash"></i> Confirm Delete
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
<script>
    $(document).ready(function () {
        function updateSelectedState() {
            const $checked = $('.item-checkbox:checked');
            const count = $checked.length;
            const total = $('.item-checkbox').length;

            $('#selectedItemsCount').text(count);
            $('#openDeleteItemsModalBtn').toggleClass('d-none', count === 0);
            $('#selectAllItems').prop('checked', total > 0 && count === total);
        }

        $('#selectAllItems').on('change', function () {
            $('.item-checkbox').prop('checked', $(this).is(':checked'));
            updateSelectedState();
        });

        $('.item-checkbox').on('change', updateSelectedState);

        $('#addItemProductNo').select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#addItemModal'),
            width: '100%'
        });

        $('#openAddItemModalBtn').on('click', function () {
            $('#addItemProductNo').val('').trigger('change');
            $('#addItemQuantity').val('1');
            $('#addItemRemark').val('');

            const modalEl = document.getElementById('addItemModal');
            if (window.bootstrap && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                $('#addItemModal').modal('show');
            }
        });

        $('#editItemProductNo').select2({
            theme: 'bootstrap-5',
            dropdownParent: $('#editItemModal'),
            width: '100%'
        });

        $('.edit-item-btn').on('click', function () {
            const $btn = $(this);
            $('#editItemForm').attr('action', $btn.data('update-url'));
            $('#editItemProductNo').val($btn.data('product-no')).trigger('change');
            $('#editItemQuantity').val($btn.data('quantity'));
            $('#editItemRemark').val('');

            const modalEl = document.getElementById('editItemModal');
            if (window.bootstrap && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                $('#editItemModal').modal('show');
            }
        });

        function escapeHtml(value) {
            return $('<div>').text(value ?? '-').html();
        }

        function renderItemsTable(items) {
            let rows = '';
            items.forEach(function (item, idx) {
                rows += `<tr>
                    <td>${idx + 1}</td>
                    <td>${escapeHtml(item.product_no || 'N/A')}</td>
                    <td>${escapeHtml(item.product_name || 'N/A')}</td>
                    <td>${escapeHtml(item.unit || 'N/A')}</td>
                    <td class="text-right">${Number(item.quantity || 0).toFixed(2)}</td>
                </tr>`;
            });
            return `<div class="table-responsive">
                <table class="table table-bordered table-sm mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>#</th>
                            <th>Product No</th>
                            <th>Product Name</th>
                            <th>Unit</th>
                            <th class="text-right">Quantity</th>
                        </tr>
                    </thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>`;
        }

        $('.view-old-data-btn').on('click', function () {
            const $btn = $(this);
            const data = $btn.data('old-data') || {};
            const action = $btn.data('action') || '';
            const date = $btn.data('date') || '';

            $('#oldDataMeta').html(`<strong>Action:</strong> ${escapeHtml(action)} &nbsp;|&nbsp; <strong>Date:</strong> ${escapeHtml(date)}`);

            let html = '';
            if (Array.isArray(data.deleted_items)) {
                html = renderItemsTable(data.deleted_items);
            } else if (Array.isArray(data.items)) {
                html = `<table class="table table-bordered table-sm mb-3">
                    <tbody>
                        <tr><td style="width: 30%; font-weight: 600; background: #f8f9fa;">Reference No</td><td>${escapeHtml(data.reference_no || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Date</td><td>${escapeHtml(data.order_date || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Agent No</td><td>${escapeHtml(data.agent_no || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Remarks</td><td>${escapeHtml(data.remarks || '-')}</td></tr>
                    </tbody>
                </table>` + (data.items.length ? renderItemsTable(data.items) : '<p class="text-muted mb-0">No items.</p>');
            } else if (data.product_no !== undefined) {
                html = `<table class="table table-bordered table-sm mb-0">
                    <tbody>
                        <tr><td style="width: 30%; font-weight: 600; background: #f8f9fa;">Product No</td><td>${escapeHtml(data.product_no || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Product Name</td><td>${escapeHtml(data.product_name || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Unit</td><td>${escapeHtml(data.unit || 'N/A')}</td></tr>
                        <tr><td style="font-weight: 600; background: #f8f9fa;">Quantity</td><td>${Number(data.quantity || 0).toFixed(2)}</td></tr>
                    </tbody>
                </table>`;
            } else {
                let kvRows = '';
                Object.keys(data).forEach(function (key) {
                    const val = typeof data[key] === 'object' ? JSON.stringify(data[key]) : data[key];
                    kvRows += `<tr><td style="width: 30%; font-weight: 600; background: #f8f9fa;">${escapeHtml(key)}</td><td>${escapeHtml(val)}</td></tr>`;
                });
                html = `<table class="table table-bordered table-sm mb-0"><tbody>${kvRows}</tbody></table>`;
            }

            $('#oldDataContent').html(html);

            const modalEl = document.getElementById('oldDataModal');
            if (window.bootstrap && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                $('#oldDataModal').modal('show');
            }
        });

        $('#openDeleteItemsModalBtn').on('click', function () {
            const $list = $('#confirmDeleteItemsList');
            const $inputs = $('#bulkDeleteHiddenInputs');
            $list.empty();
            $inputs.empty();
            $('#deleteItemsRemark').val('');

            $('.item-checkbox:checked').each(function (idx) {
                const $cb = $(this);
                const id = $cb.val();
                const productNo = $('<div>').text($cb.data('product-no')).html();
                const productName = $('<div>').text($cb.data('product-name')).html();
                const unit = $('<div>').text($cb.data('unit')).html();
                const quantity = $('<div>').text($cb.data('quantity')).html();

                $list.append(
                    `<tr>
                        <td>${idx + 1}</td>
                        <td>${productNo}</td>
                        <td>${productName}</td>
                        <td>${unit}</td>
                        <td class="text-right">${quantity}</td>
                    </tr>`
                );

                $inputs.append(`<input type="hidden" name="item_ids[]" value="${id}">`);
            });

            const modalEl = document.getElementById('deleteItemsModal');
            if (window.bootstrap && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            } else {
                $('#deleteItemsModal').modal('show');
            }
        });
    });
</script>
@endpush
