@php
    $moeda = fn (?float $v) => $v === null ? '—' : 'R$ '.number_format($v, 2, ',', '.');
    $numero = fn (float $v) => rtrim(rtrim(number_format($v, 3, ',', '.'), '0'), ',');
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Lista de compras</title>
    <style>
        @page { size: A4; margin: 14mm 14mm 16mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10pt; color: #1a1a1a; }
        header { border-bottom: 1.5pt solid #1a1a1a; padding-bottom: 4pt; margin-bottom: 8pt; }
        h1 { font-size: 16pt; margin: 0; }
        .sub { color: #555; font-size: 9pt; margin-top: 2pt; }
        table { width: 100%; border-collapse: collapse; }
        h2 { font-size: 11pt; margin: 10pt 0 2pt; padding: 2pt 4pt; background: #eee; }
        td { padding: 3.5pt 4pt; border-bottom: 0.5pt solid #ccc; vertical-align: middle; }
        tr { page-break-inside: avoid; }
        .caixa { width: 12pt; }
        .caixa div { width: 9pt; height: 9pt; border: 1pt solid #1a1a1a; }
        .quant { width: 70pt; text-align: right; white-space: nowrap; }
        .preco { width: 85pt; text-align: right; white-space: nowrap; color: #555; }
        .custo { width: 62pt; text-align: right; white-space: nowrap; }
        .meu { font-size: 7.5pt; color: #555; border: 0.5pt solid #999; padding: 0 2pt; }
        .estimada { color: #777; }
        .subtotal td { border-bottom: none; text-align: right; color: #555; font-size: 9pt; }
        .total { margin-top: 10pt; border-top: 1.5pt solid #1a1a1a; padding-top: 4pt; text-align: right; font-size: 12pt; font-weight: bold; }
        .nota { margin-top: 4pt; text-align: right; color: #555; font-size: 8.5pt; }
        .vazia { margin-top: 30pt; text-align: center; color: #555; }
    </style>
</head>
<body>
    <header>
        <h1>Lista de compras</h1>
        <div class="sub">Gerada em {{ $geradaEm->format('d/m/Y H:i') }} por {{ $quem }} · lista da casa + itens pessoais de {{ $quem }}</div>
    </header>

    @forelse ($grupos as $categoria => $itens)
        <h2>{{ $categoria }}</h2>
        <table>
            @foreach ($itens as $i)
                <tr>
                    <td class="caixa"><div></div></td>
                    <td>
                        {{ $i['produto'] }}
                        @unless ($i['casa'])<span class="meu">meu</span>@endunless
                    </td>
                    <td class="quant">
                        @if ($i['quantidade'] !== null)
                            {{ $numero($i['quantidade']) }} {{ $i['unidade'] }}
                        @elseif ($i['ultimo'])
                            <span class="estimada">≈ {{ $numero($i['ultimo']['quantidade']) }} {{ $i['unidade'] }}</span>
                        @endif
                    </td>
                    <td class="preco">
                        @if ($i['ultimo'])
                            {{ $moeda($i['ultimo']['preco_unitario']) }}/{{ $i['unidade'] }}
                        @endif
                    </td>
                    <td class="custo">{{ $moeda($i['custo_estimado']) }}</td>
                </tr>
            @endforeach
            <tr class="subtotal">
                <td colspan="5">{{ $moeda(collect($itens)->sum(fn ($i) => $i['custo_estimado'] ?? 0)) }}</td>
            </tr>
        </table>
    @empty
        <p class="vazia">A lista está vazia.</p>
    @endforelse

    @if (count($grupos))
        <div class="total">Custo estimado: {{ $moeda($total) }}</div>
        <div class="nota">
            {{ $quantidadeItens }} {{ $quantidadeItens === 1 ? 'item' : 'itens' }}.
            Preço = último pago por unidade, à vista.
            @if ($semPreco) {{ $semPreco }} sem preço anterior (fora do total). @endif
            “≈” = quantidade da última compra.
        </div>
    @endif
</body>
</html>
