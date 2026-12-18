<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Models\Team;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\Intl\Currencies;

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
            'requires_preparation' => ['sometimes', 'boolean'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('restaurant_id', $restaurant->id)],
            'currency' => [Rule::excludeIf(! $this->filled('price')), 'string'],
            'price' => ['bail', 'nullable', 'numeric', function (string $attribute, mixed $value, Closure $fail) use ($restaurant) {
                $currency = $restaurant->currency;
                if ($currency === null) {
                    $fail('Confirm a currency in Establishment before saving a price.');
                } elseif ($currency !== $this->input('currency')) {
                    $fail("The restaurant now uses $currency. Review and re-enter the price.");
                } elseif (! Product::validPrice((string) $value, $currency)) {
                    $digits = Currencies::getFractionDigits($currency);
                    $fail("Enter a non-negative $currency price with up to 10 whole digits and $digits decimal places.");
                }
            }],
            'return_to' => ['nullable', 'in:catalog'],
            'save_and_publish' => ['sometimes', 'boolean'],
            'reviewed_draft' => ['required_if:save_and_publish,true', 'nullable', 'string', 'size:64'],
        ];
    }
}
