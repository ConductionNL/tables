<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Api\V1Api;
use OCA\Tables\Controller\Api1Controller;
use OCA\Tables\Controller\ShareController;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\ImportService;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Share\IManager as ShareManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every route that creates a share answers 400 with the message when the receiver does not exist.
 */
class ShareCreateUnknownReceiverTest extends TestCase {
	private const MESSAGE = 'There is no account "nobody" to share with.';

	private ShareService $shareService;

	protected function setUp(): void {
		parent::setUp();
		$this->shareService = $this->createMock(ShareService::class);
		$this->shareService->method('create')->willThrowException(new BadRequestError(self::MESSAGE));
	}

	private function api1(): Api1Controller {
		return new Api1Controller(
			$this->createMock(IRequest::class),
			$this->createMock(TableService::class),
			$this->shareService,
			$this->createMock(ColumnService::class),
			$this->createMock(RowService::class),
			$this->createMock(ImportService::class),
			$this->createMock(ViewService::class),
			$this->createMock(RelationService::class),
			$this->createMock(ViewMapper::class),
			$this->createMock(V1Api::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'alice',
			$this->createMock(FederationService::class),
		);
	}

	public function testTheApi1ShareRouteAnswersBadRequest(): void {
		$response = $this->api1()->createShare(3, 'table', 'nobody', 'user', true);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => self::MESSAGE], $response->getData());
	}

	public function testTheApi1TableShareRouteAnswersBadRequest(): void {
		$response = $this->api1()->createTableShare(3, 'nobody', 'user', true, false, false, false, false);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => self::MESSAGE], $response->getData());
	}

	public function testTheFrontendShareRouteAnswersBadRequest(): void {
		$controller = new ShareController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->shareService,
			$this->createMock(ShareManager::class),
			'alice',
		);

		$response = $controller->create(3, 'table', 'nobody', 'user', true);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame(['message' => self::MESSAGE], $response->getData());
	}
}
