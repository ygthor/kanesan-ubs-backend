@php
    $isEdit = isset($order) && $order->exists;
    $currentAgentNo = old('agent_no', $isEdit ? $order->agent_no : '');
    $agentNames = $agents->map(fn ($a) => $a->name ?? $a->username)->all();

    $defaultDate = now()->format('Y-m-d\TH:i');
    $currentDate = old(
        'order_date',
        $isEdit && $order->order_date
            ? \Carbon\Carbon::parse($order->order_date)->format('Y-m-d\TH:i')
            : $defaultDate
    );

    $formItems = old('items');
    if (is_null($formItems)) {
        if ($isEdit && $order->items->count() > 0) {
            $formItems = $order->items->map(function ($item) {
                return [
                    'product_no' => $item->product_no,
                    'unit' => $item->unit,
                    'quantity' => $item->quantity,
                ];
            })->toArray();
        } else {
            $formItems = [
                [
                    'product_no' => '',
                    'unit' => '',
                    'quantity' => 1,
                ],
            ];
        }
    }
@endphp

<div class="row">
    <div class="col-md-4">
        <div class="form-group">
            <label for="reference_no">
                Reference No
                @if(!$isEdit)
                    <small class="text-muted">(Leave blank to auto-generate)</small>
                @else
                    <span class="text-danger">*</span>
                @endif
            </label>
            <input type="text" name="reference_no" id="reference_no"
                class="form-control @error('reference_no') is-invalid @enderror"
                value="{{ old('reference_no', $isEdit ? $order->reference_no : '') }}"
                placeholder="{{ $isEdit ? '' : 'Auto-generated if blank' }}"
                {{ $isEdit ? 'required' : '' }}>
            @error('reference_no')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
    </div>

    <div class="col-md-4">
        <div class="form-group">
            <label for="order_date">Date <span class="text-danger">*</span></label>
            <input type="datetime-local" name="order_date" id="order_date"
                class="form-control @error('order_date') is-invalid @enderror"
                value="{{ $currentDate }}" required>
            @error('order_date')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
    </div>

    <div class="col-md-4">
        <div class="form-group">
            <label for="agent_no">Agent <span class="text-danger">*</span></label>
            <select name="agent_no" id="agent_no"
                class="form-control select2 @error('agent_no') is-invalid @enderror"
                style="width: 100%;" required>
                <option value="">-- Select Agent --</option>
                @if($currentAgentNo && !in_array($currentAgentNo, $agentNames, true))
                    <option value="{{ $currentAgentNo }}" selected>{{ $currentAgentNo }}</option>
                @endif
                @foreach($agents as $agent)
                    @php $agentValue = $agent->name ?? $agent->username; @endphp
                    <option value="{{ $agentValue }}" {{ $currentAgentNo === $agentValue ? 'selected' : '' }}>
                        {{ $agentValue }}@if($agent->username && $agent->name != $agent->username) ({{ $agent->username }})@endif
                    </option>
                @endforeach
            </select>
            @error('agent_no')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-12">
        <div class="form-group">
            <label for="remarks">Remarks</label>
            <textarea name="remarks" id="remarks" rows="2"
                class="form-control @error('remarks') is-invalid @enderror"
                placeholder="Optional remarks">{{ old('remarks', $isEdit ? $order->remarks : '') }}</textarea>
            @error('remarks')
                <div class="invalid-feedback">{{ $message }}</div>
            @enderror
        </div>
    </div>
</div>

@if($isEdit)
    <div class="row">
        <div class="col-md-12">
            <div class="form-group">
                <label for="change_remark">Change Remark <small class="text-muted">(Record what changed in this DO)</small></label>
                <textarea name="change_remark" id="change_remark" rows="2"
                    class="form-control @error('change_remark') is-invalid @enderror"
                    placeholder="e.g. Adjusted item quantities or updated agent">{{ old('change_remark') }}</textarea>
                @error('change_remark')
                    <div class="invalid-feedback">{{ $message }}</div>
                @enderror
            </div>
        </div>
    </div>
@endif

<hr>

