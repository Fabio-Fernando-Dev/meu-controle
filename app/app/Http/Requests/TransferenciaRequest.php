<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TransferenciaRequest extends FormRequest
{
    public function rules(): array
    {
        $pessoas = User::pluck('id')->all();

        return [
            'data' => ['required', 'date', 'before_or_equal:today'],
            'de_id' => ['required', Rule::in($pessoas)],
            'para_id' => ['required', Rule::in($pessoas), 'different:de_id'],
            'valor' => ['required', 'numeric', 'gt:0'],
            'observacao' => ['nullable', 'string', 'max:255'],
        ];
    }
}
