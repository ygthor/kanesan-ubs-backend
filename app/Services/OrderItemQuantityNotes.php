<?php

namespace App\Services;

use Illuminate\Validation\Validator;

class OrderItemQuantityNotes
{
    public static function rules(string $attribute): array
    {
        return [
            $attribute => 'sometimes|array|list',
            "$attribute.*" => 'required|array:text,quantity',
            "$attribute.*.text" => 'required|string',
            "$attribute.*.quantity" => 'required|numeric|decimal:0,2|min:0.01',
        ];
    }

    public static function validateItem(Validator $validator, string $attribute, array $notes, float $quantity): void
    {
        if (!$notes) {
            return;
        }

        // Sum exact hundredths to avoid rejecting totals such as 0.1 + 0.2 = 0.3.
        $totalHundredths = array_sum(array_map(fn ($note) => round((float) $note['quantity'] * 100), $notes));

        if ($totalHundredths / 100 > $quantity) {
            $validator->errors()->add($attribute, 'The total sub-quantity cannot exceed the item quantity.');
        }
    }

    public static function normalize(array $notes): ?array
    {
        if ($notes === []) {
            return null;
        }

        return array_map(fn ($note) => [
            'text' => trim($note['text']),
            'quantity' => (float) $note['quantity'],
        ], $notes);
    }
}
