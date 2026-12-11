<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CompraRequest extends FormRequest
{
    public const UNIDADES = ['unid', 'kg', 'l', 'm', 'kWh', 'm²'];

    public function rules(): array
    {
        $pessoas = User::pluck('id')->all();
        $divisoes = array_merge(['repartido'], array_map('strval', $pessoas));

        return [
            'data' => ['required', 'date', 'before_or_equal:today'],
            'local_id' => ['nullable', 'integer', 'exists:locais,id'],
            'local_nome' => ['nullable', 'string', 'max:255'],
            'pago_por_id' => ['required', Rule::in($pessoas)],
            'divisao_padrao' => ['required', Rule::in($divisoes)],
            'parcelas_total' => ['nullable', 'integer', 'min:2', 'max:72'],
            'valor_total_parcelado' => ['nullable', 'required_with:parcelas_total', 'numeric', 'min:0'],
            'desconto' => ['nullable', 'numeric', 'min:0'],
            'observacao' => ['nullable', 'string', 'max:1000'],
            'pendencia_id' => ['nullable', 'integer', 'exists:pendencias,id'],
            'envio_id' => ['nullable', 'integer', 'exists:envios,id'],
            'itens' => ['required', 'array', 'min:1'],
            'itens.*.id' => ['nullable', 'integer'],
            'itens.*.produto_id' => ['nullable', 'required_without:itens.*.novo_produto', 'integer', 'exists:produtos,id'],
            'itens.*.novo_produto' => ['nullable', 'array'],
            'itens.*.novo_produto.nome' => ['required_with:itens.*.novo_produto', 'string', 'max:255'],
            'itens.*.novo_produto.categoria_id' => ['required_with:itens.*.novo_produto', 'integer', 'exists:categorias,id'],
            'itens.*.novo_produto.unidade' => ['required_with:itens.*.novo_produto', Rule::in(self::UNIDADES)],
            'itens.*.quant_embalagem' => ['required', 'numeric', 'gt:0'],
            'itens.*.num_embalagens' => ['required', 'numeric', 'gt:0'],
            'itens.*.preco_embalagem' => ['required', 'numeric', 'min:0'],
            'itens.*.divisao' => ['required', Rule::in([...$divisoes, 'congelada'])],
            'itens.*.observacao' => ['nullable', 'string', 'max:255'],
            'itens.*.descricao_original' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'itens.*.produto_id' => 'produto',
            'itens.*.novo_produto.nome' => 'nome do produto',
            'itens.*.novo_produto.categoria_id' => 'categoria',
            'itens.*.novo_produto.unidade' => 'unidade',
            'itens.*.quant_embalagem' => 'quantidade por embalagem',
            'itens.*.num_embalagens' => 'número de embalagens',
            'itens.*.preco_embalagem' => 'preço da embalagem',
            'itens.*.divisao' => 'divisão',
            'divisao_padrao' => 'divisão padrão',
            'desconto' => 'desconto',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $pagador = (int) $this->input('pago_por_id');
            $soPagador = collect($this->input('itens'))->every(fn ($i) => (string) $i['divisao'] === (string) $pagador);

            // Gasto pessoal (pago e todo de uma pessoa): só ela lança.
            if ($soPagador && $pagador !== $this->user()->id) {
                $nome = User::find($pagador)?->name;
                $validator->errors()->add('pago_por_id', "Gasto pessoal de {$nome} só {$nome} pode lançar.");
            }

            $soma = collect($this->input('itens'))->sum(fn ($i) => round((float) $i['preco_embalagem'] * (float) $i['num_embalagens'], 2));
            if ((float) $this->input('desconto', 0) > $soma) {
                $validator->errors()->add('desconto', 'O desconto é maior que o total dos itens.');
            }
        }];
    }
}
