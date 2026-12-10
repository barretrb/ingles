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
            elif "correções da professora" in low or "correcoes da professora" in low:
                section = "correction"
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

        elif section == "correction" and line.startswith("* "):
            clean = line[2:].strip().replace("**", "")
            if ":" in clean:
                topic, detail = clean.split(":", 1)
                items.append({
                    "type": "gap",
                    "prompt_wrong": topic.strip(),
                    "target_correct": detail.strip(),
                    "note": f"Teacher Patricia correction ({topic.strip()})",
                    "source_date": current_date,
                })

    return items


ENGLISH_FILE_CURRENT_UNIT_ITEMS = [
    {
        "type": "gap",
        "prompt_wrong": "We arranged a taxi coming at 6:30 / I'm waiting my friend to arrive",
        "target_correct": "We arranged for a taxi to come / I'm waiting for my friend to arrive",
        "note": "English File Advanced Unit 6A (p.152): arrange, wait, plan + for + object + to + verb",
        "source_date": "EF-6A",
    },
    {
        "type": "gap",
        "prompt_wrong": "He made me to feel guilty / She let me to explain",
        "target_correct": "He made me feel guilty / She let me explain",
        "note": "English File Advanced Unit 6A (p.152): let/make + object + base verb (no 'to' in active)",
        "source_date": "EF-6A",
    },
    {
        "type": "gap",
        "prompt_wrong": "We were made clean the servers",
        "target_correct": "We were made to clean the servers",
        "note": "English File Advanced Unit 6A (p.152): passive 'be made' requires 'to + verb'",
        "source_date": "EF-6A",
    },
    {
        "type": "gap",
        "prompt_wrong": "I recommend to visit the client / We don't allow to eat here",
        "target_correct": "I recommend visiting the client / We don't allow eating here",
        "note": "English File Advanced Unit 6A (p.152): recommend/allow/advise + -ing when no object is used",
        "source_date": "EF-6A",
    },
    {
        "type": "gap",
        "prompt_wrong": "The firewall prevented us to access the server / I don't mind you to watch",
        "target_correct": "The firewall prevented us from accessing the server / I don't mind you watching",
        "note": "English File Advanced Unit 6A (p.152): prevent + object + from + -ing; mind/keep/risk + object + -ing",
        "source_date": "EF-6A",
    },
    {
        "type": "gap",
        "prompt_wrong": "I want that you send me the report / I would hate that you think",
        "target_correct": "I want you to send me the report / I would hate you to think",
        "note": "English File Advanced Unit 6A (p.152): want / would like / would hate + object + to + verb (never 'that')",
        "source_date": "EF-6A",
    },
]


def sync_markdown_to_bot(md_text: str, cfg: dict, include_book_unit: bool = False) -> bool:
    sync_url = cfg.get("BOT_SYNC_URL")
    sync_secret = cfg.get("BOT_SYNC_SECRET")
    if not sync_url or not sync_secret:
        print("[BOT SYNC] BOT_SYNC_URL ou BOT_SYNC_SECRET não configurados.")
        return False

    items = parse_markdown_items(md_text)
    if include_book_unit:
        items.extend(ENGLISH_FILE_CURRENT_UNIT_ITEMS)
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
    sync_markdown_to_bot(md, cfg, include_book_unit=True)
