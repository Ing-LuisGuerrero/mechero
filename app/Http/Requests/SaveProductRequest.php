<?php

namespace App\Http\Requests;

use App\Models\Team;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveProductRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $restaurant = $this->route('current_team');
        assert($restaurant instanceof Team);

        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('restaurant_id', $restaurant->id)],
            'price' => ['nullable', 'numeric', 'decimal:0,2', 'between:0,9999999999.99'],
            'return_to' => ['nullable', 'in:catalog'],
            'save_and_publish' => ['sometimes', 'boolean'],
            'reviewed_draft' => ['required_if:save_and_publish,true', 'nullable', 'string', 'size:64'],
        ];
    }
}
