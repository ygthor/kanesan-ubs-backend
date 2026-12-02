@if(!empty($item->quantity_notes))
    <tr>
        <td colspan="{{ $columnSpan }}" class="item-quantity-notes px-3 py-2">
            <dl class="item-quantity-note-list small mb-0" aria-label="Item quantity notes">
                @foreach($item->quantity_notes as $note)
                    <dt class="text-nowrap">Qty {{ rtrim(rtrim(number_format($note['quantity'], 2), '0'), '.') }}</dt>
                    <dd class="mb-0 text-break">{{ $note['text'] }}</dd>
                @endforeach
            </dl>
        </td>
    </tr>
@endif
@once
    @push('styles')
        <style>
            .item-quantity-notes {
                background-color: #fff4cc;
                color: #212529;
            }

            .item-quantity-note-list {
                display: grid;
                grid-template-columns: max-content minmax(0, 1fr);
                gap: 0.25rem 0.75rem;
            }
        </style>
    @endpush
@endonce
