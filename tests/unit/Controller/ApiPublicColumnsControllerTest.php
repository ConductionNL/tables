<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ApiPublicColumnsController;
use OCA\Tables\Db\Share;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ApiPublicColumnsControllerTest extends TestCase {
	public function testATokenThatSharesNoTableOrViewIsNotFound(): void {
		$share = new Share();
		$share->setNodeType('page');
		$share->setNodeId(12);
		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$columnService = $this->createMock(ColumnService::class);
		$columnService->expects($this->never())->method('findAllByTable');
		$columnService->expects($this->never())->method('findAllByView');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$controller = new ApiPublicColumnsController($columnService, $shareService, $this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $l10n);

		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->indexByPublicLink('abcdefghijklmnop')->getStatus());
	}
}
