<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests;

use OCP\AppFramework\Http\Attribute\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;

/**
 * Keeps `docs/` mechanically in sync with the code.
 *
 * Most of this is parsed out of the source files with regular expressions,
 * because the classes involved (commands, in particular) extend
 * server-internal base classes that are not autoloadable in the standalone
 * test suite. The routes are the exception: they are `#[FrontpageRoute]`
 * attributes on controller methods, and controllers only extend
 * `OCP\AppFramework\Controller`, which the OCP stubs provide — so they are
 * read by reflection, the same way the server reads them.
 *
 * Only contracts that a reader of the docs would act on are asserted: occ
 * command names, HTTP route URLs, supported version ranges and the app
 * version. Counts of internal classes are deliberately not asserted.
 */
class DocumentationTest extends TestCase {
	/** Endpoints the app serves outside its route table, so the doc may name them. */
	private const NON_ROUTE_ENDPOINTS = [
		// Registered as an IHandler in lib/WellKnown/WebfingerHandler.php, not as a route.
		'/.well-known/webfinger',
	];

	/** The hand-written documents whose claims are checked here. */
	private const DOCUMENTATION_FILES = [
		'README.md',
		'docs/API.md',
		'docs/Architecture.md',
		'docs/OCC-Commands.md',
		'docs/User-Guide.md',
	];

	/**
	 * Options every command has without declaring one, so a section may name
	 * them with no `addOption()` to match: `--output` comes from the app's own
	 * `SocialCommand`, the rest from Symfony's default definition.
	 */
	private const INHERITED_OPTIONS = [
		'output',
		'help',
		'quiet',
		'verbose',
		'version',
		'ansi',
		'no-ansi',
		'no-interaction',
	];

	public function testInfoXmlRegistersEveryCommandClass(): void {
		$onDisk = $this->commandClassesOnDisk();
		$registered = $this->registeredCommandClasses();

		$this->assertSame(
			[],
			array_values(array_diff($onDisk, $registered)),
			'These command classes exist in lib/Command/ but are not registered:'
			. ' add a <command> entry for each in appinfo/info.xml.'
		);
		$this->assertSame(
			[],
			array_values(array_diff($registered, $onDisk)),
			'These <command> entries in appinfo/info.xml have no class in lib/Command/:'
			. ' remove them from appinfo/info.xml or add the missing class.'
		);
	}

	public function testEveryRegisteredCommandIsDocumented(): void {
		$registered = $this->registeredCommandNames();
		$documented = $this->documentedCommandNames();

		$this->assertSame(
			[],
			array_values(array_diff($registered, $documented)),
			'These occ commands are registered but undocumented:'
			. ' document them in docs/OCC-Commands.md.'
		);
		$this->assertSame(
			[],
			array_values(array_diff($documented, $registered)),
			'These occ commands are documented in docs/OCC-Commands.md but not registered:'
			. ' remove them from docs/OCC-Commands.md, or register them in appinfo/info.xml.'
		);
	}

	public function testEveryRouteIsDocumented(): void {
		$routes = $this->routeUrls();
		$documented = $this->documentedPaths();

		$this->assertSame(
			[],
			array_values(array_diff($routes, $documented)),
			'These routes of the app are undocumented:'
			. ' document these routes in docs/API.md (keep the {placeholder} names verbatim).'
		);
	}

	/**
	 * The routes docs/API.md tells clients to call with the Nextcloud session
	 * are the routes that refuse every bearer token, which RouteAuthMatrixTest
	 * finds in the code and lists in `WEB_SESSION_ONLY`: a client builds its
	 * choice of credentials from that table, so a route missing from it fails
	 * with a 403 the client was not told about.
	 */
	public function testTheNextcloudSessionRoutesInTheDocsAreTheRoutesThatRefuseBearerTokens(): void {
		$listed = (new \ReflectionClassConstant(AppInfo\RouteAuthMatrixTest::class, 'WEB_SESSION_ONLY'))->getValue();
		$this->assertIsArray($listed);

		$refusing = [];
		foreach (array_keys($listed) as $route) {
			[$controller, $method] = explode('::', $route);
			$attributes = (new \ReflectionMethod('OCA\\Social\\Controller\\' . $controller, $method))
				->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF);
			$this->assertNotEmpty($attributes, $route . ' has no route attribute.');
			foreach ($attributes as $attribute) {
				$definition = $attribute->newInstance()->toArray();
				$refusing[] = strtoupper((string)($definition['verb'] ?? 'GET')) . ' ' . $this->normalisePath((string)$definition['url']);
			}
		}

		$section = $this->read('docs/API.md');
		$start = strpos($section, "\n### Which credentials a route takes\n");
		$this->assertNotFalse($start, 'docs/API.md has no section "Which credentials a route takes".');
		$section = substr($section, $start + 1);
		$end = preg_match('/\n#{2,3} /', $section, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : strlen($section);
		preg_match_all('/^\|\s*([A-Z]+)\s*\|\s*`(\/[^`]*)`/m', substr($section, 0, $end), $rows, PREG_SET_ORDER);
		$documented = array_map(fn (array $row): string => $row[1] . ' ' . $this->normalisePath($row[2]), $rows);

		$this->assertNotEmpty($refusing, 'WEB_SESSION_ONLY names no route: the table would be checked against nothing.');
		$this->assertSame(
			$this->normalise($refusing),
			$this->normalise($documented),
			'The Nextcloud-session routes in docs/API.md ("Which credentials a route takes")'
			. ' differ from WEB_SESSION_ONLY in tests/AppInfo/RouteAuthMatrixTest.php.'
		);
	}

	public function testDocumentedPathsAreRealRoutes(): void {
		$routes = $this->routeUrls();
		$documented = $this->documentedPaths();

		$this->assertSame(
			[],
			array_values(array_diff($documented, $routes)),
			'These paths in docs/API.md are not routes:'
			. ' remove them from docs/API.md, or fix the path (a wrong {placeholder} name'
			. ' counts as a wrong path) so it matches the url of a route.'
		);
	}

	public function testOnlyTheEndpointCellCountsAsADocumentedPath(): void {
		$this->assertSame(
			'/xrpc/{method}',
			$this->documentedPathFromRow('| OPTIONS | `/xrpc/{method}` | The Fediverse `/api/` policy is separate. |'),
		);
		$this->assertSame(
			'/admin/recommendations',
			$this->documentedPathFromRow('| GET/PUT | `/admin/recommendations` | Reads or updates settings. |'),
		);
	}

