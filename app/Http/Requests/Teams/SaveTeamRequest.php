<?php

namespace App\Http\Requests\Teams;

use App\Rules\PermanentSlug;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class SaveTeamRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            ...($this->routeIs('teams.store') ? [
                'restaurant_slug' => [...PermanentSlug::rules(), 'unique:teams,slug'],
                'branch_slug' => PermanentSlug::rules(),
            ] : []),
        ];
    }
}
