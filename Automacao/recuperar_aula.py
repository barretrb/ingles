import os
import sys
from gravar_e_analisar_aula import (
    carregar_config,
    transcrever_com_groq_whisper,
    analisar_com_groq_llama,
    atualizar_tracker,
    enviar_resumo_whatsapp,
    BASE_DIR,
)
from sync_gaps_to_bot import sync_markdown_to_bot


def recuperar(wav_name: str | None = None):
    cfg = carregar_config()
    api_key = cfg.get("GROQ_API_KEY")
    if not api_key:
        print("API Key não encontrada.")
        return

    target_name = wav_name or "2026-12-14_Rafa-EF.wav"
    audio_path = target_name if os.path.isabs(target_name) else os.path.join(BASE_DIR, "Gravacoes", target_name)
    if not os.path.exists(audio_path):
        local_grav = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "Gravacoes", os.path.basename(target_name))
        if os.path.exists(local_grav):
            audio_path = local_grav
        else:
            print(f"Áudio não encontrado em {audio_path}")
            return

    print(f"Iniciando recuperação a partir de: {audio_path}")

    # 1. Transcrever
    transcricao = transcrever_com_groq_whisper(
        audio_path,
        api_key,
        cfg.get("MODELO_AUDIO", "whisper-large-v3-turbo"),
    )
    if not transcricao:
        return

    with open(os.path.join(os.path.dirname(__file__), "transcricao_debug.txt"), "w", encoding="utf-8") as f:
        f.write(transcricao)

    # 2. Analisar
    import re
    m_date = re.search(r"(\d{4}-\d{2}-\d{2})", os.path.basename(audio_path))
    data_aula = m_date.group(1) if m_date else None
    relatorio = analisar_com_groq_llama(
        transcricao,
        api_key,
        cfg.get("MODELO_TEXTO", "openai/gpt-oss-120b"),
        data_aula=data_aula,
    )

    # 3. Salvar, enviar WhatsApp e sincronizar com o bot
    if relatorio:
        local_backup = os.path.join(os.path.dirname(__file__), "Relatorio_Recuperado_Backup.md")
        with open(local_backup, "w", encoding="utf-8") as f:
            f.write(relatorio)
        print(f"Backup salvo localmente em: {local_backup}")

        atualizar_tracker(relatorio)
        enviar_resumo_whatsapp(relatorio, cfg)
        sync_markdown_to_bot(relatorio, cfg)


if __name__ == "__main__":
    arg = sys.argv[1] if len(sys.argv) > 1 else None
    recuperar(arg)
