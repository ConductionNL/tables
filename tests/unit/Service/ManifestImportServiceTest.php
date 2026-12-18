<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\View;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ManifestImportServiceTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ManifestService&MockObject $manifestService;
	private ManifestImportService $service;
	private TableService&MockObject $tableService;
	private ColumnService&MockObject $columnService;
	private ContextService&MockObject $contextService;
	private IDBConnection&MockObject $db;
	private ViewService&MockObject $viewService;
	private const IDS = ['tables' => ['projects' => 100, 'clients-contacts' => 101], 'columns' => ['projects' => ['name' => 1000, 'client' => 1001, 'budget' => 1002], 'clients-contacts' => ['company' => 1100]], 'views' => ['projects' => ['open_projects' => 200]]];
	/** @var array<string, mixed> */
	private array $example;

	protected function setUp(): void {
		$this->example = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$this->manifestService->method('exportWithIds')->willReturn(['manifest' => $this->example, 'ids' => self::IDS]);
		$this->tableService = $this->createMock(TableService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->contextService = $this->createMock(ContextService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->service = new ManifestImportService($this->manifestService, new ManifestValidator(), $this->tableService, $this->columnService, $this->contextService, $this->db, $this->viewService);
	}

	public function testImportingTheSameManifestKeepsEverything(): void {
		$plan = $this->service->preview(1, $this->example, 'alice');

		$actions = self::actions($plan);
		$this->assertSame([ManifestImportService::KEEP], array_values(array_unique($actions)));
		$this->assertSame([], $plan['relations']);
	}

	public function testPlanListsCreateChangeAbsentAndRefuse(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$incoming['tables'][0]['columns'][2]['type'] = 'text';
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'deadline', 'title' => 'Deadline', 'type' => 'datetime', 'subtype' => 'date', 'mandatory' => false, 'description' => '', 'settings' => []];
		unset($incoming['tables'][0]['columns'][0]);
		$incoming['tables'][0]['columns'] = array_values($incoming['tables'][0]['columns']);
		$incoming['tables'][] = ['slug' => 'invoices', 'title' => 'Invoices', 'emoji' => null, 'description' => '', 'views' => [], 'columns' => [
			['technicalName' => 'supplier', 'title' => 'Supplier', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'suppliers'], 'labelColumn' => null]],
		]];
		$incoming['pages'][1]['title'] = 'Client overview';
		$incoming['menu'][] = ['parent' => null, 'title' => 'Invoices', 'icon' => null, 'description' => null, 'target' => ['table' => 'invoices']];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$projects = $plan['tables'][0];
		$this->assertSame(['projects', ManifestImportService::CHANGE, ['title']], [$projects['slug'], $projects['action'], $projects['changed']]);
		$columns = array_column($projects['columns'], 'action', 'technicalName');
		$this->assertSame(['client' => 'keep', 'budget' => 'refuse', 'deadline' => 'create', 'name' => 'absent'], $columns);
		$this->assertSame('type number cannot become text', $projects['columns'][1]['reason']);
		$this->assertSame(['invoices', 'create'], [$plan['tables'][1]['slug'], $plan['tables'][1]['action']]);
		$this->assertSame(['slug' => 'client_report', 'action' => 'change', 'changed' => ['title']], $plan['pages'][1]);
		$this->assertSame(['target' => ['table' => 'invoices'], 'action' => 'create', 'changed' => []], $plan['menu'][4]);
		$this->assertSame([['table' => 'invoices', 'column' => 'supplier', 'target' => 'suppliers']], $plan['relations']);
	}

	public function testATableOwnedBySomeoneElseIsRefused(): void {
		$incoming = $this->example;
		$incoming['tables'][] = ['slug' => 'clients-contacts', 'title' => 'Clients', 'emoji' => null, 'description' => '', 'columns' => [], 'views' => []];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame(['slug' => 'clients-contacts', 'action' => 'refuse', 'reason' => 'owned by someone else'], $plan['tables'][1]);
	}

	public function testAnInvalidManifestIsABadRequest(): void {
		$incoming = $this->example;
		$incoming['formatVersion'] = 2;

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('/formatVersion: must be 1');
		$this->service->preview(1, $incoming, 'alice');
	}

	public function testAReaderCannotPreview(): void {
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willThrowException(new PermissionError('no'));
		$service = new ManifestImportService($manifestService, new ManifestValidator(), $this->tableService, $this->columnService, $this->contextService, $this->db, $this->viewService);
		$this->tableService->expects($this->never())->method('create');

		foreach (['preview', 'import'] as $method) {
			try {
				$service->$method(1, $this->example, 'reader');
				$this->fail($method . ' did not refuse a reader');
			} catch (PermissionError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testImportCreatesAndUpdatesInOneTransactionKeepingIds(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$incoming['tables'][0]['columns'][0]['title'] = 'Project name';
		$incoming['tables'][] = ['slug' => 'invoices', 'title' => 'Invoices', 'emoji' => null, 'description' => '', 'views' => [], 'columns' => [
			['technicalName' => 'amount', 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'mandatory' => true, 'description' => '', 'settings' => ['numberDecimals' => 2]],
			['technicalName' => 'project', 'title' => 'Project', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'projects'], 'labelColumn' => 'name']],
		]];
		$incoming['nodes'][] = ['type' => 'table', 'table' => 'invoices', 'permissions' => 15];
		$incoming['tables'][0]['views'][0]['title'] = 'Running projects';
		$incoming['tables'][1]['views'][] = ['technicalName' => 'large', 'title' => 'Large', 'emoji' => null, 'description' => '', 'columns' => ['amount', 'project', 'meta:-1'], 'filter' => [[['column' => 'amount', 'operator' => 'is-greater-than', 'value' => 1000], ['column' => 'gone', 'operator' => 'is-empty', 'value' => '']]], 'sort' => [['column' => 'amount', 'mode' => 'DESC']]];
		$created = new Table();
		$created->setId(300);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->tableService->expects($this->once())->method('create')->with('Invoices', 'custom', null, '', 'alice')->willReturn($created);
		$this->tableService->expects($this->once())->method('update')->with(100, 'All projects', null, '', null, 'alice');
		$this->contextService->expects($this->once())->method('addNodeToContextAndStartpage')->with(1, 300, Application::NODE_TYPE_TABLE, 15, 100, 'alice');
		$this->columnService->expects($this->once())->method('update')->with(1000, 'alice', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Project name' && $dto->getTechnicalName() === 'name'));
		$createdColumns = [];
		$this->columnService->expects($this->exactly(2))->method('create')->willReturnCallback(function (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto) use (&$createdColumns) {
			$createdColumns[] = [$tableId, $dto->getTechnicalName(), $dto->getCustomSettings()];
			$column = new \OCA\Tables\Db\Column();
			$column->setId(3000 + count($createdColumns));
			return $column;
		});
		$this->tableService->method('find')->with(300)->willReturn($created);
		$newView = new View();
		$newView->setId(400);
		$this->viewService->expects($this->once())->method('create')->with('Large', null, $created, 'alice', 'large')->willReturn($newView);
		$updates = [];
		$this->viewService->expects($this->exactly(2))->method('update')->willReturnCallback(function (int $id, ViewUpdateInput $input) use (&$updates) {
			$updates[$id] = $input;
			return new View();
		});

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame([[300, 'amount', null], [300, 'project', '{"relationType":"table","targetId":100,"labelColumn":1000}']], $createdColumns);
		$this->assertSame(['projects' => 100, 'clients-contacts' => 101, 'invoices' => 300], $result['tables']);
		$this->assertSame([200, 400], array_keys($updates));
		$this->assertSame('Running projects', self::details($updates[200])['title']);
		$large = self::details($updates[400]);
		$this->assertSame([3001, 3002, -1], array_column($large['columns'], 'columnId'));
		$this->assertSame([[['columnId' => 3001, 'operator' => 'is-greater-than', 'value' => 1000]]], $large['filter']);
		$this->assertSame([['columnId' => 3001, 'mode' => 'DESC']], $large['sort']);
	}

	public function testAFailedImportRollsBack(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$this->tableService->method('update')->willThrowException(new \RuntimeException('disk full'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->service->import(1, $incoming, 'alice');
	}

	public function testARefusedPlanIsNotApplied(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][2]['type'] = 'text';
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('projects.budget: type number cannot become text');
		$this->service->import(1, $incoming, 'alice');
	}

	/**
	 * @return array<string, mixed> what a view update sets, by parameter name
	 */
	private static function details(ViewUpdateInput $input): array {
		$details = [];
		foreach ($input->updateDetail() as $key => $value) {
			$details[$key->value] = $value instanceof \JsonSerializable ? $value->jsonSerialize() : (is_object($value) ? (string)$value : $value);
		}
		return $details;
	}

	/**
	 * @return list<string>
	 */
	private static function actions(array $plan): array {
		$actions = [];
		foreach ($plan['tables'] as $table) {
			$actions[] = $table['action'];
			array_push($actions, ...array_column($table['columns'], 'action'), ...array_column($table['views'], 'action'));
		}
		array_push($actions, ...array_column($plan['pages'], 'action'), ...array_column($plan['menu'], 'action'));
		return $actions;
	}
}
