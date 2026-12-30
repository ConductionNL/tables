<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Model\ColumnSettings;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\App;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * Deleting a column the way `DELETE /api/2/columns/{id}` does, on the database of the
 * server the suite runs on, so the CI jobs run it on PostgreSQL, MariaDB, MySQL and SQLite.
 * PostgreSQL refused the relation label check on the json `custom_settings` column.
 */
class ColumnDeleteDatabaseTest extends DatabaseTestCase {
	private const OWNER = 'column-delete-database-owner';

	protected function setUp(): void {
		if (getenv('TEST_MODE') === 'local') {
			$this->markTestSkipped('Needs the services of a running server, on its own database.');
		}
		parent::setUp();
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::OWNER)) {
			$users->createUser(self::OWNER, 'column-delete-database-' . bin2hex(random_bytes(8)));
		}
		// the request of the owner: the view update inside the delete reads the session user
		Server::get(IUserSession::class)->setUser($users->get(self::OWNER));
	}

	protected function tearDown(): void {
		if (getenv('TEST_MODE') !== 'local') {
			Server::get(IUserSession::class)->setUser(null);
			Server::get(IUserManager::class)->get(self::OWNER)?->delete();
		}
		parent::tearDown();
	}

	public function testATextColumnWithCellsInAViewIsDeletedWithItsCellsAndItsViewEntry(): void {
		$tableId = $this->createTestTable(['title' => 'Orders', 'ownership' => self::OWNER, 'created_by' => self::OWNER])['id'];
		$name = $this->createTestColumn($tableId, ['title' => 'Name', 'created_by' => self::OWNER])['id'];
		$note = $this->createTestColumn($tableId, ['title' => 'Note', 'created_by' => self::OWNER])['id'];
		$this->createTestRowWithData($tableId, ['created_by' => self::OWNER], [$name => 'Ada', $note => 'first']);
		$this->createTestRowWithData($tableId, ['created_by' => self::OWNER], [$name => 'Bob', $note => 'second']);
		$views = self::app(ViewService::class);
		$table = self::app(TableMapper::class)->find($tableId);
		$viewId = $views->create('Open', null, $table, self::OWNER)->getId();
		$views->update($viewId, new ViewUpdateInput(columnSettings: ColumnSettings::createFromInputArray([['columnId' => $name, 'order' => 0], ['columnId' => $note, 'order' => 1]])), self::OWNER);

		$columns = self::app(ColumnService::class);
		$columns->assertNotARelationLabel($note);
		$columns->delete($note, false, self::OWNER);

		$this->assertSame(0, $this->rowsWhere('tables_columns', 'id', $note));
		$this->assertSame(1, $this->rowsWhere('tables_columns', 'id', $name));
		$this->assertSame(0, $this->rowsWhere('tables_row_cells_text', 'column_id', $note));
		$this->assertSame(2, $this->rowsWhere('tables_row_cells_text', 'column_id', $name));
		$this->assertSame([$name], array_map(static fn ($column): int => $column->getId(), self::app(ViewMapper::class)->find($viewId)->getColumnsSettingsArray()));
	}

	/**
	 * A service of the app, from the app's own container as a request gets it.
	 *
	 * @template T
	 * @param class-string<T> $class
	 * @return T
	 */
	private static function app(string $class): mixed {
		return (new App('tables'))->getContainer()->get($class);
	}

	private function rowsWhere(string $table, string $field, int $id): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from($table)
			->where($qb->expr()->eq($field, $qb->createNamedParameter($id)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
