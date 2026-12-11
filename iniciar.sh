#!/usr/bin/env bash
# Meu Controle: liga o MySQL (se preciso), faz o backup do dia e sobe o
# sistema na rede de casa. Ctrl+C desliga.
set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP="$RAIZ/app"
ENV="$APP/.env"
PORTA=8000
BACKUPS="${MEU_CONTROLE_BACKUPS:-$HOME/Backups/meu-controle}"
MANTER=30

# Lê uma chave do app/.env, sem aspas em volta.
env_valor() {
    local linha valor
    linha="$(grep -E "^$1=" "$ENV" | tail -n 1 || true)"
    valor="${linha#*=}"
    if [[ "$valor" =~ ^\"(.*)\"$ || "$valor" =~ ^\'(.*)\'$ ]]; then
        valor="${BASH_REMATCH[1]}"
    fi
    printf '%s' "$valor"
}

# --- MySQL -----------------------------------------------------------------
if ! systemctl is-active --quiet mysql; then
    echo "MySQL parado; ligando (pode pedir sua senha)..."
    sudo systemctl start mysql
fi

# --- Backup (no máximo 1 por dia, mantém os últimos 30) ---------------------
backup_do_dia() {
    local hoje arquivo parcial credenciais senha
    hoje="$(date +%F)"
    arquivo="$BACKUPS/meu_controle-$hoje.sql.gz"
    umask 077   # backups e pasta visíveis só para o dono
    mkdir -p "$BACKUPS"

    if [[ -f "$arquivo" ]]; then
        echo "Backup de hoje já existe: $arquivo"
    else
        parcial="$arquivo.parcial"
        credenciais="$(mktemp)"   # criado com permissão 600
        senha="$(env_valor DB_PASSWORD)"
        senha="${senha//\\/\\\\}"
        senha="${senha//\"/\\\"}"
        printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\nport="%s"\n' \
            "$(env_valor DB_USERNAME)" "$senha" \
            "$(env_valor DB_HOST)" "$(env_valor DB_PORT)" > "$credenciais"

        echo "Fazendo backup do banco..."
        if ! mysqldump --defaults-extra-file="$credenciais" \
                --single-transaction --quick --no-tablespaces \
                --default-character-set=utf8mb4 \
                "$(env_valor DB_DATABASE)" | gzip > "$parcial"; then
            rm -f "$credenciais" "$parcial"
            echo "ERRO: o backup falhou; o sistema não foi iniciado." >&2
            return 1
        fi
        rm -f "$credenciais"
        mv "$parcial" "$arquivo"
        echo "Backup salvo: $arquivo ($(du -h "$arquivo" | cut -f1))"
    fi

    # Os nomes têm a data, então a ordem alfabética é a cronológica.
    local antigos
    mapfile -t antigos < <(find "$BACKUPS" -maxdepth 1 -name 'meu_controle-*.sql.gz' -printf '%f\n' \
        | sort -r | tail -n +$((MANTER + 1)))
    for velho in "${antigos[@]}"; do
        rm -f -- "$BACKUPS/$velho"
        echo "Backup antigo removido: $velho"
    done
}
backup_do_dia

# --- Sistema ---------------------------------------------------------------
PIDS=()
desligar() {
    trap - INT TERM EXIT
    echo
    echo "Desligando o Meu Controle..."
    kill "${PIDS[@]}" 2>/dev/null || true
    wait 2>/dev/null || true
    exit 0
}
trap desligar INT TERM EXIT

php "$APP/artisan" queue:work --tries=1 --quiet &
PIDS+=($!)

(cd "$APP/public" && exec php -d upload_max_filesize=30M -d post_max_size=32M \
    -S "0.0.0.0:$PORTA" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php \
    2>/dev/null) &
PIDS+=($!)

IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
echo
echo "Meu Controle no ar:"
echo "  http://$(hostname).local:$PORTA"
[[ -n "$IP" ]] && echo "  http://$IP:$PORTA   (se o celular não abrir o .local)"
echo "Ctrl+C para desligar."

# Se um dos dois cair, desliga tudo.
wait -n || true
echo "O servidor ou a fila parou." >&2
