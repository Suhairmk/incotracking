<?php

namespace App\Http\Requests\Employee;

class UpdateOrderRequest extends StoreOrderRequest
{
    public function authorize(): bool
    {
        return parent::authorize() && $this->user()->can('update', $this->route('order'));
    }

    public function rules(): array
    {
        return [
            'revision' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
            ...$this->itemRules(),
            'items.*' => ['array:id,product_id,quantity,free_quantity,unit_price_paise'],
            'items.*.id' => ['sometimes', 'required', 'integer', 'min:1', 'distinct'],
        ];
    }
}
