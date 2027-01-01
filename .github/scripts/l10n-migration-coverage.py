#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2027 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Report translation completeness for moving accounts; never modify catalogs.

The source is the same literal t/n calls guarded by TranslatableStringsTest.
Check those keys against the extracted POT so an extraction gap does not look
like untranslated work. Count nonempty strings and complete locale-specific
plural arrays and verify that the JSON and JavaScript catalogs agree.
"""
import argparse
import csv
import json
import re
import runpy
from pathlib import Path

MIGRATION_FILES = (
    'src/components/MigrationSettings.vue',
    'src/components/BlueskyMoveIn.vue',
    'src/components/BlueskyMoveInbound.vue',
    'src/components/BlueskyMoveAway.vue',
    'src/components/BlueskyMissingBlobs.vue',
    'src/components/MoveLastStep.vue',
    'src/components/ArchiveExport.vue',
    'src/components/BackupSettings.vue',
    'src/components/ImportResult.vue',
    'src/components/ImportProgress.vue',
    'src/components/ImportFailures.vue',
    'src/utils/importProgress.js',
    'src/utils/moveChecks.js',
    'src/views/SwitchWizard.vue',
)
COPY_HELPERS = (
    'src/components/ArchiveExport.vue',
    'src/components/BackupSettings.vue',
    'src/components/ImportResult.vue',
    'src/components/ImportProgress.vue',
    'src/components/ImportFailures.vue',
    'src/utils/importProgress.js',
)
LEAVE_HELPERS = (
    'src/components/BlueskyMoveAway.vue',
    'src/components/BlueskyMissingBlobs.vue',
    'src/utils/moveChecks.js',
)
TRANSLATION_CALL = re.compile(
    r'''(?<![\w$>])([tn])\(\s*['"]social['"]\s*,\s*'((?:[^'\\]|\\.)*)'(?:,\s*'((?:[^'\\]|\\.)*)')?'''
)
ESCAPES = {"'": "'", '"': '"', '\\': '\\', 'n': '\n', 't': '\t', 'r': '\r'}


def unescape(text):
    return re.sub(r'\\(.)', lambda match: ESCAPES.get(match[1], match[0]), text)


def keys(body):
    messages = set()
    for mode, one, many in TRANSLATION_CALL.findall(body):
        if mode == 'n':
            messages.add(f'_{unescape(one)}_::_{unescape(many)}_')
        else:
            messages.add(unescape(one))
    return messages


def scopes(root):
    def read(path):
        return (root / path).read_text(encoding='utf-8')

    def read_keys(files):
        return set().union(*(keys(read(path)) for path in files))

    settings = read('src/views/Settings.vue')
    title = keys(re.search(r"id: 'migration',.*?lede:.*?\n\s*},", settings, re.S)[0])
    errors = read('src/utils/serverError.js')
    refusals = keys(re.search(r"'bluesky-off':.*?'video-unsupported':[^\n]+", errors, re.S)[0])
    page = read('src/components/MigrationSettings.vue')
    template, script = page.split('<script>', 1)
    common, after_bring = template.split('<!-- bring an account here -->', 1)
    _, copy_and_leave = after_bring.split('<!-- keep a copy -->', 1)
    copy, leave = copy_and_leave.split('<!-- leave this server -->', 1)
    chooser = keys(re.search(r'choices\(\)\s*\{.*?\n\s*},', script, re.S)[0])
    shared = keys(common) | chooser | title | keys(script)
    return {
        'migration': read_keys(MIGRATION_FILES) | title | refusals,
        'copy_and_leave': keys(copy) | keys(leave) | shared | read_keys(COPY_HELPERS + LEAVE_HELPERS),
        'errors': refusals,
    }


def encode(value):
    return json.dumps(value, ensure_ascii=False, separators=(',', ':'))


def valid(message, translation, nplurals):
    if message.startswith('_') and '_::_' in message:
        return (
            isinstance(translation, list)
            and len(translation) == nplurals
            and all(isinstance(part, str) and part.strip() for part in translation)
        )
    return isinstance(translation, str) and bool(translation.strip())


def catalog_row(path, groups):
    document = json.loads(path.read_text(encoding='utf-8'))
    catalog = document['translations']
    nplurals = int(re.search(r'nplurals\s*=\s*(\d+)', document['pluralForm'])[1])
    javascript = path.with_suffix('.js').read_text(encoding='utf-8')
    row = {'locale': path.stem}
    for scope, messages in groups.items():
        translated = {
            message for message in messages
            if valid(message, catalog.get(message), nplurals)
        }
        row[f'{scope}_translated'] = len(translated)
        row[f'{scope}_total'] = len(messages)
        row[f'{scope}_catalog_mismatches'] = sum(
            f'{encode(message)} : {encode(catalog[message])}' not in javascript
            for message in translated
        )
    return row


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('pot', type=Path)
    parser.add_argument('--csv', type=Path, required=True)
    parser.add_argument('--root', type=Path, default=Path('.'))
    parser.add_argument('--strict-extraction', action='store_true',
                        help='fail if a migration literal is missing from the extracted POT')
    args = parser.parse_args()
    # Share the repository's existing translationtool key handling, including
    # multiline and plural POT entries.
    source_keys = runpy.run_path(
        str(Path(__file__).with_name('l10n-keep-repo-translations.py'))
    )['source_keys']
    extracted = source_keys(args.pot)
    if not extracted:
        parser.error('the extracted POT contains no source messages')
    groups = scopes(args.root)
    all_messages = set().union(*groups.values())
    extraction_gaps = sorted(all_messages - extracted)
    # Count the source literals that should be translated, even where an
    # extraction gap prevents translators from seeing one yet.
    rows = [
        catalog_row(path, groups)
        for path in sorted((args.root / 'l10n').glob('*.json'))
    ]
    if not rows:
        parser.error('no language catalogs found')
    args.csv.parent.mkdir(parents=True, exist_ok=True)
    with args.csv.open('w', encoding='utf-8', newline='') as output:
        writer = csv.DictWriter(output, fieldnames=rows[0].keys())
        writer.writeheader()
        writer.writerows(rows)

    print('## Account migration translation coverage\n')
    print(
        f'{len(rows)} shipped locales; {len(groups["migration"])} migration messages, '
        f'{len(groups["copy_and_leave"])} copy/leave and shared progress messages '
        f'and {len(groups["errors"])} related structured error messages.'
    )
    print('Coverage counts nonempty catalog values, not linguistic quality. '
          'Missing strings fall back to the English source.\n')
    if extraction_gaps:
        print(f'**{len(extraction_gaps)} migration literals absent from the POT.**\n')
        print('<details><summary>Extraction gaps</summary>\n\n')
        for message in extraction_gaps:
            print('- ' + message.replace('\n', ' '))
        print('\n</details>\n')
    else:
        print('All audited migration literals are in the extracted POT.\n')
    print('| Locale | All migration | Copy / leave | Errors | JSON/JS mismatches |')
    print('|---|---:|---:|---:|---:|')
    for row in sorted(rows, key=lambda row: (-row['migration_translated'], row['locale'])):
        cells = [
            f'{row[f"{scope}_translated"]}/{row[f"{scope}_total"]}'
            for scope in ('migration', 'copy_and_leave', 'errors')
        ]
        print(f'| {row["locale"]} | ' + ' | '.join(cells)
              + f' | {row["migration_catalog_mismatches"]} |')
    print('\nUse the Transifex project to translate missing strings. '
          'This audit does not edit or push any translation.')
    return 1 if args.strict_extraction and extraction_gaps else 0


if __name__ == '__main__':
    raise SystemExit(main())
