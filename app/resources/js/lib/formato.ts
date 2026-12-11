const brl = new Intl.NumberFormat('pt-BR', {
    style: 'currency',
    currency: 'BRL',
});
const num = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 3 });

/** R$ 1.234,56 */
export function moeda(valor: number | null | undefined): string {
    return brl.format(valor ?? 0);
}

/** 1.234,5 */
export function numero(valor: number | null | undefined): string {
    return num.format(valor ?? 0);
}

/** "2026-12-09" → "09/12/2026" (sem passar por fuso horário). */
export function data(iso: string | null | undefined): string {
    if (!iso) {
        return '';
    }

    const [a, m, d] = iso.slice(0, 10).split('-');

    return `${d}/${m}/${a}`;
}

/** "2026-12-09T14:30:00-03:00" → "09/12/2026 14:30" */
export function dataHora(iso: string): string {
    return new Date(iso).toLocaleString('pt-BR', {
        dateStyle: 'short',
        timeStyle: 'short',
    });
}

const meses = [
    'jan',
    'fev',
    'mar',
    'abr',
    'mai',
    'jun',
    'jul',
    'ago',
    'set',
    'out',
    'nov',
    'dez',
];

/** "2026-12-09" → "dez/2026" */
export function mesAno(iso: string): string {
    const [a, m] = iso.split('-');

    return `${meses[Number(m) - 1]}/${a}`;
}

/** Aceita "1.234,56", "1234.56" ou "12,5"; vazio ou inválido → null. */
export function lerNumero(
    texto: string | number | null | undefined,
): number | null {
    if (typeof texto === 'number') {
        return Number.isFinite(texto) ? texto : null;
    }

    const limpo = (texto ?? '').trim();

    if (limpo === '') {
        return null;
    }

    const normal = limpo.includes(',')
        ? limpo.replace(/\./g, '').replace(',', '.')
        : limpo;
    const valor = Number(normal);

    return Number.isFinite(valor) ? valor : null;
}

/** Número para campo de texto: 12.5 → "12,5". */
export function paraCampo(valor: number | null | undefined): string {
    return valor === null || valor === undefined
        ? ''
        : String(valor).replace('.', ',');
}

/** Sem acentos e minúsculo, para buscas. */
export function normalizar(texto: string): string {
    return texto
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase();
}
