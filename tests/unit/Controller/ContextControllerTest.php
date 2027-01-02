<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ContextController;
use OCA\Tables\Db\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContextControllerTest extends TestCase {
	public function testASchemeImportAnswersWithTheMenuItemsItSkipped(): void {
		$context = new Application();
		$context->setName('Intake');
		$skipped = [['index' => 2, 'title' => 'Elsewhere', 'reason' => 'Its table x is not part of the application.']];
		$contextService = $this->createMock(ApplicationService::class);
		$contextService->method('importScheme')->willReturn(['context' => $context, 'menuSkipped' => $skipped]);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('commit');

		$response = $this->controller($contextService, $db)->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], []);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['Intake', $skipped], [$response->getData()['name'], $response->getData()['menuSkipped']]);
	}

	public function testAFailedSettingsDeleteDuringAnApplicationDeleteAnswersTheUsualError(): void {
		$contextService = $this->createMock(ApplicationService::class);
		$contextService->method('delete')->willThrowException(new InternalError('The settings of application 7 could not be removed'));

		$response = $this->controller($contextService, $this->createMock(IDBConnection::class))->destroy(7);

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData());
	}

	public function testACreateThatSucceededAnswersTheCreatedApplicationWhenTheReadAfterItFails(): void {
		$context = new Application();
		$context->setId(5);
		$context->setName('Intake');
		$contextService = $this->createMock(ApplicationService::class);
		$contextService->expects($this->once())->method('create')->willReturn($context);
		$contextService->method('findById')->willThrowException(new InternalError('The read failed.'));

		$response = $this->controller($contextService, $this->createMock(IDBConnection::class))->create('Intake', 'star');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([5, 'Intake'], [$response->getData()['id'], $response->getData()['name']]);
	}

	public static function refusedImports(): array {
		return [
			'a bad request' => [new BadRequestError('Invalid tables structure provided.'), Http::STATUS_BAD_REQUEST],
			'something not found' => [new NotFoundError('Application 7 does not exist'), Http::STATUS_NOT_FOUND],
			'an internal error' => [new InternalError('The view could not be saved.'), Http::STATUS_INTERNAL_SERVER_ERROR],
		];
	}

	#[DataProvider('refusedImports')]
	public function testARefusedSchemeImportAnswersItsStatusAndRollsBack(\Exception $error, int $status): void {
		$contextService = $this->createMock(ApplicationService::class);
		$contextService->method('importScheme')->willThrowException($error);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('rollBack');
		$db->expects($this->never())->method('commit');

		$response = $this->controller($contextService, $db)->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []]);

		$this->assertSame($status, $response->getStatus());
	}

	public function testASchemeImportThatIsRefusedAnswers400AndRollsBack(): void {
		$contextService = $this->createMock(ApplicationService::class);
		$contextService->method('importScheme')->willThrowException(new BadRequestError('The table to modify is not here.'));
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->once())->method('rollBack');

		$response = $this->controller($contextService, $db)->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('The table to modify is not here.', $response->getData()['message']);
	}

	private function controller(ApplicationService $contextService, IDBConnection $db): ContextController {
		return new ContextController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IL10N::class),
			'user-1',
			$contextService,
			$this->createMock(TableService::class),
			$db,
			$this->createMock(ColumnService::class),
			$this->createMock(ViewService::class),
		);
	}
}
