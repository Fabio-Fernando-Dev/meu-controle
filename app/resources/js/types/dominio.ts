export type Pessoa = { id: number; name: string };

export type ResumoCompra = {
    id: number;
    data: string;
    local: string | null;
    pago_por: string;
    pago_por_id: number;
    itens: number;
    total: number;
    minha_parte: number;
    parcelas_total: number | null;
    pessoal: boolean;
    origem: string;
};

export type ProdutoOpcao = {
    id: number;
    nome: string;
    categoria_id: number;
    unidade: string;
    aliases: string[];
    usos: number;
    ultimo: { quant_embalagem: number; preco_embalagem: number } | null;
};

export type LocalOpcao = { id: number; nome: string; usos: number };

export type Categoria = { id: number; nome: string };

export type Paginado<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
