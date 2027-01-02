<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\WidgetColumnGuard;
use OCA\Tables\Service\WidgetService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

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
		$this->service = new WidgetService(
			new WidgetMapper($this->connectionAdapter),
			new ApplicationNodeRelationMapper($this->connectionAdapter),
			$this->connectionAdapter,
			$this->createMock(WidgetColumnGuard::class),
		);
		$this->removeFixtures();
		$this->page = $this->insertRow('tables_applications_page', ['context_id' => self::CONTEXT, 'page_type' => 'grid', 'slug' => 'one']);
		$this->otherPage = $this->insertRow('tables_applications_page', ['context_id' => self::CONTEXT, 'page_type' => 'grid', 'slug' => 'two']);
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
			->from('tables_applications_page')
			->where($qb->expr()->in('context_id', $qb->createNamedParameter([self::CONTEXT, self::OTHER_CONTEXT], IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$pageIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		$this->service->deleteByPageIds($pageIds);
		foreach (['tables_applications_page', 'tables_applications_rel_application_node'] as $table) {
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
		return $this->relations[$number] ??= $this->insertRow('tables_applications_rel_application_node', ['context_id' => self::CONTEXT, 'node_id' => $number, 'node_type' => 0, 'permissions' => 1, 'slug' => 'table_' . $number]);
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

	public function testASourceOfAnotherApplicationIsRefusedOnInsertAndSync(): void {
		$foreign = $this->insertRow('tables_applications_rel_application_node', ['context_id' => self::OTHER_CONTEXT, 'node_id' => 1, 'node_type' => 0, 'permissions' => 1, 'slug' => 'table_1']);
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

	public function testAWidgetRefusedByTheColumnGuardIsNeitherInsertedNorSynced(): void {
		$stored = $this->insert($this->page, 'data', 'Tasks', $this->position(0, 0, 6, 5), [], $this->rel(1));
		$before = $this->service->findByPageIds([$this->page, $this->otherPage]);
		$guard = $this->createMock(WidgetColumnGuard::class);
		$guard->expects($this->exactly(2))->method('assertColumnsOfSources')->willThrowException(new BadRequestError('A column of another source'));
		$guarded = new WidgetService(new WidgetMapper($this->connectionAdapter), new ApplicationNodeRelationMapper($this->connectionAdapter), $this->connectionAdapter, $guard);
		$input = static fn (?int $id, int $nodeRelId): WidgetInput => new WidgetInput($id, 'data', 'Changed', null, null, 0, 0, 12, 5, ['columns' => [999]], $nodeRelId);

		foreach ([
			'a sync' => fn () => $guarded->syncPage($this->page, [$input($stored->getId(), $this->rel(1))]),
			'an insert' => fn () => $guarded->insertAll($this->otherPage, [$input(null, $this->rel(1))]),
		] as $call => $save) {
			try {
				$save();
				$this->fail($call . ' stored a widget the column guard refused');
			} catch (BadRequestError) {
			}
		}

		$this->assertEquals($before, $this->service->findByPageIds([$this->page, $this->otherPage]));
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
				'groups' => null,
				'style' => null,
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
				'groups' => null,
				'style' => null,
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

	public function testAReimportKeepsTheIdGroupsAndStyleOfAnUnchangedWidgetAndSetsTheGroupsItGives(): void {
		$kept = $this->insert($this->page, 'text', 'Salaries', $this->position(0, 0, 6, 2), ['text' => 'Bands'], null);
		$this->service->setGroups($this->page, $kept->getId(), ['hr']);
		$stored = (new WidgetMapper($this->connectionAdapter))->findById($kept->getId());
		$stored->setStyle('{"background":"warning","border":null}');
		(new WidgetMapper($this->connectionAdapter))->update($stored);
		$changed = $this->insert($this->page, 'text', 'Notes', $this->position(6, 0, 6, 2), ['text' => 'Old'], null);
		$this->service->setGroups($this->page, $changed->getId(), ['hr']);

		$inputs = $this->service->keepUnchangedWidgets($this->page, [
			new WidgetInput(null, 'text', 'Salaries', null, null, 0, 0, 6, 2, ['text' => 'Bands'], null, hasStyle: false),
			new WidgetInput(null, 'text', 'Notes', null, null, 6, 0, 6, 2, ['text' => 'New'], null, groups: ['board'], hasGroups: true),
			new WidgetInput(null, 'text', 'Fresh', null, null, 0, 2, 6, 2, ['text' => ''], null, groups: [], hasGroups: true),
		]);
		$widgets = $this->service->syncPage($this->page, $inputs);

		$this->assertSame($kept->getId(), $widgets[0]['id']);
		$this->assertSame(['hr'], $widgets[0]['groups']);
		$this->assertSame(['background' => 'warning', 'border' => null], $widgets[0]['style']);
		$this->assertNotSame($changed->getId(), $widgets[1]['id']);
		$this->assertSame(['board'], $widgets[1]['groups']);
		$this->assertSame([], $widgets[2]['groups']);
	}

	public function testADeletedGroupIsFoundByItsExactNameAndAWidgetWithoutGroupsLeftStaysHidden(): void {
		$groupsOf = [];
		foreach ([['Bücher/2026'], ['Bücher/2026', 'a_b'], ['aXb'], ['he said "x"', '100%'], ['1005']] as $number => $groups) {
			$widget = $this->insert($this->page, 'text', 'Widget ' . $number, $this->position(0, $number, 3, 2), ['text' => ''], null);
			$this->service->setGroups($this->page, $widget->getId(), $groups);
			$groupsOf[$widget->getId()] = $groups;
		}
		$ids = array_keys($groupsOf);
		$mapper = new WidgetMapper($this->connectionAdapter);
		$found = static fn (string $groupId): array => array_map(static fn (Widget $widget): int => $widget->getId(), $mapper->findLimitedToGroup($groupId));

		$this->assertSame([$ids[0], $ids[1]], $found('Bücher/2026'));
		$this->assertSame([$ids[1]], $found('a_b'));
		$this->assertSame([$ids[3]], $found('he said "x"'));
		$this->assertSame([$ids[3]], $found('100%'));

		$this->service->removeGroup('Bücher/2026');
		$this->service->removeGroup('100%');

		$groups = array_map(static fn (Widget $widget): ?array => $widget->getGroupsList(), array_combine($ids, array_map(static fn (int $id): Widget => $mapper->findById($id), $ids)));
		$this->assertSame([$ids[0] => [], $ids[1] => ['a_b'], $ids[2] => ['aXb'], $ids[3] => ['he said "x"'], $ids[4] => ['1005']], $groups);
	}

	/**
	 * @return array{gridX: int, gridY: int, gridWidth: int, gridHeight: int}
	 */
	private function position(int $x, int $y, int $width, int $height): array {
		return ['gridX' => $x, 'gridY' => $y, 'gridWidth' => $width, 'gridHeight' => $height];
	}
}
