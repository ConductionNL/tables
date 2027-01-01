<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Migration\RepairFormLeftovers;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\Migration\IOutput;

/**
 * Repairing forms that name deleted columns, against the database.
 */
class RepairFormLeftoversTest extends DatabaseTestCase {
	private const CONTEXT = 990401;

	private PageMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->connectionAdapter->beginTransaction();
		$this->mapper = new PageMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testDeletedColumnsAreTakenOutAndEmptyStepsAndFormsGo(): void {
		$tableId = $this->createTestTable()['id'];
		$kept = $this->createTestColumn($tableId)['id'];
		$alsoKept = $this->createTestColumn($tableId)['id'];
		$gone = max($kept, $alsoKept) + 1000;

		$intact = $this->insertForm('intact', ['steps' => [['title' => 'All', 'columns' => [$kept, $alsoKept]]]]);
		$partly = $this->insertForm('partly', ['steps' => [['title' => 'One', 'columns' => [$gone, $kept]], ['title' => 'Two', 'columns' => [$gone + 1]]]]);
		$empty = $this->insertForm('empty', ['steps' => [['title' => 'One', 'columns' => [$gone]]]]);
		$unreadable = $this->insertForm('unreadable', ['steps' => [['title' => 'One', 'columns' => [$kept]]]]);
		$this->storeRawForm($unreadable, '{"steps":[]}');

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(false);
		$appConfig->expects($this->once())->method('setValueBool')->with('tables', RepairFormLeftovers::DONE_KEY, true);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('3 forms named columns that no longer exist and were repaired.');

		(new RepairFormLeftovers($this->connectionAdapter, $appConfig))->run($output);

		$this->assertSame([['title' => 'All', 'columns' => [$kept, $alsoKept]]], $this->steps($intact));
		$this->assertSame([['title' => 'One', 'columns' => [$kept]]], $this->steps($partly));
		$this->assertNull($this->steps($empty));
		$this->assertNull($this->steps($unreadable));
	}

	public function testTheRepairRunsOnlyOnce(): void {
		$page = $this->insertForm('leftover', ['steps' => [['title' => 'One', 'columns' => [987654]]]]);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturn(true);
		$appConfig->expects($this->never())->method('setValueBool');

		(new RepairFormLeftovers($this->connectionAdapter, $appConfig))->run($this->createMock(IOutput::class));

		$this->assertSame([['title' => 'One', 'columns' => [987654]]], $this->steps($page));
	}

	private function insertForm(string $slug, array $form): int {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_FORM);
		$page->setSlug($slug);
		$page->setTitle(ucfirst($slug));
		$page->setFormConfig(FormConfig::createFromInputArray($form)->toJson());
		return $this->mapper->insert($page)->getId();
	}

	private function storeRawForm(int $pageId, string $json): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->update('tables_contexts_page')
			->set('form_config', $qb->createNamedParameter($json))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * @return ?list<array{title: ?string, columns: list<int>}>
	 */
	private function steps(int $pageId): ?array {
		$form = $this->mapper->findById($pageId)->getFormConfig();
		return $form === null ? null : json_decode($form, true)['steps'];
	}
}
