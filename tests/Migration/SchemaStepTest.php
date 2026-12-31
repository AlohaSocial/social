<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Migration;

use Closure;
use OCA\Social\Migration\SchemaStep;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IMigrationStep;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * That the steps of an upgrade change the tables together, that it comes to
 * the same as one after the other, and that the schema is read once for it.
 */
class SchemaStepTest extends TestCase {
	private int $reads = 0;

	protected function tearDown(): void {
		SchemaStep::end();
	}

	/** @return array<string, array{?string}> */
	public static function starts(): array {
		return ['a fresh install' => [null], '0.10.0' => ['0.10.0'], '0.24.1' => ['0.24.1']];
	}

	/** @return array{list<class-string>, FakeSchema} the steps to run and the tables they start from */
	private function start(?string $release): array {
		if ($release === null) {
			return [MigrationReplay::steps(), new FakeSchema()];
		}
		$left = json_decode((string)file_get_contents(__DIR__ . '/schema-' . $release . '.json'), true);
		$run = array_map(static fn (string $name): string => 'OCA\\Social\\Migration\\' . $name, $left['migrations']);

		return [array_values(array_diff(MigrationReplay::steps(), $run)), FakeSchema::fromShape($left['schema'])];
	}

	/** @return array<string, object> */
	private function stand(): array {
		$stand = [];
		foreach (MigrationReplay::steps() as $class) {
			foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
				$name = (string)$parameter->getType();
				if ($name !== IDBConnection::class && interface_exists($name)) {
					$stand[$name] ??= $this->createStub($name);
				}
			}
		}

		return $stand;
	}

	/** @return Closure(): ISchemaWrapper */
	private function reading(FakeSchema $schema): Closure {
		return function () use ($schema): ISchemaWrapper {
			$this->reads++;

			return $schema;
		};
	}

	/**
	 * @param list<class-string> $steps
	 *
	 * @return list<class-string> the steps that changed something, as Nextcloud sees it
	 */
	private function upgrade(array $steps, FakeSchema $schema, Closure $make): array {
		SchemaStep::begin($steps, $make);
		$changed = [];
		foreach ($steps as $class) {
			if ($make($class)->changeSchema($this->createStub(IOutput::class), $this->reading($schema), []) !== null) {
				$changed[] = $class;
			}
		}

		return $changed;
	}

	public function testEveryStepIsOne(): void {
		foreach (MigrationReplay::steps() as $class) {
			if ((new \ReflectionMethod($class, 'changeSchema'))->getDeclaringClass()->getName() === \OCP\Migration\SimpleMigrationStep::class) {
				// changes no tables
				continue;
			}
			$this->assertTrue(is_subclass_of($class, SchemaStep::class), $class . ' changes tables, so it has to extend SchemaStep');
		}
	}

	#[DataProvider('starts')]
	public function testTogetherTheyMakeTheSameTablesAsOneByOne(?string $release): void {
		$stand = $this->stand();
		$make = static fn (string $class): IMigrationStep => MigrationReplay::instantiate($class, $stand);
		[$steps, $schema] = $this->start($release);
		$oneByOne = MigrationReplay::run($steps, $stand, $schema)->shape();

		[$steps, $schema] = $this->start($release);
		$changed = $this->upgrade($steps, $schema, $make);

		$this->assertSame($oneByOne, $schema->shape());
		$this->assertCount(1, $changed);
		$this->assertSame(1, $this->reads);
	}

	/** An upgrade that was stopped after its tables were changed, and is started again. */
	#[DataProvider('starts')]
	public function testStartedAgainItFindsItsTablesChanged(?string $release): void {
		$stand = $this->stand();
		$make = static fn (string $class): IMigrationStep => MigrationReplay::instantiate($class, $stand);
		[$steps, $schema] = $this->start($release);
		$this->upgrade($steps, $schema, $make);
		$shape = $schema->shape();

		$changed = $this->upgrade(array_slice($steps, 1), $schema, $make);

		$this->assertSame($shape, $schema->shape());
		// a step may answer with a schema it left alone: one comparison, no more
		$this->assertLessThanOrEqual(1, count($changed));
	}

	public function testAStepThatWaitsStartsAnotherRound(): void {
		$log = new \ArrayObject();
		$first = $this->step($log, 'first');
		$waiting = $this->waitingStep($log, 'waiting');
		SchemaStep::begin([$first::class, $waiting::class], static fn (string $class): IMigrationStep => $class === $waiting::class ? $waiting : $first);
		$output = $this->createStub(IOutput::class);
		$schema = $this->reading(new FakeSchema());

		$this->assertNotNull($first->changeSchema($output, $schema, []));
		$this->assertSame(['first'], $log->getArrayCopy(), 'the rows of the first step come before the waiting one changes its tables');
		$this->assertNotNull($waiting->changeSchema($output, $schema, []));
		$this->assertSame(['first', 'waiting'], $log->getArrayCopy());
		$this->assertSame(2, $this->reads, 'the tables have changed in between');
	}

	public function testOutsideOfAnUpgradeAStepMakesItsOwnChange(): void {
		$log = new \ArrayObject();
		$output = $this->createStub(IOutput::class);
		SchemaStep::begin([]);
		$this->assertNull($this->step($log, 'done')->changeSchema($output, $this->reading(new FakeSchema()), []));
		SchemaStep::end();
		$this->assertNotNull($this->step($log, 'own')->changeSchema($output, $this->reading(new FakeSchema()), []));

		$this->assertSame(['own'], $log->getArrayCopy());
	}

	private function step(\ArrayObject $log, string $name): SchemaStep {
		return new class($log, $name) extends SchemaStep {
			public function __construct(
				private \ArrayObject $log,
				private string $name,
			) {
			}

			protected function change(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
				$this->log->append($this->name);

				return $schemaClosure();
			}
		};
	}

	private function waitingStep(\ArrayObject $log, string $name): SchemaStep {
		return new class($log, $name) extends SchemaStep {
			public function __construct(
				private \ArrayObject $log,
				private string $name,
			) {
			}

			protected function change(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
				$this->log->append($this->name);

				return $schemaClosure();
			}

			protected function waits(): bool {
				return true;
			}
		};
	}
}
