#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Differential parity contract driver for the Nextcloud host (#187).
 *
 * The Nextcloud-side counterpart of the standalone server's
 * `bin/parity-contract.php`: it runs the same fixed contract script in
 * `OCA\Social\Parity\ContractRunner` over HTTP against a live Nextcloud
 * Social instance and writes the same canonical document, so the two
 * documents compare under the same `--expect` gate. Only the session
 * differs — `SessionFlow::Nextcloud` performs the `/login` `requesttoken`
 * flow a Nextcloud host answers instead of the standalone form shape.
 *
 * Usage:
 *   php tools/parity-contract.php --base-url=https://cloud.example \
 *       --actor=alice --password='secret' \
 *       --out=/tmp/contract-nextcloud.json [--expect=FILE] [--artifact-dir=DIR]
 *
 * Options:
 *   --base-url=URL     required; the Nextcloud host under test. The app's
 *                      client API answers at the instance root
 *                      (`/api/v1/...`), not under `/apps/social`.
 *   --actor=LOGIN      the Nextcloud login name the session uses
 *                      (default: admin)
 *   --password=SECRET  its password; required unless --no-login
 *   --no-login         skip the session steps (public reads only)
 *   --post=ID          post id to exercise; default: first fxp-* post in
 *                      the public timeline not authored by --actor. The
 *                      fxp-* fixture graph is a standalone-server seed, so
 *                      on this host --post is normally required.
 *   --limit=N          timeline page size (default 5)
 *   --label=NAME       host label recorded in provenance (default: nextcloud)
 *   --database=DRIVER  database driver label recorded in provenance
 *   --nextcloud-version=V  Nextcloud version recorded in provenance
 *   --partial          skip contract steps whose ids the host never
 *                      returned and mark the document `incomplete`
 *                      (default: on; --strict restores the abort)
 *   --strict           abort on the first step the host cannot answer,
 *                      like the standalone producer does
 *   --out=FILE         write the contract document here
 *   --expect=FILE      compare against a reference document; exit 1 on diff
 *   --artifact-dir=DIR on --expect failure, write expected/actual/diff JSON
 *   --ignore=PATHS     comma-separated dotted paths excluded from --expect
 *                      (`*` matches one segment); `provenance.created_at`
 *                      and `provenance.origin` are always ignored
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use OCA\Social\Parity\ContractException;
use OCA\Social\Parity\ContractRunner;
use OCA\Social\Parity\CurlContractTransport;
use OCA\Social\Parity\SessionFlow;

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "Run this from the command line.\n");
	exit(2);
}

$options = getopt('', [
	'base-url::', 'actor::', 'password::', 'no-login', 'post::', 'limit::',
	'label::', 'database::', 'nextcloud-version::', 'partial', 'strict',
	'out::', 'expect::', 'artifact-dir::', 'ignore::', 'help',
]);
if (isset($options['help'])) {
	fwrite(STDOUT, "Usage: php tools/parity-contract.php --base-url=URL [--actor=L] [--password=P] [--no-login] [--post=ID] [--limit=N] [--label=L] [--database=D] [--nextcloud-version=V] [--partial|--strict] [--out=F] [--expect=F] [--artifact-dir=D] [--ignore=a.b,c.d]\n");
	exit(0);
}

$baseUrl = $options['base-url'] ?? null;
if (!is_string($baseUrl) || $baseUrl === '') {
	fwrite(STDERR, "--base-url is required.\n");
	exit(2);
}
$baseUrl = rtrim($baseUrl, '/');
$noLogin = array_key_exists('no-login', $options);

$transport = new CurlContractTransport($baseUrl);

$app = ['id' => 'social'];
$infoXml = @simplexml_load_file($root . '/appinfo/info.xml');
if ($infoXml !== false) {
	$version = trim((string)$infoXml->version);
	if ($version !== '') {
		$app['version'] = $version;
	}
}
$appRef = gitReference($root);
if ($appRef !== null) {
	$app['reference'] = $appRef;
}

$provenance = [
	'tool' => 'tools/parity-contract.php',
	'host' => ['label' => option($options, 'label') ?? 'nextcloud'],
	'app' => $app,
	// The routes this host does not mount still answer — usually the
	// client-API 404 — and that answer is contract data, so the document
	// says up front which gaps are structural rather than per-run.
	'known_limits' => [
		'The step paths are the core contract\'s; routes the app does not mount answer their real status and body.',
		'The session is the Nextcloud /login requesttoken flow (SessionFlow::Nextcloud), not the standalone form shape.',
		'The fxp-* seeded graph is a standalone-server fixture; without --post the seeded steps are skipped and provenance.incomplete says why.',
		'--partial (the default here) skips steps whose ids the host never returned instead of aborting; --strict matches the standalone abort.',
	],
];
if (($database = option($options, 'database')) !== null) {
	$provenance['database'] = ['driver' => $database];
}
if (($nextcloudVersion = option($options, 'nextcloud-version')) !== null) {
	$provenance['nextcloud'] = ['version' => $nextcloudVersion];
}
$provenance['php'] = PHP_VERSION;

$runner = new ContractRunner($transport, $baseUrl, $provenance, SessionFlow::Nextcloud);

