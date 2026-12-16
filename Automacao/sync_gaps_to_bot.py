# -*- coding: utf-8 -*-
"""
Extrai Gap Log e Vocabulário Avançado de blocos Markdown do Tracker_Aulas.md
e envia para o backend do bot no Telegram (https://english.reagiu.com.br/sync.php).
"""

import os
import re
import json
import time
import requests

from drive_paths import resolver_base_dir

_BASE_DIR = resolver_base_dir()
DEFAULT_TRACKER = os.path.join(_BASE_DIR, "Tracker_Aulas.md")
DEFAULT_CONFIG = os.path.join(_BASE_DIR, "Automacao", "config_ia.json")
BOOK_MD_DIR = os.path.join(_BASE_DIR, "English_File_Student_Book_MD")
if not os.path.isdir(BOOK_MD_DIR):
    BOOK_MD_DIR = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "English_File_Student_Book_MD")
DEFAULT_DECK = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "00_Deck_Pos_Aula_Atual.md")
if not os.path.exists(DEFAULT_DECK):
    DEFAULT_DECK = os.path.join(_BASE_DIR, "00_Deck_Pos_Aula_Atual.md")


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


DEFAULT_BOOK_FILES = [
    "Student Book - 02 - 5B Not for profit (Pages 50-53).md",
    "Student Book - Vocabulary Bank - Money (Page 168).md",
    "Student Book - 01 - 6A Help, I need somebody (Pages 56-59).md",
    "Student Book - Grammar Bank - Unit 6A (Page 152).md",
    "Student Book - 02 - 6B Can't give it up (Pages 60-63).md",
    "Student Book - Grammar Bank - Unit 6B (Page 153).md",
    "Student Book - Vocabulary Bank - Prefixes (Page 169).md",
]


def extract_book_items_with_groq(cfg: dict, book_files: list | None = None, max_items_per_file: int = 4) -> list:
    """Extrai vocabulário e pontos gramaticais reais dos arquivos Markdown do English File Advanced."""
    api_key = cfg.get("GROQ_API_KEY")
    if not api_key or not os.path.isdir(BOOK_MD_DIR):
        return []

    model = cfg.get("MODELO_TEXTO", "openai/gpt-oss-120b")
    files = book_files or DEFAULT_BOOK_FILES
    extracted = []

    for fname in files:
        fpath = os.path.join(BOOK_MD_DIR, fname)
        if not os.path.exists(fpath):
            continue
        with open(fpath, "r", encoding="utf-8") as f:
            content = f.read().strip()
        if not content:
            continue

        excerpt = content[:7000]
        sys_prompt = (
            "You extract C1/C2 vocabulary and grammar items strictly from the provided English File Advanced Student Book excerpt. "
            "NEVER invent words or rules not explicitly present in the excerpt. "
            "Return ONLY valid JSON: {\"items\": [{\"type\": \"vocab\"|\"gap\", \"prompt_wrong\": \"...\", \"target_correct\": \"...\", \"note\": \"...\"}]}. "
            f"Return at most {max_items_per_file} high-value items. "
            "For 'vocab': target_correct = exact word/collocation from the excerpt, prompt_wrong = concise English meaning/cue, note = source unit/page + example from the book. "
            "For 'gap': prompt_wrong = common Brazilian/learner mistake for the book grammar rule, target_correct = natural C1/C2 sentence using the book rule, note = source unit/page."
        )
        usr_prompt = f"File: {fname}\n\n{excerpt}"
        try:
            res = None
            for attempt in range(2):
                res = requests.post(
                    "https://api.groq.com/openai/v1/chat/completions",
                    headers={"Authorization": f"Bearer {api_key}", "Content-Type": "application/json"},
                    json={
                        "model": model,
                        "messages": [
                            {"role": "system", "content": sys_prompt},
                            {"role": "user", "content": usr_prompt},
                        ],
                        "response_format": {"type": "json_object"},
                        "temperature": 0.2,
                    },
                    timeout=30,
                )
                if res.status_code != 429:
                    break
                time.sleep(5)
            time.sleep(1.5)
            if res is None or res.status_code != 200:
                code = res.status_code if res is not None else "N/A"
                print(f"[BOOK SYNC] Erro Groq em {fname}: HTTP {code}")
                continue
            raw_json = res.json()["choices"][0]["message"]["content"]
            parsed = json.loads(raw_json)
            for it in parsed.get("items", []):
                t = "vocab" if it.get("type") == "vocab" else "gap"
                pw = str(it.get("prompt_wrong", "")).strip()
                tc = str(it.get("target_correct", "")).strip()
                nt = str(it.get("note", "")).strip()
                if pw and tc:
                    extracted.append({
                        "type": t,
                        "prompt_wrong": pw,
                        "target_correct": tc,
                        "note": f"{nt} ({fname})" if nt else fname,
                        "source_date": "EF-BOOK",
                    })
        except Exception as e:
            print(f"[BOOK SYNC] Falha ao processar {fname}: {e}")

    return extracted


