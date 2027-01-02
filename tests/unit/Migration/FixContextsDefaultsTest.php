<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Migration\FixContextsDefaults;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Tests\Unit\Database\PreRenameApplicationTables;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;

/**
 * The step runs before the migrations, so it meets the table names of the version it upgrades from.
 */
class FixContextsDefaultsTest extends DatabaseTestCase {
	use PreRenameApplicationTables;

	protected function setUp(): void {
		parent::setUp();
		$this->useTableNamesBeforeTheRename();
	}

	protected function tearDown(): void {
		$this->restoreRenamedTables();
		parent::tearDown();
	}

	public function testAHiddenDefaultEntryOfAnOldInstanceIsShownToAll(): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_navigation')
			->values([
				'share_id' => $qb->createNamedParameter(987654, IQueryBuilder::PARAM_INT),
				'user_id' => $qb->createNamedParameter(''),
				'display_mode' => $qb->createNamedParameter(Application::NAV_ENTRY_MODE_HIDDEN, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('0.8.0-beta.1');

		try {
			(new FixContextsDefaults($this->createMock(IConfig::class), $this->connectionAdapter, $appConfig))->run($this->createMock(IOutput::class));

			$read = $this->connectionAdapter->getQueryBuilder();
			$mode = $read->select('display_mode')->from('tables_contexts_navigation')
				->where($read->expr()->eq('share_id', $read->createNamedParameter(987654, IQueryBuilder::PARAM_INT)))
				->executeQuery()->fetchOne();
			$this->assertSame(Application::NAV_ENTRY_MODE_ALL, (int)$mode);
		} finally {
			$delete = $this->connectionAdapter->getQueryBuilder();
			$delete->delete('tables_contexts_navigation')
				->where($delete->expr()->eq('share_id', $delete->createNamedParameter(987654, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
	}
}