	/**
	 * The method beside a route in `docs/API.md` is what a client will send.
	 *
	 * A path that exists is not enough: `GET` where the route is a `POST` is a
	 * 405 for whoever believed the document, and the existing check compares
	 * only paths. It has happened — a route changed verb and the table did
	 * not.
	 *
	 * Only rows that name exactly one path are compared: a row like
	 * "`/api/v1/statuses/{nid}/favourite`, `…/unfavourite`" is prose about two
	 * routes, and reading a verb off it would be guessing.
	 */
	public function testDocumentedMethodsMatchTheRoutes(): void {
		$verbs = [];
		foreach ($this->attributeRoutes() as $route) {
			$path = $this->normalisePath((string)$route['url']);
			$verbs[$path][] = strtoupper((string)($route['verb'] ?? 'GET'));
		}
		foreach ($this->arrayRoutes() as $route) {
			$path = $this->normalisePath((string)$route['url']);
			$verbs[$path][] = strtoupper((string)($route['verb'] ?? 'GET'));
		}

		$wrong = [];
		foreach (explode("\n", $this->read('docs/API.md')) as $line) {
			$line = trim($line);
			if (!str_starts_with($line, '|')) {
				continue;
			}

			$cells = array_map('trim', explode('|', trim($line, '|')));
			if (count($cells) < 2) {
				continue;
			}

			$method = strtoupper(trim($cells[0], ' `*'));
			if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
				continue;
			}

			preg_match_all('/`(\/[^`]*)`/', $cells[1], $matches);
			if (count($matches[1]) !== 1) {
				continue;
			}

			$path = $this->normalisePath($matches[1][0]);
			if (in_array($matches[1][0], self::NON_ROUTE_ENDPOINTS, true) || !isset($verbs[$path])) {
				// a path that is not a route at all is the other test's to report
				continue;
			}

			if (!in_array($method, $verbs[$path], true)) {
				$wrong[] = $method . ' ' . $path . ' (the route answers '
					. implode('/', array_unique($verbs[$path])) . ')';
			}
		}

