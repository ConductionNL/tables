<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Search\SearchTokenizer;
use OCA\Tables\Service\SearchIndexService;
use OCP\IConfig;

require_once __DIR__ . '/RowServiceFindPageTest.php';

/**
 * Runs every listing test again with the table searched through its search index, which has
 * to find what the LIKE search finds.
 */
class RowServiceFindPageIndexTest extends RowServiceFindPageTest {
	private SearchIndexService $searchIndex;

	protected function searchIndexService(): SearchIndexService {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('en');
		$searchIndexService = new SearchIndexService(
			new SearchIndexMapper($this->connectionAdapter),
			new SearchTokenizer($config),
			$this->columnMapper,
			$this->mapper,
			$this->connectionAdapter,
		);
		$searchIndexService->reindexTable(self::$testTableId);
		$this->assertTrue($searchIndexService->isIndexed(self::$testTableId));
		$this->searchIndex = $searchIndexService;
		return $searchIndexService;
	}

	protected function cellsWritten(): void {
		$this->searchIndex->reindexTable(self::$testTableId);
	}

	/**
	 * The index finds a word by its start, so a search for active does not find Inactive.
	 */
	public static function searchOverSelectionsProvider(): array {
		$cases = parent::searchOverSelectionsProvider();
		unset($cases['a single selection, option ids 0 and 1']);
		$cases['a single selection, the start of a label only'] = ['active', ['Alice', 'Charlie', 'Eve']];
		return $cases;
	}
}