<div class="d-flex justify-content-between align-items-center mb-2">
    <h5 class="mb-0"><i class="fas fa-boxes"></i> DO Items</h5>
    <button type="button" class="btn btn-sm btn-success" id="addDoItemBtn">
        <i class="fas fa-plus"></i> Add Item
    </button>
</div>

<div class="table-responsive">
    <table class="table table-bordered table-sm" id="doItemsTable">
        <thead class="thead-light">
            <tr>
                <th style="width: 62%;">Product <span class="text-danger">*</span></th>
                <th style="width: 12%;">Unit</th>
                <th style="width: 18%;">Quantity <span class="text-danger">*</span></th>
                <th style="width: 8%;" class="text-center">Action</th>
            </tr>
        </thead>
        <tbody id="doItemsBody">
            @foreach($formItems as $idx => $itemRow)
                <tr class="do-item-row" data-index="{{ $idx }}">
                    <td>
                        <select name="items[{{ $idx }}][product_no]" class="form-control form-control-sm item-select select2" style="width: 100%;" required>
                            <option value="">-- Select Product --</option>
                            @foreach($icitems as $icitem)
                                <option value="{{ $icitem->ITEMNO }}"
                                    data-unit="{{ $icitem->UNIT ?? '' }}"
                                    {{ ($itemRow['product_no'] ?? '') === $icitem->ITEMNO ? 'selected' : '' }}>
                                    {{ $icitem->ITEMNO }} - {{ $icitem->DESP ?? $icitem->ITEMNO }}
                                </option>
                            @endforeach
                        </select>
                    </td>
                    <td class="align-middle item-unit">{{ $itemRow['unit'] ?? '-' }}</td>
                    <td>
                        <input type="number" step="0.01" min="0.01" name="items[{{ $idx }}][quantity]"
                            class="form-control form-control-sm text-right item-qty"
                            value="{{ $itemRow['quantity'] ?? 1 }}" required>
                    </td>
                    <td class="align-middle text-center">
                        <button type="button" class="btn btn-sm btn-danger remove-item-btn" title="Remove">
                            <i class="fas fa-times"></i>
                        </button>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<template id="doItemRowTemplate">
    <tr class="do-item-row" data-index="__INDEX__">
        <td>
            <select name="items[__INDEX__][product_no]" class="form-control form-control-sm item-select" style="width: 100%;" required>
                <option value="">-- Select Product --</option>
                @foreach($icitems as $icitem)
                    <option value="{{ $icitem->ITEMNO }}"
                        data-unit="{{ $icitem->UNIT ?? '' }}">
                        {{ $icitem->ITEMNO }} - {{ $icitem->DESP ?? $icitem->ITEMNO }}
                    </option>
                @endforeach
            </select>
        </td>
        <td class="align-middle item-unit">-</td>
        <td>
            <input type="number" step="0.01" min="0.01" name="items[__INDEX__][quantity]"
                class="form-control form-control-sm text-right item-qty" value="1" required>
        </td>
        <td class="align-middle text-center">
            <button type="button" class="btn btn-sm btn-danger remove-item-btn" title="Remove">
                <i class="fas fa-times"></i>
            </button>
        </td>
    </tr>
</template>

@push('scripts')
<script>
    $(document).ready(function () {
        let nextIndex = {{ count($formItems) }};

        function initSelect2($elements) {
            $elements.select2({
                theme: 'bootstrap-5',
                width: '100%'
            });
        }

        initSelect2($('.select2'));

        $('#doItemsBody').on('change', '.item-select', function () {
            const $option = $(this).find('option:selected');
            const $row = $(this).closest('.do-item-row');
            const unit = $option.data('unit') || '-';
            $row.find('.item-unit').text(unit || '-');
        });

        $('#addDoItemBtn').on('click', function () {
            const template = $('#doItemRowTemplate').html().replace(/__INDEX__/g, nextIndex);
            nextIndex++;
            const $newRow = $(template);
            $('#doItemsBody').append($newRow);
            initSelect2($newRow.find('.item-select'));
        });

        $('#doItemsBody').on('click', '.remove-item-btn', function () {
            $(this).closest('.do-item-row').remove();
        });
    });
</script>
@endpush
