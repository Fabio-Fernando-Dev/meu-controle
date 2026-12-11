"""Transcreve um áudio em português com o faster-whisper e imprime JSON.

Uso: transcrever.py ARQUIVO [--modelo small] [--modelos DIR] [--max-segundos 300]
Saída: {"texto": "...", "duracao": 12.3}  ou  {"erro": "longo"|"...", "duracao": ...} (código 2).
"""

import argparse
import json
import os
import sys


def sair(dados, codigo=0):
    print(json.dumps(dados, ensure_ascii=False))
    sys.exit(codigo)


def duracao(caminho):
    import av

    with av.open(caminho) as arquivo:
        if arquivo.duration:
            return arquivo.duration / 1_000_000
        stream = next((s for s in arquivo.streams if s.type == "audio"), None)
        if stream is not None and stream.duration and stream.time_base:
            return float(stream.duration * stream.time_base)
    return None


def main():
    p = argparse.ArgumentParser()
    p.add_argument("arquivo")
    p.add_argument("--modelo", default="small")
    p.add_argument("--modelos", default=os.path.join(os.path.dirname(os.path.abspath(__file__)), "modelos"))
    p.add_argument("--max-segundos", type=float, default=300)
    a = p.parse_args()

    try:
        segundos = duracao(a.arquivo)
    except Exception as e:  # arquivo que não é áudio
        sair({"erro": f"arquivo de áudio inválido: {e}"}, 2)
    if segundos is not None and segundos > a.max_segundos:
        sair({"erro": "longo", "duracao": segundos}, 2)

    from faster_whisper import WhisperModel

    modelo = WhisperModel(a.modelo, device="cpu", compute_type="int8", download_root=a.modelos)
    trechos, info = modelo.transcribe(a.arquivo, language="pt", vad_filter=True, beam_size=5)
    texto = " ".join(t.text.strip() for t in trechos).strip()
    sair({"texto": texto, "duracao": info.duration})


if __name__ == "__main__":
    main()
