<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Controller\PublicSharePageController;
use OCA\Tables\Db\Share;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\NodeService;
use OCA\Tables\Service\PublicFormService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicSharePageControllerTest extends TestCase {
	public function testAuthFailedLogsCriticalActionWithoutToken(): void {
		$share = new Share();
		$share->setId(12);
		$share->setNodeType('table');
		$share->setNodeId(5);
		$share->setToken('abcdefghijklmnop');

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('token')->willReturn('abcdefghijklmnop');
		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$shareService->method('isPublicShareAccessible')->willReturn(true);
		$auditLogService = $this->createMock(AuditLogServiceInterface::class);

		$controller = new PublicSharePageController(
			'tables',
			$request,
			$this->createMock(ISession::class),
			$this->createMock(IURLGenerator::class),
			$shareService,
			$this->createMock(NodeService::class),
			$this->createMock(IInitialState::class),
			$this->createMock(IEventDispatcher::class),
			$auditLogService,
			$this->createMock(PublicFormService::class),
			$this->createMock(FormatService::class),
		);

		$auditLogService->expects($this->once())
			->method('log')
			->with(Operation::LinkShareAuthenticationFailed, 'Wrong password entered for link share %s of %s %s', [
				'shareId' => 12,
				'nodeType' => 'table',
				'nodeId' => 5,
			]);

		$authFailed = new \ReflectionMethod($controller, 'authFailed');
		$authFailed->invoke($controller);
	}

	public function testAuthFailedDoesNotLogWithoutShare(): void {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('token')->willReturn('abcdefghijklmnop');
		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willThrowException(new NotFoundError());
		$auditLogService = $this->createMock(AuditLogServiceInterface::class);

		$controller = new PublicSharePageController(
			'tables',
			$request,
			$this->createMock(ISession::class),
			$this->createMock(IURLGenerator::class),
			$shareService,
			$this->createMock(NodeService::class),
			$this->createMock(IInitialState::class),
			$this->createMock(IEventDispatcher::class),
			$auditLogService,
			$this->createMock(PublicFormService::class),
			$this->createMock(FormatService::class),
		);

		$auditLogService->expects($this->never())->method('log');

		$authFailed = new \ReflectionMethod($controller, 'authFailed');
		$authFailed->invoke($controller);
	}

	public function testAFormLinkShowsTheFormAndNoTableData(): void {
		$publicFormService = $this->createMock(PublicFormService::class);
		$publicForm = ['title' => 'Ask a question', 'description' => null, 'form' => ['steps' => []], 'columns' => []];
		$publicFormService->method('publicForm')->willReturn($publicForm);
		$nodeService = $this->createMock(NodeService::class);
		$nodeService->expects($this->never())->method('getPublicDataOfNode');
		$initialState = $this->createMock(IInitialState::class);
		$provided = [];
		$initialState->method('provideInitialState')->willReturnCallback(function (string $key, mixed $value) use (&$provided): void {
			$provided[$key] = $value;
		});

		$response = $this->formPageController($publicFormService, $nodeService, $initialState)->showShare();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('page', $provided['nodeType']);
		$this->assertSame($publicForm, $provided['publicForm']);
		$this->assertArrayNotHasKey('nodeData', $provided);
	}

	public static function formRefusals(): array {
		return [
			'public forms off' => [new NotFoundError('Public forms are turned off')],
			'no create right' => [new PermissionError('The link does not allow submitting')],
			'form without a table' => [new BadRequestError('The form has no table')],
		];
	}

	#[DataProvider('formRefusals')]
	public function testAFormLinkThatCannotShowItsFormIsNotFound(\Exception $refusal): void {
		$publicFormService = $this->createMock(PublicFormService::class);
		$publicFormService->method('publicForm')->willThrowException($refusal);
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->never())->method('provideInitialState');

		$response = $this->formPageController($publicFormService, $this->createMock(NodeService::class), $initialState)->showShare();

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	private function formPageController(PublicFormService $publicFormService, NodeService $nodeService, IInitialState $initialState): PublicSharePageController {
		$share = new Share();
		$share->setNodeType('page');
		$share->setNodeId(12);
		$share->setPermissionCreate(true);
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('token')->willReturn('abcdefghijklmnop');
		$shareService = $this->createMock(ShareService::class);
		$shareService->method('findByToken')->willReturn($share);
		$shareService->method('isPublicShareAccessible')->willReturn(true);

		return new PublicSharePageController(
			'tables',
			$request,
			$this->createMock(ISession::class),
			$this->createMock(IURLGenerator::class),
			$shareService,
			$nodeService,
			$initialState,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(AuditLogServiceInterface::class),
			$publicFormService,
			$this->createMock(FormatService::class),
		);
	}
}
