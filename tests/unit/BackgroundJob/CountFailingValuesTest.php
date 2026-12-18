<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\BackgroundJob;

use OCA\Tables\BackgroundJob\CountFailingValues;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

class CountFailingValuesTest extends DatabaseTestCase {
	private const TABLE_ID = 98761;

	private ColumnMapper $mapper;
	private FormatValueValidator&MockObject $validator;
	private CountFailingValues $job;

	protected function setUp(): void {
		parent::setUp();
		$this->connectionAdapter->beginTransaction();
		$this->mapper = new ColumnMapper($this->connectionAdapter, new NullLogger());
		$this->validator = $this->createMock(FormatValueValidator::class);
		$this->job = new CountFailingValues(
			$this->createMock(ITimeFactory::class),
			$this->mapper,
			$this->createMock(FormatService::class),
			$this->validator,
			new NullLogger(),
		);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testStoresTheCountAndClearsThePendingMark(): void {
		$column = $this->insertColumn('email', true);
		$this->validator->method('countFailingValues')->willReturn(4);

		$this->runJob($column->getId());

		$stored = $this->mapper->findUncached($column->getId());
		$this->assertSame(4, $stored->getFailingValuesCount());
		$this->assertFalse($stored->getFailingValuesCountPending());
	}

	public function testLeavesTheColumnPendingWhenItsCriteriaChangedWhileCounting(): void {
		$column = $this->insertColumn('email', true);
		$this->validator->method('countFailingValues')->willReturnCallback(function (Column $counted) use ($column): int {
			$update = $this->connectionAdapter->getQueryBuilder();
			$update->update('tables_columns')
				->set('format', $update->createNamedParameter('uri'))
				->where($update->expr()->eq('id', $update->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)))
				->executeStatement();
			return 4;
		});

		$this->runJob($column->getId());

		$stored = $this->mapper->findUncached($column->getId());
		$this->assertNull($stored->getFailingValuesCount());
		$this->assertTrue($stored->getFailingValuesCountPending());
	}

	public function testTheNewerCountIsStoredWhenTheFormatChangedWhileCounting(): void {
		$column = $this->insertColumn('email', true);
		$counts = [4, 7];
		$this->validator->expects($this->exactly(2))->method('countFailingValues')->willReturnCallback(function () use ($column, &$counts): int {
			if (count($counts) === 2) {
				// the rule of the format changes while the first job counts
				$this->assertContains($column->getId(), $this->mapper->markFailingValuesCountPendingForFormat(Column::TYPE_TEXT, 'email'));
			}
			return array_shift($counts);
		});

		$this->runJob($column->getId());

		$stored = $this->mapper->findUncached($column->getId());
		$this->assertNull($stored->getFailingValuesCount());
		$this->assertTrue($stored->getFailingValuesCountPending());

		// the job queued for the change of the format
		$this->runJob($column->getId());

		$stored = $this->mapper->findUncached($column->getId());
		$this->assertSame(7, $stored->getFailingValuesCount());
		$this->assertFalse($stored->getFailingValuesCountPending());
	}

	public function testAFailedCountLeavesTheColumnWithoutACount(): void {
		$column = $this->insertColumn('email', true);
		$this->validator->method('countFailingValues')->willThrowException(new \OCP\DB\Exception('The cells cannot be read'));

		$this->runJob($column->getId());

		$stored = $this->mapper->findUncached($column->getId());
		$this->assertNull($stored->getFailingValuesCount());
		$this->assertFalse($stored->getFailingValuesCountPending());
	}

	public function testDoesNotCountAColumnThatIsNotPending(): void {
		$column = $this->insertColumn('email', false);
		$this->validator->expects($this->never())->method('countFailingValues');

		$this->runJob($column->getId());
	}

	public function testIgnoresAColumnThatWasDeleted(): void {
		$this->validator->expects($this->never())->method('countFailingValues');

		$this->runJob(2147483647);
	}

	public function testMarksEveryColumnUsingAFormatPending(): void {
		$first = $this->insertColumn('email', false, 2);
		$second = $this->insertColumn('email', false, 0);
		$other = $this->insertColumn('uri', false, 1);

		$ids = $this->mapper->markFailingValuesCountPendingForFormat(Column::TYPE_TEXT, 'email');

		$this->assertEqualsCanonicalizing([$first->getId(), $second->getId()], $ids);
		foreach ([$first, $second] as $column) {
			$stored = $this->mapper->findUncached($column->getId());
			$this->assertNull($stored->getFailingValuesCount());
			$this->assertTrue($stored->getFailingValuesCountPending());
			$this->assertSame(1, $stored->getFailingValuesCountGeneration());
		}
		$this->assertSame(1, $this->mapper->findUncached($other->getId())->getFailingValuesCount());
		$this->assertSame(0, $this->mapper->findUncached($other->getId())->getFailingValuesCountGeneration());
	}

	private function insertColumn(string $format, bool $pending, ?int $count = null): Column {
		$column = new Column();
		$column->setTableId(self::TABLE_ID);
		$column->setTitle('Contact ' . $format . ' ' . random_int(0, PHP_INT_MAX));
		$column->setCreatedBy('alice');
		$column->setCreatedAt('2026-12-01 00:00:00');
		$column->setLastEditBy('alice');
		$column->setLastEditAt('2026-12-01 00:00:00');
		$column->setType(Column::TYPE_TEXT);
		$column->setSubtype(Column::SUBTYPE_TEXT_LINE);
		$column->setFormat($format);
		$column->setTextAllowedPattern('^a');
		$column->setNumberPrefix('');
		$column->setNumberSuffix('');
		$column->setFailingValuesCount($count);
		$column->setFailingValuesCountPending($pending);
		return $this->mapper->insert($column);
	}

	private function runJob(int $columnId): void {
		$run = new \ReflectionMethod($this->job, 'run');
		$run->invoke($this->job, ['columnId' => $columnId]);
	}
}
