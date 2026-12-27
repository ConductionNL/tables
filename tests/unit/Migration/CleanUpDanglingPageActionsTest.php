<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Migration\CleanUpDanglingPageActions;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Migration\IOutput;

/**
 * Removing page and widget actions whose targets are gone, against the database.
 */
class CleanUpDanglingPageActionsTest extends DatabaseTestCase {
	private CleanUpDanglingPageActions $step;
	private PageMapper $pageMapper;
	private WidgetMapper $widgetMapper;

	protected function setUp(): void {
		parent::setUp();
		// the step repairs every action it finds; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
		$this->pageMapper = new PageMapper($this->connectionAdapter);
		$this->widgetMapper = new WidgetMapper($this->connectionAdapter);
		$this->step = new CleanUpDanglingPageActions($this->connectionAdapter, $this->pageMapper, $this->widgetMapper);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testActionsToGoneTargetsAreRemovedAndASecondRunChangesNothing(): void {
		$contextId = $this->insert('tables_contexts_context', ['name' => 'Desk', 'icon' => 'apps', 'description' => '', 'owner_id' => 'alice', 'owner_type' => 0]);
		$nodeRelId = $this->insert('tables_contexts_rel_context_node', ['context_id' => $contextId, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1]);
		$columnId = $this->insert('tables_columns', ['table_id' => 11, 'title' => 'Status', 'created_by' => 'alice', 'created_at' => '2026-12-27 12:00:00', 'last_edit_by' => 'alice', 'last_edit_at' => '2026-12-27 12:00:00', 'type' => 'text', 'subtype' => 'line', 'number_prefix' => '', 'number_suffix' => '', 'mandatory' => 0]);
		$goneColumnId = $columnId + 1000;
		$home = $this->insert('tables_contexts_page', ['context_id' => $contextId, 'page_type' => 'grid', 'slug' => 'home', 'actions' => json_encode([
			['id' => 'report', 'label' => 'Report', 'icon' => null, 'kind' => 'open_page', 'settings' => ['page' => 'report']],
			['id' => 'home', 'label' => 'Home', 'icon' => null, 'kind' => 'open_page', 'settings' => ['page' => 'home']],
			['id' => 'done', 'label' => 'Done', 'icon' => null, 'kind' => 'set_value', 'settings' => ['nodeRelId' => $nodeRelId, 'columnId' => $goneColumnId, 'value' => 'done']],
		])]);
		$widget = $this->insert('tables_contexts_widget', ['page_id' => $home, 'type' => 'text', 'grid_x' => 0, 'grid_y' => 0, 'grid_width' => 6, 'grid_height' => 2, 'settings' => '{}', 'actions' => json_encode([
			['id' => 'add', 'label' => 'Add', 'icon' => null, 'kind' => 'create_row', 'settings' => ['nodeRelId' => $nodeRelId, 'values' => [['columnId' => $columnId, 'value' => 'a'], ['columnId' => $goneColumnId, 'value' => 'b']], 'page' => 'report']],
			['id' => 'elsewhere', 'label' => 'Elsewhere', 'icon' => null, 'kind' => 'set_value', 'settings' => ['nodeRelId' => $nodeRelId + 1000, 'columnId' => $columnId, 'value' => 'x']],
		])]);

		$this->step->run($this->createMock(IOutput::class));

		$this->assertSame(['home'], array_column($this->pageMapper->findById($home)->getActionsList(), 'id'));
		$widgetActions = $this->widgetMapper->findById($widget)->getActionsList();
		$this->assertSame(['add'], array_column($widgetActions, 'id'));
		$this->assertSame([['columnId' => $columnId, 'value' => 'a']], $widgetActions[0]['settings']['values']);
		$this->assertNull($widgetActions[0]['settings']['page']);

		$this->step->run($this->createMock(IOutput::class));
		$this->assertSame($widgetActions, $this->widgetMapper->findById($widget)->getActionsList());
	}

	/**
	 * @param array<string, int|string> $values
	 */
	private function insert(string $table, array $values): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert($table)
			->values(array_map(static fn (int|string $value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $qb->getLastInsertId();
	}
}