		$this->assertSame(
			[],
			$wrong,
			'docs/API.md states a method the route does not answer; a client that'
			. " believes the document gets a 405:\n" . implode("\n", $wrong)
		);
	}

	public function testSupportedNextcloudVersionsAreDocumented(): void {
		$doc = $this->read('docs/Architecture.md');

		$this->assertSame(
			$this->dependencyVersion('nextcloud', 'min'),
			$this->documentedVersion($doc, 'nextcloud', 'min'),
			'docs/Architecture.md states the wrong minimum Nextcloud version:'
			. ' state the <nextcloud min-version> from appinfo/info.xml.'
		);
		$this->assertSame(
			$this->dependencyVersion('nextcloud', 'max'),
			$this->documentedVersion($doc, 'nextcloud', 'max'),
			'docs/Architecture.md states the wrong maximum Nextcloud version:'
			. ' state the <nextcloud max-version> from appinfo/info.xml.'
		);
	}

	public function testSupportedPhpVersionsAreDocumented(): void {
		$doc = $this->read('docs/Architecture.md');

		$this->assertSame(
			$this->dependencyVersion('php', 'min'),
			$this->documentedVersion($doc, 'php', 'min'),
			'docs/Architecture.md states the wrong minimum PHP version:'
			. ' state the <php min-version> from appinfo/info.xml.'
		);
		$this->assertSame(
			$this->dependencyVersion('php', 'max'),
			$this->documentedVersion($doc, 'php', 'max'),
			'docs/Architecture.md states the wrong maximum PHP version:'
			. ' state the <php max-version> from appinfo/info.xml.'
		);
	}

	public function testAppVersionMatchesComposerVersion(): void {
		$composer = json_decode($this->read('composer.json'), true, 512, JSON_THROW_ON_ERROR);
		// Not an early return: this check used to disable itself when the key
		// was absent, so deleting "version" silenced it instead of failing it.
		$this->assertArrayHasKey(
			'version',
			$composer,
			'composer.json declares no version, so nothing here compares it with'
			. ' appinfo/info.xml: add "version" to composer.json.'
		);

		$this->assertSame(
			$this->appVersion(),
			(string)$composer['version'],
			'The version in composer.json disagrees with <version> in appinfo/info.xml:'
			. ' bump "version" in composer.json to the appinfo/info.xml version'
			. ' (appinfo/info.xml is the release version of the app).'
		);
	}

	/**
	 * The README summarizes integrations in a capability/limit matrix.
	 *
	 * This checks the information structure, not editorial headings or exact
	 * wording. A compact matrix is as useful as a separate "not implemented"
	 * list and avoids making routine README edits break PHPUnit.
	 */
	public function testReadmeHasAFeatureAndLimitMatrix(): void {
		$readme = $this->read('README.md');
		$this->assertStringContainsString('| Area | Supported features | Important limits |', $readme);

		$rows = [];
		$inside = false;
		foreach (explode("\n", $readme) as $line) {
			if (preg_match('/^##\s+What it supports\s*$/i', $line) === 1) {
				$inside = true;
				continue;
			}
			if ($inside && str_starts_with($line, '## ')) {
				break;
			}
			if ($inside && str_starts_with($line, '|') && !str_contains($line, '---')) {
				$rows[] = array_map('trim', explode('|', trim($line, '|')));
			}
		}

		$this->assertGreaterThanOrEqual(6, count($rows), 'The README support matrix is missing integration rows.');
		foreach ($rows as $index => $row) {
			$this->assertCount(3, $row, 'Support matrix row ' . ($index + 1) . ' needs a feature, capability and limit.');
			$this->assertNotSame('', $row[0]);
			$this->assertNotSame('', $row[1]);
			$this->assertNotSame('', $row[2]);
		}
	}

	/**
	 * Every table the code declares is in the schema table of the doc.
	 *
	 * `social_report`, `social_moderation` and `social_stream_card` were all
	 * missing, the last appearing nowhere in the document at all.
	 */
	public function testEveryDeclaredTableIsInTheSchemaTable(): void {
		$declared = $this->declaredTables();
		$documented = $this->documentedTables();

		$this->assertNotEmpty($declared, 'No TABLE_* constants found in lib/Db/CoreRequestBuilder.php.');
		$this->assertSame(
			[],
			array_values(array_diff($declared, $documented)),
			'These tables are declared in CoreRequestBuilder but missing from the schema'
			. ' table in docs/Architecture.md: add a row for each.'
		);
		$this->assertSame(
			[],
			array_values(array_diff($documented, $declared)),
			'These tables have a row in the schema table of docs/Architecture.md but are'
			. ' not declared in CoreRequestBuilder: remove the row, or fix the name.'
		);
	}

	/**
	 * Every option a command declares has a row in that command's section, and
	 * every option documented there exists.
	 *
	 * Until this existed, only command *names* were checked, so a documented
	 * flag was worth nothing: the doc claimed for months that key rotation was
	 * not part of `social:cache:refresh` while `--rotate-keys` sat in its
	 * `configure()`, and an operator who read that never rotated a key.
	 *
	 * Options every command inherits from `SocialCommand` and Symfony are not
	 * declared per command and are not required to have a row.
	 */
	public function testDocumentedCommandOptionsMatchTheCode(): void {
		$sections = $this->documentedCommandSections();
		$problems = [];

		foreach ($this->commandFiles() as $code) {
			$name = $this->commandNameOf($code);
			if ($name === null || $this->isHiddenCommand($code)) {
				continue;
			}

			$declared = $this->configuredNames($code, 'addOption');
			$documented = $this->documentedOptionNames($sections[$name] ?? '');

			foreach (array_diff($declared, $documented) as $option) {
				$problems[] = $name . ': --' . $option . ' is declared in lib/Command/'
					. ' but has no row in docs/OCC-Commands.md';
			}
			foreach (array_diff($documented, $declared, self::INHERITED_OPTIONS) as $option) {
				$problems[] = $name . ': --' . $option . ' is documented in'
					. ' docs/OCC-Commands.md but the command declares no such option';
			}
		}

		$this->assertSame([], $problems, implode("\n", $problems));
	}

	/**
	 * The same for arguments, which are positional: documenting one the
	 * command does not take, or leaving one out, makes the synopsis wrong in a
	 * way a reader cannot see.
	 */
	public function testDocumentedCommandArgumentsMatchTheCode(): void {
		$sections = $this->documentedCommandSections();
		$problems = [];

		foreach ($this->commandFiles() as $code) {
			$name = $this->commandNameOf($code);
			if ($name === null || $this->isHiddenCommand($code)) {
				continue;
			}

			$declared = $this->configuredNames($code, 'addArgument');
			$documented = $this->documentedArgumentNames($sections[$name] ?? '');

			foreach (array_diff($declared, $documented) as $argument) {
				$problems[] = $name . ': the ' . $argument . ' argument has no row'
					. ' in the argument table of docs/OCC-Commands.md';
			}
			foreach (array_diff($documented, $declared) as $argument) {
				$problems[] = $name . ': docs/OCC-Commands.md documents an argument '
					. $argument . ' the command does not declare';
			}
		}

		$this->assertSame([], $problems, implode("\n", $problems));
	}

	/**
	 * Every repair step registered in appinfo/info.xml has a row in the
	 * integration table of docs/Architecture.md, and every row is registered.
	 *
	 * `CacheFeaturedCollections` ran on every upgrade for a release without
	 * appearing in the document at all, which is the same shape of miss the
	 * `<command>` check above was written for.
	 */
	public function testEveryRepairStepIsDocumented(): void {
		$registered = $this->registeredRepairSteps();
		$documented = $this->documentedRepairSteps();

		$this->assertNotEmpty($registered, 'appinfo/info.xml registers no repair steps.');
		$this->assertSame(
			[],
			array_values(array_diff($registered, $documented)),
			'These repair steps are registered in appinfo/info.xml but missing from the'
			. ' integration table in docs/Architecture.md: add a row for each.'
		);
		$this->assertSame(
			[],
			array_values(array_diff($documented, $registered)),
			'These repair steps have a row in docs/Architecture.md but are not registered'
			. ' in appinfo/info.xml: remove the row, or register the step.'
		);
	}

	/** The documents a configuration key may be described in. */
	private const CONFIG_KEY_DOCUMENTS = [
		'docs/Admin.md',
		'docs/Atproto-Compatibility.md',
	];

	/**
	 * Every key `ConfigService` declares is described in the configuration
	 * reference.
	 *
	 * Twenty-two were not — the For you tuning, the sidebar sections, the
	 * signup notice, the Bluesky cursors among them — and an operator reading
	 * the reference had no way of knowing they existed, let alone what a value
	 * meant. The Bluesky keys are described in the Bluesky document; every
	 * other one belongs in a table of docs/Admin.md.
	 */
	public function testEveryConfigKeyIsDocumented(): void {
		preg_match_all(
			"/public const [A-Z_]+ = '([a-z_.]+)';/",
			$this->read('lib/Service/ConfigService.php'),
			$matches
		);
		$keys = $this->normalise($matches[1]);
		$this->assertNotEmpty($keys, 'No string constants found in lib/Service/ConfigService.php.');

		$documented = '';
		foreach (self::CONFIG_KEY_DOCUMENTS as $file) {
			$documented .= $this->read($file);
		}
		$missing = array_values(array_filter(
			$keys,
			static fn (string $key): bool => !str_contains($documented, '`' . $key . '`')
		));

		$this->assertSame(
			[],
			$missing,
			'These configuration keys are declared in ConfigService but described in none of '
			. implode(', ', self::CONFIG_KEY_DOCUMENTS) . ': add a row for each to the'
			. ' matching table under "Configuration" in docs/Admin.md.'
		);
	}

	/**
	 * Every background job registered in appinfo/info.xml has a row in the
	 * integration table of docs/Architecture.md, and every row that says it
	 * is registered there is.
	 *
	 * `Cron\MediaSweep` ran daily for weeks without appearing in the table,
	 * the same shape of miss the repair-step check above was written for.
	 */
	public function testEveryRegisteredBackgroundJobIsDocumented(): void {
		$registered = $this->registeredBackgroundJobs();
		$documented = $this->documentedBackgroundJobs();

		$this->assertNotEmpty($registered, 'appinfo/info.xml registers no background jobs.');
		$this->assertSame(
			[],
			array_values(array_diff($registered, array_keys($documented))),
			'These background jobs are registered in appinfo/info.xml but missing from the'
			. ' integration table in docs/Architecture.md: add a "| Background Jobs |" row for each.'
		);
		$this->assertSame(
			[],
			array_values(array_diff(array_keys(array_filter($documented)), $registered)),
			'These rows of the integration table in docs/Architecture.md say the job is'
			. ' registered in appinfo/info.xml, and it is not: fix the source column, or register the job.'
		);
	}

	public function testArchitectureStatesTheAppVersion(): void {
		$found = preg_match(
			'/\*\*App version:\*\*\s*`?([0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?)`?/',
			$this->read('docs/Architecture.md'),
			$match
		);
		$this->assertSame(
			1,
			$found,
			'docs/Architecture.md no longer states an "**App version:**", so nothing'
			. ' compares it with appinfo/info.xml.'
		);

		$this->assertSame(
			$this->appVersion(),
			$match[1],
			'docs/Architecture.md states the wrong app version: state the <version>'
			. ' from appinfo/info.xml.'
		);
	}

	/**
	 * A sentence that denies a route exists has to be right.
	 *
	 * The route tables of docs/API.md are checked both ways already, but prose
	 * saying "there is no `/api/v1/lists` route" was checked by nothing — and a
	 * documented absence that is in fact present is the direction the rest of
	 * this file is blind in. Only an explicit denial is examined, so naming a
	 * real route in ordinary prose is not an offence.
	 */
	public function testNoDocumentedDenialOfARouteIsFalse(): void {
		$routes = $this->routeUrls();
		$offenders = [];

		foreach ($this->documentationFiles() as $file => $content) {
			preg_match_all('/\bno\s+`(\/[^`]+)`\s+route\b/i', $content, $matches);
			foreach ($matches[1] as $path) {
				if (in_array($this->normalisePath($path), $routes, true)) {
					$offenders[] = $file . ' says there is no ' . $path . ' route, and there is';
				}
			}
		}

		$this->assertSame([], $offenders, implode("\n", $offenders));
	}

	/**
	 * A symbol the documentation says is commented out may not be called by
	 * live code.
	 *
	 * docs/OCC-Commands.md told operators that key-pair rotation was
	 * unavailable because "the `blindKeyRotation()` call is commented out",
	 * six lines after documenting the flag that calls it. Nothing could catch
	 * that: every check here asks whether a documented feature exists, and
	 * this was the opposite — a feature that exists, documented as absent.
	 */
	public function testNothingDocumentedAsCommentedOutIsLive(): void {
		$offenders = [];

		foreach ($this->documentationFiles() as $file => $content) {
			preg_match_all(
				'/`([A-Za-z_][A-Za-z0-9_]*)\(\)`(?:(?!`[A-Za-z_]).){0,160}?\bcommented out\b/is',
				$content,
				$matches
			);

			foreach (array_unique($matches[1]) as $symbol) {
				$callers = $this->liveCallersOf($symbol);
				if ($callers !== []) {
					$offenders[] = $file . ' says ' . $symbol . '() is commented out, but '
						. implode(', ', $callers) . ' is not commented';
				}
			}
		}

		$this->assertSame([], $offenders, implode("\n", $offenders));
	}

	/**
	 * CHANGELOG.md is generated (`make changelog`, cliff.toml) and its top
	 * heading names the version of the tree it was generated from, so that
	 * heading says how far the file goes: never past the app version, and
	 * never short of the newest release tag — a tag ahead of it is a release
	 * that was cut without regenerating the file. The tags are asked of git
	 * where there is one to ask; a shallow checkout knows none and checks the
	 * first half only.
	 */
	public function testTheChangelogIsGeneratedForTheReleasedTree(): void {
		$found = preg_match(
			'/^## (\d+\.\d+\.\d+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?)\b/m',
			$this->read('CHANGELOG.md'),
			$match
		);
		$this->assertSame(1, $found, 'CHANGELOG.md has no "## X.Y.Z" or pre-release heading: run `make changelog`.');
		$top = $match[1];

		$this->assertTrue(
			version_compare($top, $this->appVersion(), '<='),
			'CHANGELOG.md starts at ' . $top . ', which is ahead of the app version '
			. $this->appVersion() . ' in appinfo/info.xml.'
		);

		$newestTag = $this->newestReleaseTag();
		if ($newestTag !== null) {
			$this->assertTrue(
				version_compare($top, $newestTag, '>='),
				'CHANGELOG.md stops at ' . $top . ' but ' . $newestTag . ' is tagged: run'
				. ' `make changelog` and commit the result (docs/Releasing.md).'
			);
		}
	}

	public function testAppVersionMatchesPackageVersion(): void {
		$package = json_decode($this->read('package.json'), true, 512, JSON_THROW_ON_ERROR);
		$this->assertArrayHasKey('version', $package, 'package.json declares no version.');

		$this->assertSame(
			$this->appVersion(),
			(string)$package['version'],
			'The version in package.json disagrees with <version> in appinfo/info.xml:'
			. ' bump "version" in package.json to the appinfo/info.xml version'
			. ' (appinfo/info.xml is the release version of the app).'
		);
	}

	/**
	 * Table names from the `TABLE_*` constants of CoreRequestBuilder, sorted.
	 *
	 * @return list<string>
	 */
	private function declaredTables(): array {
		preg_match_all(
			'/const\s+TABLE_[A-Z_]+\s*=\s*[\'"]([a-z0-9_]+)[\'"]/',
			$this->read('lib/Db/CoreRequestBuilder.php'),
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/**
	 * Table names in the first column of the schema table of
	 * docs/Architecture.md, sorted.
	 *
	 * @return list<string>
	 */
	private function documentedTables(): array {
		$tables = [];
		foreach (explode("\n", $this->read('docs/Architecture.md')) as $line) {
			if (preg_match('/^\|\s*`(social_[a-z0-9_]+)`\s*\|/', $line, $match) === 1) {
				$tables[] = $match[1];
			}
		}

		return $this->normalise($tables);
	}

	/**
	 * The body of each command's own section in docs/OCC-Commands.md, from its
	 * heading up to the next heading of any level.
	 *
	 * @return array<string, string> command name => section body
	 */
	private function documentedCommandSections(): array {
		$sections = [];
		$current = null;

		foreach (explode("\n", $this->read('docs/OCC-Commands.md')) as $line) {
			if (preg_match('/^#{2,4}[^\S\n]+`(social:[a-z0-9:_-]+)`/', $line, $match) === 1) {
				$current = $match[1];
				$sections[$current] = '';
				continue;
			}

			if (str_starts_with($line, '#')) {
				$current = null;
				continue;
			}

			if ($current !== null) {
				$sections[$current] .= $line . "\n";
			}
		}

		return $sections;
	}

	/**
	 * The names passed to `addOption()` / `addArgument()` in one command's
	 * source, sorted.
	 *
	 * @param string $method `addOption` or `addArgument`
	 * @return string[]
	 */
	private function configuredNames(string $code, string $method): array {
		preg_match_all(
			'/->' . $method . '\(\s*[\'"]([a-zA-Z0-9][a-zA-Z0-9_-]*)[\'"]/',
			$code,
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/**
	 * Long option names written as `--name` anywhere in one command's section,
	 * sorted. A short alias (`-f`) is documented alongside its long form, so
	 * only the long form is compared.
	 *
	 * @return string[]
	 */
	private function documentedOptionNames(string $section): array {
		preg_match_all('/`--([a-zA-Z0-9][a-zA-Z0-9_-]*)`/', $section, $matches);

		return $this->normalise($matches[1]);
	}

	/**
	 * Argument names from the argument table of one command's section, sorted.
	 *
	 * A row of that table is `| \`name\` | Yes | …`; the Required column is
	 * what tells it apart from the option table, whose second column is the
	 * option's value.
	 *
	 * @return string[]
	 */
	private function documentedArgumentNames(string $section): array {
		preg_match_all(
			'/^\|\s*`([a-zA-Z0-9_]+)`\s*\|\s*(?:Yes|No)\s*\|/m',
			$section,
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/** Job classes registered as `<job>` in appinfo/info.xml, short names, sorted. */
	private function registeredBackgroundJobs(): array {
		preg_match_all(
			'/<job>\s*OCA\\\\Social\\\\Cron\\\\([A-Za-z0-9_]+)\s*<\/job>/',
			$this->read('appinfo/info.xml'),
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/**
	 * Job classes with a "Background Jobs" row in the integration table of
	 * docs/Architecture.md, short name => whether the row says the job is
	 * registered in appinfo/info.xml (the others are queued by code).
	 *
	 * @return array<string, bool>
	 */
	private function documentedBackgroundJobs(): array {
		$jobs = [];
		foreach (explode("\n", $this->read('docs/Architecture.md')) as $line) {
			if (!str_starts_with(trim($line), '| Background Jobs')) {
				continue;
			}

			if (preg_match('/^\|[^|]*\|\s*`Cron\\\\([A-Za-z0-9_]+)`\s*\|([^|]*)\|/', trim($line), $match) === 1) {
				$jobs[$match[1]] = str_contains($match[2], 'appinfo/info.xml');
			}
		}
		ksort($jobs);

		return $jobs;
	}

	/** Repair-step classes registered in appinfo/info.xml, short names, sorted. */
	private function registeredRepairSteps(): array {
		preg_match_all(
			'/<step>\s*OCA\\\\Social\\\\Migration\\\\([A-Za-z0-9_]+)\s*<\/step>/',
			$this->read('appinfo/info.xml'),
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/**
	 * Repair-step classes named in the integration table of
	 * docs/Architecture.md, short names, sorted.
	 */
	private function documentedRepairSteps(): array {
		$steps = [];
		foreach (explode("\n", $this->read('docs/Architecture.md')) as $line) {
			if (!str_starts_with(trim($line), '| Repair step')) {
				continue;
			}

			if (preg_match('/`Migration\\\\([A-Za-z0-9_]+)`/', $line, $match) === 1) {
				$steps[] = $match[1];
			}
		}

		return $this->normalise($steps);
	}

	/**
	 * Files in lib/ that call `$symbol(` on a line that is not commented out.
	 *
	 * Line-based and deliberately crude: a block of code commented out with
	 * leading `//` is what the documentation means by "commented out", and a
	 * call inside a `/* … *​/` block still begins its line with `*`.
	 *
	 * @return string[] `path:line`, at most a handful
	 */
	private function liveCallersOf(string $symbol): array {
		$found = [];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator(__DIR__ . '/../lib', \FilesystemIterator::SKIP_DOTS)
		);

		foreach ($files as $file) {
			if ($file->getExtension() !== 'php') {
				continue;
			}

			$lines = explode("\n", (string)file_get_contents($file->getPathname()));
			foreach ($lines as $number => $line) {
				$trimmed = ltrim($line);
				if ($trimmed === ''
					|| str_starts_with($trimmed, '//')
					|| str_starts_with($trimmed, '#')
					|| str_starts_with($trimmed, '*')
					|| str_starts_with($trimmed, '/*')) {
					continue;
				}

				if (preg_match('/\b' . preg_quote($symbol, '/') . '\s*\(/', $line) === 1) {
					$path = str_replace('\\', '/', $file->getPathname());
					$cut = strrpos($path, '/lib/');
					$found[] = ($cut === false ? $path : substr($path, $cut + 1))
						. ':' . ($number + 1);
				}
			}
		}

		return $found;
	}

	/**
	 * Every hand-written document this test guards.
	 *
	 * @return array<string, string> relative path => contents
	 */
	private function documentationFiles(): array {
		$files = [];
		foreach (self::DOCUMENTATION_FILES as $path) {
			$files[$path] = $this->read($path);
		}

		return $files;
	}

	/**
	 * The newest `vX.Y.Z` or pre-release tag git knows of, without the `v`;
	 * null where git or the tags are not there to be asked (a shallow checkout
	 * fetches none).
	 */
	private function newestReleaseTag(): ?string {
		$lines = [];
		$status = 1;
		@exec(
			'git -C ' . escapeshellarg(dirname(__DIR__)) . ' tag --list ' . escapeshellarg('v[0-9]*') . ' 2>/dev/null',
			$lines,
			$status
		);

		$versions = [];
		foreach ($status === 0 ? $lines : [] as $line) {
			if (preg_match('/^v(\d+\.\d+\.\d+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?)$/', trim($line), $match) === 1) {
				$versions[] = $match[1];
			}
		}
		if ($versions === []) {
			return null;
		}
		usort($versions, 'version_compare');

		return end($versions);
	}

	private function read(string $relativePath): string {
		$path = __DIR__ . '/../' . $relativePath;
		$content = file_get_contents($path);
		$this->assertIsString($content, $relativePath . ' is missing or unreadable.');

		return $content;
	}

	/** Fully qualified command classes listed as `<command>` in appinfo/info.xml, sorted. */
	private function registeredCommandClasses(): array {
		preg_match_all(
			'/<command>\s*([^<\s]+)\s*<\/command>/',
			$this->read('appinfo/info.xml'),
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/**
	 * Fully qualified command classes found in lib/Command/, sorted.
	 *
	 * Files that register no command name (the shared ExtendedBase) are not
	 * commands and are skipped.
	 */
	private function commandClassesOnDisk(): array {
		$classes = [];
		foreach ($this->commandFiles() as $file => $code) {
			if ($this->commandNameOf($code) === null) {
				continue;
			}

			$namespace = basename(dirname($file)) === 'Alias' ? 'OCA\\Social\\Command\\Alias\\' : 'OCA\\Social\\Command\\';
			$classes[] = $namespace . basename($file, '.php');
		}

		return $this->normalise($classes);
	}

	/**
	 * The names of the commands `occ list` shows, sorted. A hidden one is an
	 * old name kept for scripts, listed in the doc's table of former names.
	 */
	private function registeredCommandNames(): array {
		$names = [];
		foreach ($this->commandFiles() as $code) {
			$name = $this->commandNameOf($code);
			if ($name !== null && !$this->isHiddenCommand($code)) {
				$names[] = $name;
			}
		}

		return $this->normalise($names);
	}

	/**
	 * Command names that have their own section in docs/OCC-Commands.md, sorted.
	 *
	 * A heading is what documents a command; a name in prose may well be a
	 * counter-example ("the command is `social:details`, not `social:stream:details`").
	 */
	private function documentedCommandNames(): array {
		preg_match_all(
			'/^#{2,4}[^\S\n]+`(social:[a-z0-9:_-]+)`/m',
			$this->read('docs/OCC-Commands.md'),
			$matches
		);

		return $this->normalise($matches[1]);
	}

	/** @return array<string, string> file path => file contents */
	private function commandFiles(): array {
		$files = array_merge(glob(__DIR__ . '/../lib/Command/*.php') ?: [], glob(__DIR__ . '/../lib/Command/Alias/*.php') ?: []);
		$this->assertNotEmpty($files, 'No command classes found in lib/Command/.');

		$contents = [];
		foreach ($files as $file) {
			$contents[$file] = (string)file_get_contents($file);
		}

		return $contents;
	}

	private function commandNameOf(string $code): ?string {
		if (preg_match('/setName\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $code, $match) !== 1) {
			return null;
		}

		return $match[1];
	}

	private function isHiddenCommand(string $code): bool {
		return str_contains($code, 'setHidden(true)');
	}

	/**
	 * Two route attributes on one method need two names.
	 *
	 * A route is keyed by controller, method and postfix, so a second
	 * registration without a postfix replaces the first rather than joining
	 * it. That is how GET `/@{username}/outbox` disappeared behind its own
	 * POST: both were named `ActivityPub#outbox`, first in the array table and
	 * then in the attributes that replaced it, and a remote server fetching an
	 * outbox got nothing.
	 */
	/**
	 * The greedy post route is declared in `appinfo/routes.php`, and the pages
	 * it would otherwise swallow are not.
	 *
	 * `/@{username}/{token}` matches any single segment, so it also matches
	 * `/@{username}/collections` — which belongs to `SocialPubController`. The
	 * first route offered to the matcher wins, and attribute routes of two
	 * *different* controllers are contributed in whatever order the filesystem
	 * hands the directory back. On an install where `ActivityPubController`
	 * came back first, the page was answered by `displayPost()`, found no post
	 * of that name, and served "Post not found" to every reader without a
	 * session (#2284). Whether an instance had the bug came down to the order
	 * of two files on disk.
	 *
	 * `appinfo/routes.php` is offered after every attribute route, which is the
	 * one place in the app where "last" is a guarantee rather than an
	 * accident. Moving the greedy route there fixes the page and every
	 * reserved segment added later.
	 */
	public function testTheGreedyPostRouteCannotSwallowTheReservedPages(): void {
		$greedy = '/@{username}/{token}';

		$attributes = array_map(
			fn (array $route): string => $this->normalisePath((string)$route['url']),
			$this->attributeRoutes()
		);
		$this->assertNotContains(
			$this->normalisePath($greedy),
			$attributes,
			$greedy . ' is a controller attribute again. It matches'
			. ' /@{username}/collections, and nothing decides which of two controllers is offered'
			. ' first — put it back in appinfo/routes.php, which is always offered last.'
		);

		$arrays = array_map(
			fn (array $route): string => $this->normalisePath((string)$route['url']),
			$this->arrayRoutes()
		);
		$this->assertContains(
			$this->normalisePath($greedy),
			$arrays,
			$greedy . ' is declared nowhere: a post page would be a 404.'
		);

		// and the pages it would swallow stay attributes, so they are offered
		// before it whatever order their own file came back in
		foreach (['/@{username}/collections'] as $reserved) {
			$this->assertContains(
				$this->normalisePath($reserved),
				$attributes,
				$reserved . ' is no longer an attribute route, so it is no longer'
				. ' guaranteed to be offered before ' . $greedy . '.'
			);
		}
	}

	public function testRoutesOnTheSameMethodHaveDistinctNames(): void {
		$collisions = [];

		foreach (glob(__DIR__ . '/../lib/Controller/*.php') as $file) {
			$source = (string)file_get_contents($file);
			preg_match_all(
				'/((?:\t#\[(?:Frontpage|Api)Route\([^\]]*\)\]\n)+)\tpublic function (\w+)/',
				$source,
				$matches,
				PREG_SET_ORDER
			);

			foreach ($matches as $match) {
				preg_match_all('/#\[(?:Frontpage|Api)Route\((.*?)\)\]/', $match[1], $routes);
				if (count($routes[1]) < 2) {
					continue;
				}

				$names = array_map(
					static fn (string $route): string
						=> preg_match("/postfix:\s*'([^']*)'/", $route, $postfix) ? $postfix[1] : '',
					$routes[1]
				);

				if (count(array_unique($names)) !== count($names)) {
					$collisions[] = basename($file) . '::' . $match[2];
				}
			}
		}

		$this->assertSame(
			[],
			$collisions,
			'These methods carry route attributes that register under the same name,'
			. ' so all but the last are silently dropped: give each a distinct postfix.'
		);
	}

	/**
	 * Every route url the app registers, normalised and sorted.
	 *
	 * Both places a route can be declared are read, because the server reads
	 * both: the `#[FrontpageRoute]` attributes on the controller methods, and
	 * whatever is left in `appinfo/routes.php` (see the comment in that file
	 * for the one route that has to stay there).
	 */
	private function routeUrls(): array {
		$urls = [];
		foreach ($this->attributeRoutes() as $route) {
			$this->assertArrayHasKey('url', $route, 'A route attribute has no url.');
			$urls[] = $this->normalisePath((string)$route['url']);
		}
		foreach ($this->arrayRoutes() as $route) {
			$this->assertArrayHasKey('url', $route, 'A route in appinfo/routes.php has no url.');
			$urls[] = $this->normalisePath((string)$route['url']);
		}

		$this->assertNotEmpty(
			$urls,
			'No routes found at all: the app declares none, or this test stopped'
			. ' finding them — either way docs/API.md would be checked against nothing.'
		);

		return $this->normalise($urls);
	}

	/**
	 * The route attributes on the controllers, read the way the server reads
	 * them.
	 *
	 * `OC\Route\Router::getAttributeRoutes()` walks `lib/Controller`, reflects
	 * over every `*Controller.php` in it, and takes every method attribute that
	 * is an `OCP\AppFramework\Http\Attribute\Route` — which `FrontpageRoute`
	 * and `ApiRoute` both are. This does the same, so a route this test cannot
	 * see is a route the server cannot see either.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function attributeRoutes(): array {
		$files = glob(__DIR__ . '/../lib/Controller/*Controller.php');
		$this->assertNotEmpty($files, 'No controllers found in lib/Controller/.');

		$routes = [];
		foreach ($files as $file) {
			$class = 'OCA\\Social\\Controller\\' . basename($file, '.php');
			$this->assertTrue(
				class_exists($class),
				$file . ' declares no ' . $class . ':'
				. ' the server reflects over that class name, so its routes would be lost.'
			);

			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				$attributes = $method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF);
				foreach ($attributes as $attribute) {
					$routes[] = $attribute->newInstance()->toArray();
				}
			}
		}

		return $routes;
	}

	/**
	 * What is still declared the old way, in the `routes` key of
	 * `appinfo/routes.php`. May legitimately be empty.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function arrayRoutes(): array {
		$definition = require __DIR__ . '/../appinfo/routes.php';
		$this->assertIsArray($definition, 'appinfo/routes.php returns no array.');

		return array_values($definition['routes'] ?? []);
	}

	/**
	 * Paths documented in docs/API.md, normalised and sorted.
	 *
	 * Only code spans inside the endpoint tables count: paths in prose are
	 * illustrations (a base URL, a `/api/v1/` prefix, a full https:// example)
	 * rather than claims about a route.
	 */
	private function documentedPaths(): array {
		$paths = [];
		foreach (explode("\n", $this->read('docs/API.md')) as $line) {
			$path = $this->documentedPathFromRow($line);
			if ($path === null || in_array($path, self::NON_ROUTE_ENDPOINTS, true)) {
				continue;
			}

			$paths[] = $this->normalisePath($path);
		}

		return $this->normalise($paths);
	}

	private function documentedPathFromRow(string $line): ?string {
		if (preg_match('/^\|\s*[A-Z\/]+\s*\|\s*`(\/[^`]*)`/', trim($line), $match) !== 1) {
			return null;
		}

		return $match[1];
	}

	/** Drops a trailing slash, so `/local/` and `/local` compare equal; keeps the root. */
	private function normalisePath(string $path): string {
		$trimmed = rtrim(trim($path), '/');

		return $trimmed === '' ? '/' : $trimmed;
	}

	private function appVersion(): string {
		$found = preg_match(
			'/<version>\s*([^<\s]+)\s*<\/version>/',
			$this->read('appinfo/info.xml'),
			$match
		);
		$this->assertSame(1, $found, 'appinfo/info.xml declares no <version>.');

		return $match[1];
	}

	/**
	 * A `min-version`/`max-version` from the `<dependencies>` of appinfo/info.xml.
	 *
	 * @param string $subject `nextcloud` or `php`
	 * @param string $bound `min` or `max`
	 */
	private function dependencyVersion(string $subject, string $bound): string {
		$found = preg_match(
			'/<' . $subject . '\b[^>]*\b' . $bound . '-version="([^"]+)"/',
			$this->read('appinfo/info.xml'),
			$match
		);
		$this->assertSame(
			1,
			$found,
			'appinfo/info.xml declares no ' . $subject . ' ' . $bound . '-version.'
		);

		return $match[1];
	}

	/**
	 * The version a doc states for one bound of one dependency.
	 *
	 * Accepts the labelled forms ("Minimum NC version: 28", "PHP max version: 8.5")
	 * in either word order, and a range ("Nextcloud: 28 - 35").
	 *
	 * @param string $subject `nextcloud` or `php`
	 * @param string $bound `min` or `max`
	 */
	private function documentedVersion(string $doc, string $subject, string $bound): string {
		$name = $subject === 'nextcloud' ? '(?:nextcloud|nc)' : 'php';
		$limit = $bound === 'min' ? '(?:minimum|min)\.?' : '(?:maximum|max)\.?';
		$version = '`?([0-9]+(?:\.[0-9]+)*)`?';
		$gap = '[\s*_:]+';

		$patterns = [
			'/' . $limit . $gap . $name . $gap . '(?:version[s]?' . $gap . ')?' . $version . '/i',
			'/' . $name . $gap . $limit . $gap . '(?:version[s]?' . $gap . ')?' . $version . '/i',
		];
		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $doc, $match) === 1) {
				return $match[1];
			}
		}

		$range = '/' . $name . $gap . '(?:version[s]?' . $gap . ')?' . $version
			. '\s*(?:-|--|–|—|\.\.\.?|to)\s*' . $version . '/i';
		if (preg_match($range, $doc, $match) === 1) {
			return $bound === 'min' ? $match[1] : $match[2];
		}

		return 'not stated';
	}

	/**
	 * The reference guides stay in the repository, and stay reachable.
	 *
	 * `docs/Technical-Debt.md` was written once before and lived only in a
	 * working tree, so it was lost without anything noticing. Three of these
	 * began as reports written outside the repository; the user guide is here
	 * because it is the one document a reader who is not a developer is sent
	 * to, and the same three ways of disappearing apply to it. Prose and H1
	 * wording may change. The contract is that each guide has a title, identifies
	 * the current app version and gives an ISO review date; the exact date is not
	 * pinned so an ordinary day passing does not make documentation fail.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function surveyDocuments(): iterable {
		yield 'technical debt' => ['docs/Technical-Debt.md'];
		yield 'performance' => ['docs/Performance.md'];
		yield 'mastodon compatibility' => ['docs/Mastodon-Compatibility.md'];
		yield 'atproto specification' => ['docs/Atproto-Compatibility.md'];
		yield 'user guide' => ['docs/User-Guide.md'];
	}

	#[DataProvider('surveyDocuments')]
	public function testTheReferenceGuidesAreCurrentAndLinkedFromTheReadme(string $path): void {
		$document = $this->read($path);
		$this->assertSame(1, preg_match('/^#\s+\S.+$/m', $document), $path . ' needs a Markdown title.');
		$this->assertSame(
			1,
			preg_match('/\*\*Reviewed against:\*\*[^\n]*' . preg_quote($this->appVersion(), '/') . '[^\n]*\d{4}-\d{2}-\d{2}/', $document),
			$path . ' must identify the current app version and an ISO review date.'
		);
		$this->assertStringContainsString(
			$path,
			$this->read('README.md'),
			$path . ' is not linked from README.md, where somebody looking for it would start.'
		);
	}

	/**
	 * The web-server rules exist in three places: the file an administrator
	 * includes, the section of the admin guide that quotes it, and the Bluesky
	 * card's help, which shows the rules to paste. Two of those are copies,
	 * and a copy of a rule that answers 404 instead of serving the API is
	 * worse than no rule at all, so they are pinned to the file. The rules
	 * the app writes for a server are held to it by
	 * `tests/js/utils/webServerRules.test.js`.
	 */
	public static function quotedRuleSources(): iterable {
		yield 'admin guide' => ['docs/Admin.md'];
		yield 'bluesky help' => ['src/utils/blueskyCheckHelp.js'];
	}

	#[DataProvider('quotedRuleSources')]
	public function testQuotedApacheRulesMatchTheShippedFile(string $path): void {
		$shipped = $this->apacheDirectives($this->read('contrib/webserver/apache-social-root.conf'));
		$quoted = $this->apacheDirectives($this->read($path));

		$this->assertNotEmpty(
			$quoted,
			$path . ' quotes none of the web-server rules any more. Either it stopped'
			. ' telling an administrator what to paste, or the rules changed shape and'
			. ' this test can no longer find them.'
		);

		foreach ($quoted as $directive) {
			$this->assertContains(
				$directive,
				$shipped,
				$path . ' quotes a rule that contrib/webserver/apache-social-root.conf does'
				. ' not contain: ' . $directive
			);
		}
	}

	/**
	 * The `RewriteRule` and `ProxyPreserveHost` lines of a document, with runs
	 * of whitespace collapsed so that the alignment of the shipped file does
	 * not have to be reproduced, and with JavaScript's doubled backslashes
	 * undone so that the Vue string reads as what it renders.
	 *
	 * @return string[]
	 */
	private function apacheDirectives(string $content): array {
		preg_match_all(
			'/^[\t \x27"]*((?:RewriteRule|ProxyPreserveHost)[^\n\x27"]+)/m',
			str_replace('\\\\', '\\', $content),
			$matches
		);

		$directives = [];
		foreach ($matches[1] as $directive) {
			// the environment rule is an implementation detail of the file and
			// deliberately not quoted anywhere; nothing else is filtered
			$directives[] = trim((string)preg_replace('/\s+/', ' ', $directive));
		}

		return array_values(array_filter(
			$directives,
			static fn (string $directive): bool => !str_contains($directive, 'HTTP_AUTHORIZATION')
		));
	}

	/**
	 * The places somebody deciding whether to install the app reads first.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function firstReadDocuments(): iterable {
		yield 'app store' => ['appinfo/info.xml'];
		yield 'readme' => ['README.md'];
		yield 'user guide' => ['docs/User-Guide.md'];
	}

	/**
	 * All three said Mastodon apps *cannot* connect, long after the web-server
	 * rules that let them shipped: a person on the app store left believing
	 * their phone would never work, and the answer was reachable from none of
	 * them.
	 */
	#[DataProvider('firstReadDocuments')]
	public function testTheWayMastodonAppsConnectIsNamedWhereAReaderLooksFirst(string $path): void {
		$document = $this->read($path);

		$this->assertStringContainsString('contrib/webserver', $document, $path . ' does not say where the rules for Mastodon apps are');
		$this->assertDoesNotMatchRegularExpression(
			'/(clients?|apps?) cannot (reach|connect)/i',
			$document,
			$path . ' says Mastodon apps cannot connect; they can, once the shipped web-server rules are in place'
		);
	}

	/**
	 * A group is a list only when an administrator has chosen it, and none is
	 * by default. Promising every group as a list left people looking for lists
	 * that were never going to appear.
	 */
	#[DataProvider('firstReadDocuments')]
	public function testGroupListsAreDescribedAsTheAdministratorsChoice(string $path): void {
		$this->assertDoesNotMatchRegularExpression(
			'/every\s+Nextcloud\s+group\s+you\s+(are\s+in|belong\s+to)/i',
			$this->read($path),
			$path . ' promises every group as a list; only the groups an administrator chose are'
		);
	}

	/**
	 * How many setup checks, commands or background jobs there are went wrong
	 * in every document that said, within weeks. The lists themselves are
	 * the authority, so the prose does not count them.
	 */
	public function testTheProseDoesNotCountWhatTheCodeLists(): void {
		$number = '(?:\d+|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|twenty[- ]?\w*|thirty[- ]?\w*)';
		$paths = ['README.md', 'appinfo/info.xml', ...array_map(
			fn (string $file): string => 'docs/' . basename($file),
			glob(dirname(__DIR__) . '/docs/*.md') ?: []
		)];

		foreach ($paths as $path) {
			$this->assertDoesNotMatchRegularExpression(
				'/\b' . $number . '\s+(?:setup\s+checks|`?occ`?\s+commands|commands\s+the\s+app\s+registers|`TimedJob`s|dashboard\s+widgets)\b/i',
				$this->read($path),
				$path . ' counts something the code lists; name the list instead'
			);
		}
	}

	/**
	 * GitHub shows a file under `blob/HEAD/` as a fixed commit, without the
	 * button to edit it, although its content is the newest.
	 */
	public function testDocumentationLinksNameTheMainBranch(): void {
		foreach (['lib', 'src'] as $directory) {
			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
			);
			foreach ($files as $file) {
				$this->assertStringNotContainsString(
					'/blob/HEAD/',
					(string)file_get_contents($file->getPathname()),
					$file->getPathname() . ' links to documentation by commit; use blob/main'
				);
			}
		}
	}

	/**
	 * @param string[] $values
	 * @return string[]
	 */
	private function normalise(array $values): array {
		$unique = array_unique($values);
		sort($unique);

		return array_values($unique);
	}
}
