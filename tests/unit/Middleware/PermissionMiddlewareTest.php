<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Middleware;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Controller\ContextPageController;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Middleware\PermissionMiddleware;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\IControllerMethodReflector;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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
		$this->middleware = new PermissionMiddleware($this->createMock(IControllerMethodReflector::class), $this->permissionsService, $request, 'alice', $this->createMock(ApplicationService::class), $this->columnMapper);
		$this->controller = new class('tables', $request) extends Controller {
			#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
			public function changeApplication(): void {
			}

			#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
			public function deleteColumn(): void {
			}

			#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
			public function createColumn(): void {
			}
		};
	}

	public static function typesFromTheRequest(): array {
		return [
			'none' => [null],
			'a table' => ['table'],
			'a table by number' => [(string)AppInfo::NODE_TYPE_TABLE],
			'zero' => ['0'],
		];
	}

	#[DataProvider('typesFromTheRequest')]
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

	public function testAReaderOfTheApplicationCannotSaveAPageWithAStatWidget(): void {
		$this->params = ['contextId' => '7', 'pageId' => '2', 'widgets' => [['type' => 'stat', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 3, 'gridHeight' => 2, 'source' => ['nodeRelId' => 5], 'settings' => ['aggregate' => 'count']]]];
		$this->permissionsService->method('canAccessContextById')->with(7, 'alice')->willReturn(true);
		$this->permissionsService->method('canManageContextById')->with(7, 'alice')->willReturn(false);
		$pageService = $this->createMock(PageService::class);
		$pageService->expects($this->never())->method('update');
		$l10n = $this->createMock(IL10N::class);
		$controller = new ContextPageController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$pageService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->createMock(\OCA\Tables\Service\PermissionsService::class),
			$this->createMock(\OCA\Tables\Service\PageSidebarService::class),
			$this->createMock(PageFilterService::class),
			$this->createMock(\OCA\Tables\Service\WidgetSourceService::class),
			$this->createMock(\OCA\Tables\Service\WidgetFileTypes::class),
			$this->createMock(\OCA\Tables\Service\PageListService::class),
		);

		$this->expectException(PermissionError::class);
		$this->middleware->beforeController($controller, 'update');
	}

	public function testAUserWithoutAccessToTheApplicationCannotKeepAPageFilter(): void {
		$this->params = ['contextId' => '7', 'pageId' => '2', 'filters' => [['field' => 'status', 'value' => 'open']]];
		$this->permissionsService->method('canAccessContextById')->with(7, 'alice')->willReturn(false);
		$pageFilterService = $this->createMock(PageFilterService::class);
		$pageFilterService->expects($this->never())->method('set');
		$l10n = $this->createMock(IL10N::class);
		$controller = new ContextPageController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->createMock(PageService::class),
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->createMock(\OCA\Tables\Service\PermissionsService::class),
			$this->createMock(\OCA\Tables\Service\PageSidebarService::class),
			$pageFilterService,
			$this->createMock(\OCA\Tables\Service\WidgetSourceService::class),
			$this->createMock(\OCA\Tables\Service\WidgetFileTypes::class),
			$this->createMock(\OCA\Tables\Service\PageListService::class),
		);

		try {
			$this->middleware->beforeController($controller, 'updateFilter');
			$this->fail('a user without access kept a page filter');
		} catch (\Exception $e) {
			$response = $this->middleware->afterException($controller, 'updateFilter', $e);
			$this->assertSame(404, $response->getStatus());
		}
	}

	public function testAColumnIsCheckedAsItsTable(): void {
		$this->params = ['id' => '9', 'nodeType' => 'view', 'nodeId' => '1'];
		$column = new Column();
		$column->setTableId(5);
		$this->columnMapper->method('find')->with(9)->willReturn($column);
		$this->permissionsService->method('canAccessNodeById')->with(AppInfo::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->atLeastOnce())->method('canManageNodeById')->willReturnCallback(
			fn (int $type, int $id): bool => [$type, $id] === [AppInfo::NODE_TYPE_TABLE, 5] ? true : $this->fail('checked node ' . $type . '/' . $id)
		);

		$this->middleware->beforeController($this->controller, 'deleteColumn');
	}

	public function testAColumnIsCreatedOnATableWhenTheRequestNamesNoNodeType(): void {
		$this->params = ['baseNodeId' => '5'];
		$this->permissionsService->method('canAccessNodeById')->with(AppInfo::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);
		$this->permissionsService->expects($this->once())->method('canManageNodeById')->with(AppInfo::NODE_TYPE_TABLE, 5, 'alice')->willReturn(true);

		$this->middleware->beforeController($this->controller, 'createColumn');
	}

	public function testARouteThatReadsItsTypeFromTheRequestRefusesAColumn(): void {
		$this->params = ['baseNodeId' => '812', 'baseNodeType' => 'column'];
		$this->columnMapper->expects($this->never())->method('find');
		$this->permissionsService->expects($this->never())->method('canAccessNodeById');
		$this->permissionsService->expects($this->never())->method('canManageNodeById');

		$this->expectException(InternalError::class);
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

	public function testARefusalOfAnOcsControllerCarriesAMessage(): void {
		$controller = new class('tables', $this->createMock(IRequest::class)) extends \OCP\AppFramework\OCSController {
		};

		$notFound = $this->middleware->afterException($controller, 'index', new NotFoundError());
		$this->assertSame(404, $notFound->getStatus());
		$this->assertStringContainsString('Not found, or you have no access to it.', $notFound->render());

		$outOfRange = $this->middleware->afterException($controller, 'index', new \OCP\AppFramework\Http\ParameterOutOfRangeException('limit', 0, 1, 100));
		$this->assertSame(400, $outOfRange->getStatus());
		$this->assertNotSame('', $outOfRange->render());
	}
}
