#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Put back catalog entries a Transifex pull dropped although the source still has them.

Usage: l10n-keep-repo-translations.py <social.pot> <git-ref> <lang>...

For each language, compares l10n/<lang>.json as it is now (freshly converted
from the pulled .po files) with the same file at <git-ref>. An entry from
<git-ref> comes back when the new catalog lacks its message and the extracted
template still has it: Transifex knows no translation for it, so the repository's
own is the only one there is. Where Transifex has a translation, it wins.
The entries are appended to both l10n/<lang>.json and l10n/<lang>.js, in the
format translationtool writes, and the rest of the files is left as it is.
"""

import json
import pathlib
import re
import subprocess
import sys

ESCAPES = {'n': '\n', 't': '\t', 'r': '\r', '"': '"', '\\': '\\'}


def unquote(line: str) -> str:
    body = line[line.index('"') + 1:line.rindex('"')]
    return re.sub(r'\\(.)', lambda m: ESCAPES.get(m.group(1), m.group(0)), body)


def source_keys(pot: pathlib.Path) -> set[str]:
    """Every message of the template, keyed as translationtool keys the catalogs."""
    keys = set()
    entry: dict[str, str] = {}
    field = None

    def flush() -> None:
        if entry.get('msgid'):
            if 'msgid_plural' in entry:
                keys.add('_' + entry['msgid'] + '_::_' + entry['msgid_plural'] + '_')
            else:
                keys.add(entry['msgid'])
        entry.clear()

    for line in pot.read_text(encoding='utf-8').splitlines():
        line = line.strip()
        if line.startswith('msgid '):
            flush()
            field = 'msgid'
        elif line.startswith('msgid_plural '):
            field = 'msgid_plural'
        elif line.startswith('msgstr') or line.startswith('msgctxt') or line.startswith('#') or not line:
            field = None
            continue
        elif not line.startswith('"'):
            continue
        if field is not None:
            entry[field] = entry.get(field, '') + unquote(line)
    flush()

    return keys


def encode(value: object) -> str:
    if isinstance(value, list):
        return '[' + ','.join(json.dumps(item, ensure_ascii=False) for item in value) + ']'
    return json.dumps(value, ensure_ascii=False)


def append(path: pathlib.Path, closing: str, lines: list[str]) -> None:
    text = path.read_text(encoding='utf-8')
    cut = text.rindex(closing)
    separator = '\n' if text[:cut].rstrip().endswith('{') else ',\n'
    path.write_text(text[:cut] + separator + ',\n'.join(lines) + text[cut:], encoding='utf-8')


def main() -> int:
    pot, ref, languages = pathlib.Path(sys.argv[1]), sys.argv[2], sys.argv[3:]
    source = source_keys(pot)
    if not source:
        print(f'{pot} has no messages', file=sys.stderr)
        return 1

    for lang in languages:
        catalog = pathlib.Path('l10n') / f'{lang}.json'
        try:
            before = json.loads(subprocess.run(
                ['git', 'show', f'{ref}:{catalog}'], check=True, capture_output=True, text=True,
            ).stdout)['translations']
        except subprocess.CalledProcessError:
            continue
        now = json.loads(catalog.read_text(encoding='utf-8'))['translations']

        kept = {
            message: translation for message, translation in before.items()
            if message not in now and message in source and translation not in ('', [])
        }
        print(f'{lang}: {len(kept)} entries Transifex lacks kept from {ref}')
        for message in kept:
            print(f'  {message}')
        if not kept:
            continue

        lines = [f'    {encode(message)} : {encode(translation)}' for message, translation in kept.items()]
        append(catalog, '\n},"pluralForm"', lines)
        append(catalog.with_suffix('.js'), '\n},\n"', lines)

    return 0


if __name__ == '__main__':
    sys.exit(main())
