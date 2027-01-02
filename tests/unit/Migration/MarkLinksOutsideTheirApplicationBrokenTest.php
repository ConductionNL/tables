<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\ApplicationTables;
use OCA\Tables\Migration\MarkLinksOutsideTheirApplicationBroken;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\Migration\IOutput;

class MarkLinksOutsideTheirApplicationBrokenTest extends DatabaseTestCase {
	private MarkLinksOutsideTheirApplicationBroken $step;
	private bool $done = false;

	protected function setUp(): void {
		parent::setUp();
		// the step repairs every widget it finds; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(fn (): bool => $this->done);
		$appConfig->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value): bool {
			$this->done = $value;
			return true;
		});
		$this->step = new MarkLinksOutsideTheirApplicationBroken($this->connectionAdapter, $appConfig);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testLinksOutsideTheApplicationAreMarkedBrokenAndTheRestIsKept(): void {
		$contextId = $this->insert('context', ['name' => 'Intake portal', 'slug' => 'intake_portal', 'icon' => 'apps', 'description' => '', 'owner_id' => 'alice', 'owner_type' => 0]);
		$otherId = $this->insert('context', ['name' => 'Other', 'slug' => 'other', 'icon' => 'apps', 'description' => '', 'owner_id' => 'alice', 'owner_type' => 0]);
		$this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1, 'slug' => 'table_11']);
		$this->insert('rel_context_node', ['context_id' => $contextId, 'node_type' => 1, 'node_id' => 12, 'permissions' => 1, 'slug' => 'view_12']);
		$this->insert('rel_context_node', ['context_id' => $otherId, 'node_type' => 0, 'node_id' => 21, 'permissions' => 1, 'slug' => 'table_21']);
		$pageId = $this->insert('page', ['context_id' => $contextId, 'page_type' => 'grid', 'slug' => 'requests', 'title' => 'Requests', 'version' => 0]);
		$this->insert('page', ['context_id' => $otherId, 'page_type' => 'grid', 'slug' => 'elsewhere', 'title' => 'Elsewhere', 'version' => 0]);

		$kept = [
			$this->link($pageId, ['kind' => 'page', 'target' => 'requests']),
			$this->link($pageId, ['kind' => 'table', 'target' => 11]),
			$this->link($pageId, ['kind' => 'view', 'target' => '12']),
			$this->link($pageId, ['kind' => 'url', 'target' => 'https://example.org']),
		];
		$broken = [
			$this->link($pageId, ['kind' => 'page', 'target' => 'elsewhere']),
			$this->link($pageId, ['kind' => 'table', 'target' => 21]),
			$this->link($pageId, ['kind' => 'view', 'target' => 11]),
		];

		$list = $this->insert('widget', [
			'page_id' => $pageId, 'type' => 'links', 'grid_x' => 0, 'grid_y' => 0, 'grid_width' => 4, 'grid_height' => 4,
			'settings' => json_encode(['heading' => '', 'items' => [
				['label' => 'Ours', 'link' => ['kind' => 'table', 'target' => '11']],
				['label' => 'Theirs', 'link' => ['kind' => 'table', 'target' => '21']],
			]], JSON_THROW_ON_ERROR),
		]);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('4 widgets had a link outside their application marked as broken.');
		$this->step->run($output);

		$this->assertSame(
			[['kind' => 'table', 'target' => '11'], ['kind' => 'table', 'target' => '21', 'broken' => true]],
			array_column($this->settingsOf($list)['items'], 'link'),
			'a links widget marks only the item outside',
		);

		foreach ($kept as $id) {
			$this->assertNotSame([], $this->linkOf($id), 'widget ' . $id . ' keeps its link');
		}
		foreach ($kept as $id) {
			$this->assertArrayNotHasKey('broken', $this->linkOf($id), 'widget ' . $id . ' keeps its link whole');
		}
		foreach ($broken as $id) {
			$this->assertTrue($this->linkOf($id)['broken'] ?? false, 'widget ' . $id . ' has its link marked as broken');
		}

		$later = $this->link($pageId, ['kind' => 'page', 'target' => 'elsewhere']);
		$again = $this->createMock(IOutput::class);
		$again->expects($this->never())->method('info');
		$this->step->run($again);
		$this->assertArrayNotHasKey('broken', $this->linkOf($later), 'an upgrade after the first run scans no widget');
	}

	/**
	 * @param array<string, int|string> $link
	 */
	private function link(int $pageId, array $link): int {
		return $this->insert('widget', [
			'page_id' => $pageId, 'type' => 'link', 'grid_x' => 0, 'grid_y' => 0, 'grid_width' => 6, 'grid_height' => 1,
			'settings' => json_encode(['label' => 'Go', 'link' => $link], JSON_THROW_ON_ERROR),
		]);
	}

	private function linkOf(int $widgetId): mixed {
		return $this->settingsOf($widgetId)['link'] ?? null;
	}

	private function settingsOf(int $widgetId): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('settings')
			->from(ApplicationTables::WIDGET)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($widgetId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$settings = json_decode((string)$result->fetchOne(), true);
		$result->closeCursor();
		return is_array($settings) ? $settings : [];
	}

	/**
	 * @param array<string, int|string> $values
	 */
	private function insert(string $table, array $values): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert(ApplicationTables::RENAMED_FROM['tables_contexts_' . $table])
			->values(array_map(static fn (int|string $value) => $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR), $values))
			->executeStatement();
		return $qb->getLastInsertId();
	}
}
