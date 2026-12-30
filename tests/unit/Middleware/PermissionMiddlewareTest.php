<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Middleware;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\IControllerMethodReflector;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PermissionMiddlewareTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $columnMapper;
	private PermissionMiddleware $middleware;
	private Controller $controller;
	/** @var array<string, mixed> */
	private array $params = [];

	protected function setUp(): void {
		parent::setUp();
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(fn (string $key, mixed $default = null): mixed => $this->params[$key] ?? $default);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->middleware = new PermissionMiddleware($this->createMock(IControllerMethodReflector::class), $this->permissionsService, $request, 'alice', $this->createMock(ContextService::class), $this->columnMapper);
		$this->controller = new class('tables', $request) extends Controller {
			#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
			public function changeApplication(): void {
			}

			#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
			public function deleteColumn(): void {
			}

			#[RequirePermission(permission: Application::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
			public function createColumn(): void {
			}
		};
	}

	public static function typesFromTheRequest(): array {
		return [
			'none' => [null],
			'a table' => ['table'],
			'a table by number' => [(string)Application::NODE_TYPE_TABLE],
			'zero' => ['0'],
		];
	}

	/**
	 * @dataProvider typesFromTheRequest
	 */
	public function testAFixedTypeChecksTheApplicationWhateverTheRequestSays(?string $context): void {
		$this->params = ['contextId' => '42', 'context' => $context];
		$this->permissionsService->method('canAccessContextById')->with(42, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->once())->method('canManageContextById')->with(42, 'alice')->willReturn(false);
		$this->permissionsService->expects($this->never())->method('canAccessNodeById');
		$this->permissionsService->expects($this->never())->method('canManageNodeById');

		$this->expectException(PermissionError::class);
		$this->middleware->beforeController($this->controller, 'changeApplication');
	}

	public function testAManagerOfTheApplicationPasses(): void {
		$this->params = ['contextId' => '42', 'context' => 'table'];
		$this->permissionsService->method('canAccessContextById')->willReturn(true);
		$this->permissionsService->method('canManageContextById')->with(42, 'alice')->willReturn(true);

		$this->middleware->beforeController($this->controller, 'changeApplication');
		$this->addToAssertionCount(1);
	}

	public function testAColumnIsCheckedAsItsTable(): void {
		$this->params = ['id' => '9', 'nodeType' => 'view', 'nodeId' => '1'];
		$column = new Column();
		$column->setTableId(5);
		$this->columnMapper->method('find')->with(9)->willReturn($column);
		$this->permissionsService->method('canAccessNodeById')->with(Application::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->atLeastOnce())->method('canManageNodeById')->willReturnCallback(
			fn (int $type, int $id): bool => [$type, $id] === [Application::NODE_TYPE_TABLE, 5] ? true : $this->fail('checked node ' . $type . '/' . $id)
		);

		$this->middleware->beforeController($this->controller, 'deleteColumn');
	}

	public function testAColumnIsCreatedOnATableWhenTheRequestNamesNoNodeType(): void {
		$this->params = ['baseNodeId' => '5'];
		$this->permissionsService->method('canAccessNodeById')->with(Application::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->once())->method('canManageNodeById')->with(Application::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);

		$this->middleware->beforeController($this->controller, 'createColumn');
	}

	public function testAReaderOfTheTableMayNotDeleteItsColumn(): void {
		$this->params = ['id' => '9'];
		$column = new Column();
		$column->setTableId(5);
		$this->columnMapper->method('find')->willReturn($column);
		$this->permissionsService->method('canAccessNodeById')->willReturn(true);
		$this->permissionsService->method('canManageNodeById')->willReturn(false);

		$this->expectException(PermissionError::class);
		$this->middleware->beforeController($this->controller, 'deleteColumn');
	}

	public function testAMissingColumnIsNotFound(): void {
		$this->params = ['id' => '9'];
		$this->columnMapper->method('find')->willThrowException(new DoesNotExistException('none'));
		$this->permissionsService->expects($this->never())->method('canAccessNodeById');

		$this->expectException(NotFoundError::class);
		$this->middleware->beforeController($this->controller, 'deleteColumn');
	}
}
