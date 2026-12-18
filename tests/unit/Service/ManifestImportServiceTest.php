<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ManifestImportServiceTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ManifestService&MockObject $manifestService;
	private ManifestImportService $service;
	/** @var array<string, mixed> */
	private array $example;

	protected function setUp(): void {
		$this->example = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$this->manifestService->method('export')->willReturn($this->example);
		$this->service = new ManifestImportService($this->manifestService, new ManifestValidator());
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
		$manifestService->method('export')->willThrowException(new PermissionError('no'));

		$this->expectException(PermissionError::class);
		(new ManifestImportService($manifestService, new ManifestValidator()))->preview(1, $this->example, 'reader');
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
