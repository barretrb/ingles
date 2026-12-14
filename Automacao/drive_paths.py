# -*- coding: utf-8 -*-
"""
Resolvedor dinâmico de caminhos do Google Drive entre múltiplos laptops.
Procura a pasta de Inglês em qualquer letra de unidade montada (I:, H:, G:, etc.)
antes de recorrer ao diretório local do workspace.
"""

import os
import string

_DRIVE_REL_PATHS = (
    os.path.join("Meu Drive", "Estudos", "Inglês", "Advanced"),
    os.path.join("My Drive", "Estudos", "Inglês", "Advanced"),
)


def resolver_base_dir(local_fallback: str | None = None) -> str:
    """Retorna o diretório raiz do projeto no Google Drive (qualquer letra) ou fallback local."""
    for letter in string.ascii_uppercase:
        drive_root = f"{letter}:\\"
        if not os.path.exists(drive_root):
            continue
        for rel in _DRIVE_REL_PATHS:
            candidate = os.path.join(drive_root, rel)
            if os.path.isdir(candidate):
                return candidate

    if local_fallback:
        return local_fallback
    return os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
