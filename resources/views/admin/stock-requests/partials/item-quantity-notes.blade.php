@if(!empty($item->quantity_notes))
    @foreach($item->quantity_notes as $note)
        <tr style="background-color: #fff4cc; color: #212529;">
            <td></td>
            <td></td>
            <td class="pl-4 small font-italic text-break">{{ $note['text'] }}</td>
            <td class="text-center small">{{ rtrim(rtrim(number_format((float) $note['quantity'], 2, '.', ''), '0'), '.') }}</td>
            <td></td>
            <td></td>
            <td></td>
        </tr>
    @endforeach
@endif
