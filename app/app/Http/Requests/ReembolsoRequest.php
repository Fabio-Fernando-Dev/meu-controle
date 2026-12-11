<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReembolsoRequest extends FormRequest
{
    public function rules(): array
    {
        $pessoas = User::pluck('id')->all();

        return [
            'data' => ['required', 'date', 'before_or_equal:today'],
            'de_quem' => ['required', 'string', 'max:255'],
            'recebido_por_id' => ['required', Rule::in($pessoas)],
            'dono_id' => ['nullable', Rule::in($pessoas)],
            'valor' => ['required', 'numeric', 'gt:0'],
            'observacao' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return ['de_quem' => 'de quem', 'dono_id' => 'divisão'];
    }
}