$runOptions = [
	'actor' => option($options, 'actor') ?? 'admin',
	'password' => option($options, 'password') ?? '',
	'login' => !$noLogin,
	'limit' => option($options, 'limit') !== null ? (int)option($options, 'limit') : 5,
	'partial' => !isset($options['strict']),
	'dataset' => ['seed_fixture' => true],
];
if (($post = option($options, 'post')) !== null) {
	$runOptions['post'] = $post;
}

try {
	$document = $runner->run($runOptions);
} catch (ContractException $exception) {
	fwrite(STDERR, 'Contract failed: ' . $exception->getMessage() . "\n");
	exit(2);
} catch (Throwable $exception) {
	fwrite(STDERR, 'Contract error: ' . $exception->getMessage() . "\n");
	exit(2);
}

$canonical = ContractRunner::canonical($document);

$out = $options['out'] ?? null;
if (is_string($out) && $out !== '') {
	if (file_put_contents($out, $canonical) === false) {
		fwrite(STDERR, "Cannot write contract document to {$out}\n");
		exit(2);
	}
	fwrite(STDOUT, "contract document written to {$out}\n");
} else {
	fwrite(STDOUT, $canonical);
}

$expect = $options['expect'] ?? null;
if (!is_string($expect) || $expect === '') {
	exit(0);
}
if (!is_file($expect)) {
	fwrite(STDERR, "Reference document {$expect} not found.\n");
	exit(2);
}

$expected = json_decode((string)file_get_contents($expect), true);
if (!is_array($expected)) {
	fwrite(STDERR, "Reference document {$expect} is not valid JSON.\n");
	exit(2);
}

$ignore = ['provenance.created_at', 'provenance.origin'];
if (isset($options['ignore']) && is_string($options['ignore']) && $options['ignore'] !== '') {
	foreach (explode(',', $options['ignore']) as $path) {
		$path = trim($path);
		if ($path !== '') {
			$ignore[] = $path;
		}
	}
}

$differences = ContractRunner::diff($expected, $document, $ignore);
if ($differences === []) {
	fwrite(STDOUT, "contract matches {$expect}\n");
	exit(0);
}

$artifactDir = $options['artifact-dir'] ?? null;
if (is_string($artifactDir) && $artifactDir !== '') {
	if (!is_dir($artifactDir) && !mkdir($artifactDir, 0o770, true) && !is_dir($artifactDir)) {
		fwrite(STDERR, "Cannot create artifact directory {$artifactDir}\n");
	} else {
		file_put_contents($artifactDir . '/expected.json', ContractRunner::canonical($expected));
		file_put_contents($artifactDir . '/actual.json', $canonical);
		file_put_contents(
			$artifactDir . '/diff.json',
			json_encode(['differences' => $differences], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
		);
		fwrite(STDOUT, "failure artifacts written to {$artifactDir}\n");
	}
}

fwrite(STDERR, sprintf("contract diverges from %s in %d place(s):\n", $expect, count($differences)));
foreach (array_slice($differences, 0, 20) as $difference) {
	fwrite(STDERR, '  ' . $difference['path'] . "\n");
}
if (count($differences) > 20) {
	fwrite(STDERR, '  … ' . (count($differences) - 20) . " more\n");
}

exit(1);

/**
 * A getopt long option's string value, or null when absent or bare.
 *
 * @param array<string, mixed> $options
 */
function option(array $options, string $name): ?string {
	$value = $options[$name] ?? null;

	return is_string($value) && $value !== '' ? $value : null;
}

/**
 * The checkout's HEAD commit, read from .git without shelling out: handles
 * a plain checkout and a linked worktree (`.git` is a file naming the real
 * gitdir, whose `commondir` points back at the shared one).
 */
function gitReference(string $root): ?string {
	$gitDir = $root . '/.git';
	if (is_file($gitDir)) {
		$pointer = trim((string)@file_get_contents($gitDir));
		if (str_starts_with($pointer, 'gitdir:')) {
			$gitDir = trim(substr($pointer, 7));
		}
	}
	if (!is_dir($gitDir)) {
		return null;
	}

	$head = trim((string)@file_get_contents($gitDir . '/HEAD'));
	if (preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
		return $head;
	}
	if (!str_starts_with($head, 'ref: ')) {
		return null;
	}
	$ref = substr($head, 5);

	$dirs = [$gitDir];
	$commonFile = $gitDir . '/commondir';
	if (is_file($commonFile)) {
		$common = trim((string)@file_get_contents($commonFile));
		if ($common !== '') {
			$resolved = realpath($gitDir . '/' . $common);
			if (is_string($resolved)) {
				$dirs[] = $resolved;
			}
		}
	}

	foreach ($dirs as $dir) {
		$sha = trim((string)@file_get_contents($dir . '/' . $ref));
		if (preg_match('/^[0-9a-f]{40}$/', $sha) === 1) {
			return $sha;
		}
		$packed = $dir . '/packed-refs';
		if (is_file($packed)) {
			foreach (file($packed, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
				if ($line !== '' && $line[0] !== '#' && $line[0] !== '^'
					&& str_ends_with($line, ' ' . $ref)
				) {
					$sha = substr($line, 0, 40);
					if (preg_match('/^[0-9a-f]{40}$/', $sha) === 1) {
						return $sha;
					}
				}
			}
		}
	}

	return null;
}
