<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\TableSchemaController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\TableSchemaService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TableSchemaControllerTest extends TestCase {
	public function testASchemaWhoseRelationMayNotConstrainItsTargetIsRefusedNamingTheColumn(): void {
		$message = 'The relation column "Owner" may only cascade or restrict when its targets are deleted if you may delete rows in its target.';
		$schemaService = $this->createMock(TableSchemaService::class);
		$schemaService->method('importAsNewTable')->willThrowException(new BadRequestError($message, 0, null, $message));
		$controller = new TableSchemaController($this->createMock(IRequest::class), $this->createMock(LoggerInterface::class), $this->createMock(IL10N::class), 'alice', $schemaService);

		$response = $controller->importAsNewTable(['type' => 'object', 'properties' => []]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertStringContainsString('"Owner"', $response->getData()['message']);
	}
}
