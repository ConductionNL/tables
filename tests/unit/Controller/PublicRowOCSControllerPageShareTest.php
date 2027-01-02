<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\PublicRowOCSController;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;

/**
 * The link share of a form page allows submitting through its own route only: the
 * row routes of table and view shares answer 404 for its token, and touch no row.
 */
class PublicRowOCSControllerPageShareTest extends TestCase {
	private const TOKEN = 'abcdefgh12345678';

	private PublicRowOCSController $controller;

	protected function setUp(): void {
		$share = new Share();
		$share->setNodeType('page');
		$share->setNodeId(12);
		$share->setPermissionRead(true);
		$share->setPermissionCreate(true);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(true);

		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$rowService = $this->createMock(RowService::class);
		// a method that is renamed or removed makes the mock refuse to configure it
		foreach (['findAllByTable', 'findAllByView', 'create', 'updateSet', 'delete', 'formatRowsForPublicShare'] as $method) {
			$rowService->expects($this->never())->method($method);
		}
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$reflection = new ReflectionClass(PublicRowOCSController::class);
		$this->controller = $reflection->newInstanceWithoutConstructor();
		$properties = [
			'shareService' => $shareService,
			'rowService' => $rowService,
			'row2Mapper' => $this->createMock(Row2Mapper::class),
			'logger' => $this->createMock(LoggerInterface::class),
			'n' => $l10n,
		];
		foreach ($properties as $name => $value) {
			$property = $reflection->getProperty($name);
			$property->setValue($this->controller, $value);
		}
	}

	public function testReadingRowsIsNotFound(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->getRows(self::TOKEN, null, null)->getStatus());
	}

	public function testCreatingARowIsNotFound(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->createRow(self::TOKEN, ['5' => 'Ann'])->getStatus());
	}

	public function testUpdatingARowIsNotFound(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->updateRow(self::TOKEN, 3, ['5' => 'Ann'])->getStatus());
	}

	public function testDeletingARowIsNotFound(): void {
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->deleteRow(self::TOKEN, 3)->getStatus());
	}
}