def post_items_to_bot(items: list, cfg: dict) -> bool:
    sync_url = cfg.get("BOT_SYNC_URL")
    sync_secret = cfg.get("BOT_SYNC_SECRET")
    if not sync_url or not sync_secret:
        print("[BOT SYNC] BOT_SYNC_URL ou BOT_SYNC_SECRET não configurados.")
        return False

    if not items:
        print("[BOT SYNC] Nenhum item encontrado para sincronizar.")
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


def parse_flashcard_deck(md_text: str) -> list:
    """Extrai flashcards estruturados de 00_Deck_Pos_Aula_Atual.md para a fila do bot."""
    items = []
    blocks = re.split(r"^###\s+Card\s+\d+.*$", md_text, flags=re.MULTILINE)
    for blk in blocks[1:]:
        m_front = re.search(r"\*\*Frente:\*\*\s*\n(.+?)(?:\n\*\*Verso:\*\*|\Z)", blk, re.DOTALL)
        m_resp = re.search(r"-\s+\*\*Resposta:\*\*\s*(.+)", blk)
        m_pad = re.search(r"-\s+\*\*Padr[aã]o:\*\*\s*(.+)", blk)
        m_arm = re.search(r"-\s+\*\*Armadilha:\*\*\s*(.+)", blk)
        if not m_front or not m_resp:
            continue
        frente = re.sub(r"\s+", " ", m_front.group(1)).strip()
        resp = m_resp.group(1).replace("**", "").replace("*", "").strip()
        pad = m_pad.group(1).strip() if m_pad else ""
        arm = m_arm.group(1).strip() if m_arm else ""
        note_parts = [p for p in (pad, arm) if p]
        items.append({
            "type": "gap",
            "prompt_wrong": f"{frente} | Trap: {arm}" if arm else frente,
            "target_correct": resp,
            "note": " — ".join(note_parts) if note_parts else "Flashcard Deck (EF-DECK)",
            "source_date": "EF-DECK",
        })
    return items


def sync_markdown_to_bot(md_text: str, cfg: dict, include_book_unit: bool = False) -> bool:
    items = parse_markdown_items(md_text)
    if include_book_unit:
        items.extend(ENGLISH_FILE_CURRENT_UNIT_ITEMS)
        items.extend(extract_book_items_with_groq(cfg))
        if os.path.exists(DEFAULT_DECK):
            with open(DEFAULT_DECK, "r", encoding="utf-8") as df:
                items.extend(parse_flashcard_deck(df.read()))
    return post_items_to_bot(items, cfg)


if __name__ == "__main__":
    with open(DEFAULT_CONFIG, "r", encoding="utf-8") as f:
        cfg = json.load(f)
    with open(DEFAULT_TRACKER, "r", encoding="utf-8") as f:
        md = f.read()
    sync_markdown_to_bot(md, cfg, include_book_unit=True)
