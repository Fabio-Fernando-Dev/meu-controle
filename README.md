# Meu Controle

[![tests](https://github.com/Fabio-Fernando-Dev/meu-controle/actions/workflows/tests.yml/badge.svg)](https://github.com/Fabio-Fernando-Dev/meu-controle/actions/workflows/tests.yml)

Sistema local de controle de gastos de uma casa com duas pessoas: compras da casa (divididas) e gastos pessoais (privados), num só lugar. Feito para rodar num computador de casa e ser acessado pela rede local, inclusive pelo celular.

Laravel 13 + Vue 3 + Inertia + TypeScript + Tailwind, MySQL 8.

## O que faz

- **Compras** com itens, desconto, parcelamento e juros. Cada item é **Repartido** (50/50) ou todo de uma pessoa.
- **Saldo** entre as duas pessoas, com a frase de acerto ("Se A passar R$ X para B, fica tudo acertado"), transferências e reembolsos.
- **Privacidade**: gastos pessoais só o dono vê. Numa compra mista, a outra pessoa vê só os itens da casa.
- **Nota fiscal pela foto**: lê o QR code da NFC-e e consulta a página pública da SEFAZ-PR. Se não der (QR ilegível, outro estado, captcha), a foto vai para o Claude (API da Anthropic). Captcha nunca é contornado.
- **Compra por áudio**: transcrição local com [faster-whisper](https://github.com/SYSTRAN/faster-whisper), e o texto vai para o Claude estruturar.
- Produtos reconhecidos pelo nome da nota (nomes alternativos aprendidos).
- **Assinaturas** mensais que geram um lançamento para confirmar.
- **Análises**: gasto por mês, categoria, local e pessoa; histórico de preço e comparação entre mercados; ritmo de consumo; saldo ao longo do tempo; produtos que mais pesam; parcelas futuras.
- **Lista de compras** da casa + itens pessoais, sugestões pelo ritmo de consumo, baixa automática ao registrar a compra e PDF A4 para imprimir.
- Tudo em português, R$ e datas dd/mm/aaaa. Login por usuário e senha, sem cadastro aberto.

## Requisitos

- PHP 8.5 com as extensões usuais do Laravel (`pdo_mysql`, `mbstring`, `gd`, `zip`, `intl`), Composer
- MySQL 8
- Node.js e npm
- Opcional, para ler fotos de nota: `zbar-tools` (`sudo apt install zbar-tools`)
- Opcional, para áudio: Python 3.12 com venv (`sudo apt install python3.12-venv`)
- Opcional, para foto sem QR e áudio: uma chave da [API da Anthropic](https://console.anthropic.com/)

## Instalação

```bash
cd app
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
```

Crie o banco e o usuário no MySQL e preencha `DB_PASSWORD` (e, se quiser, `ANTHROPIC_API_KEY`) no `app/.env`. Depois:

```bash
php artisan migrate --seed
php artisan senha:definir <usuário>
```

O seeder cria dois usuários. Para outros nomes, edite `database/seeders/DatabaseSeeder.php` antes de rodar. Com `--provisoria`, a pessoa precisa trocar a senha no primeiro login.

### Áudio (opcional)

```bash
cd whisper
python3 -m venv .venv
.venv/bin/pip install faster-whisper==1.2.1
```

O modelo (`WHISPER_MODELO`, padrão `small`, ~460 MB) é baixado em `whisper/modelos/` na primeira transcrição.

## Uso

```bash
./iniciar.sh
```

O script:

1. liga o MySQL, se estiver parado (pede a senha do `sudo`);
2. faz o backup do banco, no máximo um por dia, em `~/Backups/meu-controle`, mantendo os 30 mais recentes (se o backup falhar, o sistema não sobe);
3. sobe o servidor na porta 8000 e a fila que processa fotos e áudios;
4. mostra o endereço: `http://<nome-do-computador>.local:8000` (mDNS/Avahi) e o IP, para celulares que não abrem `.local`.

Ctrl+C desliga tudo.

**Segurança**: o servidor escuta em toda a rede local, sem HTTPS. Use só numa rede de confiança e não exponha a porta à internet.

### Restaurar um backup

Com o sistema parado (substitui os dados atuais):

```bash
gunzip < ~/Backups/meu-controle/meu_controle-AAAA-MM-DD.sql.gz | mysql -u meu_controle -p meu_controle
```

## Testes

```bash
cd app
php artisan test
```

Os testes rodam num SQLite em memória e nunca chamam a API do Claude, a SEFAZ, o Whisper ou o zbar (tudo simulado).

## Importação de planilhas

O comando `php artisan importar:planilhas` (com `--simular` para testar sem gravar) foi feito para as duas planilhas originais deste projeto: ele espera abas, colunas e nomes de usuário específicos. Serve de referência, mas não vai funcionar com outras planilhas sem adaptação.

## Licença

MIT. Veja [LICENSE](LICENSE).
