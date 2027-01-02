<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowSearch;
use OCA\Tables\Search\SearchTokenizer;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\SearchIndexService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Tests\Unit\Db\Row2MapperTestDependencies;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Indexes a small table on the real database and searches it the way the rows listing does.
 */
class SearchIndexServiceTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private SearchIndexService $service;
	private SearchIndexMapper $indexMapper;
	private int $tableId;
	/** @var array<string, int> */
	private array $columnIds = [];
	/** @var array<string, int> */
	private array $rowIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->cleanupTablesData();

		$this->tableId = $this->createTestTable(['title' => 'Search test'])['id'];
		$this->columnIds = [
			'line' => $this->createTestColumn($this->tableId, ['title' => 'Line', 'type' => 'text', 'subtype' => 'line'])['id'],
			'rich' => $this->createTestColumn($this->tableId, ['title' => 'Rich', 'type' => 'text', 'subtype' => 'rich'])['id'],
			'link' => $this->createTestColumn($this->tableId, ['title' => 'Link', 'type' => 'text', 'subtype' => 'link'])['id'],
			'status' => $this->createTestColumn($this->tableId, ['title' => 'Status', 'type' => 'selection', 'subtype' => '', 'selection_options' => json_encode([['id' => 1, 'label' => 'Étude'], ['id' => 2, 'label' => 'Archived']])])['id'],
			'amount' => $this->createTestColumn($this->tableId, ['title' => 'Amount', 'type' => 'number'])['id'],
			'owner' => $this->createTestColumn($this->tableId, ['title' => 'Owner', 'type' => 'usergroup'])['id'],
		];
		$this->givenRow('café', ['line' => 'Café de Paris', 'rich' => '<p>Open <strong>terrace</strong></p>', 'link' => json_encode(['title' => 'Website', 'value' => 'https://bistro.example.org', 'providerId' => 'url']), 'status' => 'Étude', 'amount' => 4200]);
		$this->givenRow('library', ['line' => 'City library', 'status' => 'Archived']);
		$this->setupRealColumnMapper($this->tableId);
		// the fixture loads columns without their options
		$this->columnMapper->find($this->columnIds['status'])->setSelectionOptions(json_encode([['id' => 1, 'label' => 'Étude'], ['id' => 2, 'label' => 'Archived']]));
		$this->columnMapper->method('findAllByTable')->willReturnCallback(fn (): array => array_map(fn (int $id): Column => $this->columnMapper->find($id), array_values($this->columnIds)));

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('en');
		$this->indexMapper = new SearchIndexMapper($this->connectionAdapter);
		$this->service = new SearchIndexService($this->indexMapper, new SearchTokenizer($config), $this->columnMapper, $this->mapper, $this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->indexMapper->deleteForTable($this->tableId);
		$this->cleanupTablesData();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{string, list<string>}>
	 */
	public static function searchProvider(): array {
		return [
			'a word of a text line' => ['paris', ['café']],
			'the beginning of a word' => ['libr', ['library']],
			'without the accent' => ['cafe', ['café']],
			'in another case, with the accent' => ['CAFÉ', ['café']],
			'rich text without its markup' => ['terrace', ['café']],
			'a link by its title' => ['website', ['café']],
			'a link by its URL' => ['bistro', ['café']],
			'a selection by its label' => ['etude', ['café']],
			'every word has to match' => ['city archived', ['library']],
			'words in different columns' => ['paris etude', ['café']],
			'a number is not indexed' => ['4200', []],
			'the middle of a word' => ['brary', []],
		];
	}

	/**
	 * @param list<string> $expectedRows
	 */
	#[DataProvider('searchProvider')]
	public function testFindsRowsByTheWordsOfTheirCells(string $search, array $expectedRows): void {
		$this->service->reindexTable($this->tableId);

		$this->assertEqualsCanonicalizing($expectedRows, $this->search($search));
	}

	public function testATableIsSearchedThroughTheIndexOnlyOnceItIsBuilt(): void {
		$this->assertNull($this->service->queryTokensFor($this->tableId, 'paris'));

		$this->service->reindexTable($this->tableId);

		$this->assertSame(['paris'], $this->service->queryTokensFor($this->tableId, 'Paris'));
		$this->assertNull($this->service->queryTokensFor($this->tableId, 'of'), 'a search without indexable words is searched without the index');
	}

	public function testIndexingARowReplacesOnlyTheGivenColumns(): void {
		$this->service->reindexTable($this->tableId);
		$qb = $this->connection->getQueryBuilder();
		$qb->update('tables_row_cells_text')
			->set('value', $qb->createNamedParameter('Café de Lyon'))
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($this->rowIds['café'])))
			->andWhere($qb->expr()->eq('column_id', $qb->createNamedParameter($this->columnIds['line'])))
			->executeStatement();

		$this->service->indexRows($this->tableId, [$this->rowIds['café']], [$this->columnIds['line']]);

		$this->assertSame(['café'], $this->search('lyon'));
		$this->assertSame([], $this->search('paris'));
		$this->assertSame(['café'], $this->search('terrace'), 'the other columns keep their tokens');
	}

	public function testDeletingATableRemovesItsIndex(): void {
		$this->service->reindexTable($this->tableId);

		$this->service->deleteForTable($this->tableId);

		$this->assertFalse($this->service->isIndexed($this->tableId));
		$this->assertSame(0, $this->countTokens());
	}

	public function testDeletingAColumnsDataRemovesItsTokens(): void {
		$this->service->reindexTable($this->tableId);

		$this->mapper->deleteDataForColumn($this->columnMapper->find($this->columnIds['rich']));

		$this->assertSame([], $this->search('terrace'));
		$this->assertSame(['café'], $this->search('paris'));
	}

	public function testARenamedSelectionLabelIsFoundOnceTheColumnIsReindexed(): void {
		$this->service->reindexTable($this->tableId);
		$status = $this->columnMapper->find($this->columnIds['status']);
		$before = SearchIndexService::indexedTextSignature($status);
		$status->setSelectionOptions(json_encode([['id' => 1, 'label' => 'Draft'], ['id' => 2, 'label' => 'Archived']]));

		$this->assertNotSame($before, SearchIndexService::indexedTextSignature($status), 'a renamed label queues reindexing the column');
		$this->assertSame(['café'], $this->search('etude'), 'until the job ran, the old label is found');

		$this->service->reindexColumn($this->tableId, $this->columnIds['status']);

		$this->assertSame(['café'], $this->search('draft'));
		$this->assertSame([], $this->search('etude'));
		$this->assertSame(['café'], $this->search('paris'), 'other columns keep their tokens');
	}

	public function testATitleChangeDoesNotChangeWhatAColumnIsFoundBy(): void {
		$status = $this->columnMapper->find($this->columnIds['status']);
		$before = SearchIndexService::indexedTextSignature($status);
		$status->setTitle('State');

		$this->assertSame($before, SearchIndexService::indexedTextSignature($status));
	}

	public function testRebuildingATableReplacesItsTokens(): void {
		$this->service->reindexTable($this->tableId);
		$tokens = $this->countTokens();

		$this->service->reindexTable($this->tableId);

		$this->assertSame($tokens, $this->countTokens());
		$this->assertTrue($this->service->isIndexed($this->tableId));
	}

	public function testRebuildingATableRemovesTheTokensOfRowsThatNoLongerExist(): void {
		$this->service->reindexTable($this->tableId);
		$tokens = $this->countTokens();
		$this->indexMapper->insert([['tableId' => $this->tableId, 'rowId' => PHP_INT_MAX >> 33, 'columnId' => $this->columnIds['line'], 'token' => 'ghost']]);

		$this->service->reindexTable($this->tableId);

		$this->assertSame($tokens, $this->countTokens());
	}

	public function testAColumnThatIsNoLongerSearchableLosesItsTokens(): void {
		$this->service->reindexTable($this->tableId);
		$this->columnMapper->find($this->columnIds['status'])->setType('number');

		$this->service->reindexColumn($this->tableId, $this->columnIds['status']);

		$this->assertSame([], $this->search('etude'));
		$this->assertSame(['café'], $this->search('paris'));
	}

	public function testASearchWithoutSpacesBetweenWordsIsSearchedWithoutTheIndex(): void {
		$this->service->reindexTable($this->tableId);

		$this->assertNull($this->service->queryTokensFor($this->tableId, '中文测试'));
		$this->assertNull($this->service->queryTokensFor($this->tableId, 'ภาษาไทย'));
	}

	public function testAFailedIndexUpdateNeverLeavesATransactionOpen(): void {
		$row2Mapper = $this->createMock(Row2Mapper::class);
		$row2Mapper->method('findByIds')->willThrowException(new \TypeError('not a database error'));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('en');
		$service = new SearchIndexService($this->indexMapper, new SearchTokenizer($config), $this->columnMapper, $row2Mapper, $this->connectionAdapter);

		try {
			$service->indexRows($this->tableId, [$this->rowIds['café']]);
			$this->fail('the error is passed on');
		} catch (\TypeError) {
		}

		$this->assertFalse($this->connectionAdapter->inTransaction());
	}

	public function testARenamedUserIsFoundOnceTheirCellsAreReindexed(): void {
		$userManager = Server::get(IUserManager::class);
		$userId = 'search_' . uniqid();
		$user = $userManager->createUser($userId, 'Search-Test-Passw0rd-1');
		$user->setDisplayName('Ada Lovelace');
		try {
			$this->insertUsergroupCell($this->rowIds['library'], $this->columnIds['owner'], $userId);
			$this->service->reindexTable($this->tableId);
			$this->assertSame(['library'], $this->search('lovelace'));

			$user->setDisplayName('Ada King');
			$this->service->reindexUsergroupCells(UsergroupType::USER, $userId);

			$this->assertSame(['library'], $this->search('king'));
			$this->assertSame([], $this->search('lovelace'));
		} finally {
			$user->delete();
		}
	}

	public function testASearchThatDropsWordsStillFindsAUserByTheirWholeName(): void {
		$this->withUser('Jan de Vries', function (string $userId): void {
			$this->insertUsergroupCell($this->rowIds['library'], $this->columnIds['owner'], $userId);
			$this->givenRow('jan', ['line' => 'Jan Vries']);
			$this->service->reindexTable($this->tableId);

			$this->assertSame(['library'], $this->searchAsListed('jan de vries', ['line', 'status', 'owner']), 'the phrase is not in the text of the other row');
			$this->assertSame(['library'], $this->searchAsListed('jan de vries', ['owner']), 'a table with only user and group columns');
		});
	}

	public function testASearchThatDropsWordsKeepsTheFilterOfTheView(): void {
		$this->withUser('Jan de Vries', function (string $userId): void {
			$this->insertUsergroupCell($this->rowIds['library'], $this->columnIds['owner'], $userId);
			$this->service->reindexTable($this->tableId);
			$filterOn = fn (int $optionId): array => [[['columnId' => $this->columnIds['status'], 'operator' => 'is-equal', 'value' => (string)$optionId]]];

			$this->assertSame(['library'], $this->searchAsListed('jan de vries', ['line', 'owner'], $filterOn(2)));
			$this->assertSame([], $this->searchAsListed('jan de vries', ['line', 'owner'], $filterOn(1)));
			$this->assertSame([], $this->searchAsListed('jan de vries', ['line', 'status']), 'the user column is not in the view');
		});
	}

	public function testASearchThatDropsWordsMatchesTheTextAsWritten(): void {
		$this->service->reindexTable($this->tableId);

		$this->assertSame(['café'], $this->searchAsListed('café de paris', ['line', 'owner']));
		$this->assertSame([], $this->searchAsListed('paris de café', ['line', 'owner']));
	}

	/**
	 * @param callable(string): void $test
	 */
	private function withUser(string $displayName, callable $test): void {
		$user = Server::get(IUserManager::class)->createUser('search_' . uniqid(), 'Search-Test-Passw0rd-1');
		$user->setDisplayName($displayName);
		try {
			$test($user->getUID());
		} finally {
			$user->delete();
		}
	}

	/**
	 * A search the way the rows listing makes it, in the given columns of the table or a view.
	 *
	 * @param list<string> $columnKeys
	 * @return list<string>
	 */
	private function searchAsListed(string $search, array $columnKeys, array $viewFilter = []): array {
		$columns = array_map(fn (string $key): Column => $this->columnMapper->find($this->columnIds[$key]), $columnKeys);
		$tokens = $this->service->queryTokensFor($this->tableId, $search);
		$this->assertNotNull($tokens, 'searched through the index');
		$criteria = (new RowQueryResolver())->resolve(
			RowListQuery::createFromRequest(null, null, null, null, $search, null, null),
			$columns,
			$viewFilter,
			[],
			$tokens,
			$this->service->searchNeedsPhrase($search),
		);
		if ($criteria['matchesNothing']) {
			return [];
		}
		$rows = $this->mapper->findAll(array_values($this->columnIds), $this->tableId, null, null, $criteria['filter'] ?: null, null, 'user1', $criteria['search']);
		$names = array_flip($this->rowIds);
		$found = array_map(static fn ($row): string => $names[$row->getId()], $rows);
		sort($found);
		return $found;
	}

	private function insertUsergroupCell(int $rowId, int $columnId, string $userId): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('tables_row_cells_usergroup')->values([
			'row_id' => $qb->createNamedParameter($rowId),
			'column_id' => $qb->createNamedParameter($columnId),
			'value' => $qb->createNamedParameter($userId),
			'value_type' => $qb->createNamedParameter(UsergroupType::USER),
			'last_edit_at' => $qb->createNamedParameter(date('Y-m-d H:i:s')),
			'last_edit_by' => $qb->createNamedParameter('user1'),
		])->executeStatement();
	}

	/**
	 * @param array<string, mixed> $values by column key
	 */
	private function givenRow(string $name, array $values): void {
		$rowId = $this->createTestRow($this->tableId)['id'];
		$this->rowIds[$name] = $rowId;
		foreach ($values as $columnKey => $value) {
			$this->insertCellData($rowId, $this->columnIds[$columnKey], $value);
		}
	}

	/**
	 * @return list<string>
	 */
	private function search(string $search): array {
		$tokens = $this->service->queryTokensFor($this->tableId, $search);
		if ($tokens === null) {
			return [];
		}
		$rows = $this->mapper->findAll(array_values($this->columnIds), $this->tableId, null, null, null, null, 'user1', new RowSearch($tokens, array_values($this->columnIds)));
		$names = array_flip($this->rowIds);
		return array_map(static fn ($row): string => $names[$row->getId()], $rows);
	}

	private function countTokens(): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from(SearchIndexMapper::TABLE)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($this->tableId)));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
