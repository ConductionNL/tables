<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\PermissionsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ColumnServiceCreatePermissionTest extends TestCase {
	use BuildsColumnService;

	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $mapper;
	private ColumnService $service;

	protected function setUp(): void {
		parent::setUp();

		$table = new Table();
		$table->setId(5);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->with(5)->willReturn($table);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->mapper = $this->createMock(ColumnMapper::class);

		$this->service = $this->buildColumnService([
			'permissionsService' => $this->permissionsService,
			'userId' => 'reader',
			'mapper' => $this->mapper,
			'tableMapper' => $tableMapper,
		]);
	}

	public function testReaderCannotCreateJsonColumn(): void {
		$this->permissionsService->expects($this->once())
			->method('canCreateColumns')
			->willReturn(false);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->service->create('reader', 5, null, new ColumnDto(title: 'Payload', type: 'json'));
	}
}
