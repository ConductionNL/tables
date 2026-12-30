<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApiTablesController;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\TableScheme;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\StructureService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiTablesControllerSchemeTest extends TestCase {
	private TableService&MockObject $tableService;
	private ApiTablesController $controller;

	protected function setUp(): void {
		$this->tableService = $this->createMock(TableService::class);
		$this->controller = new ApiTablesController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->tableService,
			$this->createMock(ColumnService::class),
			$this->createMock(ViewService::class),
			$this->createMock(IL10N::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(StructureService::class),
			'alice',
		);
	}

	public function testTheSchemeIsReadForTheRequestingUser(): void {
		$scheme = new TableScheme('Cases', null, [], [], '', '3.0.0');
		$this->tableService->expects($this->once())
			->method('getScheme')
			->with(7, 'alice')
			->willReturn($scheme);

		$response = $this->controller->showScheme(7);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('Cases', $response->getData()['title']);
	}

	public function testAPermissionErrorAnswers403(): void {
		$this->tableService->method('getScheme')->willThrowException(new PermissionError('can not read views for tableId'));

		$response = $this->controller->showScheme(7);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}

	public function testAnExportedSchemeWithoutEmojiIsImportedAgain(): void {
		$table = new Table();
		$table->setId(12);
		$table->setTitle('Cases');
		$this->tableService->expects($this->once())
			->method('create')
			->with('Cases', 'custom', null, '')
			->willReturn($table);
		$response = $this->controller->createFromScheme('Cases', null, '', [], []);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}
}
