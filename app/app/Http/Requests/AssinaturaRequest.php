<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssinaturaRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $pessoas = User::pluck('id')->all();

        return [
            'produto_id' => ['nullable', 'required_without:novo_produto', 'integer', 'exists:produtos,id'],
            'novo_produto' => ['nullable', 'array'],
            'novo_produto.nome' => ['required_with:novo_produto', 'string', 'max:255'],
            'novo_produto.categoria_id' => ['required_with:novo_produto', 'integer', 'exists:categorias,id'],
            'local_nome' => ['nullable', 'string', 'max:255'],
            'pago_por_id' => ['required', Rule::in($pessoas)],
            'divisao' => ['required', Rule::in(['repartido', ...array_map('strval', $pessoas)])],
            'valor' => ['required', 'numeric', 'gt:0'],
            'dia_mes' => ['required', 'integer', 'min:1', 'max:31'],
            'inicio' => ['required', 'date'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'produto_id' => 'produto',
            'novo_produto.categoria_id' => 'categoria',
            'pago_por_id' => 'quem paga',
            'divisao' => 'divisão',
            'dia_mes' => 'dia do mês',
            'inicio' => 'início',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            // Mesma regra das compras: gasto pessoal (pago e todo de uma pessoa) só ela lança.
            $pagador = (int) $this->input('pago_por_id');
            if ((string) $this->input('divisao') === (string) $pagador && $pagador !== $this->user()->id) {
                $nome = User::find($pagador)?->name;
                $validator->errors()->add('pago_por_id', "Gasto pessoal de {$nome} só {$nome} pode lançar.");
            }
        }];
    }
}
