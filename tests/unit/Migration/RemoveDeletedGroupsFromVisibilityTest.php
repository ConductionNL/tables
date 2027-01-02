<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\RemoveDeletedGroupsFromVisibility;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class RemoveDeletedGroupsFromVisibilityTest extends TestCase {
	/** @var array<string, list<array{id: int, visible_groups: string}>> stored rows by table */
	private array $rows = [];
	/** @var list<array{string, ?int, mixed}> table, id and stored groups of every update */
	private array $updates = [];

	private function connection(): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$state = ['table' => null, 'update' => null, 'groups' => null, 'id' => null];
			$qb = $this->createMock(IQueryBuilder::class);
			$expr = $this->createMock(IExpressionBuilder::class);
			$qb->method('expr')->willReturn($expr);
			$qb->method('select')->willReturnSelf();
			$qb->method('where')->willReturnSelf();
			$qb->method('from')->willReturnCallback(static function (string $table) use ($qb, &$state): IQueryBuilder {
				$state['table'] = $table;
				return $qb;
			});
			$qb->method('update')->willReturnCallback(static function (string $table) use ($qb, &$state): IQueryBuilder {
				$state['update'] = $table;
				return $qb;
			});
			$qb->method('createNamedParameter')->willReturnCallback(static function (mixed $value, mixed $type = null) use (&$state): string {
				if (is_int($value)) {
					$state['id'] = $value;
					return ':id';
				}
				$state['groups'] = $value;
				return ':groups';
			});
			$qb->method('set')->willReturnSelf();
			$qb->method('executeQuery')->willReturnCallback(function () use (&$state): IResult {
				$rows = $this->rows[$state['table']] ?? [];
				$result = $this->createMock(IResult::class);
				$result->method('fetch')->willReturnOnConsecutiveCalls(...[...$rows, false]);
				return $result;
			});
			$qb->method('executeStatement')->willReturnCallback(function () use (&$state): int {
				$this->updates[] = [$state['update'], $state['id'], $state['groups']];
				return 1;
			});
			return $qb;
		});
		return $db;
	}

	private function appConfig(bool &$done): IAppConfig {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static function () use (&$done): bool {
			return $done;
		});
		$appConfig->method('setValueBool')->willReturnCallback(static function () use (&$done): bool {
			$done = true;
			return true;
		});
		return $appConfig;
	}

	public function testDeletedGroupsLeaveMenuItemsPagesAndWidgetsOnce(): void {
		$this->rows = [
			'tables_applications_menu_item' => [['id' => 1, 'visible_groups' => '["gone","staff"]'], ['id' => 2, 'visible_groups' => '["staff"]']],
			'tables_applications_page' => [['id' => 3, 'visible_groups' => '["gone"]']],
			'tables_applications_widget' => [['id' => 4, 'visible_groups' => '["staff","gone"]']],
		];
		$groupManager = $this->createMock(IGroupManager::class);
		// Each group is looked up once for all three tables
		$groupManager->expects($this->exactly(2))->method('groupExists')->willReturnCallback(static fn (string $gid): bool => $gid === 'staff');
		$done = false;
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('3 '));
		$step = new RemoveDeletedGroupsFromVisibility($this->connection(), $groupManager, $this->appConfig($done));

		$step->run($output);
		$step->run($output);

		$this->assertSame([
			['tables_applications_menu_item', 1, '["staff"]'],
			// A page whose last group was deleted stays limited, to no group: only its managers see it
			['tables_applications_page', 3, '[]'],
			['tables_applications_widget', 4, '["staff"]'],
		], $this->updates);
		$this->assertTrue($done);
	}
}
