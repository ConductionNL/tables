<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\MenuItem;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContent;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ContextServiceTest extends TestCase {
	private ApplicationService $service;
	private MockObject $contextMapper;
	private MockObject $contextNodeRelMapper;
	private MockObject $pageMapper;
	private MockObject $pageContentMapper;
	private MockObject $userManager;
	private MockObject $auditLogService;
	private MockObject $logger;
	private bool $contextExists = true;
	/** @var list<string> the writes of a test in the order they ran */
	private array $calls = [];
	private MockObject $widgetService;
	private MockObject $dbConnection;
	private MockObject $menuItemMapper;
	private ColumnMapper&MockObject $columnMapper;
	private MockObject $menuService;
	private ShareService&MockObject $shareService;
	private MockObject $pageFilterService;
	private MockObject $permissionsService;
	private MockObject $tableMapper;
	private MockObject $viewMapper;
	private ApplicationSettingsService&MockObject $contextSettingsService;
	private ApplicationPreferencesService&MockObject $contextPreferencesService;
	/** @var array<class-string, object> services replaced for a test, with the originals */
	private array $replacedServices = [];
	/** @var list<mixed> */
	private array $serviceArguments;

	protected function setUp(): void {
		parent::setUp();

		$this->contextMapper = $this->createMock(ApplicationMapper::class);
		$this->contextMapper->method('lock')->willReturnCallback(function (int $contextId): bool {
			$this->calls[] = 'lock ' . $contextId;
			return $this->contextExists;
		});
		$this->contextNodeRelMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageContentMapper = $this->createMock(PageContentMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);
		$this->dbConnection = $this->createMock(IDBConnection::class);
		$this->widgetService = $this->createMock(WidgetService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->shareService = $this->createMock(ShareService::class);
		$navigationManager = $this->createMock(INavigationManager::class);
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$this->menuItemMapper = $this->createMock(MenuItemMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->menuService = $this->createMock(MenuService::class);
		$this->contextSettingsService = $this->createMock(ApplicationSettingsService::class);
		$this->contextPreferencesService = $this->createMock(ApplicationPreferencesService::class);
		$this->pageFilterService = $this->createMock(PageFilterService::class);

		$this->serviceArguments = [
			$this->contextMapper,
			$this->contextNodeRelMapper,
			$this->pageMapper,
			$this->pageContentMapper,
			$this->logger,
			$this->permissionsService,
			$this->userManager,
			$this->auditLogService,
			$this->dbConnection,
			$this->shareService,
			false,
			$navigationManager,
			$urlGenerator,
			$this->tableMapper,
			$this->viewMapper,
			$this->widgetService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->menuItemMapper,
			$this->menuService,
			$this->contextSettingsService,
			$this->contextPreferencesService,
			$this->pageFilterService,
			$this->columnMapper,
		];
		$this->service = new ApplicationService(...$this->serviceArguments);
	}

	protected function tearDown(): void {
		foreach ($this->replacedServices as $class => $original) {
			$this->registerService($class, $original);
		}
		parent::tearDown();
	}

	/**
	 * Lets `\OCP\Server::get()` hand out a mock for the rest of the test.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T&MockObject
	 */
	private function replaceService(string $class): MockObject {
		$this->replacedServices[$class] ??= \OCP\Server::get($class);
		$mock = $this->createMock($class);
		$this->registerService($class, $mock);
		self::assertSame($mock, \OCP\Server::get($class), 'The mock of ' . $class . ' does not reach \\OCP\\Server::get().');
		return $mock;
	}

	/**
	 * Registers a service where `\OCP\Server::get()` resolves it: the app container for
	 * an app class, the server otherwise.
	 */
	private function registerService(string $class, object $service): void {
		$container = \OC::$server->getAppContainerForService($class) ?? \OC::$server;
		$container->registerService($class, static fn (): object => $service);
	}

	public function testAnApplicationSaysWhetherTheUserMayManageIt(): void {
		$managed = new Application();
		$managed->setId(7);
		$read = new Application();
		$read->setId(8);
		$this->contextMapper->method('findAll')->willReturn([$managed, $read]);
		$this->contextMapper->method('findById')->willReturnCallback(fn (int $id): Application => $id === 7 ? $managed : $read);
		$this->pageMapper->method('findGroupsByContextId')->willReturn([]);
		$this->permissionsService->method('canManageContext')->willReturnCallback(static fn (Application $context, string $userId): bool => $context->getId() === 7 && $userId === 'bob');

		$listed = $this->service->findAll('bob');
		$this->assertSame([true, false], array_map(static fn (Application $context): ?bool => $context->jsonSerialize()['canManage'] ?? null, $listed));
		$this->assertTrue($this->service->findById(7, 'bob')->jsonSerialize()['canManage']);
		$this->assertFalse($this->service->findById(8, 'bob')->jsonSerialize()['canManage']);
	}

	public function testTransferLogsPreviousAndNewOwner(): void {
		$context = new Application();
		$context->setId(7);
		$context->setSlug('crm');
		$context->setOwnerId('alice');
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$this->contextMapper->method('findById')->with(7)->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->userManager->method('userExists')->with('bob')->willReturn(true);

		$this->auditLogService->expects($this->once())
			->method('log')
			->with(
				Operation::ContextTransferred,
				'Tables application with ID %s was transferred to user %s',
				['contextId' => 7, 'toUserId' => 'bob', 'fromUserId' => 'alice'],
			);

		$this->service->transfer(7, 'bob', AppInfo::OWNER_TYPE_USER);
	}

	public function testUpdateReordersStartPageContentsFromSubmittedNodes(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => [
				'id' => 101,
				'node_type' => 0,
				'node_id' => 11,
				'permissions' => 1,
			],
			102 => [
				'id' => 102,
				'node_type' => 0,
				'node_id' => 12,
				'permissions' => 1,
			],
		]);
		$context->setPages([
			301 => [
				'id' => 301,
				'page_type' => Page::TYPE_STARTPAGE,
				'content' => [
					501 => [
						'id' => 501,
						'node_rel_id' => 101,
						'order' => 10,
					],
					502 => [
						'id' => 502,
						'node_rel_id' => 102,
						'order' => 20,
					],
				],
			],
		]);

		$pageContentsById = [
			501 => $this->buildPageContent(501, 301, 101, 10),
			502 => $this->buildPageContent(502, 301, 102, 20),
		];
		$updatedOrders = [];

		$this->contextMapper
			->expects($this->once())
			->method('findById')
			->with(7, 'user-1')
			->willReturn($context);

		$this->pageContentMapper
			->expects($this->exactly(2))
			->method('findById')
			->willReturnCallback(static fn (int $contentId): PageContent => $pageContentsById[$contentId]);

		$this->pageContentMapper
			->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(function (PageContent $pageContent) use (&$updatedOrders): PageContent {
				$updatedOrders[$pageContent->getId()] = $pageContent->getOrder();
				return $pageContent;
			});

		$this->contextMapper
			->expects($this->once())
			->method('update')
			->with($context)
			->willReturn($context);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [],
			]);

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			[
				'id' => 12,
				'type' => 0,
				'permissions' => 1,
			],
			[
				'id' => 11,
				'type' => 0,
				'permissions' => 1,
			],
		]);

		self::assertCount(2, $updatedOrders);
		self::assertSame(20, $updatedOrders[501]);
		self::assertSame(10, $updatedOrders[502]);
		self::assertSame(20, $updatedContext->getPages()[301]['content'][501]['order']);
		self::assertSame(10, $updatedContext->getPages()[301]['content'][502]['order']);
	}

	public function testAFailedOrderWriteFailsTheUpdateAndIsNotLogged(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
			102 => ['id' => 102, 'node_type' => 0, 'node_id' => 12, 'permissions' => 1],
		]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => [
			501 => ['id' => 501, 'node_rel_id' => 101, 'order' => 10],
			502 => ['id' => 502, 'node_rel_id' => 102, 'order' => 20],
		]]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageContentMapper->method('findById')->willReturnCallback(fn (int $contentId): PageContent => $this->buildPageContent($contentId, 301, $contentId - 400, 10));
		$this->pageContentMapper->method('update')->willThrowException(new Exception('serialization failure'));
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(Exception::class);
		$this->service->update(7, 'user-1', null, null, null, [
			['id' => 12, 'type' => 0, 'permissions' => 1],
			['id' => 11, 'type' => 0, 'permissions' => 1],
		]);
	}

	public static function addedNodePermissions(): array {
		return [
			'given' => [['id' => 13, 'type' => 0, 'permissions' => 5], 5],
			'omitted' => [['id' => 13, 'type' => 0], AppInfo::PERMISSION_READ],
		];
	}

	#[DataProvider('addedNodePermissions')]
	public function testTheAuditEntryOfAnAddedNodeHasItsPermissions(array $node, int $expectedPermissions): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([]);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
			$relation->id = 103;
			return $relation;
		});
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content): PageContent {
			$content->id = 503;
			return $content;
		});
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [['nodeType' => 0, 'nodeId' => 13, 'permissions' => $expectedPermissions]],
				'removedNodes' => [],
				'updatedNodes' => [],
			]);

		$this->service->update(7, 'user-1', null, null, null, [$node]);
	}

	public function testUpdateGivesAnAddedNodeTheShapeOfTheLoadedNodesAndInsertsItAtItsPosition(): void {
		[$insertedOrders, $updatedOrders] = $this->expectNodeAddedToContext(10, [501]);

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			['id' => 12, 'type' => 1, 'permissions' => 3],
			['id' => 11, 'type' => 0, 'permissions' => 1],
		]);

		self::assertSame([10], $insertedOrders->getArrayCopy());
		self::assertSame([501 => 20], $updatedOrders->getArrayCopy());
		self::assertSame(['id' => 102, 'node_id' => 12, 'node_type' => 1, 'permissions' => 3, 'slug' => 'view_12'], $updatedContext->getNodes()[102]);
		self::assertSame(['order' => 10, 'node_rel_id' => 102], $updatedContext->getPages()[301]['content'][502]);
		self::assertSame(20, $updatedContext->getPages()[301]['content'][501]['order']);
	}

	public function testUpdateStoresTheOrderSentForAddedAndKeptNodes(): void {
		[$insertedOrders, $updatedOrders] = $this->expectNodeAddedToContext(5, [501]);

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0, 'permissions' => 1, 'order' => 40],
			['id' => 12, 'type' => 1, 'permissions' => 3, 'order' => 5],
		]);

		self::assertSame([5], $insertedOrders->getArrayCopy());
		self::assertSame([501 => 40], $updatedOrders->getArrayCopy());
		self::assertSame(5, $updatedContext->getPages()[301]['content'][502]['order']);
		self::assertSame(40, $updatedContext->getPages()[301]['content'][501]['order']);
	}

	/**
	 * Prepares a context with node 11 (relation 101, content 501 at order 10) on its startpage,
	 * to which an update adds node 12 as relation 102 with content 502.
	 *
	 * @param int[] $updatedContentIds
	 * @return array{\ArrayObject<int, int>, \ArrayObject<int, int>} the inserted orders and the updated orders by content id
	 */
	private function expectNodeAddedToContext(int $insertedOrder, array $updatedContentIds): array {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
		]);
		$context->setPages([
			301 => [
				'id' => 301,
				'page_type' => Page::TYPE_STARTPAGE,
				'content' => [501 => ['order' => 10, 'node_rel_id' => 101]],
			],
		]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->contextNodeRelMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
				$relation->id = 102;
				return $relation;
			});

		$insertedOrders = new \ArrayObject();
		$this->pageContentMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (PageContent $content) use ($insertedOrders): PageContent {
				$insertedOrders[] = $content->getOrder();
				$content->id = 502;
				return $content;
			});

		$pageContentsById = [
			501 => $this->buildPageContent(501, 301, 101, 10),
			502 => $this->buildPageContent(502, 301, 102, $insertedOrder),
		];
		$this->pageContentMapper->expects($this->exactly(count($updatedContentIds)))
			->method('findById')
			->willReturnCallback(static fn (int $contentId): PageContent => $pageContentsById[$contentId]);

		$updatedOrders = new \ArrayObject();
		$this->pageContentMapper->expects($this->exactly(count($updatedContentIds)))
			->method('update')
			->willReturnCallback(static function (PageContent $content) use ($updatedOrders): PageContent {
				$updatedOrders[$content->getId()] = $content->getOrder();
				return $content;
			});

		return [$insertedOrders, $updatedOrders];
	}

	public function testUpdateLogsRemovedNodes(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setContextId(7);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->contextNodeRelMapper->method('delete')->willReturnArgument(0);
		$this->pageContentMapper->method('findByNodeRelation')->willReturn([]);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [['nodeType' => 0, 'nodeId' => 11]],
				'updatedNodes' => [],
			]);

		$this->service->update(7, 'user-1', null, null, null, []);
	}

	public function testATableAddedLaterGetsNoWidgetOfItsOwn(): void {
		$context = new Application();
		$context->id = 7;
		$context->setPages([3 => ['id' => 3, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []], 4 => ['id' => 4, 'page_type' => Page::TYPE_GRID, 'content' => []]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageContentMapper->method('findByPageAndNodeRelation')->willReturn(null);
		$this->pageContentMapper->method('insert')->willReturnArgument(0);
		$relation = new ApplicationNodeRelation();
		$relation->id = 55;
		$relation->setContextId(7);
		// the tables widget of the start page lists it
		$this->widgetService->expects($this->never())->method('insertAll');

		$this->service->addNodeRelToPage($relation);
		$this->service->addNodeRelToPage($relation, null, 4);
	}

	public function testAnUpdateRefusedForAnAddedNodeRemovesNothing(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1]]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->permissionsService->method('canManageNodeById')->willReturn(false);
		$this->widgetService->expects($this->never())->method('deleteSourcesByNodeRelIds');
		$this->contextNodeRelMapper->expects($this->never())->method('delete');
		$this->contextMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->update(7, 'user-1', 'Renamed', null, null, [['id' => 12, 'type' => 0, 'permissions' => 1]]);
	}

	public function testUpdateLogsNodePermissionChanges(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 1],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setNodeType(0);
		$nodeRelation->setNodeId(11);
		$nodeRelation->setPermissions(1);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->contextNodeRelMapper->expects($this->once())->method('update')->with($nodeRelation)->willReturnArgument(0);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [['nodeType' => 0, 'nodeId' => 11, 'previousPermissions' => 1, 'permissions' => 3]],
			]);

		$this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0, 'permissions' => 3],
		]);

		self::assertSame(3, $nodeRelation->getPermissions());
	}

	public function testUpdateKeepsThePermissionsOfAKeptNodeWithoutPermissions(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 7],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->never())->method('update');
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [],
			]);

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0],
		]);

		self::assertSame(7, $updatedContext->getNodes()[101]['permissions']);
	}

	public function testUpdateKeepsThePermissionsOfAKeptNodeGivenWithItsSlugOnly(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 7, 'slug' => 'clients'],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->contextNodeRelMapper->expects($this->never())->method('update');

		$updatedContext = $this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0, 'slug' => 'clients'],
		]);

		self::assertSame(7, $updatedContext->getNodes()[101]['permissions']);
		self::assertSame('clients', $updatedContext->getNodes()[101]['slug']);
	}

	public function testUpdateRevokesThePermissionsOfAKeptNodeGivenZero(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			101 => ['id' => 101, 'node_type' => 0, 'node_id' => 11, 'permissions' => 7],
		]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setNodeType(0);
		$nodeRelation->setNodeId(11);
		$nodeRelation->setPermissions(7);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->contextNodeRelMapper->expects($this->once())->method('update')->with($nodeRelation)->willReturnArgument(0);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextUpdated, 'Tables application with ID %s was updated', [
				'contextId' => 7,
				'addedNodes' => [],
				'removedNodes' => [],
				'updatedNodes' => [['nodeType' => 0, 'nodeId' => 11, 'previousPermissions' => 7, 'permissions' => 0]],
			]);

		$this->service->update(7, 'user-1', null, null, null, [
			['id' => 11, 'type' => 0, 'permissions' => 0],
		]);

		self::assertSame(0, $nodeRelation->getPermissions());
	}

	public function testCreateLogsCriticalAction(): void {
		$this->contextMapper->method('insert')->willReturnCallback(function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(function (Page $page): Page {
			$page->id = 1;
			return $page;
		});
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextCreated, 'Tables application with ID %s was created for user %s', [
				'contextId' => 9,
				'ownerId' => 'alice',
				'nodes' => [],
			]);

		$this->service->create('Projects', 'icon', '', [], 'alice', AppInfo::OWNER_TYPE_USER);
	}

	public function testCreateGivesANodeWithoutPermissionsReadPermissions(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->permissionsService->method('canManageNodeById')->with(0, 5, 'alice')->willReturn(true);
		$insertedRelation = null;
		$this->contextNodeRelMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (ApplicationNodeRelation $relation) use (&$insertedRelation): ApplicationNodeRelation {
				$relation->id = 101;
				$insertedRelation = $relation;
				return $relation;
			});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 1;
			return $page;
		});
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $pageContent): PageContent {
			$pageContent->id = 501;
			return $pageContent;
		});

		$this->service->create('Projects', 'icon', '', [['id' => 5, 'type' => 0]], 'alice', AppInfo::OWNER_TYPE_USER);

		self::assertInstanceOf(ApplicationNodeRelation::class, $insertedRelation);
		self::assertSame(AppInfo::PERMISSION_READ, $insertedRelation->getPermissions());
	}

	public function testCreateSkipsANodeThatFailsToBeAddedAndLogsIt(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$this->contextNodeRelMapper->method('insert')->willThrowException(new Exception('insert failed'));
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 1;
			return $page;
		});
		$this->logger->expects($this->once())
			->method('warning')
			->with(
				'Could not add node {ntype}/{nid} to context {cid}, skipping.',
				$this->callback(static fn (array $logContext): bool => $logContext['cid'] === 9
					&& $logContext['ntype'] === 0
					&& $logContext['nid'] === 5),
			);

		$context = $this->service->create('Projects', 'icon', '', [['id' => 5, 'type' => 0]], 'alice', AppInfo::OWNER_TYPE_USER);

		self::assertSame([], $context->getNodes());
	}

	public function testDeleteLogsCriticalAction(): void {
		$context = new Application();
		$context->id = 9;
		$context->setOwnerId('alice');
		$this->contextMapper->method('findById')->with(9, 'alice')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->willReturn([]);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ContextDeleted, 'Tables application with ID %s was deleted', [
				'contextId' => 9,
				'ownerId' => 'alice',
			]);

		$this->service->delete(9, 'alice');
	}

	public function testASecondDeleteOfTheSameApplicationIsNotFoundAndNotLogged(): void {
		$context = new Application();
		$context->id = 9;
		$this->contextMapper->method('findById')->with(9, 'alice')->willReturn($context);
		$this->contextExists = false;

		$this->contextMapper->expects($this->never())->method('delete');
		$this->auditLogService->expects($this->never())->method('log');
		$this->expectException(NotFoundError::class);

		$this->service->delete(9, 'alice');
	}

	public function testDeleteRemovesTheWidgetsOfEveryPage(): void {
		$context = new Application();
		$context->id = 7;
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([301, 302]);

		$this->widgetService->expects($this->once())->method('deleteByPageIds')->with([301, 302]);
		$this->pageMapper->expects($this->exactly(2))->method('deleteByPageId');
		$this->contextSettingsService->expects($this->once())->method('deleteForContext')->with(7);
		$this->contextPreferencesService->expects($this->once())->method('deleteForContext')->with(7);
		$this->contextMapper->expects($this->once())->method('delete')->with($context);

		$this->service->delete(7, 'user-1');
	}

	public function testAMemberGetsTheApplicationWithoutThePagesOfGroupsTheyAreInNoneOf(): void {
		$context = new Application();
		$context->id = 7;
		$context->setPages([1 => ['id' => 1], 2 => ['id' => 2], 3 => ['id' => 3]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->permissionsService->method('canManageContext')->willReturn(false);
		$this->permissionsService->method('getUserGroupIds')->with('bob')->willReturn(['intake']);
		$this->pageMapper->method('findGroupsByContextId')->with(7)->willReturn([2 => '["managers"]', 3 => '["intake"]']);

		$this->assertSame([1, 3], array_keys($this->service->findById(7, 'bob')->getPages()));
	}

	public function testAManagerGetsEveryPageOfTheApplicationWithItsGroups(): void {
		$context = new Application();
		$context->id = 7;
		$context->setPages([1 => ['id' => 1], 2 => ['id' => 2]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$this->pageMapper->method('findGroupsByContextId')->with(7)->willReturn([2 => '["managers"]']);

		$pages = $this->service->findById(7, 'alice')->getPages();
		$this->assertSame([1, 2], array_keys($pages));
		$this->assertArrayNotHasKey('groups', $pages[1]);
		$this->assertSame(['managers'], $pages[2]['groups']);
	}

	public function testTheListOfApplicationsLeavesOutThePagesAMemberMayNotSeeAndGivesManagersTheGroups(): void {
		$member = new Application();
		$member->id = 7;
		$member->setPages([1 => ['id' => 1], 2 => ['id' => 2], 3 => ['id' => 3]]);
		$managed = new Application();
		$managed->id = 8;
		$managed->setPages([4 => ['id' => 4], 5 => ['id' => 5]]);
		$this->contextMapper->method('findAll')->willReturn([$member, $managed]);
		$this->permissionsService->method('canManageContext')->willReturnCallback(static fn (Application $context): bool => $context->getId() === 8);
		$this->permissionsService->method('getUserGroupIds')->with('bob')->willReturn(['intake']);
		$this->pageMapper->expects($this->once())->method('findGroupsByContextIds')->with([7, 8])->willReturn([
			7 => [2 => '["managers"]', 3 => '["intake"]'],
			8 => [5 => '[]'],
		]);

		[$first, $second] = $this->service->findAll('bob');

		$this->assertSame([1, 3], array_keys($first->getPages()));
		$this->assertSame([4, 5], array_keys($second->getPages()));
		$this->assertArrayNotHasKey('groups', $second->getPages()[4]);
		$this->assertSame([], $second->getPages()[5]['groups']);
	}

	public function testDeletingAnApplicationDeletesTheLinkSharesOfItsPages(): void {
		$context = new Application();
		$context->id = 7;
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([301, 302]);

		$this->shareService->expects($this->once())->method('deleteAllForPages')->with([301, 302]);

		$this->service->delete(7, 'user-1');
	}

	public function testDeleteForgetsThePageFiltersOfEveryPage(): void {
		$context = new Application();
		$context->id = 7;
		$this->contextMapper->method('findById')->with(7, 'user-1')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([301, 302]);

		$this->pageFilterService->expects($this->once())->method('deleteForPages')->with([301, 302]);

		$this->service->delete(7, 'user-1');
	}

	public function testDeletingAnApplicationRemovesItsMenuLastBeforeTheApplication(): void {
		$context = new Application();
		$context->id = 7;
		$this->contextMapper->method('findById')->willReturn($context);
		$this->pageMapper->method('getPageIdsForContext')->willReturn([301]);
		$calls = $this->recordCalls([
			[$this->contextNodeRelMapper, 'deleteAllByContextId', 'relations'],
			[$this->pageMapper, 'deleteByPageId', 'pages'],
			[$this->menuItemMapper, 'deleteByContextId', 'menu items'],
			[$this->contextMapper, 'delete', 'application'],
		]);

		$this->service->delete(7, 'user-1');

		self::assertSame(['relations', 'pages', 'menu items', 'application'], $calls->getArrayCopy());
	}

	public static function nodeRemovals(): array {
		return [
			'a deleted table or view' => [static fn (ApplicationService $service) => $service->deleteNodeRel(11, 0)],
			'a node taken out of an application' => [static fn (ApplicationService $service) => $service->removeNodeFromContextAndPages(101)],
		];
	}

	#[DataProvider('nodeRemovals')]
	public function testANodeIsRemovedInOneOrder(\Closure $remove): void {
		$this->contextNodeRelMapper->method('getRelIdsForNode')->willReturn([101]);
		$relation = new ApplicationNodeRelation();
		$relation->setContextId(7);
		$this->contextNodeRelMapper->method('findById')->willReturn($relation);
		$calls = $this->recordCalls([
			[$this->widgetService, 'deleteSourcesByNodeRelIds', 'widget sources'],
			[$this->pageContentMapper, 'deleteByNodeRelIds', 'page contents'],
			[$this->menuItemMapper, 'deleteByNodeRelIds', 'menu items'],
			[$this->contextNodeRelMapper, 'deleteByNodeRelIds', 'relations'],
			[$this->contextNodeRelMapper, 'delete', 'relations'],
		]);

		$remove($this->service);

		self::assertSame(['widget sources', 'page contents', 'menu items', 'relations'], $calls->getArrayCopy());
	}

	public function testDeletingANodeUnlinksItsWidgets(): void {
		$this->contextNodeRelMapper->method('getRelIdsForNode')->with(11, 0)->willReturn([101, 102]);

		$this->widgetService->expects($this->once())->method('deleteSourcesByNodeRelIds')->with([101, 102]);
		$this->pageContentMapper->expects($this->once())->method('deleteByNodeRelIds')->with([101, 102]);

		$this->service->deleteNodeRel(11, 0);
	}

	public function testADeletedTableMarksTheLinksToItBrokenInEveryApplication(): void {
		$this->contextNodeRelMapper->method('getContextIdsForNode')->with(11, 0)->willReturn([3, 9, 3]);
		$this->contextNodeRelMapper->method('getRelIdsForNode')->willReturn([101, 102]);
		$this->pageMapper->method('getPageIdsForContext')->willReturnMap([[3, [30, 31]], [9, [90]]]);
		$marked = [];
		$this->widgetService->method('markLinksBroken')->willReturnCallback(function (array $pageIds, string $kind, string $target) use (&$marked): void {
			$marked[] = [$pageIds, $kind, $target];
		});

		$this->service->deleteNodeRel(11, 0);

		$this->assertSame([[[30, 31], 'table', '11'], [[90], 'table', '11']], $marked);
	}

	public function testAViewTakenOutOfAnApplicationMarksTheLinksToItBrokenThere(): void {
		$relation = new ApplicationNodeRelation();
		$relation->id = 101;
		$relation->setContextId(7);
		$relation->setNodeId(5);
		$relation->setNodeType(1);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($relation);
		$this->contextNodeRelMapper->method('delete')->willReturnArgument(0);
		$this->pageContentMapper->method('findByNodeRelation')->willReturn([]);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([70]);
		$this->widgetService->expects($this->once())->method('markLinksBroken')->with([70], 'view', '5');

		$this->service->removeNodeFromContextAndPages(101);
	}

	public function testAFailedNodeRemovalRollsBackTheDeletedSources(): void {
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setContextId(7);
		$this->contextNodeRelMapper->method('findById')->willReturn($nodeRelation);
		$this->contextNodeRelMapper->method('delete')->willThrowException(new Exception('gone'));
		$this->widgetService->expects($this->once())->method('deleteSourcesByNodeRelIds')->with([101]);
		$this->dbConnection->expects($this->once())->method('rollBack');
		$this->dbConnection->expects($this->never())->method('commit');

		$this->expectException(Exception::class);
		$this->service->removeNodeFromContextAndPages(101);
	}

	public function testDeletingANodeLocksItsApplicationsInAscendingOrderFirst(): void {
		$this->contextNodeRelMapper->method('getContextIdsForNode')->with(11, 0)->willReturn([9, 3, 9]);
		$this->contextNodeRelMapper->method('getRelIdsForNode')->willReturnCallback(function (): array {
			$this->calls[] = 'read relations';
			return [101, 102];
		});
		$this->recordNodeRemoval();
		$this->contextNodeRelMapper->method('deleteByNodeRelIds')->willReturnCallback(function (): void {
			$this->calls[] = 'relations';
		});

		$this->service->deleteNodeRel(11, 0);

		$this->assertSame(['lock 3', 'lock 9', 'read relations', 'sources', 'contents', 'relations'], $this->calls);
	}

	public function testRemovingANodeFromAnApplicationLocksTheApplicationFirst(): void {
		$nodeRelation = new ApplicationNodeRelation();
		$nodeRelation->id = 101;
		$nodeRelation->setContextId(7);
		$this->contextNodeRelMapper->method('findById')->with(101)->willReturn($nodeRelation);
		$this->pageContentMapper->method('findByNodeRelation')->willReturn([]);
		$this->recordNodeRemoval();
		$this->contextNodeRelMapper->method('delete')->willReturnCallback(function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
			$this->calls[] = 'relations';
			return $relation;
		});

		$this->service->removeNodeFromContextAndPages(101);

		$this->assertSame(['lock 7', 'sources', 'contents', 'relations'], $this->calls);
	}

	private function recordNodeRemoval(): void {
		$this->widgetService->method('deleteSourcesByNodeRelIds')->willReturnCallback(function (): void {
			$this->calls[] = 'sources';
		});
		$this->pageContentMapper->method('deleteByNodeRelIds')->willReturnCallback(function (): void {
			$this->calls[] = 'contents';
		});
	}

	public function testImportContextRemapsSourcesAndSkipsInvalidWidgets(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
			$relation->id = 501;
			return $relation;
		});
		$insertedPages = [];
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$insertedPages): Page {
			$page->id = 600 + count($insertedPages);
			$insertedPages[] = $page;
			return $page;
		});

		$insertedContents = [];
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content) use (&$insertedContents): PageContent {
			$insertedContents[] = [$content->getPageId(), $content->getNodeRelId(), $content->getOrder()];
			return $content;
		});

		$inserted = [];
		$this->widgetService->method('insertAll')->willReturnCallback(function (int $pageId, array $widgets) use (&$inserted): array {
			if ($pageId === 600) {
				$inserted = [...$inserted, ...self::widgetArgs($pageId, $widgets)];
			}
			return [];
		});

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'slug' => 'overview',
				'title' => '  Overview ',
				'icon' => 'star',
				'description' => 'At a glance',
				'content' => [['node_rel_id' => 101, 'order' => 10], ['node_rel_id' => 999, 'order' => 20]],
				'widgets' => [
					['type' => 'data', 'title' => 'Tasks', 'icon' => 'star', 'description' => 'Open tasks', 'gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => ['unknown' => 10], 'source' => ['nodeRelId' => 101]],
					['type' => 'data', 'title' => null, 'gridX' => 0, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 5, 'settings' => [], 'source' => ['nodeRelId' => 999]],
					['type' => 'text', 'title' => null, 'gridX' => 6, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi'], 'source' => ['nodeRelId' => 101]],
					['type' => 'header', 'title' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 2, 'settings' => ['heading' => ''], 'source' => null],
					['type' => 'radar', 'title' => null, 'gridX' => 0, 'gridY' => 9, 'gridWidth' => 12, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					['type' => 'text', 'title' => null, 'gridX' => 8, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					['type' => 'text', 'title' => '  Notes ', 'gridX' => 6, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
				],
			]],
		], 'user-1', [5 => 77], []);

		self::assertSame(['overview', 'Overview', 'star', 'At a glance'], [$insertedPages[0]->getSlug(), $insertedPages[0]->getTitle(), $insertedPages[0]->getIcon(), $insertedPages[0]->getDescription()]);
		self::assertCount(4, $inserted);
		self::assertSame(['Notes', ['gridX' => 6, 'gridY' => 11, 'gridWidth' => 6, 'gridHeight' => 2]], [$inserted[3][2], $inserted[3][3]]);
		self::assertSame([[600, 501, 10], [601, 501, 10]], $insertedContents, 'the archive has no start page, so a new one holds the table');
		self::assertSame([600, 'data', 'Tasks', ['gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5], ['pageSize' => '50', 'titleField' => ''], 501, 'star', 'Open tasks'], $inserted[0]);
		self::assertNull($inserted[1][5]);
		self::assertSame([600, 'text', null, ['gridX' => 6, 'gridY' => 7, 'gridWidth' => 6, 'gridHeight' => 2], ['text' => 'Hi'], null, null, null], $inserted[2]);
	}

	public function testAnImportedImageWidgetDropsItsFileIdAndIsSkipped(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 600;
			return $page;
		});
		$inserted = [];
		$this->widgetService->method('insertAll')->willReturnCallback(function (int $pageId, array $widgets) use (&$inserted): array {
			$inserted = [...$inserted, ...self::widgetArgs($pageId, $widgets)];
			return [];
		});

		$this->service->importContext([
			'name' => 'Gallery',
			'nodes' => [],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'slug' => 'photos',
				'widgets' => [
					['type' => 'image', 'title' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 4, 'settings' => ['file' => '4711', 'alt' => 'Team photo', 'fit' => 'cover'], 'source' => null],
					['type' => 'text', 'title' => null, 'gridX' => 6, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi'], 'source' => null],
				],
			]],
		], 'user-1', [], []);

		$types = array_map(static fn (array $widget): string => $widget[1], $inserted);
		self::assertContains('text', $types);
		self::assertNotContains('image', $types, 'the file id of another instance never reaches this one');
	}

	public function testAnImportedLinkLeadsToTheTableOrViewItWasImportedAsAndOneThatDidNotComeAlongIsKeptBroken(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
			$relation->id = 501;
			return $relation;
		});
		$pageCount = 0;
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$pageCount): Page {
			$page->id = 600 + $pageCount++;
			return $page;
		});
		$inserted = [];
		$this->widgetService->method('insertAll')->willReturnCallback(function (int $pageId, array $widgets) use (&$inserted): array {
			if ($pageId === 600) {
				$inserted = [...$inserted, ...self::widgetArgs($pageId, $widgets)];
			}
			return [];
		});
		$this->logger->expects(self::atLeastOnce())->method('warning');

		$link = static fn (string $label, array $target, int $gridY): array => ['type' => 'link', 'title' => null, 'gridX' => 0, 'gridY' => $gridY, 'gridWidth' => 3, 'gridHeight' => 1, 'settings' => ['label' => $label, 'link' => $target, 'variant' => 'primary'], 'source' => null];
		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1], ['id' => 102, 'node_id' => 9, 'node_type' => 1, 'permissions' => 1]],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'slug' => 'overview',
				'title' => 'Overview',
				'widgets' => [
					$link('Tasks', ['kind' => 'table', 'target' => '5'], 0),
					$link('Open tasks', ['kind' => 'view', 'target' => '9'], 1),
					$link('Gone', ['kind' => 'table', 'target' => '6'], 2),
					$link('Site', ['kind' => 'url', 'target' => 'https://example.com'], 3),
				],
			]],
		], 'user-1', [5 => 77], [9 => 88]);

		self::assertSame(
			[
				['Tasks', ['kind' => 'table', 'target' => '77']],
				['Open tasks', ['kind' => 'view', 'target' => '88']],
				['Gone', ['kind' => 'table', 'target' => '6', 'broken' => true]],
				['Site', ['kind' => 'url', 'target' => 'https://example.com']],
			],
			array_map(static fn (array $widget): array => [$widget[4]['label'], $widget[4]['link']], $inserted),
			'the link to table 6, which was not imported, is kept but broken, so it opens no table of this instance',
		);
	}

	public function testANewApplicationGetsAStartPageNamedDashboard(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 7;
			return $context;
		});
		$inserted = [];
		$this->pageMapper->expects($this->once())->method('insert')
			->willReturnCallback(static function (Page $page) use (&$inserted): Page {
				$page->id = 70;
				$inserted[] = $page;
				return $page;
			});

		$context = $this->service->create('Projects', 'star', '', [], 'user-1', 0);

		self::assertSame(Page::TYPE_STARTPAGE, $inserted[0]->getPageType());
		self::assertSame('dashboard', $inserted[0]->getSlug());
		self::assertSame('dashboard', $context->getPages()[70]['slug']);
	}

	public static function startPagesOfNewApplications(): array {
		return [
			'tables and views' => [[['id' => 5, 'type' => 0], ['id' => 9, 'type' => 1]], [['tables', 0, null, null, null]]],
			'no tables yet' => [[], [['tables', 0, null, null, null]]],
		];
	}

	/**
	 * @param list<array{0: string, 1: int, 2: ?string, 3: ?string, 4: ?int}> $expected type, row, heading, subheading and source of each widget
	 */
	#[DataProvider('startPagesOfNewApplications')]
	public function testANewApplicationStartsWithItsWidgets(array $nodes, array $expected): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 3;
			return $page;
		});
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$relId = 40;
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation) use (&$relId): ApplicationNodeRelation {
			$relation->id = ++$relId;
			return $relation;
		});
		$contentId = 100;
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content) use (&$contentId): PageContent {
			$content->id = ++$contentId;
			return $content;
		});
		$widgets = [];
		$this->widgetService->expects($this->once())->method('insertAll')->willReturnCallback(static function (int $pageId, array $inputs) use (&$widgets): array {
			foreach ($inputs as $input) {
				$widgets[] = [$input->type, $input->gridY, $input->settings['heading'] ?? null, $input->settings['subheading'] ?? null, $input->nodeRelId];
			}
			return [];
		});

		$context = $this->service->create('Intake portal', 'heart', 'Requests', $nodes, 'user-1', 0);

		self::assertSame($expected, $widgets);
		self::assertCount(count($nodes), $context->getPages()[3]['content'] ?? [], 'every table or view keeps its own page content');
	}

	public static function importedPages(): array {
		$start = Page::TYPE_STARTPAGE;
		$grid = Page::TYPE_GRID;
		return [
			'free names are kept, the rest get the default' => [
				[
					['id' => 1, 'page_type' => $start],
					['id' => 2, 'page_type' => $grid, 'slug' => 'sales'],
					['id' => 3, 'page_type' => $grid, 'slug' => 'sales'],
					['id' => 4, 'page_type' => $grid, 'slug' => 'Bad Name'],
					['id' => 5, 'page_type' => $grid],
					['id' => 6, 'page_type' => $grid, 'slug' => 'page_2'],
				],
				[80 => [$start, 'dashboard'], 81 => [$grid, 'sales'], 82 => [$grid, 'page_82'], 83 => [$grid, 'page_83'], 84 => [$grid, 'page_84'], 85 => [$grid, 'page_85']],
			],
			'the start page leaves dashboard to the page exported with it' => [
				[['id' => 1, 'page_type' => $start], ['id' => 2, 'page_type' => $grid, 'slug' => 'dashboard']],
				[80 => [$start, 'page_80'], 81 => [$grid, 'dashboard']],
			],
			'only one start page and grid pages are imported' => [
				[
					['id' => 1, 'page_type' => $start, 'slug' => 'home'],
					['id' => 2, 'page_type' => $start],
					['id' => 3, 'page_type' => 'chart'],
					['id' => 4],
					'not a page',
					['id' => 5, 'page_type' => $grid],
				],
				[80 => [$start, 'home'], 81 => [$grid, 'page_81']],
			],
			'an application without a start page gets one' => [
				[['id' => 2, 'page_type' => $grid, 'slug' => 'sales', 'title' => 'Sales']],
				[80 => [$grid, 'sales'], 81 => [$start, 'dashboard']],
			],
			'the new start page leaves dashboard to an imported page' => [
				[['id' => 2, 'page_type' => $grid, 'slug' => 'dashboard']],
				[80 => [$grid, 'dashboard'], 81 => [$start, 'page_81']],
			],
			'no pages at all' => [
				[],
				[80 => [$start, 'dashboard']],
			],
			'a roadmap page is imported, one with invalid entries is skipped' => [
				[
					['id' => 1, 'page_type' => $start],
					['id' => 2, 'page_type' => Page::TYPE_ROADMAP, 'slug' => 'roadmap', 'title' => 'Roadmap', 'settings' => ['features' => [['title' => 'Export']]]],
					['id' => 3, 'page_type' => Page::TYPE_ROADMAP, 'slug' => 'broken', 'title' => 'Broken', 'settings' => ['features' => 'not a list']],
				],
				[80 => [$start, 'dashboard'], 81 => [Page::TYPE_ROADMAP, 'roadmap']],
			],
		];
	}

	/**
	 * @param array<int, array{0: string, 1: string}> $expected type and slug by page id
	 */
	#[DataProvider('importedPages')]
	public function testImportedPages(array $pages, array $expected): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation): ApplicationNodeRelation {
			$relation->id = 501;
			return $relation;
		});
		$inserted = [];
		$pageId = 80;
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$inserted, &$pageId): Page {
			$page->id = $pageId++;
			$inserted[$page->getId()] = [$page->getPageType(), $page->getSlug()];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use (&$inserted, &$pageId): Page {
			$page->id = $pageId++;
			$page->setSlug('page_' . $page->getId());
			$inserted[$page->getId()] = [$page->getPageType(), $page->getSlug()];
			return $page;
		});
		$titles = [];
		$this->pageMapper->method('update')->willReturnCallback(static function (Page $page) use (&$titles): Page {
			$titles[$page->getId()] = $page->getTitle();
			return $page;
		});

		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => $pages], 'user-1', [4 => 40], []);

		self::assertSame($expected, $inserted);
		$titled = array_column(array_filter($pages, static fn ($page): bool => is_array($page) && isset($page['title'])), 'slug');
		$untitledGridPages = array_keys(array_filter($inserted, static fn (array $page): bool => $page[0] === Page::TYPE_GRID && !in_array($page[1], $titled, true)));
		self::assertSame(array_map(static fn (int $id): string => $inserted[$id][1], $untitledGridPages), array_values($titles), 'every grid page without a title is named after its slug');
	}

	public static function invalidSchemeNodePermissions(): array {
		return [
			'none' => [0],
			'without read' => [2],
			'unknown bit' => [33],
			'negative' => [-1],
			'not a number' => ['all'],
		];
	}

	/**
	 * @dataProvider invalidSchemeNodePermissions
	 */
	public function testASchemeImportWithInvalidNodePermissionsIsRefusedBeforeAnyWrite(mixed $permissions): void {
		$this->tableMapper->expects($this->never())->method('findByUuid');
		$this->viewMapper->expects($this->never())->method('findByUuid');
		$this->contextMapper->expects($this->never())->method('findById');
		$this->contextMapper->expects($this->never())->method('update');
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$this->contextNodeRelMapper->expects($this->never())->method('update');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Node permissions must include read (1) and may only combine 1, 2, 4, 8 and 16');
		$this->service->importScheme(7, 'Projects', 'star', '', [
			['node_type' => 0, 'node_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'permissions' => 1],
			['node_type' => 0, 'node_uuid' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'permissions' => $permissions],
		], ['addTables' => [['title' => 'New', 'columns' => [], 'views' => []]], 'modifyTables' => []], 'user-1');
	}

	public static function importedNodePermissions(): array {
		return [
			'missing' => [[], 1, false],
			'none, from an old export' => [['permissions' => 0], 1, true],
			'not a number' => [['permissions' => 'all'], 1, true],
			'read' => [['permissions' => 1], 1, false],
			'read, create and update' => [['permissions' => 7], 7, false],
		];
	}

	/**
	 * @dataProvider importedNodePermissions
	 */
	public function testAnImportedNodeWithoutPermissionsGetsRead(array $permissions, int $expected, bool $logged): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 80;
			return $page;
		});
		$inserted = [];
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation) use (&$inserted): ApplicationNodeRelation {
			$relation->id = 501;
			$inserted[] = $relation->getPermissions();
			return $relation;
		});
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0] + $permissions]], 'user-1', [4 => 77], []);

		self::assertSame([$expected], $inserted);
		self::assertCount($logged ? 1 : 0, array_filter($warnings, static fn (string $message): bool => str_contains($message, 'it gets read permissions instead')));
	}

	public function testImportKeepsTheTitleIconAndDescriptionOfAPage(): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$inserted = [];
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$inserted): Page {
			$page->id = 80 + count($inserted);
			$inserted[] = $page;
			return $page;
		});
		$this->pageMapper->expects($this->never())->method('update');

		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => [
			['id' => 1, 'page_type' => Page::TYPE_STARTPAGE, 'title' => 'Welcome', 'icon' => 'star', 'description' => 'Start here'],
			['id' => 2, 'page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'title' => '  Overview ', 'icon' => 'no-such-icon', 'description' => str_repeat('a', 2001)],
		]], 'user-1', [4 => 40], []);

		self::assertSame(
			[['Welcome', 'star', 'Start here'], ['Overview', null, null]],
			array_map(static fn (Page $page): array => [$page->getTitle(), $page->getIcon(), $page->getDescription()], $inserted),
		);
	}

	public static function importedStartPages(): array {
		return [
			'an exported start page' => [[['id' => 1, 'page_type' => Page::TYPE_GRID, 'title' => 'Overview'], ['id' => 2, 'page_type' => Page::TYPE_STARTPAGE]], 81],
			'a new start page' => [[['id' => 1, 'page_type' => Page::TYPE_GRID, 'title' => 'Overview']], 81],
		];
	}

	#[DataProvider('importedStartPages')]
	public function testAnImportedApplicationGetsAMenuThatOpensItsStartPage(array $pages, int $startPageId): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$pageId = 80;
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$pageId): Page {
			$page->id = $pageId++;
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use (&$pageId): Page {
			$page->id = $pageId++;
			return $page;
		});
		$this->menuItemMapper->expects($this->once())->method('insert')->with($this->callback(
			static fn (MenuItem $item): bool => [$item->getContextId(), $item->getOrder(), $item->getPageId(), $item->getTitle()] === [9, 0, $startPageId, null],
		))->willReturnArgument(0);

		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => $pages], 'user-1', [4 => 40], []);
	}

	public static function importedMenus(): array {
		return [
			'a menu that keeps the start page item' => [[MenuItem::forStartPage(9, 80)], 0, 0],
			'a menu of which no item is kept' => [[], 1, 0],
			'a menu that keeps items but not the start page item' => [[new MenuItem()], 1, 1],
		];
	}

	/**
	 * @dataProvider importedMenus
	 */
	public function testAnImportedApplicationGetsOnlyTheStartPageItemWhenItsMenuKeepsNoItemOrNoneForTheStartPage(array $kept, int $seeded, int $cleared): void {
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 9;
			return $context;
		});
		$this->contextMapper->method('findById')->willReturn(new Application());
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 80;
			return $page;
		});
		$menu = [['title' => 'Site', 'target' => ['url' => 'https://nextcloud.com']]];
		$this->menuService->expects($this->once())->method('import')->with($this->anything(), $menu)->willReturn([]);
		$this->menuItemMapper->method('findByContextId')->with(9)->willReturn($kept);
		$this->menuItemMapper->expects($this->exactly($cleared))->method('deleteByContextId')->with(9);
		$this->menuItemMapper->expects($this->exactly($seeded))->method('insert')->with($this->callback(
			static fn (MenuItem $item): bool => [$item->getContextId(), $item->getPageId()] === [9, 80],
		))->willReturnArgument(0);

		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => [
			['id' => 1, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'home'],
		], 'menu' => $menu], 'user-1', [4 => 40], []);
	}

	public function testAFailedImportIsRolledBack(): void {
		$this->contextMapper->method('insert')->willReturnArgument(0);
		$this->contextNodeRelMapper->method('insert')->willReturnArgument(0);
		$this->pageMapper->method('insert')->willThrowException(new \RuntimeException('database error'));
		$this->dbConnection->expects($this->once())->method('beginTransaction');
		$this->dbConnection->expects($this->once())->method('rollBack');
		$this->dbConnection->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->service->importContext(['name' => 'Projects', 'nodes' => [['id' => 1, 'node_id' => 4, 'node_type' => 0]], 'pages' => [
			['id' => 1, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'home'],
		]], 'user-1', [4 => 40], []);
	}

	/**
	 * Records the name of each call, in call order.
	 *
	 * @param list<array{MockObject, string, string}> $methods mock, method and name
	 */
	private function recordCalls(array $methods): \ArrayObject {
		$calls = new \ArrayObject();
		foreach ($methods as [$mock, $method, $name]) {
			$mock->method($method)->willReturnCallback(static function (mixed $argument = null) use ($calls, $name): mixed {
				$calls[] = $name;
				return $argument;
			});
		}
		return $calls;
	}

	private function buildPageContent(int $id, int $pageId, int $nodeRelId, int $order): PageContent {
		$pageContent = new PageContent();
		$pageContent->id = $id;
		$pageContent->setPageId($pageId);
		$pageContent->setNodeRelId($nodeRelId);
		$pageContent->setOrder($order);

		return $pageContent;
	}

	/**
	 * Mocks the inserts of an import and returns what they write.
	 *
	 * @return \ArrayObject<string, list<mixed>> pages, relations and widgets as inserted
	 */
	private function recordImport(): \ArrayObject {
		$record = new \ArrayObject(['pages' => [], 'relations' => [], 'widgets' => []]);
		$this->contextMapper->method('insert')->willReturnCallback(static function (Application $context): Application {
			$context->id = 8;
			return $context;
		});
		$this->contextNodeRelMapper->method('insert')->willReturnCallback(static function (ApplicationNodeRelation $relation) use ($record): ApplicationNodeRelation {
			$relation->id = 501 + count($record['relations']);
			$record['relations'] = [...$record['relations'], $relation];
			return $relation;
		});
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use ($record): Page {
			$page->id = 600 + count($record['pages']);
			$record['pages'] = [...$record['pages'], $page];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use ($record): Page {
			$page->id = 600 + count($record['pages']);
			$record['pages'] = [...$record['pages'], $page];
			return $page;
		});
		$this->widgetService->method('insertAll')->willReturnCallback(static function (int $pageId, array $widgets) use ($record): array {
			// the first imported page; a start page the archive lacked comes later and is filled on its own
			if ($pageId === 600) {
				$record['widgets'] = [...$record['widgets'], ...self::widgetArgs($pageId, $widgets)];
			}
			return [];
		});
		return $record;
	}

	/**
	 * The widgets handed to insertAll(), each as page id, type, title, position, settings,
	 * source, icon and description.
	 *
	 * @param list<WidgetInput> $widgets
	 * @return list<list<mixed>>
	 */
	private static function widgetArgs(int $pageId, array $widgets): array {
		return array_map(static fn (WidgetInput $w): array => [$pageId, $w->type, $w->title, ['gridX' => $w->gridX, 'gridY' => $w->gridY, 'gridWidth' => $w->gridWidth, 'gridHeight' => $w->gridHeight], $w->settings, $w->nodeRelId, $w->icon, $w->description], $widgets);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function dataWidget(int $gridY, mixed $source): array {
		return ['type' => 'data', 'title' => null, 'gridX' => 0, 'gridY' => $gridY, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => $source];
	}

	public function testAnApplicationIsImportedOnceWithEachNodeOnItsOwnTableOrView(): void {
		$exported = [
			'name' => 'Projects',
			'nodes' => [
				['id' => 101, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
				['id' => 102, 'node_id' => 6, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 3],
				['id' => 103, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
				['id' => 104, 'node_id' => 9, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'slug' => 'overview',
				'content' => [['node_rel_id' => 101, 'order' => 10], ['node_rel_id' => 103, 'order' => 20], ['node_rel_id' => 104, 'order' => 30]],
				'widgets' => [
					self::dataWidget(0, ['nodeRelId' => 101]),
					self::dataWidget(5, ['nodeRelId' => 102]),
					self::dataWidget(10, ['nodeRelId' => 103]),
					self::dataWidget(15, ['nodeRelId' => 104]),
				],
			]],
		];
		$record = $this->recordImport();
		$contents = [];
		$this->pageContentMapper->method('insert')->willReturnCallback(static function (PageContent $content) use (&$contents): PageContent {
			$contents[] = $content->getNodeRelId();
			return $content;
		});

		$imported = $this->service->importContext($exported, 'user-1', [5 => 77, 6 => 78], [5 => 90]);

		self::assertSame('user-1', $imported->getOwnerId());
		self::assertSame(
			[[AppInfo::NODE_TYPE_TABLE, 77, 1], [AppInfo::NODE_TYPE_TABLE, 78, 3], [AppInfo::NODE_TYPE_VIEW, 90, 1]],
			array_map(static fn (ApplicationNodeRelation $relation): array => [$relation->getNodeType(), $relation->getNodeId(), $relation->getPermissions()], $record['relations']),
		);
		// the grid page's own contents, then the start page the archive lacked, holding every node
		self::assertSame([501, 503, 501, 502, 503], $contents);
		self::assertSame([501, 502, 503, null], array_column($record['widgets'], 5));
	}

	public function testAnApplicationWithoutImportedNodesIsImportedWithItsPagesAndMenu(): void {
		$record = $this->recordImport();
		$this->logger->expects($this->exactly(3))->method('info')->with('Leaving a node out of an imported application: its table or view was not imported.');
		$this->menuService->expects($this->once())->method('import')->willReturn([]);

		$imported = $this->service->importContext([
			'name' => 'Projects',
			'nodes' => [
				['id' => 101, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_TABLE],
				['id' => 102, 'node_id' => '6', 'node_type' => AppInfo::NODE_TYPE_TABLE],
				['id' => 103, 'node_id' => 6, 'node_type' => 7],
			],
			'pages' => [['id' => 301, 'page_type' => Page::TYPE_GRID, 'slug' => 'notes', 'widgets' => [
				['type' => 'text', 'title' => 'Notes', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi'], 'source' => null],
			]]],
			'menu' => [['title' => 'Site', 'target' => ['url' => 'https://nextcloud.com']]],
		], 'user-1', [6 => 78], [5 => 90]);

		self::assertSame(['user-1', AppInfo::OWNER_TYPE_USER], [$imported->getOwnerId(), $imported->getOwnerType()]);
		self::assertSame([], $record['relations']);
		self::assertSame([Page::TYPE_GRID, Page::TYPE_STARTPAGE], array_map(static fn (Page $page): string => $page->getPageType(), $record['pages']));
		self::assertSame(['Notes'], array_column($record['widgets'], 2));
	}

	public function testABrokenExportFileSkipsTheWidgetInsteadOfFailing(): void {
		$record = $this->recordImport();

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [['id' => [101], 'node_id' => 5, 'node_type' => 0, 'permissions' => 1], ['id' => 102, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [[
				'id' => 301,
				'page_type' => Page::TYPE_GRID,
				'slug' => 'overview',
				'title' => ['Overview'],
				'description' => str_repeat('a', 2001),
				'content' => [['node_rel_id' => [102], 'order' => 10]],
				'widgets' => [
					self::dataWidget(0, ['nodeRelId' => [102]]),
					self::dataWidget(5, 'a source'),
					self::dataWidget(10, ['nodeRelId' => '102']),
					['type' => 'text', 'title' => null, 'description' => str_repeat('a', 2001), 'gridX' => 0, 'gridY' => 15, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null],
					self::dataWidget(20, ['nodeRelId' => 102]),
				],
			]],
		], 'user-1', [5 => 77], []);

		self::assertSame(['overview', null], [$record['pages'][0]->getTitle(), $record['pages'][0]->getDescription()], 'an unusable title falls back to the slug');
		self::assertCount(1, $record['widgets']);
		self::assertSame([20, 502], [$record['widgets'][0][3]['gridY'], $record['widgets'][0][5]]);
	}

	public function testAnImportedNodeOfAnUnknownTypeIsLeftOut(): void {
		$record = $this->recordImport();

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [
				['id' => 101, 'node_id' => 4, 'node_type' => 'view', 'permissions' => 1],
				['id' => 102, 'node_id' => 4, 'node_type' => ['x'], 'permissions' => 1],
				['id' => 103, 'node_id' => 4, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
			],
			'pages' => [['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'home', 'content' => []]],
		], 'user-1', [4 => 77], [4 => 90]);

		self::assertSame([[AppInfo::NODE_TYPE_VIEW, 90]], array_map(static fn (ApplicationNodeRelation $relation): array => [$relation->getNodeType(), $relation->getNodeId()], $record['relations']));
	}

	public function testAnImportedPageKeepsAtMostTheMaximumNumberOfWidgets(): void {
		$record = $this->recordImport();
		$widgets = [];
		for ($i = 0; $i < GridWidgetTypes::MAX_WIDGETS_PER_PAGE + 5; $i++) {
			$widgets[] = ['type' => 'text', 'title' => null, 'gridX' => 0, 'gridY' => $i * 2, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => [], 'source' => null];
		}

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1]],
			'pages' => [['id' => 301, 'page_type' => Page::TYPE_GRID, 'slug' => 'one', 'content' => [], 'widgets' => $widgets]],
		], 'user-1', [5 => 77], []);

		self::assertCount(GridWidgetTypes::MAX_WIDGETS_PER_PAGE, $record['widgets']);
	}

	public function testAnEmptyMenuIsNotImported(): void {
		$this->recordImport();
		$this->contextMapper->expects($this->never())->method('findById');
		$this->menuService->expects($this->never())->method('import');

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [['id' => 101, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1]],
			'menu' => [],
		], 'user-1', [5 => 77], []);
	}

	public function testAMenuItemFindsItsViewByUuidAmongTheNodesOfTheApplication(): void {
		$record = $this->recordImport();
		$this->contextMapper->expects($this->never())->method('findById');
		$this->viewMapper->expects($this->never())->method('findByUuid');
		$nodeRelIdOf = null;
		$this->menuService->expects($this->once())->method('import')
			->willReturnCallback(static function (Application $context, array $menu, \Closure $resolve) use (&$nodeRelIdOf): array {
				$nodeRelIdOf = $resolve;
				return [];
			});

		$this->service->importContext([
			'name' => 'Projects',
			'nodes' => [
				['id' => 101, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
				['id' => 102, 'node_id' => 6, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
			],
			'menu' => [['title' => 'Team', 'target' => ['view' => 'shared-uuid']]],
		], 'user-1', [5 => 77], [6 => 90, 7 => 91], ['table' => ['table-uuid' => [77]], 'view' => ['shared-uuid' => [91, 90]]]);

		self::assertSame([501, 502], array_map(static fn (ApplicationNodeRelation $relation): int => $relation->getId(), $record['relations']));
		self::assertSame(
			[502, 501, null, null],
			[$nodeRelIdOf('view', 'shared-uuid'), $nodeRelIdOf('table', 'table-uuid'), $nodeRelIdOf('table', 'shared-uuid'), $nodeRelIdOf('view', 'unknown-uuid')],
		);
	}

	private function callPrivate(string $method, mixed ...$args): mixed {
		return (new \ReflectionMethod(ApplicationService::class, $method))->invoke($this->service, ...$args);
	}

	private static function stageColumn(int $id, string $technicalName): Column {
		$column = new Column();
		$column->id = $id;
		$column->setTableId(5);
		$column->setTechnicalName($technicalName);
		return $column;
	}

	public function testAnExportNamesTheStageColumnByItsTechnicalName(): void {
		$this->columnMapper->method('find')->willReturnCallback(static fn (int $id): Column => $id === 41 ? self::stageColumn(41, 'status') : throw new DoesNotExistException('gone'));
		$pages = [2 => ['widgets' => [
			['type' => 'stages', 'settings' => ['column' => 41, 'order' => 'options']],
			['type' => 'stages', 'settings' => ['column' => 99, 'order' => 'options']],
			['type' => 'text', 'settings' => ['text' => '41']],
		]]];

		$exported = $this->callPrivate('exportColumnNames', $pages);

		$this->assertSame('status', $exported[2]['widgets'][0]['settings']['column']);
		$this->assertNull($exported[2]['widgets'][1]['settings']['column'], 'a column that is gone is left empty');
		$this->assertSame(['text' => '41'], $exported[2]['widgets'][2]['settings']);
	}

	public function testAnImportFindsTheStageColumnByItsTechnicalNameInTheTableItShows(): void {
		$this->columnMapper->method('findAllByTable')->with(5)->willReturn([self::stageColumn(77, 'status'), self::stageColumn(78, 'owner')]);
		$view = new View();
		$view->setTableId(5);
		$this->viewMapper->method('find')->with(9)->willReturn($view);
		$widget = ['type' => 'stages', 'settings' => ['column' => 'status']];

		$this->assertSame(77, $this->callPrivate('importedColumns', $widget, [AppInfo::NODE_TYPE_TABLE, 5])['settings']['column']);
		$this->assertSame(77, $this->callPrivate('importedColumns', $widget, [AppInfo::NODE_TYPE_VIEW, 9])['settings']['column'], 'a view takes the column from its table');
		$this->assertNull($this->callPrivate('importedColumns', ['type' => 'stages', 'settings' => ['column' => 'missing']], [AppInfo::NODE_TYPE_TABLE, 5])['settings']['column']);
		$this->assertNull($this->callPrivate('importedColumns', ['type' => 'stages', 'settings' => ['column' => 41]], [AppInfo::NODE_TYPE_TABLE, 5])['settings']['column'], 'an id of the exporting instance is never kept');
		$this->assertNull($this->callPrivate('importedColumns', $widget, null)['settings']['column'], 'without a source there is no column');
	}

	public function testImportingSchemePagesKeepsWhatCanBeUsedAndSkipsTheRestWithAReason(): void {
		$context = new Application();
		$context->id = 7;
		$context->setName('Intake portal');
		$context->setOwnerId('user-1');
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$context->setNodes([]);
		$context->setPages([
			301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'dashboard', 'title' => null, 'icon' => null, 'description' => null, 'content' => []],
			302 => ['id' => 302, 'page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'title' => 'Overview', 'icon' => 'star', 'description' => null, 'content' => []],
		]);
		// once to resolve the nodes, once in update(), once after it for the pages and the menu, once for the answer
		$this->contextMapper->expects($this->exactly(4))->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->pageMapper->expects($this->never())->method('findById');
		$raised = [];
		$this->pageMapper->method('raiseVersion')->willReturnCallback(static function (int $pageId, ?int $expected) use (&$raised): bool {
			$raised[] = [$pageId, $expected];
			return true;
		});
		$updated = [];
		$this->pageMapper->method('update')->willReturnCallback(static function (Page $page) use (&$updated): Page {
			$updated[] = [$page->getId(), $page->getTitle(), $page->getIcon(), array_keys($page->getUpdatedFields())];
			return $page;
		});
		$inserted = [];
		$settings = [];
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page) use (&$inserted, &$settings): Page {
			$page->id = 400 + count($inserted);
			$settings[$page->id] = $page->getSettings();
			$inserted[] = [$page->getSlug(), $page->getTitle(), $page->getPageType()];
			return $page;
		});
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page) use (&$inserted, &$settings): Page {
			$page->id = 400 + count($inserted);
			$settings[$page->id] = $page->getSettings();
			$page->setSlug('page_' . $page->getId());
			$inserted[] = ['page_' . $page->getId(), $page->getTitle(), $page->getPageType()];
			return $page;
		});
		$synced = [];
		$widgetsOf = static fn (array $widgets): array => array_map(static fn (WidgetInput $widget): array => [$widget->type, $widget->title, $widget->nodeRelId], $widgets);
		$styles = [];
		$this->widgetService->method('keepUnchangedWidgets')->willReturnArgument(1);
		$this->widgetService->method('syncPage')->willReturnCallback(static function (int $pageId, array $widgets) use (&$synced, &$styles, $widgetsOf): array {
			$synced[$pageId] = $widgetsOf($widgets);
			$styles[$pageId] = array_map(static fn (WidgetInput $widget): ?array => $widget->style?->jsonSerialize(), $widgets);
			return [];
		});
		$this->widgetService->method('insertAll')->willReturnCallback(static function (int $pageId, array $widgets) use (&$synced, $widgetsOf): array {
			$synced[$pageId] = $widgetsOf($widgets);
			return [];
		});
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});
		$text = static fn (?string $title): array => ['type' => 'text', 'title' => $title, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi']];

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', null, [
			['page_type' => Page::TYPE_STARTPAGE, 'slug' => 'dashboard', 'title' => 'Home', 'icon' => 'star', 'widgets' => [['style' => ['background' => 'primary']] + $text('On the start page')]],
			['page_type' => Page::TYPE_STARTPAGE, 'title' => 'Second start'],
			['page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'title' => 'Overview', 'icon' => 'star', 'widgets' => [
				['id' => '12', 'icon' => 'no-such-icon', 'style' => ['background' => '#123456']] + $text('Kept'),
				['type' => 'data', 'title' => 'Without source', 'gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => null],
				['type' => 'data', 'title' => 'Old source', 'gridX' => 0, 'gridY' => 7, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['nodeRelId' => 5]],
				['type' => 'data', 'title' => 'Not a resource', 'gridX' => 0, 'gridY' => 7, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['targetType' => 'table', 'targetUuid' => 'elsewhere']],
				['type' => 'radar', 'title' => 'Unknown type', 'gridX' => 0, 'gridY' => 12, 'gridWidth' => 12, 'gridHeight' => 5],
			]],
			['page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'title' => '   '],
			['page_type' => 'kanban'],
			['page_type' => Page::TYPE_GRID, 'slug' => 'reports', 'title' => 'Reports', 'widgets' => array_fill(0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE + 50, $text(null))],
			['page_type' => Page::TYPE_LIST, 'slug' => 'cases', 'title' => 'Cases', 'targetType' => 'view', 'targetUuid' => 'elsewhere'],
			['page_type' => Page::TYPE_ROADMAP, 'slug' => 'overview', 'title' => 'Roadmap', 'settings' => ['features' => [['title' => 'Export']], 'roadmap' => [['title' => 'Charts', 'status' => 'planned']]]],
			['page_type' => Page::TYPE_ROADMAP, 'slug' => 'later', 'title' => 'Later', 'settings' => ['features' => [], 'roadmap' => [['title' => 'Charts', 'status' => 'someday']]]],
		]);

		$this->assertSame([[301, null], [302, null]], $raised);
		$this->assertSame([[301, 'Home', 'star', ['title', 'icon']], [400, 'page_400', null, ['title']]], $updated);
		$this->assertSame([['page_400', null, Page::TYPE_GRID], ['reports', 'Reports', Page::TYPE_GRID], ['page_402', 'Roadmap', Page::TYPE_ROADMAP]], $inserted);
		$this->assertNull($settings[400]);
		$this->assertSame(['features' => [['title' => 'Export', 'description' => '']], 'roadmap' => [['title' => 'Charts', 'description' => '', 'status' => 'planned']]], json_decode((string)$settings[402], true));
		$this->assertSame([], $synced[402]);
		$this->assertSame([['text', 'On the start page', null]], $synced[301]);
		$this->assertSame([['text', 'Kept', null], ['data', 'Without source', null], ['data', 'Old source', null], ['data', 'Not a resource', null]], $synced[302]);
		$this->assertSame([], $synced[400]);
		$this->assertCount(GridWidgetTypes::MAX_WIDGETS_PER_PAGE, $synced[401]);
		$this->assertSame([['background' => 'primary', 'border' => null]], $styles[301]);
		$this->assertSame([null, null, null, null], $styles[302]);
		$this->assertSame([
			'Dropping an imported widget style: The widget background must be one of the theme colours primary, success, warning, error, background-dark.',
			'Skipping page 1 of an imported scheme: an application has one start page',
			'Skipping widget 4 of page 2 of an imported scheme: Unknown widget type "radar", expected one of: header, text, data, objecttable, cardgrid, map, relatedrows, tables, banner, label, divider, row, tabs, container, image, video, stages, stat, delta, gauge, statsblock, chart, stackedbar, pagefilter, link, links, quicklinks, tile, menu',
			'Skipping page 4 of an imported scheme: its type is not startpage, grid, settings, detail, form, list, roadmap',
			'Skipping page 5 of an imported scheme: 50 widgets past the limit of 100 widgets of a page',
			'Skipping page 6 of an imported scheme: the table or view of a list page is not in the application',
			'Skipping page 8 of an imported scheme: its roadmap entries are not valid: A roadmap item has the status inProgress, planned, done.',
		], $warnings);
	}

	public function testASchemePageWithAnAutomaticSlugUpdatesThePageThatHasIt(): void {
		$context = new Application();
		$context->id = 7;
		$context->setName('Intake portal');
		$context->setOwnerId('user-1');
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$context->setNodes([]);
		$context->setPages([
			301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'dashboard', 'title' => null, 'icon' => null, 'description' => null, 'content' => []],
			302 => ['id' => 302, 'page_type' => Page::TYPE_GRID, 'slug' => 'page_302', 'title' => 'Mine', 'icon' => null, 'description' => null, 'content' => []],
		]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('update')->willReturnArgument(0);
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');
		$this->pageMapper->expects($this->never())->method('insert');
		$this->widgetService->expects($this->once())->method('syncPage')->with(302, []);

		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', null, [
			['page_type' => Page::TYPE_GRID, 'slug' => 'page_302', 'title' => 'Theirs'],
		]);
	}

	public function testASchemeBringsAtMostTheMaximumNumberOfPages(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			$page->id = 500;
			return $page;
		});
		$this->widgetService->expects($this->exactly(ApplicationService::MAX_SCHEME_PAGES))->method('insertAll');
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		$pages = [];
		for ($i = 0; $i < ApplicationService::MAX_SCHEME_PAGES + 30; $i++) {
			$pages[] = ['page_type' => Page::TYPE_GRID, 'slug' => 'page' . $i, 'title' => 'Page ' . $i];
		}
		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => []], 'user-1', null, $pages);

		$this->assertSame(['Skipping page 50 of an imported scheme: 30 pages past the limit of 50 pages of a scheme'], $warnings);
	}

	private const TABLE_UUID = '0195f1a0-0000-7000-8000-000000000001';
	private const OTHER_TABLE_UUID = '0195f1a0-0000-7000-8000-000000000002';
	private const VIEW_UUID = '0195f1a0-0000-7000-8000-000000000003';
	private const NEW_TABLE_UUID = '0195f1a0-0000-7000-8000-000000000004';
	private const NEW_VIEW_UUID = '0195f1a0-0000-7000-8000-000000000005';
	private const UNAVAILABLE = 'Node 0 of the scheme is not a table or view that is here and can be managed by the user.';

	/**
	 * @return array<string, array{mixed, ?int}>
	 */
	public static function tablesThatCannotBeModified(): array {
		return [
			'not here' => [self::TABLE_UUID, null],
			'here but cannot be managed' => [self::TABLE_UUID, 5],
			'a uuid that is not a string' => [123, 5],
			'a string that is not a uuid' => ['some-uuid', 5],
		];
	}

	/**
	 * @dataProvider tablesThatCannotBeModified
	 */
	public function testImportingASchemeRefusesToModifyATableThatIsNotHereOrCannotBeManagedBeforeWriting(mixed $uuid, ?int $tableId): void {
		$this->tableMapper->method('findAllByUuids')->willReturn($tableId === null ? [] : [$this->table($tableId, self::TABLE_UUID)]);
		$this->permissionsService->method('canManageTable')->willReturn(false);
		$tableService = $this->replaceService(TableService::class);
		$tableService->expects($this->never())->method('importTable');
		$tableService->expects($this->never())->method('updateTableStructure');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The table ' . (is_string($uuid) ? $uuid : 'at position 0') . ' to modify is not here or cannot be managed by the user.');
		$this->service->importScheme(7, 'Intake', 'star', '', [], [
			'addTables' => [$this->tableScheme(self::NEW_TABLE_UUID)],
			'modifyTables' => [$this->tableScheme($uuid)],
		], 'user-1');
	}

	public function testImportingASchemeModifiesATableTheUserCanManage(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithNodes([]));
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->tableMapper->method('findAllByUuids')->willReturn([$this->table(5, self::TABLE_UUID), $this->table(6, self::OTHER_TABLE_UUID)]);
		$this->permissionsService->method('canManageTable')->willReturnCallback(static fn (Table $table): bool => $table->getId() === 5);
		$tableService = $this->replaceService(TableService::class);

		$tableService->expects($this->once())->method('updateTableStructure')->with(5);
		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => [$this->tableScheme(self::TABLE_UUID)]], 'user-1');

		$this->expectException(BadRequestError::class);
		$this->service->importScheme(7, 'Intake', 'star', '', [], ['addTables' => [], 'modifyTables' => [$this->tableScheme(self::OTHER_TABLE_UUID)]], 'user-1');
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function nodesThatCannotBeImported(): array {
		return [
			'a table that is not here' => [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => self::OTHER_TABLE_UUID, 'permissions' => 1]],
			'a table that cannot be managed' => [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => self::TABLE_UUID, 'permissions' => 1]],
			'a view that cannot be managed' => [['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => self::VIEW_UUID, 'permissions' => 1]],
			'a uuid that is not a string' => [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => 123, 'permissions' => 1]],
			'a string that is not a uuid' => [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => 'some-uuid', 'permissions' => 1]],
			'no uuid' => [['node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1]],
			'a node type that is a string' => [['node_type' => '0', 'node_uuid' => self::TABLE_UUID, 'permissions' => 1]],
			'not an object' => ['table'],
		];
	}

	/**
	 * @dataProvider nodesThatCannotBeImported
	 */
	public function testImportingASchemeRefusesANodeThatCannotBeImportedAlikeBeforeWriting(mixed $node): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithNodes([]));
		$this->tableMapper->method('findAllByUuids')->willReturnCallback(fn (array $uuids): array => in_array(self::TABLE_UUID, $uuids, true) ? [$this->table(5, self::TABLE_UUID)] : []);
		$this->viewMapper->method('findAllByUuids')->willReturnCallback(fn (array $uuids): array => in_array(self::VIEW_UUID, $uuids, true) ? [$this->view(6, 5, self::VIEW_UUID)] : []);
		$this->permissionsService->method('canManageTable')->willReturn(false);
		$this->permissionsService->method('canManageView')->willReturn(false);
		$tableService = $this->replaceService(TableService::class);
		$tableService->expects($this->never())->method('importTable');
		$this->contextNodeRelMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage(self::UNAVAILABLE);
		$this->service->importScheme(7, 'Intake', 'star', '', [$node], ['addTables' => [$this->tableScheme(self::NEW_TABLE_UUID)], 'modifyTables' => []], 'user-1');
	}

	public function testImportingASchemeLooksUpEachUuidOnceAndCountsTheNodesItRefuses(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithNodes([]));
		$this->tableMapper->expects($this->once())->method('findAllByUuids')->with([self::TABLE_UUID, self::OTHER_TABLE_UUID])->willReturn([]);
		$this->viewMapper->expects($this->never())->method('findAllByUuids');
		$node = static fn (string $uuid): array => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => $uuid, 'permissions' => 1];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage(self::UNAVAILABLE . ' 2 more nodes cannot be imported either.');
		$this->service->importScheme(7, 'Intake', 'star', '', [$node(self::TABLE_UUID), $node(self::OTHER_TABLE_UUID), $node(self::TABLE_UUID)], ['addTables' => [], 'modifyTables' => []], 'user-1');
	}

	public function testImportingASchemeRefusesMoreNodesThanItTakesBeforeLookingThemUp(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithNodes([]));
		$this->tableMapper->expects($this->never())->method('findAllByUuids');
		$nodes = array_fill(0, ApplicationService::MAX_SCHEME_NODES + 1, ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => self::TABLE_UUID, 'permissions' => 1]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('A scheme has at most ' . ApplicationService::MAX_SCHEME_NODES . ' nodes.');
		$this->service->importScheme(7, 'Intake', 'star', '', $nodes, ['addTables' => [], 'modifyTables' => []], 'user-1');
	}

	public function testImportingASchemeKeepsACurrentNodeAndAddsManageableAndImportedOnes(): void {
		// table 3 is a node of the application the user cannot manage, table 4 and view 9 can be managed
		$before = $this->contextWithNodes([101 => ['id' => 101, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1]]);
		$after = $this->contextWithNodes([
			101 => ['id' => 101, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			202 => ['id' => 202, 'node_id' => 20, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			203 => ['id' => 203, 'node_id' => 21, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
		]);
		// the check reads the application without its other pages, the menu import reads it after the update
		$this->contextMapper->method('findById')->willReturnCallback(static fn (int $id, ?string $userId = null, bool $withAllPages = true): Application => $withAllPages ? $after : $before);
		$this->tableMapper->method('findAllByUuids')->with([self::TABLE_UUID, self::OTHER_TABLE_UUID])
			->willReturn([$this->table(3, self::TABLE_UUID), $this->table(4, self::OTHER_TABLE_UUID)]);
		// two views have the uuid, the user can manage one of them
		$this->viewMapper->method('findAllByUuids')->with([self::VIEW_UUID])
			->willReturn([$this->view(8, 3, self::VIEW_UUID), $this->view(9, 4, self::VIEW_UUID)]);
		$this->permissionsService->method('canManageTable')->willReturnCallback(static fn (Table $table): bool => $table->getId() === 4);
		$this->permissionsService->method('canManageView')->willReturnCallback(static fn (View $view): bool => $view->getId() === 9);
		$tableService = $this->replaceService(TableService::class);
		$tableService->expects($this->once())->method('importTable')->willReturn($this->table(20, self::NEW_TABLE_UUID));
		$viewService = $this->replaceService(ViewService::class);
		$viewService->expects($this->once())->method('importView')->with(20)->willReturn($this->view(21, 20, self::NEW_VIEW_UUID));
		$this->replaceService(ColumnService::class)->method('findAllByTable')->willReturn([]);
		$nodeRelIdOf = null;
		$this->menuService->method('import')->willReturnCallback(static function (Application $context, array $menu, \Closure $nodeRelIds) use (&$nodeRelIdOf): array {
			$nodeRelIdOf = $nodeRelIds;
			return [];
		});
		$node = static fn (int $type, string $uuid): array => ['node_type' => $type, 'node_uuid' => $uuid, 'permissions' => 1];
		$viewScheme = ['uuid' => self::NEW_VIEW_UUID, 'title' => 'Open', 'emoji' => null, 'columnSettings' => [], 'sort' => [], 'filter' => []];

		$service = $this->getMockBuilder(ApplicationService::class)->setConstructorArgs($this->serviceArguments)->onlyMethods(['update'])->getMock();
		$service->expects($this->once())->method('update')
			->with(7, 'user-1', 'Intake', 'star', '', [
				['id' => 3, 'type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
				['id' => 4, 'type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
				['id' => 9, 'type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
				['id' => 20, 'type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
				['id' => 21, 'type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
			])
			->willReturn($after);

		$service->importScheme(7, 'Intake', 'star', '', [
			$node(AppInfo::NODE_TYPE_TABLE, self::TABLE_UUID),
			$node(AppInfo::NODE_TYPE_TABLE, self::OTHER_TABLE_UUID),
			$node(AppInfo::NODE_TYPE_VIEW, self::VIEW_UUID),
			$node(AppInfo::NODE_TYPE_TABLE, self::NEW_TABLE_UUID),
			$node(AppInfo::NODE_TYPE_VIEW, self::NEW_VIEW_UUID),
		], ['addTables' => [$this->tableScheme(self::NEW_TABLE_UUID, [$viewScheme])], 'modifyTables' => []], 'user-1', []);

		$this->assertSame([101, 202, 203, null], [
			$nodeRelIdOf('table', self::TABLE_UUID),
			$nodeRelIdOf('table', self::NEW_TABLE_UUID),
			$nodeRelIdOf('view', self::NEW_VIEW_UUID),
			$nodeRelIdOf('view', self::OTHER_TABLE_UUID),
		]);
	}

	public function testUpdateAcceptsWhatTheImportKeepsAsANodeOfTheApplication(): void {
		// the update itself, not a mock: a current node the user cannot manage is kept
		$context = $this->contextWithNodes([101 => ['id' => 101, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1]]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->tableMapper->method('findAllByUuids')->willReturn([$this->table(3, self::TABLE_UUID)]);
		$this->permissionsService->method('canManageTable')->willReturn(false);
		$this->permissionsService->method('canManageNodeById')->willReturn(false);
		$this->contextNodeRelMapper->expects($this->never())->method('insert');
		$this->contextNodeRelMapper->expects($this->never())->method('delete');

		$imported = $this->service->importScheme(7, 'Intake', 'star', '', [
			['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => self::TABLE_UUID, 'permissions' => 1],
		], ['addTables' => [], 'modifyTables' => []], 'user-1')['context'];

		$this->assertSame([101], array_keys($imported->getNodes()));
	}

	public function testImportingASchemeRefusesAViewUuidThatMatchesSeveralManageableViews(): void {
		$this->contextMapper->method('findById')->willReturn($this->contextWithNodes([]));
		$this->viewMapper->method('findAllByUuids')->willReturn([$this->view(8, 3, self::VIEW_UUID), $this->view(9, 4, self::VIEW_UUID)]);
		$this->permissionsService->method('canManageView')->willReturn(true);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Node 0 of the scheme matches more than one view here that the user can manage.');
		$this->service->importScheme(7, 'Intake', 'star', '', [['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => self::VIEW_UUID, 'permissions' => 1]], ['addTables' => [], 'modifyTables' => []], 'user-1');
	}

	/**
	 * @param array<int, array<string, int>> $nodes
	 */
	private function contextWithNodes(array $nodes): Application {
		$context = new Application();
		$context->id = 7;
		$context->setNodes($nodes);
		$context->setPages([301 => ['id' => 301, 'page_type' => Page::TYPE_STARTPAGE, 'content' => []]]);
		return $context;
	}

	private function table(int $id, string $uuid): Table {
		$table = new Table();
		$table->id = $id;
		$table->setUuid($uuid);
		return $table;
	}

	private function view(int $id, int $tableId, string $uuid): View {
		$view = new View();
		$view->id = $id;
		$view->setTableId($tableId);
		$view->setUuid($uuid);
		return $view;
	}

	/**
	 * @param list<array<string, mixed>> $views
	 * @return array<string, mixed>
	 */
	private function tableScheme(mixed $uuid, array $views = []): array {
		return ['uuid' => $uuid, 'title' => 'T', 'emoji' => null, 'description' => '', 'archived' => false, 'columns' => [], 'views' => $views, 'columnOrder' => [], 'sort' => []];
	}
}
