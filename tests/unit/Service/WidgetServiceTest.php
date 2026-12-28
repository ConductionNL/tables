<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\WidgetService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Runs against the database: widgets, their settings and sources.
 */
class WidgetServiceTest extends DatabaseTestCase {
	private const CONTEXT = 990001;
	private const OTHER_CONTEXT = 990002;

	private int $page;
	private int $otherPage;
	/** @var array<int, int> node relation ids of the application, by the number a test names them by */
	private array $relations = [];

	private WidgetService $service;

	protected function setUp(): void {
		parent::setUp();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->service = new WidgetService(
			new WidgetMapper($this->connectionAdapter),
			new ContextNodeRelationMapper($this->connectionAdapter),
			new PageMapper($this->connectionAdapter),
			new ColumnMapper($this->connectionAdapter, $this->createMock(LoggerInterface::class)),
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->connectionAdapter,
		);
		$this->removeFixtures();
		$this->page = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'grid', 'slug' => 'one']);
		$this->otherPage = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'grid', 'slug' => 'two']);
	}

	protected function tearDown(): void {
		$this->removeFixtures();
		parent::tearDown();
	}

	/**
	 * Removes the pages, widgets and relations of the test applications, found by their
	 * fixed ids, so a run that stopped half way does not break the next one.
	 */
	private function removeFixtures(): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('id')
			->from('tables_contexts_page')
			->where($qb->expr()->in('context_id', $qb->createNamedParameter([self::CONTEXT, self::OTHER_CONTEXT], IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$pageIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		$this->service->deleteByPageIds($pageIds);
		foreach (['tables_contexts_page', 'tables_contexts_rel_context_node'] as $table) {
			$qb = $this->connectionAdapter->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in('context_id', $qb->createNamedParameter([self::CONTEXT, self::OTHER_CONTEXT], IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		$this->relations = [];
	}

	/**
	 * @param array{gridX: int, gridY: int, gridWidth: int, gridHeight: int} $position
	 * @param array<string, mixed> $settings
	 */
	private function insert(int $pageId, string $type, ?string $title, array $position, array $settings, ?int $nodeRelId, ?string $icon = null, ?string $description = null): Widget {
		return $this->service->insertAll($pageId, [new WidgetInput(null, $type, $title, $icon, $description, $position['gridX'], $position['gridY'], $position['gridWidth'], $position['gridHeight'], $settings, $nodeRelId)])[0];
	}

	/**
	 * @param list<array{id: ?int, type: string, title: ?string, icon?: ?string, description?: ?string, position: array{gridX: int, gridY: int, gridWidth: int, gridHeight: int}, settings: array<string, mixed>, nodeRelId: ?int}> $rows
	 */
	private function sync(int $pageId, array $rows): void {
		$this->service->syncPage($pageId, array_map(static fn (array $row): WidgetInput => new WidgetInput(
			$row['id'], $row['type'], $row['title'], $row['icon'] ?? null, $row['description'] ?? null,
			$row['position']['gridX'], $row['position']['gridY'], $row['position']['gridWidth'], $row['position']['gridHeight'],
			$row['settings'], $row['nodeRelId'], $row['parentIndex'] ?? null, $row['parentTab'] ?? null,
		), $rows));
	}

	/**
	 * A node relation of the application of the test pages.
	 */
	private function rel(int $number): int {
		return $this->relations[$number] ??= $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::CONTEXT, 'node_id' => $number, 'node_type' => 0, 'permissions' => 1]);
	}

	/**
	 * @param array<string, int|string> $values
	 */
	private function insertRow(string $table, array $values): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert($table)
			->values(array_map(static fn (int|string $value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $qb->getLastInsertId();
	}

	public function testAFormWidgetNamesOnlyAFormPageOfItsOwnApplication(): void {
		$form = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'form', 'slug' => 'form']);
		$foreignForm = $this->insertRow('tables_contexts_page', ['context_id' => self::OTHER_CONTEXT, 'page_type' => 'form', 'slug' => 'form']);

		$widget = $this->insert($this->page, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$form], null);
		$this->assertSame(['formPage' => (string)$form], $widget->getSettingsArray());

		foreach (['another application' => $foreignForm, 'not a form page' => $this->otherPage] as $case => $pageId) {
			try {
				$this->insert($this->page, 'form', null, $this->position(6, 0, 6, 8), ['formPage' => (string)$pageId], null);
				$this->fail('An insert accepted a form widget naming a page of ' . $case . '.');
			} catch (\InvalidArgumentException) {
			}
			try {
				$this->sync($this->page, [
					['id' => $widget->getId(), 'type' => 'form', 'title' => null, 'position' => $this->position(0, 0, 6, 8), 'settings' => ['formPage' => (string)$pageId], 'nodeRelId' => null],
				]);
				$this->fail('A sync accepted a form widget naming a page of ' . $case . '.');
			} catch (\InvalidArgumentException) {
			}
		}

		$widgets = $this->service->findByPageIds([$this->page])[$this->page];
		$this->assertSame([['formPage' => (string)$form]], array_map(static fn (array $widget): array => (array)$widget['settings'], $widgets));
	}

	public function testAFormWidgetLinksThroughARelationColumnOfItsFormsTableOnly(): void {
		$tableId = (int)$this->createTestTable(['title' => 'Calls'])['id'];
		$otherTableId = (int)$this->createTestTable(['title' => 'Elsewhere'])['id'];
		$relation = (int)$this->createTestColumn($tableId, ['title' => 'Project', 'type' => 'relation'])['id'];
		$text = (int)$this->createTestColumn($tableId, ['title' => 'Topic', 'type' => 'text'])['id'];
		$foreignRelation = (int)$this->createTestColumn($otherTableId, ['title' => 'Project', 'type' => 'relation'])['id'];
		$nodeRel = $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::CONTEXT, 'node_id' => $tableId, 'node_type' => 0, 'permissions' => 1]);
		$form = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'form', 'slug' => 'log', 'node_rel_id' => $nodeRel]);
		try {
			$widget = $this->insert($this->page, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$form, 'linkColumn' => (string)$relation], null);
			$this->assertSame(['formPage' => (string)$form, 'linkColumn' => (string)$relation], $widget->getSettingsArray());

			$refused = [
				'a text column' => ['formPage' => (string)$form, 'linkColumn' => (string)$text],
				'a column of another table' => ['formPage' => (string)$form, 'linkColumn' => (string)$foreignRelation],
				'a column without a form page' => ['formPage' => '', 'linkColumn' => (string)$relation],
				'a column that does not exist' => ['formPage' => (string)$form, 'linkColumn' => '999999999'],
			];
			foreach ($refused as $case => $settings) {
				try {
					$this->insert($this->page, 'form', null, $this->position(6, 0, 6, 8), $settings, null);
					$this->fail('An insert accepted a form widget linking through ' . $case . '.');
				} catch (\InvalidArgumentException) {
				}
			}
		} finally {
			foreach (['tables_columns' => 'table_id', 'tables_tables' => 'id'] as $table => $key) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in($key, $qb->createNamedParameter([$tableId, $otherTableId], IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
		}
	}

	public function testOnADetailPageTheLinkColumnPointsAtTheTableOfThatPage(): void {
		$projects = (int)$this->createTestTable(['title' => 'Projects'])['id'];
		$calls = (int)$this->createTestTable(['title' => 'Calls'])['id'];
		$elsewhere = (int)$this->createTestTable(['title' => 'Elsewhere'])['id'];
		$toProjects = (int)$this->createTestColumn($calls, ['title' => 'Project', 'type' => 'relation', 'custom_settings' => json_encode(['relationType' => 'table', 'targetId' => $projects])])['id'];
		$toElsewhere = (int)$this->createTestColumn($calls, ['title' => 'Other', 'type' => 'relation', 'custom_settings' => json_encode(['relationType' => 'table', 'targetId' => $elsewhere])])['id'];
		$callsRel = $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::CONTEXT, 'node_id' => $calls, 'node_type' => 0, 'permissions' => 1]);
		$projectsRel = $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::CONTEXT, 'node_id' => $projects, 'node_type' => 0, 'permissions' => 1]);
		$form = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'form', 'slug' => 'log', 'node_rel_id' => $callsRel]);
		$detail = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'detail', 'slug' => 'project', 'node_rel_id' => $projectsRel]);
		try {
			$widget = $this->insert($detail, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$form, 'linkColumn' => (string)$toProjects], null);
			$this->assertSame((string)$toProjects, $widget->getSettingsArray()['linkColumn']);
			try {
				$this->insert($detail, 'form', null, $this->position(6, 0, 6, 8), ['formPage' => (string)$form, 'linkColumn' => (string)$toElsewhere], null);
				$this->fail('A detail page accepted a link column that points at another table.');
			} catch (\InvalidArgumentException $e) {
				$this->assertStringContainsString('does not point at the table of detail page', $e->getMessage());
			}
			$onGrid = $this->insert($this->page, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$form, 'linkColumn' => (string)$toElsewhere], null);
			$this->assertSame((string)$toElsewhere, $onGrid->getSettingsArray()['linkColumn'], 'a grid page has no open row, so any relation column of the form is accepted');
		} finally {
			foreach (['tables_columns' => 'table_id', 'tables_tables' => 'id'] as $table => $key) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in($key, $qb->createNamedParameter([$projects, $calls, $elsewhere], IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
		}
	}

	public function testALocationWidgetReadsNumberColumnsOfItsDetailPagesTable(): void {
		$sites = (int)$this->createTestTable(['title' => 'Sites'])['id'];
		$latitude = (int)$this->createTestColumn($sites, ['title' => 'Latitude', 'type' => 'number'])['id'];
		$longitude = (int)$this->createTestColumn($sites, ['title' => 'Longitude', 'type' => 'number'])['id'];
		$name = (int)$this->createTestColumn($sites, ['title' => 'Name', 'type' => 'text'])['id'];
		$sitesRel = $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::CONTEXT, 'node_id' => $sites, 'node_type' => 0, 'permissions' => 1]);
		$detail = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'detail', 'slug' => 'site', 'node_rel_id' => $sitesRel]);
		try {
			$widget = $this->insert($detail, 'location', null, $this->position(0, 0, 6, 6), ['latitudeColumn' => (string)$latitude, 'longitudeColumn' => (string)$longitude], null);
			$this->assertSame(['latitudeColumn' => (string)$latitude, 'longitudeColumn' => (string)$longitude], $widget->getSettingsArray());
			$refused = [
				'a text column' => [$detail, ['latitudeColumn' => (string)$name, 'longitudeColumn' => (string)$longitude]],
				'a grid page, which has no table' => [$this->page, ['latitudeColumn' => (string)$latitude, 'longitudeColumn' => (string)$longitude]],
			];
			foreach ($refused as $case => [$pageId, $settings]) {
				try {
					$this->insert($pageId, 'location', null, $this->position(6, 0, 6, 6), $settings, null);
					$this->fail('An insert accepted a location widget with ' . $case . '.');
				} catch (\InvalidArgumentException) {
				}
			}
		} finally {
			foreach (['tables_columns' => 'table_id', 'tables_tables' => 'id'] as $table => $key) {
				$qb = $this->connectionAdapter->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in($key, $qb->createNamedParameter([$sites], IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
		}
	}

	public function testDeletingAFormPageEmptiesTheFormWidgetsThatNameIt(): void {
		$form = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'form', 'slug' => 'form']);
		$keptForm = $this->insertRow('tables_contexts_page', ['context_id' => self::CONTEXT, 'page_type' => 'form', 'slug' => 'kept']);
		$this->insert($this->page, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$form], null);
		$this->insert($this->otherPage, 'form', null, $this->position(0, 0, 6, 8), ['formPage' => (string)$keptForm], null);

		$this->service->clearPageReferences(self::CONTEXT, [$form]);

		$settings = fn (int $pageId): array => array_map(static fn (array $widget): array => (array)$widget['settings'], $this->service->findByPageIds([$pageId])[$pageId]);
		$this->assertSame([['formPage' => '']], $settings($this->page));
		$this->assertSame([['formPage' => (string)$keptForm]], $settings($this->otherPage));
	}

	public function testASourceOfAnotherApplicationIsRefusedOnInsertAndSync(): void {
		$foreign = $this->insertRow('tables_contexts_rel_context_node', ['context_id' => self::OTHER_CONTEXT, 'node_id' => 1, 'node_type' => 0, 'permissions' => 1]);
		$widget = $this->insert($this->page, 'data', null, $this->position(0, 0, 6, 5), [], $this->rel(1));

		try {
			$this->insert($this->page, 'data', null, $this->position(6, 0, 6, 5), [], $foreign);
			$this->fail('An insert accepted a node of another application.');
		} catch (\InvalidArgumentException) {
		}
		try {
			$this->sync($this->page, [
				['id' => $widget->getId(), 'type' => 'data', 'title' => null, 'position' => $this->position(0, 0, 6, 5), 'settings' => [], 'nodeRelId' => $foreign],
			]);
			$this->fail('A sync accepted a node of another application.');
		} catch (\InvalidArgumentException) {
		}

		$widgets = $this->service->findByPageIds([$this->page])[$this->page];
		$this->assertSame([['nodeRelId' => $this->rel(1)]], array_column($widgets, 'source'));
	}

	public function testInsertedWidgetsAreReadBackWithSettingsAndSource(): void {
		$data = $this->insert($this->page, 'data', 'Tasks', $this->position(0, 4, 12, 5), [], $this->rel(31), 'star', 'Open tasks');
		$header = $this->insert($this->page, 'header', null, $this->position(0, 0, 12, 2), [
			'text' => 'Projects',
			'showTitle' => false,
			'level' => 2,
			'color' => null,
		], null);
		$this->insert($this->otherPage, 'text', null, $this->position(0, 0, 6, 2), ['text' => 'Other'], null);

		$byPage = $this->service->findByPageIds([$this->page]);

		$this->assertSame([$this->page], array_keys($byPage));
		$this->assertSame([
			[
				'id' => $header->getId(),
				'type' => 'header',
				'title' => null,
				'icon' => null,
				'description' => null,
				'gridX' => 0,
				'gridY' => 0,
				'gridWidth' => 12,
				'gridHeight' => 2,
				'settings' => ['color' => null, 'level' => 2, 'showTitle' => false, 'text' => 'Projects'],
				'source' => null,
				'parentId' => null,
				'parentTab' => null,
			],
			[
				'id' => $data->getId(),
				'type' => 'data',
				'title' => 'Tasks',
				'icon' => 'star',
				'description' => 'Open tasks',
				'gridX' => 0,
				'gridY' => 4,
				'gridWidth' => 12,
				'gridHeight' => 5,
				'settings' => [],
				'source' => ['nodeRelId' => $this->rel(31)],
				'parentId' => null,
				'parentTab' => null,
			],
		], json_decode(json_encode($byPage[$this->page]), true));
	}

	public function testDeletingPagesDeletesTheirWidgets(): void {
		$this->insert($this->page, 'data', null, $this->position(0, 0, 6, 5), [], $this->rel(51));
		$other = $this->insert($this->otherPage, 'data', null, $this->position(0, 0, 6, 5), [], $this->rel(52));

		$this->service->deleteByPageIds([$this->page]);

		$this->assertSame([], $this->service->findByPageIds([$this->page]));
		$this->assertSame([[$other->getId(), ['nodeRelId' => $this->rel(52)]]], array_map(static fn (array $widget): array => [$widget['id'], $widget['source']], $this->service->findByPageIds([$this->otherPage])[$this->otherPage]));
	}

	public function testRemovingANodeRelationUnlinksItsWidgetsAndKeepsThem(): void {
		$shown = $this->insert($this->page, 'data', null, $this->position(0, 0, 6, 5), [], $this->rel(53));
		$other = $this->insert($this->page, 'data', null, $this->position(6, 0, 6, 5), [], $this->rel(54));

		$this->service->deleteSourcesByNodeRelIds([$this->rel(53)]);

		$this->assertSame(
			[[$shown->getId(), null], [$other->getId(), ['nodeRelId' => $this->rel(54)]]],
			array_map(static fn (array $widget): array => [$widget['id'], $widget['source']], $this->service->findByPageIds([$this->page])[$this->page]),
		);
	}

	public function testSyncUpdatesListedInsertsNewAndDeletesMissingWidgets(): void {
		$kept = $this->insert($this->page, 'header', null, $this->position(0, 0, 12, 2), ['heading' => 'Old', 'subheading' => 'Gone'], null);
		$removed = $this->insert($this->page, 'data', null, $this->position(0, 2, 12, 5), [], $this->rel(61));
		$other = $this->insert($this->otherPage, 'text', null, $this->position(0, 0, 6, 2), ['text' => 'Stays'], null);

		$this->sync($this->page, [
			['id' => $kept->getId(), 'type' => 'header', 'title' => 'Intro', 'position' => $this->position(0, 0, 6, 3), 'settings' => ['heading' => 'New'], 'nodeRelId' => null],
			['id' => null, 'type' => 'data', 'title' => null, 'position' => $this->position(6, 0, 6, 5), 'settings' => [], 'nodeRelId' => $this->rel(62)],
		]);

		$widgets = $this->service->findByPageIds([$this->page, $this->otherPage]);
		$this->assertCount(2, $widgets[$this->page]);
		[$header, $data] = $widgets[$this->page];
		$this->assertSame($kept->getId(), $header['id']);
		$this->assertSame(['Intro', 0, 0, 6, 3], [$header['title'], $header['gridX'], $header['gridY'], $header['gridWidth'], $header['gridHeight']]);
		$this->assertSame(['heading' => 'New'], (array)$header['settings']);
		$this->assertNotSame($removed->getId(), $data['id']);
		$this->assertSame(['nodeRelId' => $this->rel(62)], $data['source']);
		$this->assertSame($other->getId(), $widgets[$this->otherPage][0]['id']);
	}

	public function testSyncWritesAndClearsTheOptionalFields(): void {
		$widget = $this->insert($this->page, 'text', 'Notes', $this->position(0, 0, 6, 2), ['text' => 'A'], null, 'star', 'Before');
		$sync = fn (?string $title, ?string $icon, ?string $description, array $settings) => $this->sync($this->page, [
			['id' => $widget->getId(), 'type' => 'text', 'title' => $title, 'icon' => $icon, 'description' => $description, 'position' => $this->position(0, 0, 6, 2), 'settings' => $settings, 'nodeRelId' => null],
		]);
		$read = fn (): array => array_map(static fn (array $widget): array => [$widget['title'], $widget['icon'], $widget['description'], json_encode($widget['settings'])], $this->service->findByPageIds([$this->page])[$this->page]);

		$sync('Tasks', 'home', 'After', ['text' => 'B']);
		$this->assertSame([['Tasks', 'home', 'After', '{"text":"B"}']], $read());

		$sync(null, null, null, []);
		$this->assertSame([[null, null, null, '{}']], $read());
	}

	public function testAFailedSyncChangesNothing(): void {
		$kept = $this->insert($this->page, 'text', null, $this->position(0, 0, 6, 2), ['text' => 'A'], null);

		try {
			$this->sync($this->page, [
				['id' => null, 'type' => 'text', 'title' => null, 'position' => $this->position(0, 0, 6, 2), 'settings' => ['text' => NAN], 'nodeRelId' => null],
			]);
			$this->fail('Settings that are no JSON were saved.');
		} catch (\JsonException) {
		}

		$this->assertSame([$kept->getId()], array_column($this->service->findByPageIds([$this->page])[$this->page], 'id'));
	}

	public function testSyncPutsWidgetsInTabsAndTakesThemOutAgain(): void {
		$tabs = $this->insert($this->page, 'tabs', null, $this->position(0, 0, 12, 8), ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]], null);

		$this->sync($this->page, [
			['id' => null, 'type' => 'text', 'title' => null, 'position' => $this->position(0, 0, 6, 2), 'settings' => ['text' => 'A'], 'nodeRelId' => null, 'parentIndex' => 1, 'parentTab' => 'closed'],
			['id' => $tabs->getId(), 'type' => 'tabs', 'title' => null, 'position' => $this->position(0, 0, 12, 8), 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]], 'nodeRelId' => null],
		]);
		$widgets = $this->service->findByPageIds([$this->page])[$this->page];
		$inTab = array_values(array_filter($widgets, static fn (array $widget): bool => $widget['type'] === 'text'))[0];
		$this->assertSame([$tabs->getId(), 'closed'], [$inTab['parentId'], $inTab['parentTab']]);

		$this->sync($this->page, [
			['id' => $inTab['id'], 'type' => 'text', 'title' => null, 'position' => $this->position(0, 9, 6, 2), 'settings' => ['text' => 'A'], 'nodeRelId' => null],
		]);
		$widgets = $this->service->findByPageIds([$this->page])[$this->page];
		$this->assertSame([[$inTab['id'], null, null]], array_map(static fn (array $widget): array => [$widget['id'], $widget['parentId'], $widget['parentTab']], $widgets));
	}

	public function testAWidgetInATabThatIsNotThereIsRefusedBeforeAnyWrite(): void {
		$widget = new WidgetInput(null, 'text', null, null, null, 0, 0, 6, 2, ['text' => 'A'], null, 5, 'open');
		try {
			$this->service->insertAll($this->page, [$widget]);
			$this->fail('A widget naming a tabs widget past the list was saved.');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('Widget 0 must sit in a tabs widget', $e->getMessage());
		}

		$this->assertSame([], $this->service->findByPageIds([$this->page])[$this->page] ?? []);
	}

	public function testSyncRejectsTheIdOfAWidgetOnAnotherPage(): void {
		$own = $this->insert($this->page, 'text', null, $this->position(0, 0, 6, 2), ['text' => 'Own'], null);
		$other = $this->insert($this->otherPage, 'text', null, $this->position(0, 0, 6, 2), ['text' => 'Other'], null);

		try {
			$this->sync($this->page, [
				['id' => $other->getId(), 'type' => 'text', 'title' => null, 'position' => $this->position(0, 0, 6, 2), 'settings' => ['text' => 'Moved'], 'nodeRelId' => null],
			]);
			$this->fail('A widget of another page was accepted.');
		} catch (\InvalidArgumentException) {
		}

		$this->assertSame([$own->getId()], array_column($this->service->findByPageIds([$this->page])[$this->page], 'id'));
		$this->assertSame(['text' => 'Other'], (array)$this->service->findByPageIds([$this->otherPage])[$this->otherPage][0]['settings']);
	}

	/**
	 * @return array{gridX: int, gridY: int, gridWidth: int, gridHeight: int}
	 */
	private function position(int $x, int $y, int $width, int $height): array {
		return ['gridX' => $x, 'gridY' => $y, 'gridWidth' => $width, 'gridHeight' => $height];
	}
}
