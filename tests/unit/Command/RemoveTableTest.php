<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Command;

use OCA\Tables\Command\RemoveTable;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCA\Tables\Model\TableDeleteRelationMode;
use OCA\Tables\Service\TableService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

class RemoveTableTest extends TestCase {
	private TableService&MockObject $tableService;
	private CommandTester $tester;

	protected function setUp(): void {
		$this->tableService = $this->createMock(TableService::class);
		$this->tester = new CommandTester(new RemoveTable($this->tableService, $this->createMock(LoggerInterface::class)));
	}

	public function testRemovesATableWithTheRulesOfAnAdministrator(): void {
		$this->tableService->expects($this->once())->method('delete')
			->with(5, '', TableDeleteRelationMode::FollowAsAdmin)
			->willReturn(new Table());

		$this->assertSame(0, $this->tester->execute(['ID' => 5]));
		$this->assertStringContainsString('Table deleted.', $this->tester->getDisplay());
	}

	public function testARefusedDeleteFailsWithTheReason(): void {
		$this->tableService->method('delete')->willThrowException(
			new RowDeleteRefusedError(RowDeleteRefusedError::REASON_RESTRICTED, 'Nothing was deleted, because rows of "Tasks" link to the rows.'),
		);

		$this->assertSame(1, $this->tester->execute(['ID' => 5]));
		$this->assertStringContainsString('The table was not deleted: Nothing was deleted, because rows of "Tasks" link to the rows.', $this->tester->getDisplay());
	}
}
