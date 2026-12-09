# -*- coding: utf-8 -*-
"""
Extrai Gap Log e Vocabulário Avançado de blocos Markdown do Tracker_Aulas.md
e envia para o backend do bot no Telegram (https://english.reagiu.com.br/sync.php).
"""

import os
import re
import json
import requests

DEFAULT_TRACKER = r"I:\Meu Drive\Estudos\Inglês\Advanced\Tracker_Aulas.md"
DEFAULT_CONFIG = r"I:\Meu Drive\Estudos\Inglês\Advanced\Automacao\config_ia.json"


def parse_markdown_items(md_text: str) -> list:
    items = []
    current_date = ""
    section = None

    date_re = re.compile(r"^##\s+\[(\d{2}/\d{2}/\d{4}|\d{4}-\d{2}-\d{2})\]\s+Aula Conclu", re.IGNORECASE)
    vocab_re = re.compile(r"^\d+\.\s+\*\*(.+?)\*\*\s+[—–-]\s+(.+)$")

    for raw_line in md_text.splitlines():
        line = raw_line.strip()

        m_date = date_re.match(line)
        if m_date:
            current_date = m_date.group(1)
            section = None
            continue

        if line.startswith("### "):
            low = line.lower()
            if "gap log" in low and "para preencher" not in low:
                section = "gap"
            elif "vocabulário avançado" in low or "vocabulario avancado" in low:
                section = "vocab"
            else:
                section = None
            continue

        if line.startswith("## ") or line == "---":
            section = None
            continue

        if section == "gap" and line.startswith("|"):
            parts = [p.strip() for p in line.strip("|").split("|")]
            if len(parts) >= 2:
                wrong, right = parts[0], parts[1]
                if (
                    not wrong
                    or not right
                    or wrong.startswith(":---")
                    or wrong.startswith("---")
                    or "o que foi dito" in wrong.lower()
                    or "o que eu quis dizer" in wrong.lower()
                    or "(exemplo)" in wrong.lower()
                ):
                    continue
                items.append({
                    "type": "gap",
                    "prompt_wrong": wrong.replace("*", ""),
                    "target_correct": right.replace("*", ""),
                    "note": "Extracted from class Gap Log",
                    "source_date": current_date,
                })

        elif section == "vocab":
            m_voc = vocab_re.match(line)
            if m_voc:
                term = m_voc.group(1).strip()
                meaning = m_voc.group(2).strip()
                items.append({
                    "type": "vocab",
                    "prompt_wrong": meaning,
                    "target_correct": term,
                    "note": meaning,
                    "source_date": current_date,
                })

    return items


def sync_markdown_to_bot(md_text: str, cfg: dict) -> bool:
    sync_url = cfg.get("BOT_SYNC_URL")
    sync_secret = cfg.get("BOT_SYNC_SECRET")
    if not sync_url or not sync_secret:
        print("[BOT SYNC] BOT_SYNC_URL ou BOT_SYNC_SECRET não configurados.")
        return False

    items = parse_markdown_items(md_text)
    if not items:
        print("[BOT SYNC] Nenhum item de Gap Log ou Vocabulário encontrado para sincronizar.")
        return True

    try:
        res = requests.post(
            sync_url,
            headers={"X-Sync-Secret": sync_secret, "Content-Type": "application/json"},
            json={"items": items},
            timeout=15,
        )
        if res.status_code == 200:
            data = res.json()
            print(f"[BOT SYNC] OK — {data.get('added', 0)} novos itens adicionados (total: {data.get('total_items', '?')}).")
            return True
        else:
            print(f"[BOT SYNC] Erro HTTP {res.status_code}: {res.text}")
            return False
    except Exception as e:
        print(f"[BOT SYNC] Falha ao conectar: {e}")
        return False


if __name__ == "__main__":
    with open(DEFAULT_CONFIG, "r", encoding="utf-8") as f:
        cfg = json.load(f)
    with open(DEFAULT_TRACKER, "r", encoding="utf-8") as f:
        md = f.read()
    sync_markdown_to_bot(md, cfg)
