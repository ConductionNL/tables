<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\Server;
use OCP\SystemTag\ISystemTagManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tag cells keep one row per tag; these tests check that reading, filtering and sorting treat
 * those rows as one cell on the real database.
 */
class Row2MapperTagTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private int $tableId;
	private int $columnId;
	/** @var array<string, int> tag ids by name */
	private array $tags = [];
	/** @var array<string, int> row ids by name */
	private array $rows = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->cleanupTablesData();

		$this->tableId = $this->createTestTable(['title' => 'Tag test'])['id'];
		$this->columnId = $this->createTestColumn($this->tableId, ['title' => 'Labels', 'type' => Column::TYPE_TAG])['id'];
		$tagManager = Server::get(ISystemTagManager::class);
		$suffix = uniqid();
		foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
			$this->tags[$name] = (int)$tagManager->createTag($name . ' ' . $suffix, true, true)->getId();
		}
		$this->givenRow('alpha and beta', ['Alpha', 'Beta']);
		$this->givenRow('beta', ['Beta']);
		$this->givenRow('none', []);
		$this->givenRow('gamma', ['Gamma']);
		$this->setupRealColumnMapper($this->tableId);
	}

	protected function tearDown(): void {
		Server::get(ISystemTagManager::class)->deleteTags(array_map(strval(...), array_values($this->tags)));
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testACellReadsAsTheListOfItsTagsWithTheirNames(): void {
		$rows = $this->find(null);
		$tagsByRow = $this->tagsByRow($rows);
		$beta = array_values(array_filter($rows, fn (Row2 $row): bool => $row->getId() === $this->rows['beta']))[0];
		$this->assertSame([['id' => $this->tags['Beta'], 'name' => Server::get(ISystemTagManager::class)->getTagsByIds([(string)$this->tags['Beta']])[$this->tags['Beta']]->getName()]], $this->getCellValue($beta, $this->columnId));

		sort($tagsByRow['alpha and beta']);
		$this->assertSame([$this->tags['Alpha'], $this->tags['Beta']], $tagsByRow['alpha and beta']);
		$this->assertSame([$this->tags['Beta']], $tagsByRow['beta']);
		$this->assertArrayNotHasKey('none', $tagsByRow);
	}

	/**
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function filterProvider(): array {
		return [
			'contains-item' => ['contains-item', 'Alpha', ['alpha and beta']],
			'is-equal' => ['is-equal', 'Beta', ['alpha and beta', 'beta']],
			'contains' => ['contains', 'Gamma', ['gamma']],
			'does-not-contain' => ['does-not-contain', 'Beta', ['none', 'gamma']],
			'is-not-equal' => ['is-not-equal', 'Alpha', ['beta', 'none', 'gamma']],
			'is-empty' => ['is-empty', '', ['none']],
			'is-not-empty' => ['is-not-empty', '', ['alpha and beta', 'beta', 'gamma']],
		];
	}

	/**
	 * @param list<string> $expectedRows
	 */
	#[DataProvider('filterProvider')]
	public function testFiltersTreatTheTagsOfARowAsOneCell(string $operator, string $tag, array $expectedRows): void {
		$value = $tag === '' ? '' : (string)$this->tags[$tag];

		$rows = $this->find([[['columnId' => $this->columnId, 'operator' => $operator, 'value' => $value]]]);

		$this->assertEqualsCanonicalizing($expectedRows, $this->namesOf($rows));
	}

	public function testViewFiltersFromTheUiNameTagsAsTheFrontendStoresThem(): void {
		$byPlaceholder = $this->find([[['columnId' => $this->columnId, 'operator' => 'contains', 'value' => '@tag-id-' . $this->tags['Beta']]]]);
		$byTagObjects = $this->find([[['columnId' => $this->columnId, 'operator' => 'contains-item', 'value' => [['id' => $this->tags['Alpha'], 'label' => 'Alpha'], ['id' => $this->tags['Gamma'], 'label' => 'Gamma']]]]]);

		$this->assertEqualsCanonicalizing(['alpha and beta', 'beta'], $this->namesOf($byPlaceholder));
		$this->assertEqualsCanonicalizing(['alpha and beta', 'gamma'], $this->namesOf($byTagObjects));
	}

	public function testAWrittenRowReturnsItsTagsAsTheyAreRead(): void {
		$row = new Row2();
		$row->setTableId($this->tableId);
		$row->setData([['columnId' => $this->columnId, 'value' => [$this->tags['Gamma'], $this->tags['Alpha']]]]);

		$written = $this->mapper->insert($row, 'user1');

		$this->assertSame([$this->tags['Gamma'], $this->tags['Alpha']], array_column($this->getCellValue($written, $this->columnId), 'id'));
		$this->assertStringStartsWith('Gamma ', $this->getCellValue($written, $this->columnId)[0]['name']);
	}

	public function testSortsByTagName(): void {
		$rows = $this->find(null, [['columnId' => $this->columnId, 'mode' => 'DESC']]);

		$this->assertSame(['gamma', 'alpha and beta', 'beta'], array_slice($this->namesOf($rows), 0, 3));
	}

	public function testADeletedTagLeavesEveryCell(): void {
		Server::get(RowCellTagMapper::class)->deleteAllForTag($this->tags['Beta']);

		$tagsByRow = $this->tagsByRow($this->find(null));
		$this->assertSame([$this->tags['Alpha']], $tagsByRow['alpha and beta']);
		$this->assertArrayNotHasKey('beta', $tagsByRow);
	}

	public function testATagNobodySeesIsNotReadAndStaysWhenTheCellIsWritten(): void {
		$hidden = $this->givenHiddenTag();
		$this->insertCellIntoTypeTable($this->rows['beta'], $this->columnId, $hidden, Column::TYPE_TAG, '');

		$this->assertSame([$this->tags['Beta']], $this->tagsByRow($this->find(null))['beta'], 'without a user only tags everyone sees are read');

		$row = array_values(array_filter($this->find(null), fn (Row2 $row): bool => $row->getId() === $this->rows['beta']))[0];
		$row->markAsLoaded();
		$row->insertOrUpdateCell(['columnId' => $this->columnId, 'value' => [$this->tags['Gamma']]]);
		$written = $this->mapper->update($row, 'user1');

		$this->assertSame([$this->tags['Gamma']], array_column($this->getCellValue($written, $this->columnId), 'id'));
		$stored = array_map(static fn ($cell): int => (int)$cell->getValue(), Server::get(RowCellTagMapper::class)->findAllByRowIdsAndColumnIds([$this->rows['beta']], [$this->columnId]));
		sort($stored);
		$expected = [$this->tags['Gamma'], $hidden];
		sort($expected);
		$this->assertSame($expected, $stored, 'the tag the writer could not see is kept');
	}

	public function testACellWithOnlyTagsNobodySeesIsEmpty(): void {
		$this->insertCellIntoTypeTable($this->rows['none'], $this->columnId, $this->givenHiddenTag(), Column::TYPE_TAG, '');

		$empty = $this->find([[['columnId' => $this->columnId, 'operator' => 'is-empty', 'value' => '']]]);
		$notEmpty = $this->find([[['columnId' => $this->columnId, 'operator' => 'is-not-empty', 'value' => '']]]);

		$this->assertEqualsCanonicalizing(['none'], $this->namesOf($empty));
		$this->assertEqualsCanonicalizing(['alpha and beta', 'beta', 'gamma'], $this->namesOf($notEmpty));
	}

	public function testSortingLeavesOutTheNamesOfTagsNobodySees(): void {
		// named to sort first if its name counted
		$this->insertCellIntoTypeTable($this->rows['beta'], $this->columnId, $this->givenHiddenTag('Zzz'), Column::TYPE_TAG, '');

		$rows = $this->find(null, [['columnId' => $this->columnId, 'mode' => 'DESC']]);

		$this->assertSame(['gamma', 'alpha and beta', 'beta'], array_slice($this->namesOf($rows), 0, 3));
	}

	public function testAStoredFilterThatIsNoTagMatchesNoRowInsteadOfFailing(): void {
		$this->assertSame([], $this->find([[['columnId' => $this->columnId, 'operator' => 'contains', 'value' => '@tag-id-abc']]]));
		$this->assertSame([], $this->find([[['columnId' => $this->columnId, 'operator' => 'begins-with', 'value' => (string)$this->tags['Beta']]]]));
	}

	private function givenHiddenTag(string $name = 'Hidden'): int {
		$tagId = (int)Server::get(ISystemTagManager::class)->createTag($name . ' ' . uniqid(), false, false)->getId();
		$this->tags[$name] = $tagId;
		return $tagId;
	}

	/**
	 * @param list<string> $tagNames
	 */
	private function givenRow(string $name, array $tagNames): void {
		$rowId = $this->createTestRow($this->tableId)['id'];
		$this->rows[$name] = $rowId;
		foreach ($tagNames as $tagName) {
			$this->insertCellIntoTypeTable($rowId, $this->columnId, $this->tags[$tagName], Column::TYPE_TAG, '');
		}
	}

	/**
	 * @return Row2[]
	 */
	private function find(?array $filter, ?array $sort = null): array {
		return $this->mapper->findAll([$this->columnId], $this->tableId, null, null, $filter, $sort, 'user1');
	}

	/**
	 * @param Row2[] $rows
	 * @return list<string>
	 */
	private function namesOf(array $rows): array {
		$names = array_flip($this->rows);
		return array_map(static fn (Row2 $row): string => $names[$row->getId()], $rows);
	}

	/**
	 * @param Row2[] $rows
	 * @return array<string, list<int>>
	 */
	private function tagsByRow(array $rows): array {
		$names = array_flip($this->rows);
		$tags = [];
		foreach ($rows as $row) {
			// a row without tags has no cell, which the helper reads as an empty string
			$value = $this->getCellValue($row, $this->columnId);
			if ($value !== '') {
				$tags[$names[$row->getId()]] = array_column($value, 'id');
			}
		}
		return $tags;
	}
}
