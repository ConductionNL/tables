<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use InvalidArgumentException;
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
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\PageListSettings;
use OCA\Tables\Helper\PageSidebar;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\ColumnSettings;
use OCA\Tables\Model\ContextScheme;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RoadmapSettings;
use OCA\Tables\Model\SortRuleSet;
use OCA\Tables\Model\ViewSettings;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Model\WidgetStyle;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\ContextNodeInput;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

class ApplicationService {
	/** The most pages a scheme import brings; the rest are skipped. */
	public const MAX_SCHEME_PAGES = 50;

	/** The page types an export or a scheme can bring along */
	private const IMPORTABLE_PAGE_TYPES = [Page::TYPE_STARTPAGE, Page::TYPE_GRID, Page::TYPE_SETTINGS, Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST, Page::TYPE_ROADMAP];

	/** The most nodes a scheme import takes */
	public const MAX_SCHEME_NODES = 1_000;

	private const NODE_UNAVAILABLE = 'is not a table or view that is here and can be managed by the user';
	private const NODE_AMBIGUOUS = 'matches more than one view here that the user can manage';

	public function __construct(
		private ApplicationMapper $applicationMapper,
		private ApplicationNodeRelationMapper $contextNodeRelMapper,
		private PageMapper $pageMapper,
		private PageContentMapper $pageContentMapper,
		private LoggerInterface $logger,
		private PermissionsService $permissionsService,
		private IUserManager $userManager,
		private AuditLogServiceInterface $auditLogService,
		private IDBConnection $dbc,
		private ShareService $shareService,
		private bool $isCLI,
		protected INavigationManager $navigationManager,
		protected IURLGenerator $urlGenerator,
		private TableMapper $tableMapper,
		private ViewMapper $viewMapper,
		private WidgetService $widgetService,
		private GridWidgetTypes $gridWidgetTypes,
		private MenuItemMapper $menuItemMapper,
		private MenuService $menuService,
		private ApplicationSettingsService $contextSettingsService,
		private ApplicationPreferencesService $contextPreferencesService,
		private PageFilterService $pageFilterService,
		private ColumnMapper $columnMapper,
	) {
	}

	use TTransactional;

	/**
	 * @return Application[]
	 * @throws Exception
	 * @throws InternalError
	 */
	public function findAll(?string $userId, bool $withAllPages = true): array {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}
		$contexts = $this->applicationMapper->findAll($userId, $withAllPages);
		if ($userId !== null && $contexts !== []) {
			$limited = $this->pageMapper->findGroupsByContextIds(array_values(array_map(static fn (Application $context): int => $context->getId(), $contexts)));
			foreach ($contexts as $context) {
				$this->applyPageGroups($context, $userId, $limited[$context->getId()] ?? []);
			}
		}
		return $contexts;
	}

	public function findForNavigation(string $userId): array {
		return $this->applicationMapper->findForNavBar($userId);
	}

	public function addToNavigation(string $userId): void {
		$contexts = $this->findForNavigation($userId);
		foreach ($contexts as $context) {
			$iconRelPath = 'material/' . $context->getIcon() . '.svg';
			if (file_exists(__DIR__ . '/../../img/' . $iconRelPath)) {
				$iconUrl = $this->urlGenerator->imagePath(AppInfo::APP_ID, $iconRelPath);
			} else {
				$iconUrl = $this->urlGenerator->imagePath('core', 'places/default-app-icon.svg');
			}

			$contextUrl = $this->urlGenerator->linkToRoute('tables.page.context', ['contextId' => $context->getId()]);

			$this->navigationManager->add([
				'id' => AppInfo::APP_ID . '_application_' . $context->getId(),
				'name' => $context->getName(),
				'href' => $contextUrl,
				'icon' => $iconUrl,
				'order' => 500,
				'type' => 'link',
			]);
		}
	}

	/**
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findById(int $id, ?string $userId, bool $withAllPages = true): Application {
		if ($userId !== null && trim($userId) === '') {
			$userId = null;
		}
		if ($userId === null && !$this->isCLI) {
			$error = 'Try to set no user in context, but request is not allowed.';
			$this->logger->warning($error);
			throw new InternalError($error);
		}

		$context = $this->applicationMapper->findById($id, $userId, $withAllPages);
		if ($userId !== null) {
			$this->applyPageGroups($context, $userId, $this->pageMapper->findGroupsByContextId($context->getId()));
		}
		return $context;
	}

	/**
	 * Managers get every page with the groups it is limited to; anyone else gets only the
	 * pages their groups let them see. The application says which of the two the user is.
	 *
	 * @param array<int, string> $limited stored groups of the limited pages, by page id
	 */
	private function applyPageGroups(Application $context, string $userId, array $limited): void {
		$canManage = $this->permissionsService->canManageContext($context, $userId);
		$context->setCanManage($canManage);
		if ($canManage) {
			$this->addPageGroups($context, $limited);
		} else {
			$this->leaveOutHiddenPages($context, $userId, $limited);
		}
	}

	/**
	 * Gives each page of the application the groups it is limited to, for its managers.
	 *
	 * @param array<int, string> $limited stored groups of the limited pages, by page id
	 */
	private function addPageGroups(Application $context, array $limited): void {
		if ($limited === []) {
			return;
		}
		$pages = $context->getPages() ?? [];
		foreach ($limited as $pageId => $stored) {
			$groups = GroupVisibility::decode($stored);
			if ($groups !== null && isset($pages[$pageId]) && is_array($pages[$pageId])) {
				$pages[$pageId]['groups'] = $groups;
			}
		}
		$context->setPages($pages);
	}

	/**
	 * Leaves the pages limited to groups the member is in none of out of the application.
	 * The groups never grant access to data; they only keep a role's screen clean.
	 *
	 * @param array<int, string> $limited stored groups of the limited pages, by page id
	 */
	private function leaveOutHiddenPages(Application $context, string $userId, array $limited): void {
		if ($limited === []) {
			return;
		}
		$userGroupIds = $this->permissionsService->getUserGroupIds($userId);
		$pages = $context->getPages() ?? [];
		foreach ($limited as $pageId => $stored) {
			if (!GroupVisibility::allows(GroupVisibility::decode($stored), $userGroupIds)) {
				unset($pages[$pageId]);
			}
		}
		$context->setPages($pages);
	}

	/**
	 * Creates an application with its start page and a menu of one item, without a
	 * title, opening the start page.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param ?string $slug unique on the instance; application_{id} when null
	 * @throws Exception|PermissionError|InvalidArgumentException|BadRequestError
	 */
	public function create(string $name, string $iconName, string $description, array $nodes, string $ownerId, int $ownerType, ?string $slug = null): Application {
		if ($slug !== null) {
			$this->assertApplicationSlugValid($slug);
		}

		$context = new Application();
		$context->setName(trim($name));
		$context->setIcon(trim($iconName));
		$context->setDescription(trim($description));
		$context->setOwnerId($ownerId);
		$context->setOwnerType($ownerType);

		$this->atomic(function () use ($context, $nodes, $slug): void {
			$this->insertContext($context, $slug);

			if (!empty($nodes)) {
				$context->resetUpdatedFields();
				$this->insertNodesFromArray($context, $nodes);
			}
			$this->insertPage($context);

			$this->menuItemMapper->insert(MenuItem::forStartPage($context->getId(), (int)array_key_first($context->getPages())));
		}, $this->dbc);
		$this->auditLogService->log(Operation::ContextCreated, 'Tables application with ID %s was created for user %s', [
			'contextId' => $context->getId(),
			'ownerId' => $ownerId,
			'nodes' => array_map(static fn (array $node): array => ['nodeType' => (int)$node['type'], 'nodeId' => (int)$node['id']], $nodes),
		]);

		return $context;
	}

	/**
	 * Slugs are fixed once given: the application and a node it keeps cannot get a
	 * new slug. A node gets another slug only by being removed and added again,
	 * which deletes its menu items, widget sources and page placements and gives
	 * it a new relation id. The slugs in the request are checked against the nodes the
	 * application has after the update, before anything is written, so an added
	 * node can take the slug of a node removed in the same request. All changes
	 * are written in one transaction.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param ?string $slug the current slug of the application; another slug is refused
	 * @throws Exception
	 * @throws DoesNotExistException
	 * @throws PermissionError|MultipleObjectsReturnedException|BadRequestError
	 */
	public function update(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug = null, bool $slugsFromScheme = false): Application {
		return $this->updateAndLog($contextId, $userId, $name, $iconName, $description, $nodes, $slug, $slugsFromScheme);
	}

	/**
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>|null $nodes
	 * @param bool $slugsFromScheme whether a new node whose slug cannot be used gets the default slug, instead of the update being refused
	 * @throws Exception|PermissionError|NotFoundError|BadRequestError
	 */
	private function updateAndLog(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug, bool $slugsFromScheme): Application {
		// a refused or failing request changes nothing
		[$context, $changes] = $this->atomic(fn (): array => $this->updateInTransaction($contextId, $userId, $name, $iconName, $description, $nodes, $slug, $slugsFromScheme), $this->dbc);
		$this->auditLogService->log(Operation::ContextUpdated, 'Tables application with ID %s was updated', ['contextId' => $contextId] + $changes);
		return $context;
	}

	/**
	 * @return array{Application, array{addedNodes: list<array{nodeType: int, nodeId: int, permissions: int}>, removedNodes: list<array{nodeType: int, nodeId: int}>, updatedNodes: list<array{nodeType: int, nodeId: int, previousPermissions: int, permissions: int}>}} the saved application and what changed, for the audit log
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>|null $nodes
	 * @throws Exception|PermissionError|NotFoundError|BadRequestError
	 */
	private function updateInTransaction(int $contextId, string $userId, ?string $name, ?string $iconName, ?string $description, ?array $nodes, ?string $slug, bool $slugsFromScheme): array {
		$this->applicationMapper->lock($contextId);
		$context = $this->applicationMapper->findById($contextId, $userId);

		if ($slug !== null && $slug !== $context->getSlug()) {
			throw new BadRequestError('The slug of an application cannot be changed.');
		}

		if ($name !== null) {
			$context->setName(trim($name));
		}
		if ($iconName !== null) {
			$context->setIcon(trim($iconName));
		}
		if ($description !== null) {
			$context->setDescription(trim($description));
		}

		$keptSlugs = [];
		if ($nodes !== null) {
			$keptSlugs = $this->slugsKeptByUpdate($contextId, $context->getNodes() ?? [], $nodes);
			if ($slugsFromScheme) {
				$nodes = $this->withImportableNodeSlugs($nodes, $context->getNodes() ?? [], $keptSlugs);
			}
			$this->assertNodeSlugsAfterUpdate($context->getNodes() ?? [], $nodes, $keptSlugs);
		}

		$hasUpdatedNodeInformation = false;
		$addedNodes = [];
		$removedNodes = [];
		$updatedNodes = [];
		if ($nodes !== null) {
			$currentNodes = $context->getNodes();
			$currentPages = $context->getPages();

			$nodesBeingRemoved = [];
			$nodesBeingAdded = [];
			$nodesBeingKept = [];
			$nodeOrders = [];

			// new node relationships do not have an ID. We can recognize them
			// through their nodeType and nodeIds. For this we need to transform
			// the known relationships` keys to a compatible format.
			$oldNodeResolvableIdMapper = self::relationIdsByNodeKey($currentNodes);

			foreach ($nodes as $index => $node) {
				$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
				$nodeOrders[$key] = isset($node['order']) ? (int)$node['order'] : ($index + 1) * 10;
				if (isset($oldNodeResolvableIdMapper[$key])) {
					$nodesBeingKept[$key] = $node;
					// a node that is kept without permissions keeps the ones it has
					if (isset($node['permissions']) && $node['permissions'] !== $currentNodes[$oldNodeResolvableIdMapper[$key]]['permissions']) {
						$nodeRel = $this->contextNodeRelMapper->findById($currentNodes[$oldNodeResolvableIdMapper[$key]]['id']);
						$updatedNodes[] = [
							'nodeType' => $nodeRel->getNodeType(),
							'nodeId' => $nodeRel->getNodeId(),
							'previousPermissions' => $nodeRel->getPermissions(),
							'permissions' => (int)$node['permissions'],
						];
						$nodeRel->setPermissions($node['permissions']);
						$this->contextNodeRelMapper->update($nodeRel);
						$currentNodes[$oldNodeResolvableIdMapper[$key]]['permissions'] = $nodeRel->getPermissions();
						$hasUpdatedNodeInformation = true;
					}
					unset($oldNodeResolvableIdMapper[$key]);
					continue;
				}
				$nodesBeingAdded[$key] = $node;
			}

			foreach (array_diff_key($oldNodeResolvableIdMapper, $nodesBeingAdded, $nodesBeingKept) as $toRemoveId) {
				$nodesBeingRemoved[$toRemoveId] = $currentNodes[$toRemoveId];
			}
			unset($nodesBeingKept);

			$hasUpdatedNodeInformation = $hasUpdatedNodeInformation || !empty($nodesBeingAdded) || !empty($nodesBeingRemoved);

			foreach ($nodesBeingAdded as $node) {
				if (!$this->permissionsService->canManageNodeById((int)$node['type'], (int)$node['id'], $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', (int)$node['id'], (int)$node['type']));
				}
			}

			// removals go first, so their slugs are free for the nodes that are added
			foreach ($nodesBeingRemoved as $node) {
				$removedNodes[] = ['nodeType' => (int)$node['node_type'], 'nodeId' => (int)$node['node_id']];
				/** @var ApplicationNodeRelation $removedNode */
				/** @var PageContent[] $removedContents */
				[$removedNode, $removedContents] = $this->removeNodeFromContextAndPages($node['id']);
				foreach ($removedContents as $removedContent) {
					unset($currentPages[$removedContent->getPageId()]['content'][$removedContent->getId()]);
				}
				unset($currentNodes[$removedNode->getId()]);
			}
			unset($nodesBeingRemoved);

			// a default slug must not take a slug that a later node of this request asks for
			$requestedSlugs = self::requestedSlugs($nodesBeingAdded);
			// after the removals the application holds exactly the kept slugs
			$takenSlugs = $keptSlugs;
			foreach ($nodesBeingAdded as $key => $node) {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);
				$permissions = (int)($node['permissions'] ?? AppInfo::PERMISSION_READ);
				$addedNodes[] = ['nodeType' => $nodeType, 'nodeId' => $nodeId, 'permissions' => $permissions];

				/** @var ApplicationNodeRelation $addedNode */
				/** @var PageContent $updatedContent */
				[$addedNode, $updatedContent] = $this->addNodeToContextAndStartpage(
					$contextId,
					$node['id'],
					$node['type'],
					$permissions,
					$nodeOrders[$key],
					$userId,
					$node['slug'] ?? null,
					$requestedSlugs,
					$takenSlugs,
				);
				$takenSlugs[$addedNode->getSlug()] = true;
				// The same shape as the nodes and contents the mapper loads
				$currentNodes[$addedNode->getId()] = [
					'id' => $addedNode->getId(),
					'node_id' => $addedNode->getNodeId(),
					'node_type' => $addedNode->getNodeType(),
					'permissions' => $addedNode->getPermissions(),
					'slug' => $addedNode->getSlug(),
				];
				$currentPages[$updatedContent->getPageId()]['content'][$updatedContent->getId()] = [
					'order' => $updatedContent->getOrder(),
					'node_rel_id' => $updatedContent->getNodeRelId(),
				];
			}
			unset($nodesBeingAdded);

			// Update order of nodes
			$startPageId = null;
			foreach ($currentPages as $page) {
				if ($page['page_type'] === Page::TYPE_STARTPAGE) {
					$startPageId = $page['id'];
					break;
				}
			}

			if ($startPageId !== null && isset($currentPages[$startPageId]['content'])) {
				$nodeTypeIdToRelId = [];
				foreach ($currentNodes as $relId => $nodeData) {
					$key = ContextNodeInput::nodeKey($nodeData['node_type'], $nodeData['node_id']);
					$nodeTypeIdToRelId[$key] = $relId;
				}

				$relIdToContentId = [];
				foreach ($currentPages[$startPageId]['content'] as $contentId => $content) {
					$relIdToContentId[$content['node_rel_id']] = $contentId;
				}

				$contentsToUpdate = [];
				foreach ($nodes as $node) {
					$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
					if (isset($nodeTypeIdToRelId[$key])) {
						$relId = $nodeTypeIdToRelId[$key];
						if (isset($relIdToContentId[$relId])) {
							$contentId = $relIdToContentId[$relId];
							$newOrder = $nodeOrders[$key];

							if ($currentPages[$startPageId]['content'][$contentId]['order'] !== $newOrder) {
								$contentsToUpdate[] = [
									'id' => $contentId,
									'order' => $newOrder
								];
								$currentPages[$startPageId]['content'][$contentId]['order'] = $newOrder;
								$hasUpdatedNodeInformation = true;
							}
						}
					}
				}

				// a failed write fails the update, so the answer never shows an order that was not saved
				foreach ($contentsToUpdate as $content) {
					$this->updatePageContent($startPageId, $content['id'], $content['order']);
				}
			}
		}

		$context = $this->applicationMapper->update($context);
		if (isset($currentNodes, $currentPages) && $hasUpdatedNodeInformation) {
			$context->setNodes($currentNodes);
			$context->setPages($currentPages);
		}

		return [$context, [
			'addedNodes' => $addedNodes,
			'removedNodes' => $removedNodes,
			'updatedNodes' => $updatedNodes,
		]];
	}

	/**
	 * A node the application keeps may repeat the slug of any of its relations,
	 * and a node that is added may only take a slug that no relation staying in
	 * the application has.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param array<string, true> $keptSlugs the slugs of every relation that stays
	 * @throws BadRequestError
	 */
	private function assertNodeSlugsAfterUpdate(array $currentNodes, array $nodes, array $keptSlugs): void {
		$currentSlugs = self::slugsByNodeKey($currentNodes);

		// the API refuses a node listed more than once; for any other caller the last entry counts
		$nodesByKey = [];
		foreach ($nodes as $node) {
			$nodesByKey[ContextNodeInput::nodeKey($node['type'], $node['id'])] = $node;
		}

		$slugsAfterUpdate = $keptSlugs;
		foreach ($nodesByKey as $key => $node) {
			$requestedSlug = $node['slug'] ?? null;
			if (isset($currentSlugs[$key])) {
				if ($requestedSlug !== null && !isset($currentSlugs[$key][$requestedSlug])) {
					throw new BadRequestError('The slug of a node in an application cannot be changed.');
				}
				continue;
			}
			if ($requestedSlug === null) {
				continue;
			}
			$this->assertNodeSlugValid($requestedSlug);
			if (isset($slugsAfterUpdate[$requestedSlug])) {
				throw new BadRequestError('The slug ' . $requestedSlug . ' is already used in this application.');
			}
			$slugsAfterUpdate[$requestedSlug] = true;
		}
	}

	/**
	 * The slugs of the relations that stay in the application after an update with
	 * the given nodes: all of its relations, also those no page shows, except the
	 * relation the update removes for each node it does not list. Read after the
	 * application is locked.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @return array<string, true>
	 * @throws Exception
	 */
	private function slugsKeptByUpdate(int $contextId, array $currentNodes, array $nodes): array {
		$listedKeys = [];
		foreach ($nodes as $node) {
			$listedKeys[ContextNodeInput::nodeKey($node['type'], $node['id'])] = true;
		}
		$removedSlugs = [];
		foreach (array_diff_key(self::relationIdsByNodeKey($currentNodes), $listedKeys) as $relationId) {
			$removedSlug = $currentNodes[$relationId]['slug'] ?? null;
			if ($removedSlug !== null) {
				$removedSlugs[$removedSlug] = true;
			}
		}
		return array_diff_key($this->contextNodeRelMapper->findSlugsByContextId($contextId), $removedSlugs);
	}

	/**
	 * The relation an update resolves for each node: of several relations to one
	 * node, the last one.
	 *
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @return array<string, int> the relation id by node key
	 */
	private static function relationIdsByNodeKey(array $currentNodes): array {
		$relationIds = [];
		foreach ($currentNodes as $relationId => $currentNode) {
			$relationIds[ContextNodeInput::nodeKey($currentNode['node_type'], $currentNode['node_id'])] = $relationId;
		}
		return $relationIds;
	}

	/**
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes
	 * @return array<string, array<string, true>> the slugs of all relations to each node, by node key
	 */
	private static function slugsByNodeKey(array $currentNodes): array {
		$slugs = [];
		foreach ($currentNodes as $currentNode) {
			$key = ContextNodeInput::nodeKey($currentNode['node_type'], $currentNode['node_id']);
			$slugs[$key] ??= [];
			$slug = $currentNode['slug'] ?? null;
			if ($slug !== null) {
				$slugs[$key][$slug] = true;
			}
		}
		return $slugs;
	}

	/**
	 * @throws NotFoundError
	 * @throws InternalError when the settings or preferences of the application cannot be removed
	 * @throws Exception
	 */
	public function delete(int $contextId, string $userId): Application {
		$context = $this->applicationMapper->findById($contextId, $userId);

		$this->atomic(function () use ($context): void {
			// a page added in the meantime waits for this and then finds no application,
			// and a delete that waited for another one finds it gone
			if (!$this->applicationMapper->lock($context->getId())) {
				throw new NotFoundError('Application ' . $context->getId() . ' does not exist');
			}
			$this->shareService->deleteAllForContext($context);
			$this->contextNodeRelMapper->deleteAllByContextId($context->getId());
			$pageIds = $this->pageMapper->getPageIdsForContext($context->getId());
			$this->widgetService->deleteByPageIds($pageIds);
			$this->shareService->deleteAllForPages($pageIds);
			$this->pageFilterService->deleteForPages($pageIds);
			foreach ($pageIds as $pageId) {
				$this->pageContentMapper->deleteByPageId($pageId);
				$this->pageMapper->deleteByPageId($pageId);
			}
			$this->menuItemMapper->deleteByContextId($context->getId());
			$this->contextSettingsService->deleteForContext($context->getId());
			$this->contextPreferencesService->deleteForContext($context->getId());
			$this->applicationMapper->delete($context);
		}, $this->dbc);
		$this->auditLogService->log(Operation::ContextDeleted, 'Tables application with ID %s was deleted', [
			'contextId' => $context->getId(),
			'ownerId' => $context->getOwnerId(),
		]);
		return $context;
	}

	public function deleteNodeRel(int $nodeId, int $nodeType): void {
		try {
			$this->atomic(function () use ($nodeId, $nodeType): void {
				$contextIds = $this->contextNodeRelMapper->getContextIdsForNode($nodeId, $nodeType);
				$this->lockContexts($contextIds);
				$nodeRelIds = $this->contextNodeRelMapper->getRelIdsForNode($nodeId, $nodeType);
				$this->widgetService->deleteSourcesByNodeRelIds($nodeRelIds);
				$this->markLinksToNodeBroken($contextIds, $nodeId, $nodeType);
				$this->pageMapper->clearNodeRelIds($nodeRelIds);
				$this->pageContentMapper->deleteByNodeRelIds($nodeRelIds);
				$this->menuItemMapper->deleteByNodeRelIds($nodeRelIds);
				$this->contextNodeRelMapper->deleteByNodeRelIds($nodeRelIds);
			}, $this->dbc);
		} catch (Exception $e) {
			$this->logger->error('Something went wrong while deleting node relation for node id: ' . (string)$nodeId . ' and node type ' . (string)$nodeType, ['exception' => $e]);
		}
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws BadRequestError
	 */
	public function transfer(int $contextId, string $newOwnerId, int $newOwnerType): Application {
		$context = $this->applicationMapper->findById($contextId);

		// the owner type check can be dropped as soon as NC 29 is the lowest supported version,
		// as the int range as defined in the Controller will be enforced by the Http/Dispatcher.
		if ($newOwnerType !== AppInfo::OWNER_TYPE_USER) {
			throw new BadRequestError('Unsupported owner type');
		}

		if (!$this->userManager->userExists($newOwnerId)) {
			throw new BadRequestError('User does not exist');
		}

		$oldOwnerId = $context->getOwnerId();
		$context->setOwnerId($newOwnerId);
		$context->setOwnerType($newOwnerType);

		try {
			$context = $this->atomic(function () use ($context, $contextId, $newOwnerId, $oldOwnerId) {
				$context = $this->applicationMapper->update($context);
				$this->shareService->transferSharesForContext($contextId, $newOwnerId, $oldOwnerId);
				return $context;
			}, $this->dbc);
		} catch (\Exception $e) {
			$this->logger->error('Failed to transfer context ownership: ' . $e->getMessage(), ['exception' => $e]);
			throw new InternalError('Failed to transfer context ownership: ' . $e->getMessage());
		}

		$this->auditLogService->log(Operation::ContextTransferred, 'Tables application with ID %s was transferred to user %s', [
			'contextId' => $contextId,
			'toUserId' => $newOwnerId,
			'fromUserId' => $oldOwnerId,
		]);

		return $context;
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function addNodeToContextById(int $contextId, int $nodeId, int $nodeType, int $permissions, ?string $userId, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): ApplicationNodeRelation {
		$context = $this->applicationMapper->findById($contextId, $userId, false);
		return $this->addNodeToContext($context, $nodeId, $nodeType, $permissions, $slug, $reservedSlugs, $takenSlugs);
	}

	/**
	 * @throws Exception
	 */
	public function removeNodeFromContext(ApplicationNodeRelation $nodeRelation): ApplicationNodeRelation {
		return $this->contextNodeRelMapper->delete($nodeRelation);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function removeNodeFromContextById(int $nodeRelationId): ApplicationNodeRelation {
		$nodeRelation = $this->contextNodeRelMapper->findById($nodeRelationId);
		return $this->contextNodeRelMapper->delete($nodeRelation);
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function addNodeToContextAndStartpage(int $contextId, int $nodeId, int $nodeType, int $permissions, int $order, string $userId, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): array {
		$relation = $this->addNodeToContextById($contextId, $nodeId, $nodeType, $permissions, $userId, $slug, $reservedSlugs, $takenSlugs);
		$pageContent = $this->addNodeRelToPage($relation, $order);
		return [$relation, $pageContent];
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function removeNodeFromContextAndPages(int $nodeRelationId): array {
		return $this->atomic(function () use ($nodeRelationId): array {
			// the order of deleteNodeRel(): application, widget sources, page contents, menu items, relation
			$nodeRelation = $this->contextNodeRelMapper->findById($nodeRelationId);
			$this->lockContexts([$nodeRelation->getContextId()]);
			$this->widgetService->deleteSourcesByNodeRelIds([$nodeRelationId]);
			$this->markLinksToNodeBroken([(int)$nodeRelation->getContextId()], (int)$nodeRelation->getNodeId(), (int)$nodeRelation->getNodeType());
			$this->pageMapper->clearNodeRelIds([$nodeRelationId]);
			$contents = $this->pageContentMapper->findByNodeRelation($nodeRelationId);
			$this->pageContentMapper->deleteByNodeRelIds([$nodeRelationId]);
			$this->menuItemMapper->deleteByNodeRelIds([$nodeRelationId]);
			$nodeRelation = $this->removeNodeFromContext($nodeRelation);
			return [$nodeRelation, $contents];
		}, $this->dbc);
	}

	/**
	 * Marks the links on the pages of these applications that lead to a table or view that
	 * is no longer part of them as broken. A broken link is kept, so the page can still be
	 * saved and its owner sees what to repair.
	 *
	 * @param int[] $contextIds
	 * @throws Exception
	 */
	private function markLinksToNodeBroken(array $contextIds, int $nodeId, int $nodeType): void {
		$kind = $nodeType === AppInfo::NODE_TYPE_TABLE ? 'table' : 'view';
		foreach (array_unique($contextIds) as $contextId) {
			$pageIds = $this->pageMapper->getPageIdsForContext($contextId);
			if ($pageIds !== []) {
				$this->widgetService->markLinksBroken($pageIds, $kind, (string)$nodeId);
			}
		}
	}

	/**
	 * Locks application rows until the transaction ends, in ascending id order. A write
	 * that removes tables or views from applications takes them before it touches widgets,
	 * contents or relations, the order of a page save and of an application delete, so
	 * neither waits for the other while holding what the other needs.
	 *
	 * @param list<int> $contextIds
	 * @throws Exception
	 */
	private function lockContexts(array $contextIds): void {
		$contextIds = array_values(array_unique($contextIds));
		sort($contextIds);
		foreach ($contextIds as $contextId) {
			$this->applicationMapper->lock($contextId);
		}
	}

	/**
	 * @param ?string $slug unique within the application; table_{id} or view_{id} when null
	 * @param array<string, true> $reservedSlugs slugs a default slug must avoid, because other nodes of the same request ask for them
	 * @param ?array<string, true> $takenSlugs the slugs the application's relations have; read from the database when null
	 * @throws Exception
	 * @throws BadRequestError
	 */
	public function addNodeToContext(Application $context, int $nodeId, int $nodeType, int $permissions, ?string $slug = null, array $reservedSlugs = [], ?array $takenSlugs = null): ApplicationNodeRelation {
		$takenSlugs ??= $this->contextNodeRelMapper->findSlugsByContextId($context->getId());
		if ($slug === null) {
			$slug = self::uniqueSlug(self::defaultNodeSlug($nodeType, $nodeId), $takenSlugs + $reservedSlugs);
		} else {
			$this->assertNodeSlugAvailable($slug, $takenSlugs);
		}

		$contextNodeRel = new ApplicationNodeRelation();
		$contextNodeRel->setContextId($context->getId());
		$contextNodeRel->setNodeId($nodeId);
		$contextNodeRel->setNodeType($nodeType);
		$contextNodeRel->setPermissions($permissions);
		$contextNodeRel->setSlug($slug);

		try {
			return $this->contextNodeRelMapper->insert($contextNodeRel);
		} catch (Exception $e) {
			throw $this->toSlugConflict($e, 'The slug ' . $slug . ' is already used in this application.');
		}
	}

	/**
	 * Finds the table or view that an application, both given by slug,
	 * calls by the given slug. A relation to any other node type is not found.
	 *
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function resolveNode(string $contextSlug, string $nodeSlug, string $userId): ApplicationNodeRelation {
		$contextId = $this->findIdBySlug($contextSlug, $userId);

		try {
			$nodeRelation = $this->contextNodeRelMapper->findByContextAndSlug($contextId, $nodeSlug);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('The application ' . $contextSlug . ' has no table or view with the slug ' . $nodeSlug . '.', 0, $e);
		}
		if (!in_array($nodeRelation->getNodeType(), [AppInfo::NODE_TYPE_TABLE, AppInfo::NODE_TYPE_VIEW], true)) {
			throw new NotFoundError('The application ' . $contextSlug . ' has no table or view with the slug ' . $nodeSlug . '.');
		}
		return $nodeRelation;
	}

	/**
	 * The application with the slug among those the user can access, with its nodes.
	 *
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function findBySlug(string $contextSlug, string $userId): Application {
		return $this->applicationMapper->findById($this->findIdBySlug($contextSlug, $userId), $userId);
	}

	/**
	 * @throws NotFoundError when the user cannot access an application with the slug
	 * @throws Exception
	 */
	private function findIdBySlug(string $contextSlug, string $userId): int {
		$contextId = $this->applicationMapper->findIdBySlug($contextSlug, $userId);
		if ($contextId === null) {
			throw new NotFoundError('No application with the slug ' . $contextSlug . ' found.');
		}
		return $contextId;
	}

	public function addNodeRelToPage(ApplicationNodeRelation $nodeRel, ?int $order = null, ?int $pageId = null): PageContent {
		if ($pageId === null) {
			// when no page is given, find the startpage to add it to
			$context = $this->applicationMapper->findById($nodeRel->getContextId(), null, false);
			$pages = $context->getPages();
			foreach ($pages as $page) {
				if ($page['page_type'] === 'startpage') {
					$pageId = $page['id'];
					break;
				}
			}
		}

		$pageContent = $this->pageContentMapper->findByPageAndNodeRelation($pageId, $nodeRel->getId());

		if ($pageContent === null) {
			$pageContent = new PageContent();
			$pageContent->setPageId($pageId);
			$pageContent->setNodeRelId($nodeRel->getId());
			$pageContent->setOrder($order ?? 100); //FIXME: demand or calc order

			$pageContent = $this->pageContentMapper->insert($pageContent);
		}
		return $pageContent;
	}

	public function updateContentOrder(int $pageId, array $contents): array {
		$updated = [];
		foreach ($contents as $content) {
			try {
				$updated[] = $this->updatePageContent($pageId, $content['id'], $content['order']);
			} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception|InvalidArgumentException $e) {
				$this->logger->info('Could not updated order of content with ID {cID}', [
					'cID' => $content['id'],
					'exception' => $e,
				]);
			}
		}
		return $updated;
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InvalidArgumentException
	 */
	protected function updatePageContent(int $pageId, int $contentId, int $order): PageContent {
		$pageContent = $this->pageContentMapper->findById($contentId);
		if ($pageContent->getPageId() !== $pageId) {
			throw new InvalidArgumentException('Content does not belong to given page');
		}
		$pageContent->setOrder($order);
		return $this->pageContentMapper->update($pageContent);
	}

	/**
	 * Inserts the context under the given slug, or under
	 * application_{id} when it is null. The id only exists after the insert, so the
	 * row first gets a random slug that no client can choose; the caller runs it in
	 * a transaction, so the random slug never stays. No other application can have
	 * application_{id}, as that form is reserved for the application with that id.
	 *
	 * @throws Exception
	 * @throws BadRequestError when another application has the slug
	 */
	protected function insertContext(Application $context, ?string $slug): void {
		if ($slug !== null) {
			$context->setSlug($slug);
			try {
				$this->applicationMapper->insert($context);
			} catch (Exception $e) {
				throw $this->toSlugConflict($e, 'The slug ' . $slug . ' is already used by another application.');
			}
			return;
		}

		$context->setSlug('_' . bin2hex(random_bytes(16)));
		$this->applicationMapper->insert($context);
		$context->setSlug(Application::DEFAULT_SLUG_PREFIX . $context->getId());
		$this->applicationMapper->update($context);
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertSlugValid(string $slug): void {
		if (TechnicalNameValidator::isTooLong($slug)) {
			throw new BadRequestError('Slug must not exceed ' . TechnicalNameValidator::MAX_LENGTH . ' characters.');
		}
		if (!TechnicalNameValidator::hasValidCharacters($slug)) {
			throw new BadRequestError('Slug must start with a lowercase letter and contain only lowercase letters, numbers, and underscores.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertApplicationSlugValid(string $slug): void {
		$this->assertSlugValid($slug);
		if (Application::isDefaultSlug($slug)) {
			throw new BadRequestError('Slug must not have the form application_<number>, which is reserved for automatic slugs.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertNodeSlugValid(string $slug): void {
		$this->assertSlugValid($slug);
		if (ApplicationNodeRelation::isDefaultSlug($slug)) {
			throw new BadRequestError('Slug must not have the form table_<number> or view_<number>, which is reserved for automatic slugs.');
		}
	}

	/**
	 * @param array<string, true> $takenSlugs
	 * @throws BadRequestError
	 */
	private function assertNodeSlugAvailable(string $slug, array $takenSlugs): void {
		$this->assertNodeSlugValid($slug);
		if (isset($takenSlugs[$slug])) {
			throw new BadRequestError('The slug ' . $slug . ' is already used in this application.');
		}
	}

	/**
	 * A unique constraint violation means another request took the slug
	 * after it was checked.
	 */
	private function toSlugConflict(Exception $e, string $message): BadRequestError|Exception {
		if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return new BadRequestError($message, 0, $e);
		}
		return $e;
	}

	public static function defaultNodeSlug(int $nodeType, int $nodeId): string {
		return ($nodeType === AppInfo::NODE_TYPE_VIEW
			? ApplicationNodeRelation::DEFAULT_VIEW_SLUG_PREFIX
			: ApplicationNodeRelation::DEFAULT_TABLE_SLUG_PREFIX) . $nodeId;
	}

	/**
	 * The base slug, or the base with the lowest free suffix _2, _3, ...
	 *
	 * @param array<string, true> $taken
	 */
	public static function uniqueSlug(string $base, array $taken): string {
		$slug = $base;
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = $base . '_' . $suffix;
		}
		return $slug;
	}

	/**
	 * The valid, unreserved slugs the given nodes ask for.
	 *
	 * @param array<array-key, array<string, mixed>> $nodes
	 * @return array<string, true>
	 */
	private static function requestedSlugs(array $nodes): array {
		$slugs = [];
		foreach ($nodes as $node) {
			if (isset($node['slug']) && is_string($node['slug']) && self::isAvailableForNode($node['slug'])) {
				$slugs[$node['slug']] = true;
			}
		}
		return $slugs;
	}

	private static function isAvailableForNode(string $slug): bool {
		return TechnicalNameValidator::isValid($slug) && !ApplicationNodeRelation::isDefaultSlug($slug);
	}

	/**
	 * The requested application slug when it is valid and unreserved, with the
	 * lowest free suffix when another application has it. Null when it is invalid
	 * or reserved, or when its suffixed form is too long or reserved.
	 *
	 * @throws Exception
	 */
	public function importableApplicationSlug(mixed $requested): ?string {
		if (!is_string($requested) || !TechnicalNameValidator::isValid($requested) || Application::isDefaultSlug($requested)) {
			return null;
		}
		$slug = self::uniqueSlug($requested, $this->applicationMapper->findSlugsWithBase($requested));
		if (!TechnicalNameValidator::isValid($slug) || Application::isDefaultSlug($slug)) {
			return null;
		}
		return $slug;
	}

	/**
	 * The requested node slug when it is valid, unreserved and free, else null.
	 *
	 * @param array<string, true> $taken
	 */
	private static function availableNodeSlug(mixed $requested, array $taken): ?string {
		if (!is_string($requested) || !self::isAvailableForNode($requested) || isset($taken[$requested])) {
			return null;
		}
		return $requested;
	}

	protected function insertPage(Application $context): void {
		$page = new Page();
		$page->setContextId($context->getId());
		$page->setPageType(Page::TYPE_STARTPAGE);
		$page->setSlug(Page::START_PAGE_SLUG);
		$this->pageMapper->insert($page);

		$addedPage = $page->jsonSerialize();

		$i = 1;
		$contextNodes = $context->getNodes();
		if ($contextNodes) {
			foreach ($contextNodes as $node) {
				$pageContent = new PageContent();
				$pageContent->setPageId($page->getId());
				$pageContent->setNodeRelId($node['id']);
				$pageContent->setOrder(10 * $i++);

				$this->pageContentMapper->insert($pageContent);

				$addedPage['content'][$pageContent->getId()] = $pageContent->jsonSerialize();
				// the content is already embedded in the page
				unset($addedPage['content'][$pageContent->getId()]['pageId']);
			}
		}

		$this->insertStartPageWidgets($page->getId());

		$context->setPages([$addedPage['id'] => $addedPage]);
	}

	/**
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @throws PermissionError|InvalidArgumentException|BadRequestError
	 */
	protected function insertNodesFromArray(Application $context, array $nodes): void {
		$addedNodes = [];

		$userId = $context->getOwnerType() === AppInfo::OWNER_TYPE_USER ? $context->getOwnerId() : null;
		$requestedSlugs = self::requestedSlugs($nodes);
		$takenSlugs = $this->contextNodeRelMapper->findSlugsByContextId($context->getId());
		foreach ($nodes as $node) {
			try {
				$nodeType = (int)($node['type']);
				$nodeId = (int)($node['id']);

				if (!$this->permissionsService->canManageNodeById($nodeType, $nodeId, $userId)) {
					throw new PermissionError(sprintf('Owner cannot manage node %d (type %d)', $nodeId, $nodeType));
				}
				$contextNodeRel = $this->addNodeToContext($context, $nodeId, $nodeType, $node['permissions'] ?? AppInfo::PERMISSION_READ, $node['slug'] ?? null, $requestedSlugs, $takenSlugs);
				$takenSlugs[$contextNodeRel->getSlug()] = true;
				$addedNodes[] = $contextNodeRel->jsonSerialize();
			} catch (Exception $e) {
				$this->logger->warning('Could not add node {ntype}/{nid} to context {cid}, skipping.', [
					'app' => AppInfo::APP_ID,
					'ntype' => $node['type'],
					'nid' => $node['id'],
					'permissions' => $node['permissions'] ?? '',
					'cid' => $context->getId(),
					'exception' => $e,
				]);
			}
		}
		$context->setNodes($addedNodes);
	}

	/**
	 * The exported pages that can be imported, see {@see self::pageSkipReason()}. Others
	 * are skipped with a warning.
	 *
	 * @param array<array-key, mixed> $pages exported pages
	 * @return array<array-key, array<array-key, mixed>>
	 */
	private function importablePages(array $pages): array {
		$importable = [];
		$hasStartPage = false;
		$hasSettingsPage = false;
		foreach ($pages as $key => $pageArr) {
			$reason = self::pageSkipReason($pageArr, $hasStartPage, $hasSettingsPage);
			if ($reason !== null) {
				$this->logger->warning('Skipping an imported page: ' . $reason . '.');
				continue;
			}
			$importable[$key] = $pageArr;
		}
		return $importable;
	}

	/**
	 * Why an exported page cannot be imported, or null when it can: it must be a start,
	 * grid, settings, detail, form, list or roadmap page, a roadmap page with valid entries,
	 * and an application has one start page and at most one settings page.
	 *
	 * @param bool $hasStartPage whether an earlier page of the import is the start page; set when this one is
	 * @param bool $hasSettingsPage whether an earlier page of the import is a settings page; set when this one is
	 */
	private static function pageSkipReason(mixed $pageArr, bool &$hasStartPage, bool &$hasSettingsPage): ?string {
		$type = is_array($pageArr) ? ($pageArr['page_type'] ?? null) : null;
		if (!in_array($type, self::IMPORTABLE_PAGE_TYPES, true)) {
			return 'its type is not ' . implode(', ', self::IMPORTABLE_PAGE_TYPES);
		}
		if ($type === Page::TYPE_SETTINGS) {
			if ($hasSettingsPage) {
				return 'an application has at most one settings page';
			}
			$hasSettingsPage = true;
		}
		if ($type === Page::TYPE_ROADMAP) {
			try {
				RoadmapSettings::normalize($pageArr['settings'] ?? []);
			} catch (BadRequestError $e) {
				return 'its roadmap entries are not valid: ' . $e->getMessage();
			}
		}
		if ($type === Page::TYPE_STARTPAGE && $hasStartPage) {
			return 'an application has one start page';
		}
		$hasStartPage = $hasStartPage || $type === Page::TYPE_STARTPAGE;
		return null;
	}

	/**
	 * The form of an imported form page with its column ids swapped for the ids the import
	 * gave those columns. Null when the form does not pass or none of its columns came along.
	 *
	 * @param array<array-key, int> $columnIds new column ids by exported id
	 */
	private function importedForm(mixed $formArr, array $columnIds): ?FormConfig {
		if ($formArr === null) {
			return null;
		}
		try {
			return FormConfig::createFromInputArray($formArr)->withColumnsMapped($columnIds);
		} catch (InvalidArgumentException $e) {
			$this->logger->warning('Importing a form page without its form: ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * The stored settings of an imported page: the checked entries of a roadmap page as
	 * JSON, null for the other page types. Only call it for a page that
	 * {@see self::pageSkipReason()} accepted.
	 *
	 * @param array<array-key, mixed> $pageArr
	 * @throws BadRequestError
	 * @throws \JsonException
	 */
	private static function importedPageSettings(array $pageArr): ?string {
		if (($pageArr['page_type'] ?? null) !== Page::TYPE_ROADMAP) {
			return null;
		}
		return json_encode(RoadmapSettings::normalize($pageArr['settings'] ?? []), JSON_THROW_ON_ERROR);
	}

	/**
	 * Imports an exported application of a moved user's data as an application of
	 * `$ownerId`, with each node pointing at the table or view it was imported as. A node
	 * that was not imported is left out, with a log line, together with the page contents,
	 * widget sources and menu items showing it. A menu item finds its table or view by the
	 * uuid it was exported with, among the nodes of this application only. Without a menu,
	 * when none of its items is kept, or when none of the kept items opens the start page,
	 * the menu gets only the item that opens the start page.
	 *
	 * @param array<array-key, mixed> $context exported application
	 * @param string $ownerId the user the application is imported for
	 * @param array<int, int> $tableIds ids of the tables this import created, by exported id
	 * @param array<int, int> $viewIds ids of the views this import created, by exported id
	 * @param array{table?: array<string, list<int>>, view?: array<string, list<int>>} $uuids ids of the tables and views this import created, by kind and exported uuid
	 * @param array<int, int> $columnIds ids of the columns this import created, by exported id
	 * @return Application the imported application
	 *
	 * @throws \Exception
	 */
	public function importContext(array $context, string $ownerId, array $tableIds, array $viewIds, array $uuids = [], array $columnIds = []): Application {
		$nodes = [];
		foreach (is_array($context['nodes'] ?? null) ? $context['nodes'] : [] as $nodeArr) {
			$node = is_array($nodeArr) ? self::importedNode($nodeArr, $tableIds, $viewIds) : null;
			if ($node === null) {
				$this->logger->info('Leaving a node out of an imported application: its table or view was not imported.', [
					'app' => AppInfo::APP_ID,
					'node' => $nodeArr,
				]);
				continue;
			}
			$node['permissions'] = $this->importedNodePermissions($nodeArr['permissions'] ?? null);
			$nodes[] = $node;
		}

		return $this->atomic(fn (): Application => $this->insertImportedContext($context, $ownerId, $nodes, $uuids, $tableIds, $viewIds, $columnIds), $this->dbc);
	}

	/**
	 * Inserts an exported application with its node relations, pages, page contents and menu,
	 * or a menu that opens its start page when it brings no item of one.
	 *
	 * @param list<array{oldRelId: int|string|null, nodeType: int, nodeId: int, permissions: int, slug: ?string}> $nodes
	 * @param array{table?: array<string, list<int>>, view?: array<string, list<int>>} $uuids
	 * @param array<int, int> $tableIds ids of the tables this import created, by exported id
	 * @param array<int, int> $viewIds ids of the views this import created, by exported id
	 * @param array<int, int> $columnIds ids of the columns this import created, by exported id
	 * @throws Exception
	 */
	private function insertImportedContext(array $context, string $ownerId, array $nodes, array $uuids, array $tableIds = [], array $viewIds = [], array $columnIds = []): Application {
		$newContext = new Application();
		$newContext->setName($context['name'] ?? '');
		$newContext->setIcon($context['iconName'] ?? '');
		$newContext->setDescription($context['description'] ?? '');
		$newContext->setOwnerId($ownerId);
		$newContext->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$this->insertContext($newContext, $this->importableApplicationSlug($context['slug'] ?? null));
		if (isset($context['settings'])) {
			try {
				$this->contextSettingsService->restore($newContext->getId(), $context['settings'], $ownerId);
			} catch (BadRequestError $e) {
				$this->logger->warning('Leaving the settings out of an imported application: ' . $e->getMessage(), ['app' => AppInfo::APP_ID]);
			}
		}

		$nodeRelMap = [];
		$relIdsByNode = [];
		$takenNodeSlugs = [];
		$requestedSlugs = self::requestedSlugs($nodes);
		foreach ($nodes as $node) {
			$slug = self::availableNodeSlug($node['slug'], $takenNodeSlugs);
			$contextNodeRel = $this->addNodeToContext($newContext, $node['nodeId'], $node['nodeType'], $node['permissions'], $slug, $requestedSlugs, $takenNodeSlugs);
			$takenNodeSlugs[(string)$contextNodeRel->getSlug()] = true;
			$relIdsByNode[$node['nodeType']][$node['nodeId']] = $contextNodeRel->getId();
			if ($node['oldRelId'] !== null) {
				$nodeRelMap[$node['oldRelId']] = $contextNodeRel;
			}
		}

		// insert pages
		$pageIdsBySlug = [];
		$pages = $this->importablePages(is_array($context['pages'] ?? null) ? $context['pages'] : []);
		$slugs = $this->importedPageSlugs($pages);
		$startPageId = null;
		foreach ($pages as $pageKey => $pageArr) {
			$page = new Page();
			$page->setContextId($newContext->getId());
			$page->setPageType($pageArr['page_type'] ?? '');
			$page->setTitle($this->importedText($pageArr['title'] ?? null, TextHelper::TITLE_MAX_LENGTH, 'page title'));
			$page->setIcon($this->importedIcon($pageArr['icon'] ?? null));
			$page->setDescription($this->importedText($pageArr['description'] ?? null, TextHelper::DESCRIPTION_MAX_LENGTH, 'page description'));
			if ($page->getPageType() === Page::TYPE_DETAIL) {
				// a detail page stays bound to its table when that table came along
				$oldBoundRelId = self::importedKey($pageArr['node_rel_id'] ?? $pageArr['nodeRelId'] ?? null);
				$bound = $oldBoundRelId !== null ? ($nodeRelMap[$oldBoundRelId] ?? null) : null;
				$page->setNodeRelId($bound !== null && $bound->getNodeType() === AppInfo::NODE_TYPE_TABLE ? $bound->getId() : null);
				$page->setSidebarList(PageSidebar::forImport($pageArr['sidebar'] ?? null, $columnIds));
			}
			if ($page->getPageType() === Page::TYPE_LIST) {
				// a list page stays bound to its table or view when it came along, and its list
				// settings name the columns the import gave the ids of the old instance
				$oldBoundRelId = self::importedKey($pageArr['node_rel_id'] ?? $pageArr['nodeRelId'] ?? null);
				$bound = $oldBoundRelId !== null ? ($nodeRelMap[$oldBoundRelId] ?? null) : null;
				$page->setNodeRelId($bound?->getId());
				$listSettings = is_array($pageArr['listSettings'] ?? null) ? PageListSettings::decode(json_encode($pageArr['listSettings'])) : null;
				$page->setListSettingsList($bound !== null && $listSettings !== null ? PageListSettings::withColumnsMapped($listSettings, $columnIds) : null);
			}
			if ($page->getPageType() === Page::TYPE_FORM) {
				// a form page needs its table and a form with at least one of its columns
				$oldBoundRelId = self::importedKey($pageArr['node_rel_id'] ?? $pageArr['nodeRelId'] ?? null);
				$bound = $oldBoundRelId !== null ? ($nodeRelMap[$oldBoundRelId] ?? null) : null;
				$form = $bound !== null && $bound->getNodeType() === AppInfo::NODE_TYPE_TABLE ? $this->importedForm($pageArr['form'] ?? null, $columnIds) : null;
				if ($form === null) {
					$this->logger->warning('Skipping an imported form page: its table or every column of its form did not come along.');
					continue;
				}
				$page->setNodeRelId($bound->getId());
				$page->setFormConfig($form->toJson());
			}
			$page->setSettings(self::importedPageSettings($pageArr));
			$page->setGroupsList($this->importedPageGroups($pageArr['groups'] ?? null));
			if ($slugs[$pageKey] === null) {
				$page = $this->pageMapper->insertWithDefaultName($page);
			} else {
				$page->setSlug($slugs[$pageKey]);
				$page = $this->pageMapper->insert($page);
			}
			if ($startPageId === null && $page->getPageType() === Page::TYPE_STARTPAGE) {
				$startPageId = $page->getId();
			}
			if ($page->getPageType() !== Page::TYPE_STARTPAGE && trim((string)$page->getTitle()) === '') {
				// a grid or roadmap page is named by its title, so it never stays without one
				$page->resetUpdatedFields();
				$page->setTitle((string)$page->getSlug());
				$this->pageMapper->update($page);
			}
			if (is_string($pageArr['slug'] ?? null)) {
				$pageIdsBySlug[$pageArr['slug']] ??= $page->getId();
			}

			// insert page conten
			if (!empty($pageArr['content'])) {
				foreach ($pageArr['content'] as $contentArr) {
					$oldNodeRelId = self::importedKey($contentArr['node_rel_id'] ?? $contentArr['nodeRelId'] ?? null);
					$newNodeRel = $oldNodeRelId !== null ? ($nodeRelMap[$oldNodeRelId] ?? null) : null;
					if ($newNodeRel === null) {
						continue;
					}
					$pageContent = new PageContent();
					$pageContent->setPageId($page->getId());
					$pageContent->setNodeRelId($newNodeRel->getId());
					$pageContent->setOrder($contentArr['order'] ?? 100);
					$this->pageContentMapper->insert($pageContent);
				}
			}

			// A start page exported before pages held widgets starts filled, like a new one
			if ($page->getPageType() === Page::TYPE_STARTPAGE && !array_key_exists('widgets', $pageArr)) {
				$this->insertStartPageWidgets($page->getId());
			}

			// a settings page shows the settings of its application and holds no widgets
			$widgets = is_array($pageArr['widgets'] ?? null) && $page->getPageType() !== Page::TYPE_SETTINGS ? array_values($pageArr['widgets']) : [];
			if (count($widgets) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
				$this->logger->warning('Skipping ' . (count($widgets) - GridWidgetTypes::MAX_WIDGETS_PER_PAGE) . ' imported widgets: a page holds at most ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . '.');
			}
			$this->importWidgets($page->getId(), array_slice($widgets, 0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE), $nodeRelMap, $tableIds, $viewIds, $columnIds);
		}

		if ($startPageId === null) {
			$this->logger->warning('An imported application had no start page; it gets a new one.');
			$startPageId = $this->insertImportedStartPage($newContext->getId(), in_array(Page::START_PAGE_SLUG, $slugs, true), array_values($nodeRelMap));
		}

		$menuKept = false;
		if (is_array($context['menu'] ?? null) && $context['menu'] !== []) {
			$this->logSkippedMenuItems($this->menuService->import(
				$newContext,
				$context['menu'],
				static fn (string $kind, string $uuid): ?int => self::importedNodeRelId($relIdsByNode, $uuids, $kind, $uuid),
				static fn (string $slug): ?int => $pageIdsBySlug[$slug] ?? null,
			));
			$kept = $this->menuItemMapper->findByContextId($newContext->getId());
			$menuKept = array_filter($kept, static fn (MenuItem $item): bool => $item->getPageId() === $startPageId) !== [];
			if ($kept !== [] && !$menuKept) {
				$this->logger->warning('Skipping an imported menu: none of its items opens the start page.');
				$this->menuItemMapper->deleteByContextId($newContext->getId());
			}
		}
		if (!$menuKept) {
			$this->menuItemMapper->insert(MenuItem::forStartPage($newContext->getId(), $startPageId));
		}

		return $newContext;
	}

	/**
	 * The groups an imported page is limited to, null for everyone. A group this instance
	 * lacks is kept, so the page stays hidden from members, and a value that is not a list
	 * of group ids limits the page to no group.
	 *
	 * @return list<string>|null
	 */
	private function importedPageGroups(mixed $groups): ?array {
		try {
			return GroupVisibility::imported($groups);
		} catch (BadRequestError $e) {
			$this->logger->warning('Hiding an imported page from members: ' . $e->getMessage(), ['app' => AppInfo::APP_ID]);
			return [];
		}
	}

	/**
	 * A start page for an imported application that came without one, holding all of its
	 * tables and views. It is named `dashboard` unless an imported page took that name.
	 *
	 * @param list<ApplicationNodeRelation> $nodeRelations
	 * @return int the id of the start page
	 * @throws Exception
	 */
	private function insertImportedStartPage(int $contextId, bool $startPageNameTaken, array $nodeRelations): int {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_STARTPAGE);
		if ($startPageNameTaken) {
			$page = $this->pageMapper->insertWithDefaultName($page);
		} else {
			$page->setSlug(Page::START_PAGE_SLUG);
			$page = $this->pageMapper->insert($page);
		}
		foreach ($nodeRelations as $i => $nodeRelation) {
			$pageContent = new PageContent();
			$pageContent->setPageId($page->getId());
			$pageContent->setNodeRelId($nodeRelation->getId());
			$pageContent->setOrder(10 * ($i + 1));
			$this->pageContentMapper->insert($pageContent);
		}
		$this->insertStartPageWidgets($page->getId());
		return $page->getId();
	}

	/**
	 * Fills a new start page with a widget that lists the tables and views of its application.
	 *
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function insertStartPageWidgets(int $pageId): void {
		$this->widgetService->insertAll($pageId, $this->gridWidgetTypes->startPageWidgets());
	}

	/**
	 * An exported node as it is imported, without its permissions, or null when its table or
	 * view was not imported.
	 *
	 * @param array<array-key, mixed> $nodeArr
	 * @param array<int, int> $tableIds new table ids by exported id
	 * @param array<int, int> $viewIds new view ids by exported id
	 * @return array{oldRelId: int|string|null, nodeType: int, nodeId: int, slug: ?string}|null
	 */
	private static function importedNode(array $nodeArr, array $tableIds, array $viewIds): ?array {
		$nodeType = $nodeArr['node_type'] ?? $nodeArr['nodeType'] ?? null;
		$oldNodeId = $nodeArr['node_id'] ?? $nodeArr['nodeId'] ?? null;
		if (!is_int($oldNodeId)) {
			return null;
		}
		$nodeId = match ($nodeType) {
			AppInfo::NODE_TYPE_TABLE => $tableIds[$oldNodeId] ?? null,
			AppInfo::NODE_TYPE_VIEW => $viewIds[$oldNodeId] ?? null,
			default => null,
		};
		if ($nodeId === null) {
			return null;
		}
		return [
			'oldRelId' => self::importedKey($nodeArr['id'] ?? null),
			'nodeType' => $nodeType,
			'nodeId' => $nodeId,
			'slug' => is_string($nodeArr['slug'] ?? null) ? $nodeArr['slug'] : null,
		];
	}

	/**
	 * The node relation of an imported application for the table or view a menu item
	 * names by its exported uuid. Several imported tables or views can share a uuid; the
	 * one that is a node of the application is taken.
	 *
	 * @param array<int, array<int, int>> $relIdsByNode node relation ids by node type and node id
	 * @param array{table?: array<string, list<int>>, view?: array<string, list<int>>} $uuids
	 */
	private static function importedNodeRelId(array $relIdsByNode, array $uuids, string $kind, string $uuid): ?int {
		$nodeType = $kind === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW;
		foreach ($uuids[$kind][$uuid] ?? [] as $nodeId) {
			if (isset($relIdsByNode[$nodeType][$nodeId])) {
				return $relIdsByNode[$nodeType][$nodeId];
			}
		}
		return null;
	}

	/**
	 * @param list<array{index: int, title: ?string, reason: string}> $skipped
	 */
	private function logSkippedMenuItems(array $skipped): void {
		if ($skipped !== []) {
			$this->logger->warning('Skipping imported menu items: ' . implode('; ', array_map(static fn (array $item): string => $item['index'] . ': ' . $item['reason'], $skipped)));
		}
	}

	/**
	 * The node relation of an application for a table or view (by kind, `table` or `view`) and id.
	 */
	private function nodeRelId(Application $context, string $kind, ?int $nodeId): ?int {
		if ($nodeId === null) {
			return null;
		}
		$nodeType = $kind === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW;
		foreach ($context->getNodes() ?? [] as $relId => $relation) {
			if ($relation['node_type'] === $nodeType && $relation['node_id'] === $nodeId) {
				return (int)$relId;
			}
		}
		return null;
	}

	/**
	 * The tables and views the nodes of a scheme name, for the preview and the import alike.
	 * A node resolves to a table or view that is a node of the application, comes with a
	 * table the import adds (id null until it is added), or is the only one with its uuid
	 * the user can manage. Every other node is unresolved, with the reason.
	 *
	 * @param array<array-key, mixed> $nodes nodes of the scheme
	 * @param array<array-key, mixed> $addTables tables the import adds
	 * @return array{resolved: list<array{index: int, kind: 'table'|'view', uuid: string, type: int, id: ?int, permissions: mixed}>, unresolved: list<array{index: int, uuid: ?string, title: ?string, reason: string}>}
	 * @throws BadRequestError when the scheme has more than MAX_SCHEME_NODES nodes
	 * @throws Exception
	 */
	private function resolveSchemeNodes(Application $context, array $nodes, array $addTables, string $userId): array {
		if (count($nodes) > self::MAX_SCHEME_NODES) {
			throw new BadRequestError('A scheme has at most ' . self::MAX_SCHEME_NODES . ' nodes.');
		}

		$added = ['table' => [], 'view' => []];
		foreach ($addTables as $tableScheme) {
			if (is_string($tableScheme['uuid'] ?? null) && Uuid::isValid($tableScheme['uuid'])) {
				$added['table'][$tableScheme['uuid']] = true;
			}
			foreach (is_array($tableScheme['views'] ?? null) ? $tableScheme['views'] : [] as $viewScheme) {
				if (is_string($viewScheme['uuid'] ?? null) && Uuid::isValid($viewScheme['uuid'])) {
					$added['view'][$viewScheme['uuid']] = true;
				}
			}
		}

		$nodes = array_values($nodes);
		$valid = [];
		$lookup = ['table' => [], 'view' => []];
		$unresolved = [];
		foreach ($nodes as $index => $node) {
			$kind = match (is_array($node) ? $node['node_type'] ?? null : null) {
				AppInfo::NODE_TYPE_TABLE => 'table',
				AppInfo::NODE_TYPE_VIEW => 'view',
				default => null,
			};
			$uuid = is_array($node) && is_string($node['node_uuid'] ?? null) ? $node['node_uuid'] : null;
			if ($kind === null || $uuid === null || !Uuid::isValid($uuid)) {
				$unresolved[$index] = $this->unresolvedSchemeNode($index, $node, self::NODE_UNAVAILABLE);
				continue;
			}
			$valid[$index] = [$kind, $uuid];
			if (!isset($added[$kind][$uuid])) {
				$lookup[$kind][$uuid] = true;
			}
		}

		$candidates = ['table' => [], 'view' => []];
		foreach ($lookup['table'] === [] ? [] : $this->tableMapper->findAllByUuids(array_keys($lookup['table'])) as $table) {
			$candidates['table'][$table->getUuid()][] = $table;
		}
		foreach ($lookup['view'] === [] ? [] : $this->viewMapper->findAllByUuids(array_keys($lookup['view'])) as $view) {
			$candidates['view'][$view->getUuid()][] = $view;
		}

		$currentNodes = [];
		foreach ($context->getNodes() ?? [] as $relation) {
			$currentNodes[sprintf('t%di%d', $relation['node_type'], $relation['node_id'])] = true;
		}

		$resolved = [];
		foreach ($valid as $index => [$kind, $uuid]) {
			$type = $kind === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW;
			$id = null;
			if (!isset($added[$kind][$uuid])) {
				$found = $candidates[$kind][$uuid] ?? [];
				$current = array_filter($found, static fn (Table|View $node): bool => isset($currentNodes[sprintf('t%di%d', $type, $node->getId())]));
				$usable = $current !== [] ? $current : array_filter($found, fn (Table|View $node): bool => $node instanceof Table
					? $this->permissionsService->canManageTable($node, $userId)
					: $this->permissionsService->canManageView($node, $userId));
				if (count($usable) !== 1) {
					$unresolved[$index] = $this->unresolvedSchemeNode($index, $nodes[$index], $usable === [] ? self::NODE_UNAVAILABLE : self::NODE_AMBIGUOUS);
					continue;
				}
				$id = reset($usable)->getId();
			}
			$resolved[] = ['index' => $index, 'kind' => $kind, 'uuid' => $uuid, 'type' => $type, 'id' => $id, 'permissions' => $nodes[$index]['permissions'] ?? null];
		}
		ksort($unresolved);

		return ['resolved' => $resolved, 'unresolved' => array_values($unresolved)];
	}

	/**
	 * @return array{index: int, uuid: ?string, title: ?string, reason: string}
	 */
	private function unresolvedSchemeNode(int $index, mixed $node, string $reason): array {
		return [
			'index' => $index,
			'uuid' => is_array($node) && is_string($node['node_uuid'] ?? null) ? $node['node_uuid'] : null,
			'title' => is_array($node) && is_string($node['node_title'] ?? null) ? $node['node_title'] : null,
			'reason' => $reason,
		];
	}

	/**
	 * The slugs of the pages of an imported application, by page key. A valid
	 * exported name is kept unless an earlier page of the import uses it or it has the
	 * reserved form `page_<id>`, a start page without one gets `dashboard` while it is
	 * free, and null leaves the default name.
	 *
	 * @param array<array-key, mixed> $pages exported pages
	 * @return array<array-key, ?string>
	 */
	private function importedPageSlugs(array $pages): array {
		$names = [];
		$taken = [];
		foreach ($pages as $key => $pageArr) {
			$name = is_array($pageArr) ? ($pageArr['slug'] ?? null) : null;
			$names[$key] = null;
			if (is_string($name) && TechnicalNameValidator::isValid($name) && !Page::isDefaultSlug($name) && !isset($taken[$name])) {
				$names[$key] = $name;
				$taken[$name] = true;
			}
		}
		foreach ($pages as $key => $pageArr) {
			$isStartPage = is_array($pageArr) && ($pageArr['page_type'] ?? '') === Page::TYPE_STARTPAGE;
			if ($names[$key] === null && $isStartPage && !isset($taken[Page::START_PAGE_SLUG])) {
				$names[$key] = Page::START_PAGE_SLUG;
				$taken[Page::START_PAGE_SLUG] = true;
			}
		}
		return $names;
	}

	/**
	 * The pages of an application, each with its widgets.
	 *
	 * @return array<int, array<string, mixed>>
	 * @throws Exception
	 */
	public function getPagesWithWidgets(Application $context): array {
		$pages = $context->getPages() ?? [];
		$widgets = $this->widgetService->findByPageIds(array_keys($pages));
		foreach ($pages as $pageId => $page) {
			$pages[$pageId]['widgets'] = $widgets[$pageId] ?? [];
		}
		return $pages;
	}

	/**
	 * Gives every page of the applications its widgets, with one query for all of them.
	 *
	 * @param Application[] $contexts
	 * @throws Exception
	 */
	public function addWidgetsToPages(array $contexts): void {
		$pageIds = [];
		foreach ($contexts as $context) {
			array_push($pageIds, ...array_keys($context->getPages() ?? []));
		}
		$widgets = $this->widgetService->findByPageIds($pageIds);
		foreach ($contexts as $context) {
			$pages = $context->getPages() ?? [];
			foreach ($pages as $pageId => $page) {
				$pages[$pageId]['widgets'] = $widgets[$pageId] ?? [];
			}
			$context->setPages($pages);
		}
	}

	/**
	 * Imports the widgets of a page the way the API would save them: a widget that does
	 * not pass is skipped with the reason, and a data widget keeps its source only when
	 * that table or view came along. A widget in a tab goes into the imported tabs widget
	 * it was in, and onto the page when that tabs widget or tab did not come along. A link
	 * to a table or view leads to the one it was imported as; a link to one that did not
	 * come along loses its target, so a widget that needs one is skipped with the reason.
	 *
	 * @param list<mixed> $widgets
	 * @param array<array-key, ApplicationNodeRelation> $nodeRelMap new node relations by exported id
	 * @param array<int, int> $tableIds ids of the tables this import created, by exported id
	 * @param array<int, int> $viewIds ids of the views this import created, by exported id
	 * @param array<int, int> $columnIds ids of the columns this import created, by exported id
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function importWidgets(int $pageId, array $widgets, array $nodeRelMap, array $tableIds = [], array $viewIds = [], array $columnIds = []): void {
		$inputs = [];
		foreach ($widgets as $index => $widgetArr) {
			try {
				if (is_array($widgetArr)) {
					$exportedSource = $widgetArr['source']['nodeRelId'] ?? null;
					$importedSource = is_int($exportedSource) ? ($nodeRelMap[$exportedSource] ?? null)?->getId() : null;
					$widgetArr = $this->gridWidgetTypes->withImportedFilter($widgetArr, $importedSource, $columnIds, fn (string $reason) => $this->logger->warning('Dropping the filter of imported widget ' . $index . ': ' . $reason));
				}
				$input = $this->gridWidgetTypes->readWidget($index, is_array($widgetArr) ? $this->importedLinks($this->prepareImportedWidget($widgetArr), $tableIds, $viewIds) : $widgetArr);
			} catch (BadRequestError $e) {
				$this->logger->warning('Skipping an imported widget: ' . $e->getMessage());
				continue;
			}
			$newNodeRel = $input->nodeRelId !== null ? ($nodeRelMap[$input->nodeRelId] ?? null) : null;
			$inputs[] = $input->withNodeRelId($newNodeRel?->getId());
		}
		$this->widgetService->insertAll($pageId, $this->placeImportedWidgets($inputs));
	}

	/**
	 * Puts each imported widget in the imported tabs widget it was in, named by its
	 * exported id, and onto the page when that tabs widget or tab did not come along.
	 *
	 * @param list<WidgetInput> $inputs the imported widgets with their exported ids
	 * @return list<WidgetInput> the widgets without ids, a widget in a tab naming its tabs widget by position
	 */
	private function placeImportedWidgets(array $inputs): array {
		$exportedIds = array_filter(array_map(static fn (WidgetInput $input): ?int => $input->id, $inputs), static fn (?int $id): bool => $id !== null);
		foreach ($inputs as $position => $input) {
			if ($input->parentId !== null && !in_array($input->parentId, $exportedIds, true)) {
				$this->logger->warning('Putting imported widget ' . $position . ' on the page: its tabs widget did not come along.');
				$inputs[$position] = $input->withParent(null, null);
			}
		}
		$inputs = GridWidgetTypes::resolveParents($inputs);
		// tabs widgets first: one that moves to the page can still hold the widgets of its tabs
		foreach ([true, false] as $tabsWidgets) {
			foreach ($inputs as $position => $input) {
				if (in_array($input->type, GridWidgetTypes::PARENT_TYPES, true) !== $tabsWidgets) {
					continue;
				}
				try {
					GridWidgetTypes::validateParent($position, $inputs);
				} catch (BadRequestError $e) {
					$this->logger->warning('Putting imported widget ' . $position . ' on the page: ' . $e->getMessage());
					$inputs[$position] = $input->withParent(null, null);
				}
			}
		}
		return array_map(static fn (WidgetInput $input): WidgetInput => $input->withId(null), $inputs);
	}

	/**
	 * A widget of an exported scheme read the way the API reads one, with its source set
	 * aside: a scheme names a table or view by uuid, which the caller resolves. It keeps its
	 * exported id until {@see self::placeImportedWidgets()} has put it in its tab.
	 *
	 * @return array{widget: WidgetInput, source: mixed}
	 * @throws BadRequestError
	 */
	private function readImportedWidget(int $index, mixed $widgetArr): array {
		if (!is_array($widgetArr)) {
			throw new BadRequestError('Widget ' . $index . ' must be an object.');
		}
		$widgetArr = $this->prepareImportedWidget($widgetArr);
		// the exported id only places the widgets of a tab, so one of another type is dropped
		if (!is_int($widgetArr['id'] ?? null)) {
			unset($widgetArr['id']);
		}
		$source = $widgetArr['source'] ?? null;
		$widgetArr['source'] = null;
		return ['widget' => $this->gridWidgetTypes->readWidget($index, $widgetArr), 'source' => $source];
	}

	/**
	 * A scheme widget whose links to a table or view name the one here with their
	 * `targetUuid`. Ids are per instance, so a link without a uuid of a node of the
	 * application after the import is marked as broken. A node whose id is not known yet, in a
	 * preview of an import that adds it, keeps the exported id, which is never written.
	 *
	 * @param array<string, ?int> $nodes the nodes of the application after the import, by `<type>:<uuid>`
	 */
	private static function schemeLinks(mixed $widgetArr, array $nodes): mixed {
		if (!is_array($widgetArr) || !is_array($widgetArr['settings'] ?? null)) {
			return $widgetArr;
		}
		$uuids = [];
		self::collectTargetUuids($widgetArr['settings'], $uuids);
		$widgetArr['settings'] = GridWidgetTypes::mapLinks($widgetArr['settings'], static function (array $link) use ($nodes, $uuids): array {
			if ($link['kind'] !== 'table' && $link['kind'] !== 'view') {
				return $link;
			}
			$key = ($link['kind'] === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW) . ':' . ($uuids[$link['kind'] . ':' . $link['target']] ?? '');
			if (!array_key_exists($key, $nodes)) {
				return GridWidgetTypes::broken($link);
			}
			return $nodes[$key] === null ? $link : ['kind' => $link['kind'], 'target' => (string)$nodes[$key]];
		});
		return $widgetArr;
	}

	/**
	 * The `targetUuid` of every link in the settings, by `<kind>:<target>`.
	 *
	 * @param array<array-key, mixed> $value
	 * @param array<string, string> $uuids
	 */
	private static function collectTargetUuids(array $value, array &$uuids): void {
		if (is_string($value['kind'] ?? null) && (is_string($value['target'] ?? null) || is_int($value['target'] ?? null)) && is_string($value['targetUuid'] ?? null)) {
			$uuids[$value['kind'] . ':' . $value['target']] = $value['targetUuid'];
			return;
		}
		foreach ($value as $child) {
			if (is_array($child)) {
				self::collectTargetUuids($child, $uuids);
			}
		}
	}

	/**
	 * An exported widget made ready for {@see GridWidgetTypes::readWidget()}. An unknown
	 * icon, or a source on a type that shows none, is dropped rather than the widget, and
	 * so is a parentIndex, as an export names the tabs widget by its id.
	 *
	 * @param array<array-key, mixed> $widgetArr
	 * @return array<array-key, mixed>
	 */
	private function prepareImportedWidget(array $widgetArr): array {
		unset($widgetArr['parentIndex']);
		if (isset($widgetArr['icon'])) {
			$widgetArr['icon'] = $this->importedIcon($widgetArr['icon']);
		}
		if (array_key_exists('style', $widgetArr)) {
			$widgetArr['style'] = $this->importedStyle($widgetArr['style']);
		}
		if (is_string($widgetArr['type'] ?? null) && !($this->gridWidgetTypes->all()[$widgetArr['type']]['hasSource'] ?? true)) {
			$widgetArr['source'] = null;
		}
		// A Files node id names a file of the exporting instance; here the same id can be
		// another file, so it is dropped and a widget that needs one is skipped with the reason.
		$settingTypes = is_string($widgetArr['type'] ?? null) ? ($this->gridWidgetTypes->all()[$widgetArr['type']]['settings'] ?? []) : [];
		if (is_array($widgetArr['settings'] ?? null)) {
			foreach ($settingTypes as $key => $setting) {
				if (($setting['type'] ?? null) === 'file') {
					unset($widgetArr['settings'][$key]);
				}
			}
		}
		return $widgetArr;
	}

	/**
	 * An exported widget whose link settings to a table or view name the table or view it
	 * was imported as. Ids are per instance, so a link to one that was not imported is
	 * marked as broken: it opens nothing, so it cannot open an unrelated table of the importer.
	 *
	 * @param array<array-key, mixed> $widgetArr
	 * @param array<int, int> $tableIds ids of the tables this import created, by exported id
	 * @param array<int, int> $viewIds ids of the views this import created, by exported id
	 * @return array<array-key, mixed>
	 */
	private function importedLinks(array $widgetArr, array $tableIds, array $viewIds): array {
		if (!is_array($widgetArr['settings'] ?? null)) {
			return $widgetArr;
		}
		$widgetArr['settings'] = GridWidgetTypes::mapLinks($widgetArr['settings'], function (array $link) use ($tableIds, $viewIds): array {
			if ($link['kind'] !== 'table' && $link['kind'] !== 'view') {
				return $link;
			}
			$ids = $link['kind'] === 'table' ? $tableIds : $viewIds;
			$newId = ctype_digit($link['target']) ? ($ids[(int)$link['target']] ?? null) : null;
			if ($newId === null) {
				$this->logger->warning('Marking an imported link as broken: its ' . $link['kind'] . ' was not imported.');
				return GridWidgetTypes::broken($link);
			}
			return ['kind' => $link['kind'], 'target' => (string)$newId];
		});
		return $widgetArr;
	}

	/**
	 * An exported id usable as an array key, or null for a value of another type.
	 */
	private static function importedKey(mixed $id): int|string|null {
		return is_int($id) || is_string($id) ? $id : null;
	}

	/**
	 * An exported text, trimmed, or null when it is empty, not a text or too long.
	 */
	private function importedText(mixed $text, int $maxLength, string $what): ?string {
		try {
			return TextHelper::optional($text, $maxLength);
		} catch (\InvalidArgumentException $e) {
			$this->logger->warning('Dropping an imported ' . $what . ': it is ' . $e->getMessage() . '.');
			return null;
		}
	}

	/**
	 * The exported permissions of a node, or read when they are missing or none.
	 */
	private function importedNodePermissions(mixed $permissions): int {
		if ($permissions === null) {
			return AppInfo::PERMISSION_READ;
		}
		if (!is_numeric($permissions) || (int)$permissions <= 0) {
			$this->logger->warning('An imported application node has the permissions ' . json_encode($permissions) . ', it gets read permissions instead.');
			return AppInfo::PERMISSION_READ;
		}
		return (int)$permissions;
	}

	/**
	 * An exported icon name, or null when this instance has no such icon.
	 */
	private function importedIcon(mixed $icon): ?string {
		return is_string($icon) && IconHelper::isValid($icon) ? $icon : null;
	}

	/**
	 * An exported widget style, or null when it is not one this instance accepts: a style
	 * only changes how a widget is drawn, so the widget is imported without it.
	 *
	 * @return ?array{background: ?string, border: ?string}
	 */
	private function importedStyle(mixed $style): ?array {
		try {
			return WidgetStyle::createFromInputArray($style)->jsonSerialize();
		} catch (\InvalidArgumentException $e) {
			$this->logger->warning('Dropping an imported widget style: ' . $e->getMessage());
			return null;
		}
	}

	/**
	 * @param int $contextId
	 *
	 * @return ContextScheme
	 *
	 * @throws ContainerExceptionInterface
	 * @throws Exception
	 * @throws NotFoundError
	 * @throws NotFoundExceptionInterface
	 */
	public function getScheme(int $contextId, string $userId): ContextScheme {
		$context = $this->applicationMapper->findById($contextId);
		$this->addPageGroups($context, $this->pageMapper->findGroupsByContextId($contextId));
		$tableService = \OCP\Server::get(TableService::class);
		$viewService = \OCP\Server::get(ViewService::class);
		$nodes = $context->getNodes();
		$tables = [];

		foreach ($nodes as &$node) {
			if ($node['node_type'] === AppInfo::NODE_TYPE_TABLE) {
				try {
					$table = $tableService->find($node['node_id']);
					$tableScheme = $tableService->getScheme($node['node_id'], $userId)->jsonSerialize();
					$tables[$node['node_id']] = $tableScheme;
					$node['node_uuid'] = $table->getUuid();
					$node['node_title'] = $table->getTitle();
				} catch (InternalError|PermissionError|NotFoundError $e) {
					$this->logger->error('Failed to enhance context scheme for table node: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
			if ($node['node_type'] === AppInfo::NODE_TYPE_VIEW) {
				try {
					$view = $viewService->find($node['node_id']);
					$node['node_uuid'] = $view->getUuid();
					$node['node_title'] = $view->getTitle();
					if (isset($tables[$view->getTableId()])) {
						continue;
					}
					$tables[$view->getTableId()] = $tableService->getScheme($view->getTableId(), $userId)->jsonSerialize();
				} catch (InternalError|PermissionError|NotFoundError $e) {
					$this->logger->error('Failed to enhance context scheme for view node: ' . $e->getMessage(), ['exception' => $e]);
				}
			}
		}

		return new ContextScheme(
			$context->getName(),
			$context->getIcon(),
			$context->getDescription(),
			array_values($nodes),
			$this->exportColumnNames(self::exportPages($this->getPagesWithWidgets($context), $nodes)),
			array_values($tables),
			$this->menuService->export($context),
			$context->getSlug(),
			$this->contextSettingsService->exportObjects($contextId),
		);
	}

	/**
	 * The pages of an application as a scheme carries them: the source of a widget also
	 * names its table or view by `targetType` and `targetUuid`, and a link to a table or
	 * view carries its `targetUuid`, which an import resolves (a broken link, or one to a
	 * table or view that is not a node, is exported as broken without its target); so does a detail or form page
	 * for the table it is bound to, and a list page for its table or view.
	 *
	 * @param array<int, array<string, mixed>> $pages the pages with their widgets
	 * @param array<array-key, array<string, mixed>> $nodes the nodes of the scheme, with their uuid
	 * @return array<int, array<string, mixed>>
	 */
	private static function exportPages(array $pages, array $nodes): array {
		$targets = [];
		$uuids = [];
		foreach ($nodes as $node) {
			if (isset($node['node_uuid'])) {
				$kind = $node['node_type'] === AppInfo::NODE_TYPE_TABLE ? 'table' : 'view';
				$targets[$node['id']] = ['targetType' => $kind, 'targetUuid' => $node['node_uuid']];
				$uuids[$kind . ':' . $node['node_id']] = $node['node_uuid'];
			}
		}
		foreach ($pages as $pageId => $page) {
			$bound = isset($page['node_rel_id']) ? ($targets[$page['node_rel_id']] ?? null) : null;
			if (in_array($page['page_type'] ?? null, [Page::TYPE_DETAIL, Page::TYPE_FORM], true) && $bound !== null && $bound['targetType'] === 'table') {
				$pages[$pageId] += $bound;
			}
			if (($page['page_type'] ?? null) === Page::TYPE_LIST && $bound !== null) {
				$pages[$pageId] += $bound;
			}
			foreach ($page['widgets'] ?? [] as $index => $widget) {
				if (is_array($widget['source'] ?? null)) {
					$pages[$pageId]['widgets'][$index]['source'] += $targets[$widget['source']['nodeRelId']] ?? [];
				}
				if (is_array($widget['settings'] ?? null)) {
					$pages[$pageId]['widgets'][$index]['settings'] = GridWidgetTypes::mapLinks(
						$widget['settings'],
						static fn (array $link): array => match (true) {
							GridWidgetTypes::isBroken($link) => GridWidgetTypes::brokenWithoutTarget($link),
							isset($uuids[$link['kind'] . ':' . $link['target']]) => $link + ['targetUuid' => $uuids[$link['kind'] . ':' . $link['target']]],
							// a table or view that is not a node of the application opens nothing elsewhere
							in_array($link['kind'], ['table', 'view'], true) => GridWidgetTypes::brokenWithoutTarget($link),
							default => $link,
						},
					);
				}
			}
		}
		return $pages;
	}

	/**
	 * The pages with every column setting of a widget, and every column of the filter of a
	 * stat or chart widget, given as the column's technical name: ids are per instance, so
	 * an import finds the column by its name in the table the widget shows. A column that
	 * is gone is left empty, and a filter condition on it is left out.
	 *
	 * @param array<int, array<string, mixed>> $pages
	 * @return array<int, array<string, mixed>>
	 * @throws Exception
	 */
	private function exportColumnNames(array $pages): array {
		$technicalNames = [];
		foreach ($pages as $pageId => $page) {
			foreach ($page['widgets'] ?? [] as $index => $widget) {
				if (!is_array($widget) || !is_array($widget['settings'] ?? null)) {
					continue;
				}
				$filter = $widget['settings']['filter'] ?? null;
				if (in_array($widget['type'] ?? null, GridWidgetTypes::AGGREGATE_TYPES, true) && is_array($filter)) {
					foreach ($filter as $group) {
						foreach (is_array($group) ? $group : [] as $condition) {
							$columnId = is_array($condition) ? ($condition['columnId'] ?? null) : null;
							if (is_int($columnId) && !Column::isValidMetaTypeId($columnId) && !array_key_exists($columnId, $technicalNames)) {
								try {
									$technicalNames[$columnId] = $this->columnMapper->find($columnId)->getTechnicalName();
								} catch (DoesNotExistException|MultipleObjectsReturnedException) {
									$technicalNames[$columnId] = null;
								}
							}
						}
					}
					$pages[$pageId]['widgets'][$index]['settings']['filter'] = WidgetFilterConverter::toPortable($filter, array_filter($technicalNames, 'is_string'));
				}
				foreach ($this->columnSettingNames($widget['type'] ?? null) as $name) {
					$columnId = $widget['settings'][$name] ?? null;
					if (!is_int($columnId)) {
						continue;
					}
					try {
						$pages[$pageId]['widgets'][$index]['settings'][$name] = $this->columnMapper->find($columnId)->getTechnicalName();
					} catch (DoesNotExistException|MultipleObjectsReturnedException) {
						$pages[$pageId]['widgets'][$index]['settings'][$name] = null;
					}
				}
			}
		}
		return $pages;
	}

	/**
	 * @return list<string> the settings of a widget type that name a column
	 */
	private function columnSettingNames(mixed $type): array {
		return is_string($type) ? $this->gridWidgetTypes->columnSettings($type) : [];
	}

	/**
	 * An imported widget whose column settings, given by technical name, name the column
	 * of that name in the table the widget shows here, or are left empty when that table
	 * has none. An id from another instance is never kept.
	 *
	 * @param array<array-key, mixed> $widgetArr
	 * @param array{0: int, 1: ?int}|null $node the node the widget shows here: its type and id
	 * @return array<array-key, mixed>
	 * @throws Exception
	 */
	private function importedColumns(array $widgetArr, ?array $node): array {
		$names = $this->columnSettingNames($widgetArr['type'] ?? null);
		if ($names === [] || !is_array($widgetArr['settings'] ?? null)) {
			return $widgetArr;
		}
		$columns = null;
		foreach ($names as $name) {
			$technicalName = $widgetArr['settings'][$name] ?? null;
			if (!is_string($technicalName)) {
				// an id names a column of the exporting instance
				$widgetArr['settings'][$name] = null;
				continue;
			}
			if ($node !== null && $node[1] === null) {
				// a preview of an import that adds the table: its columns get ids only when it
				// is written, and a preview writes nothing, so any id stands for the name
				$widgetArr['settings'][$name] = PHP_INT_MAX;
				continue;
			}
			$columns ??= $this->columnsByTechnicalName($node);
			$widgetArr['settings'][$name] = $columns[$technicalName] ?? null;
		}
		return $widgetArr;
	}

	/**
	 * @param array{0: int, 1: ?int}|null $node
	 * @return array<string, int> column ids of the node's table by technical name
	 * @throws Exception
	 */
	private function columnsByTechnicalName(?array $node): array {
		if ($node === null || $node[1] === null) {
			return [];
		}
		try {
			$tableId = $node[0] === AppInfo::NODE_TYPE_TABLE ? $node[1] : $this->viewMapper->find($node[1])->getTableId();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
		$ids = [];
		foreach ($this->columnMapper->findAllByTable($tableId) as $column) {
			$ids[$column->getTechnicalName()] = $column->getId();
		}
		return $ids;
	}

	/**
	 * @param int $contextId
	 * @param array $updateScheme
	 *
	 * @return array|array[]
	 *
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws ContainerExceptionInterface
	 * @throws NotFoundExceptionInterface
	 * @throws BadRequestError
	 */
	public function compareSchemeChanges(int $contextId, array $updateScheme, string $userId): array {
		$context = $this->applicationMapper->findById($contextId);
		$currentScheme = $this->getScheme($contextId, $userId);
		$tableService = \OCP\Server::get(TableService::class);

		$changes = [
			'name' => [
				'from' => $context->getName(),
				'to' => $updateScheme['name'] ?? $context->getName()
			],
			'icon' => [
				'from' => $context->getIcon(),
				'to' => $updateScheme['icon'] ?? $context->getIcon()
			],
			'description' => [
				'from' => $context->getDescription(),
				'to' => $updateScheme['description'] ?? $context->getDescription()
			],
			'nodes' => [
				'from' => $currentScheme->getNodes(),
				'to' => $updateScheme['nodes'] ?? $currentScheme->getNodes()
			],
		];

		$tables = $tableService->findAll();
		$tablesMap = [];
		foreach ($tables as $table) {
			$tablesMap[$table->getUuid()] = $table;
		}

		$updateSchemeTables = $updateScheme['tables'] ?? [];
		$changes['addTables'] = [];
		$changes['modifyTables'] = [];

		// Detect new tables
		foreach ($updateSchemeTables as $table) {
			if (!isset($tablesMap[$table['uuid']])) {
				$changes['addTables'][] = $table;
			}
		}

		// Detect modify tables
		foreach ($updateSchemeTables as $tableUpdateScheme) {
			if (isset($tablesMap[$tableUpdateScheme['uuid']])) {
				$tableLocalId = $tablesMap[$tableUpdateScheme['uuid']]->getId();
				$tableChanges = $tableService->compareTableSchemeChanges($tableLocalId, $tableUpdateScheme);
				if ($tableChanges['hasChanges']) {
					$changes['modifyTables'][$tableUpdateScheme['uuid']] = $tableChanges;
				}
			}
		}

		$changes['nodes']['unresolved'] = is_array($updateScheme['nodes'] ?? null)
			? $this->resolveSchemeNodes($context, $updateScheme['nodes'], $changes['addTables'], $userId)['unresolved']
			: [];

		$pagesGiven = is_array($updateScheme['pages'] ?? null);
		$menuGiven = is_array($updateScheme['menu'] ?? null);
		if ($pagesGiven && !self::areSchemePages($updateScheme['pages'])) {
			throw new BadRequestError('The pages of a scheme must be objects.');
		}
		$schemeNodes = [];
		if (($pagesGiven && $updateScheme['pages'] !== []) || ($menuGiven && $updateScheme['menu'] !== [])) {
			$schemeNodes = $this->previewSchemeNodes(
				$currentScheme->getNodes() ?? [],
				is_array($updateScheme['nodes'] ?? null) ? $updateScheme['nodes'] : [],
				is_array($updateSchemeTables) ? $updateSchemeTables : [],
				$tablesMap,
				$userId,
			);
		}
		$schemePageIds = [];
		$addedPagePositions = [];
		if ($pagesGiven) {
			['pages' => $pages, 'skipped' => $skipped] = $this->resolveSchemePages($context, array_values($updateScheme['pages']), $schemeNodes);
			$changes['pages'] = [
				'to' => array_column($pages, 'entry'),
				'summary' => array_map(static fn (array $page): array => [
					'action' => $page['pageId'] === null ? 'add' : 'update',
					'pageType' => $page['pageType'],
					'title' => $page['title'],
					'currentTitle' => $page['currentTitle'],
					'slug' => $page['slug'],
					'widgetCount' => count($page['widgets']),
					'unlinkedWidgetCount' => $page['unlinkedWidgetCount'],
				], $pages),
				'skipped' => $skipped,
			];
			foreach ($pages as $position => $page) {
				if ($page['exportedSlug'] !== null) {
					$schemePageIds[$page['exportedSlug']] = $page['pageId'];
					if ($page['pageId'] === null) {
						$addedPagePositions[$page['exportedSlug']] = $position;
					}
				}
			}
		}
		if ($menuGiven && $updateScheme['menu'] !== []) {
			$changes['menu'] = ['from' => $currentScheme->getMenu()] + $this->menuService->previewSchemeImport(
				$context,
				$updateScheme['menu'],
				$schemePageIds,
				$schemeNodes,
				$addedPagePositions,
			);
			$currentNodes = $currentScheme->getNodes() ?? [];
			$changes['menu']['withCurrentNodes'] = $this->menuService->previewSchemeImport(
				$context,
				$updateScheme['menu'],
				$schemePageIds,
				$this->previewSchemeNodes($currentNodes, $currentNodes, [], $tablesMap, $userId),
				$addedPagePositions,
			);
		}
		if (($updateScheme['settings'] ?? null) !== null) {
			$changes['settings'] = $this->previewSchemeSettings($context->getId(), $updateScheme['settings']);
		}

		return $changes;
	}

	/**
	 * What an import of the settings of a scheme would write: the settings it replaces, the
	 * ones it writes, whether they differ, and why it would refuse them.
	 *
	 * @return array{from: array{schema: \stdClass, values: \stdClass}, to: mixed, changed: bool, error: ?string}
	 * @throws InternalError
	 */
	private function previewSchemeSettings(int $contextId, mixed $settings): array {
		$from = $this->contextSettingsService->exportObjects($contextId);
		try {
			$validated = $this->contextSettingsService->validateImport($settings);
		} catch (BadRequestError $e) {
			return ['from' => $from, 'to' => $settings, 'changed' => true, 'error' => $e->getMessage()];
		}
		// compared as the maps they are, so the order of keys does not count as a change
		$changed = $validated != $this->contextSettingsService->export($contextId);
		return ['from' => $from, 'to' => $validated, 'changed' => $changed, 'error' => null];
	}

	/**
	 * Whether the pages of a scheme are all objects, in a list or by exported id as the
	 * export gives them.
	 *
	 * @psalm-assert-if-true array<array-key, array<array-key, mixed>> $pages
	 */
	public static function areSchemePages(mixed $pages): bool {
		return is_array($pages) && array_filter($pages, static fn (mixed $page): bool => !is_array($page)) === [];
	}

	/**
	 * The nodes of a scheme that an import makes nodes of the application, by node type and
	 * uuid (`<type>:<uuid>`) as {@see self::resolveSchemePages()} takes them, with their id
	 * when they are here: a node the application has, one the import adds and one here that
	 * the user can manage. Views of different tables can share a uuid, so a view is looked
	 * up only within its table among the tables of the scheme.
	 *
	 * @param array<array-key, mixed> $currentNodes the nodes of the application as its scheme lists them, with their uuid
	 * @param array<array-key, mixed> $schemeNodes
	 * @param array<array-key, mixed> $schemeTables
	 * @param array<string, Table> $localTables the tables here by uuid
	 * @return array<string, ?int>
	 * @throws Exception
	 */
	private function previewSchemeNodes(array $currentNodes, array $schemeNodes, array $schemeTables, array $localTables, string $userId): array {
		$current = [];
		foreach ($currentNodes as $node) {
			if (is_array($node) && is_string($node['node_uuid'] ?? null)) {
				$current[$node['node_type'] . ':' . $node['node_uuid']] = (int)$node['node_id'];
			}
		}
		$schemeTableUuids = [];
		$tableUuidOfView = [];
		foreach ($schemeTables as $table) {
			if (!is_array($table) || !is_string($table['uuid'] ?? null)) {
				continue;
			}
			$schemeTableUuids[$table['uuid']] = true;
			foreach (is_array($table['views'] ?? null) ? $table['views'] : [] as $view) {
				if (is_array($view) && is_string($view['uuid'] ?? null)) {
					$tableUuidOfView[$view['uuid']] = $table['uuid'];
				}
			}
		}

		$wanted = [];
		$lookUp = [];
		foreach ($schemeNodes as $node) {
			$nodeType = is_array($node) ? ($node['node_type'] ?? null) : null;
			$uuid = is_array($node) ? ($node['node_uuid'] ?? null) : null;
			if (($nodeType !== AppInfo::NODE_TYPE_TABLE && $nodeType !== AppInfo::NODE_TYPE_VIEW) || !is_string($uuid)) {
				continue;
			}
			$wanted[$nodeType . ':' . $uuid] = [$nodeType, $uuid];
			$table = $nodeType === AppInfo::NODE_TYPE_VIEW ? ($localTables[$tableUuidOfView[$uuid] ?? ''] ?? null) : null;
			if ($table !== null && !isset($current[$nodeType . ':' . $uuid])) {
				$lookUp[$table->getId()][$uuid] = true;
			}
		}
		$localViews = [];
		if ($lookUp !== []) {
			$uuids = array_keys(array_merge(...array_values($lookUp)));
			foreach ($this->viewMapper->findByTableIdsAndUuids(array_keys($lookUp), $uuids) as $view) {
				$localViews[$view->getTableId() . ':' . $view->getUuid()] = $view->getId();
			}
		}

		$nodes = [];
		foreach ($wanted as $key => [$nodeType, $uuid]) {
			if (isset($current[$key])) {
				$nodes[$key] = $current[$key];
				continue;
			}
			if ($nodeType === AppInfo::NODE_TYPE_TABLE) {
				$id = isset($localTables[$uuid]) ? $localTables[$uuid]->getId() : null;
				$added = $id === null && isset($schemeTableUuids[$uuid]);
			} else {
				$table = $localTables[$tableUuidOfView[$uuid] ?? ''] ?? null;
				$id = $table !== null ? ($localViews[$table->getId() . ':' . $uuid] ?? null) : null;
				$added = $id === null && isset($tableUuidOfView[$uuid]);
			}
			if ($id === null ? $added : $this->permissionsService->canManageNodeById($nodeType, $id, $userId)) {
				$nodes[$key] = $id;
			}
		}
		return $nodes;
	}

	/**
	 * Checks the pages of a scheme against an application of this instance. Pages follow
	 * {@see self::pageSkipReason()}: the start page of the scheme is the start page of the
	 * application, and a grid page is the grid page with its slug, or a new one,
	 * which keeps that name unless the start page has it. An automatic `page_<id>` slug
	 * holds the id of a page, which is unique on the instance, so it is the grid page of the
	 * application with that slug, or a new page with the default name. A scheme brings at most {@see self::MAX_SCHEME_PAGES} pages. A widget is checked as the
	 * API would save it, and the table or view it shows, named by uuid, must be a node of
	 * the application once the nodes of the scheme are imported; a widget never adds a
	 * node, and one whose table or view is not a node is kept without it. A widget that
	 * does not pass is skipped with the reason, and so is a page that cannot be imported;
	 * the pages past the limit, and the widgets of a page past
	 * {@see GridWidgetTypes::MAX_WIDGETS_PER_PAGE}, are skipped with one entry each.
	 *
	 * Each page comes with the id the scheme gives it, the id of the page it updates, its
	 * slug (null for a new page that gets the default name), the title it gets
	 * (the slug for a grid page without one) and its entry with the kept
	 * widgets only.
	 *
	 * @param list<array<array-key, mixed>> $schemePages
	 * @param array<string, ?int> $nodes the nodes of the application after the import, by node type and uuid (`<type>:<uuid>`), with their id when it is known
	 * @return array{pages: list<array{entry: array<array-key, mixed>, exportedSlug: ?string, pageId: ?int, pageType: string, binding: ?array{0: int, 1: ?int}, slug: ?string, title: ?string, settings: ?string, currentTitle: ?string, icon: ?string, description: ?string, widgets: list<array{widget: WidgetInput, source: ?array{0: int, 1: ?int}}>, unlinkedWidgetCount: int}>, skipped: list<array{pageIndex: int, page: mixed, widgetIndex: ?int, widget: mixed, reason: string}>}
	 */
	private function resolveSchemePages(Application $context, array $schemePages, array $nodes): array {
		$startPageId = null;
		$settingsPageId = null;
		$pageIdsByName = [];
		$takenNames = [];
		$currentPages = $context->getPages() ?? [];
		foreach ($currentPages as $pageId => $page) {
			$isStartPage = ($page['page_type'] ?? null) === Page::TYPE_STARTPAGE;
			if ($isStartPage) {
				$startPageId ??= (int)$pageId;
			}
			if (($page['page_type'] ?? null) === Page::TYPE_SETTINGS) {
				$settingsPageId ??= (int)$pageId;
			}
			if (is_string($page['slug'] ?? null)) {
				$takenNames[$page['slug']] = true;
				if (!$isStartPage) {
					$pageIdsByName[($page['page_type'] ?? '') . ':' . $page['slug']] = (int)$pageId;
				}
			}
		}

		$pages = [];
		$skipped = [];
		$skip = static function (int $pageIndex, mixed $pageArr, string $reason, ?int $widgetIndex = null, mixed $widget = null) use (&$skipped): void {
			$skipped[] = [
				'pageIndex' => $pageIndex,
				'page' => is_array($pageArr) ? ($pageArr['title'] ?? $pageArr['slug'] ?? null) : null,
				'widgetIndex' => $widgetIndex,
				'widget' => is_array($widget) ? ($widget['title'] ?? null) : null,
				'reason' => $reason,
			];
		};
		if (count($schemePages) > self::MAX_SCHEME_PAGES) {
			$skip(self::MAX_SCHEME_PAGES, null, (count($schemePages) - self::MAX_SCHEME_PAGES) . ' pages past the limit of ' . self::MAX_SCHEME_PAGES . ' pages of a scheme');
			$schemePages = array_slice($schemePages, 0, self::MAX_SCHEME_PAGES);
		}
		$usedNames = [];
		$hasStartPage = false;
		$hasSettingsPage = false;
		foreach ($schemePages as $pageIndex => $pageArr) {
			$reason = self::pageSkipReason($pageArr, $hasStartPage, $hasSettingsPage);
			if ($reason !== null) {
				$skip($pageIndex, $pageArr, $reason);
				continue;
			}
			$pageType = (string)$pageArr['page_type'];
			$binding = null;
			if ($pageType === Page::TYPE_DETAIL || $pageType === Page::TYPE_FORM) {
				$targetUuid = $pageArr['targetUuid'] ?? null;
				$tableKey = AppInfo::NODE_TYPE_TABLE . ':' . (is_string($targetUuid) ? $targetUuid : '');
				if (($pageArr['targetType'] ?? null) !== 'table' || !is_string($targetUuid) || !array_key_exists($tableKey, $nodes)) {
					$skip($pageIndex, $pageArr, 'the table of a ' . $pageType . ' page is not in the application');
					continue;
				}
				$binding = [AppInfo::NODE_TYPE_TABLE, $nodes[$tableKey]];
			}
			if ($pageType === Page::TYPE_LIST) {
				$targetUuid = $pageArr['targetUuid'] ?? null;
				$nodeType = match ($pageArr['targetType'] ?? null) {
					'table' => AppInfo::NODE_TYPE_TABLE,
					'view' => AppInfo::NODE_TYPE_VIEW,
					default => null,
				};
				$nodeKey = $nodeType . ':' . (is_string($targetUuid) ? $targetUuid : '');
				if ($nodeType === null || !is_string($targetUuid) || !array_key_exists($nodeKey, $nodes)) {
					$skip($pageIndex, $pageArr, 'the table or view of a list page is not in the application');
					continue;
				}
				$binding = [$nodeType, $nodes[$nodeKey]];
			}
			$name = $pageArr['slug'] ?? null;
			$name = is_string($name) && TechnicalNameValidator::isValid($name) && !isset($usedNames[$name]) ? $name : null;
			$pageId = null;
			$slug = null;
			if ($pageType === Page::TYPE_STARTPAGE) {
				if ($startPageId === null) {
					$skip($pageIndex, $pageArr, 'the application has no start page');
					continue;
				}
				$pageId = $startPageId;
			} elseif ($name !== null && isset($pageIdsByName[$pageType . ':' . $name])) {
				$pageId = $pageIdsByName[$pageType . ':' . $name];
			} elseif ($pageType === Page::TYPE_SETTINGS && $settingsPageId !== null) {
				// an application has at most one settings page, so the scheme's one updates it
				$pageId = $settingsPageId;
			} elseif ($name !== null && !Page::isDefaultSlug($name) && !isset($takenNames[$name])) {
				$slug = $name;
			}
			if ($name !== null) {
				$usedNames[$name] = true;
			}
			if ($pageId !== null) {
				$slug = $currentPages[$pageId]['slug'] ?? null;
			}

			$widgets = [];
			$keptEntries = [];
			$unlinked = 0;
			// a settings page shows the settings of its application and holds no widgets
			$widgetArrs = is_array($pageArr['widgets'] ?? null) && $pageType !== Page::TYPE_SETTINGS ? array_values($pageArr['widgets']) : [];
			if (count($widgetArrs) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
				$skip($pageIndex, $pageArr, (count($widgetArrs) - GridWidgetTypes::MAX_WIDGETS_PER_PAGE) . ' widgets past the limit of ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . ' widgets of a page');
				$widgetArrs = array_slice($widgetArrs, 0, GridWidgetTypes::MAX_WIDGETS_PER_PAGE);
			}
			foreach ($widgetArrs as $widgetIndex => $widgetArr) {
				$source = is_array($widgetArr) ? ($widgetArr['source'] ?? null) : null;
				$node = null;
				if ($source !== null) {
					$targetType = is_array($source) ? ($source['targetType'] ?? null) : null;
					$targetUuid = is_array($source) ? ($source['targetUuid'] ?? null) : null;
					$nodeType = $targetType === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW;
					if (($targetType === 'table' || $targetType === 'view') && is_string($targetUuid) && array_key_exists($nodeType . ':' . $targetUuid, $nodes)) {
						$node = [$nodeType, $nodes[$nodeType . ':' . $targetUuid]];
					}
				}
				try {
					$linked = self::schemeLinks($widgetArr, $nodes);
					if (is_array($linked)) {
						$linked = $this->gridWidgetTypes->withSchemeFilter(
							$this->importedColumns($linked, $node),
							$node,
							fn (string $reason) => $this->logger->warning('Dropping the filter of widget ' . $widgetIndex . ' of page ' . $pageIndex . ' of an imported scheme: ' . $reason),
						);
					}
					$widget = $this->readImportedWidget($widgetIndex, $linked);
				} catch (BadRequestError $e) {
					$skip($pageIndex, $pageArr, $e->getMessage(), $widgetIndex, $widgetArr);
					continue;
				}
				if ($source !== null && $node === null) {
					$unlinked++;
				}
				$widgets[] = ['widget' => $widget['widget'], 'source' => $node];
				$keptEntries[] = $widgetArr;
			}

			$title = $this->importedText($pageArr['title'] ?? null, TextHelper::TITLE_MAX_LENGTH, 'page title');
			$pages[] = [
				'entry' => ['widgets' => $keptEntries] + $pageArr,
				'exportedSlug' => $name,
				'pageId' => $pageId,
				'pageType' => $pageType,
				'binding' => $binding,
				'slug' => $slug,
				// a grid page is named by its title, so it never stays without one
				'title' => $title ?? ($pageType !== Page::TYPE_STARTPAGE ? $slug : null),
				'settings' => self::importedPageSettings($pageArr),
				'currentTitle' => $pageId !== null ? ($currentPages[$pageId]['title'] ?? null) : null,
				'icon' => $this->importedIcon($pageArr['icon'] ?? null),
				'description' => $this->importedText($pageArr['description'] ?? null, TextHelper::DESCRIPTION_MAX_LENGTH, 'page description'),
				'widgets' => $widgets,
				'unlinkedWidgetCount' => $unlinked,
			];
		}
		return ['pages' => $pages, 'skipped' => $skipped];
	}

	/**
	 * Saves the pages of a scheme as {@see self::resolveSchemePages()} resolved them. A page
	 * takes the title, icon and description of the scheme, and its widgets replace the
	 * widgets of the page. A new page without a free slug gets the default name,
	 * and a new grid page without a title gets that name as its title. Like a save through
	 * {@see PageService}, the import raises the version of every page it updates, so a save
	 * based on the version from before the import is refused.
	 *
	 * @param Application $context the application, loaded after its nodes were imported
	 * @param list<array{exportedSlug: ?string, pageId: ?int, pageType: string, binding: ?array{0: int, 1: ?int}, slug: ?string, title: ?string, settings: ?string, icon: ?string, description: ?string, widgets: list<array{widget: WidgetInput, source: ?array{0: int, 1: ?int}}>, ...}> $pages
	 * @param array<int, int> $columnIdMap imported column ids by the id the scheme names them with
	 * @return array<int, int> ids of the pages by their position in `$pages`; a page that is skipped has none
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function importSchemePages(Application $context, array $pages, array $columnIdMap = []): array {
		$relIds = [];
		foreach ($context->getNodes() ?? [] as $relId => $node) {
			$relIds[sprintf('t%di%d', $node['node_type'], $node['node_id'])] = (int)$relId;
		}
		$currentPages = $context->getPages() ?? [];
		$pageIds = [];
		foreach ($pages as $position => $resolved) {
			$widgets = $this->placeImportedWidgets(array_map(
				static fn (array $kept): WidgetInput => $kept['widget']->withNodeRelId($kept['source'] !== null ? ($relIds[sprintf('t%di%d', $kept['source'][0], $kept['source'][1])] ?? null) : null),
				$resolved['widgets'],
			));
			$pageId = $resolved['pageId'];
			$pageType = $resolved['pageType'];
			$boundRelId = $resolved['binding'] !== null ? ($relIds[sprintf('t%di%d', $resolved['binding'][0], $resolved['binding'][1])] ?? null) : null;
			$rebinds = $pageId === null || $boundRelId !== ($currentPages[$pageId]['node_rel_id'] ?? null);
			if ($rebinds && $pageType === Page::TYPE_DETAIL && $boundRelId !== null && $this->pageMapper->hasDetailPageForNodeRel($context->getId(), $boundRelId)) {
				// an application has one detail page per table, and an existing one is kept
				$this->logger->warning('Skipping a detail page of an imported scheme: its table already has a detail page');
				continue;
			}
			$columnMap = in_array($pageType, [Page::TYPE_FORM, Page::TYPE_LIST], true) ? $this->schemeColumnMap($context, $boundRelId, $columnIdMap) : [];
			$form = null;
			if ($pageType === Page::TYPE_FORM) {
				$form = $boundRelId !== null ? $this->importedForm($resolved['entry']['form'] ?? null, $columnMap) : null;
				if ($form === null) {
					$this->logger->warning('Skipping a form page of an imported scheme: its table or every column of its form is not here');
					continue;
				}
			}
			if ($pageId === null && $pageType === Page::TYPE_SETTINGS && $this->pageMapper->countByType($context->getId(), Page::TYPE_SETTINGS) > 0) {
				$this->logger->warning('Skipping a settings page of an imported scheme: the application has one');
				continue;
			}
			$listSettings = $pageType === Page::TYPE_LIST && is_array($resolved['entry']['listSettings'] ?? null)
				? PageListSettings::decode(json_encode($resolved['entry']['listSettings']))
				: null;
			if ($pageId !== null) {
				$this->pageMapper->raiseVersion($pageId, null);
				$current = $currentPages[$pageId] ?? [];
				$page = Page::fromRow(['id' => $pageId, 'title' => $current['title'] ?? null, 'icon' => $current['icon'] ?? null, 'description' => $current['description'] ?? null]);
				$page->setTitle($resolved['title']);
				$page->setIcon($resolved['icon']);
				$page->setDescription($resolved['description']);
				if (in_array($pageType, [Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST], true) && $rebinds) {
					$page->setNodeRelId($boundRelId);
					if ($pageType === Page::TYPE_LIST && $listSettings === null) {
						$page->setListSettingsList(null);
					}
				}
				if ($listSettings !== null) {
					$page->setListSettingsList(PageListSettings::withColumnsMapped($listSettings, $columnMap));
				}
				if ($form !== null) {
					$page->setFormConfig($form->toJson());
				}
				$this->importSchemeSidebar($page, $context, $resolved, $boundRelId, $columnIdMap);
				if ($pageType === Page::TYPE_ROADMAP) {
					$page->setSettings($resolved['settings']);
				}
				// a page of the scheme without groups keeps the groups it has here
				if (array_key_exists('groups', $resolved['entry'])) {
					$page->setGroupsList($this->importedPageGroups($resolved['entry']['groups']));
				}
				if ($page->getUpdatedFields() !== []) {
					$this->pageMapper->update($page);
				}
				// a widget that did not change keeps its id, so it keeps what the scheme does not carry
				$this->widgetService->syncPage($pageId, $this->widgetService->keepUnchangedWidgets($pageId, $widgets));
			} else {
				$page = new Page();
				$page->setContextId($context->getId());
				$bindsNode = in_array($pageType, [Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST], true);
				$page->setPageType($bindsNode || in_array($pageType, [Page::TYPE_ROADMAP, Page::TYPE_SETTINGS], true) ? $pageType : Page::TYPE_GRID);
				$page->setNodeRelId($bindsNode ? $boundRelId : null);
				$page->setTitle($resolved['title']);
				$page->setIcon($resolved['icon']);
				$page->setDescription($resolved['description']);
				$page->setSettings($resolved['settings']);
				$page->setFormConfig($form?->toJson());
				if ($listSettings !== null) {
					$page->setListSettingsList(PageListSettings::withColumnsMapped($listSettings, $columnMap));
				}
				$this->importSchemeSidebar($page, $context, $resolved, $boundRelId, $columnIdMap);
				$page->setGroupsList($this->importedPageGroups($resolved['entry']['groups'] ?? null));
				if ($resolved['slug'] === null) {
					$page = $this->pageMapper->insertWithDefaultName($page);
				} else {
					$page->setSlug($resolved['slug']);
					$page = $this->pageMapper->insert($page);
				}
				if ($resolved['title'] === null) {
					$page->resetUpdatedFields();
					$page->setTitle((string)$page->getSlug());
					$this->pageMapper->update($page);
				}
				$pageId = $page->getId();
				$this->widgetService->insertAll($pageId, $widgets);
			}
			$pageIds[$position] = $pageId;
		}
		return $pageIds;
	}

	/**
	 * The column ids a page of a scheme names, mapped to the columns of the table the page is
	 * bound to here (the table of a view): a column of a table the import added or changed is
	 * found by its uuid, and a column of a table that stayed keeps its id.
	 *
	 * @param array<int, int> $columnIdMap imported column ids by exported id
	 * @return array<int, int> column ids here by the id the scheme names them with
	 * @throws Exception
	 */
	private function schemeColumnMap(Application $context, ?int $boundRelId, array $columnIdMap): array {
		$node = $boundRelId !== null ? ($context->getNodes()[$boundRelId] ?? null) : null;
		$tableColumns = [];
		if ($node !== null) {
			try {
				$tableId = $node['node_type'] === AppInfo::NODE_TYPE_TABLE ? (int)$node['node_id'] : $this->viewMapper->find((int)$node['node_id'])->getTableId();
				if ($tableId === null) {
					return [];
				}
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				return [];
			}
			foreach ($this->columnMapper->findAllByTable($tableId) as $column) {
				$tableColumns[$column->getId()] = $column->getId();
			}
		}
		return array_filter($columnIdMap, static fn (int $id): bool => isset($tableColumns[$id])) + $tableColumns;
	}

	/**
	 * The columns of an imported scheme: the id a scheme names a column with, mapped to the
	 * id of the column with the same uuid in the tables the import added or changed.
	 *
	 * @param list<array<string, mixed>> $tableSchemes the tables of the scheme that were imported
	 * @param list<int> $tableIds the ids of those tables here
	 * @return array<int, int> imported column ids by exported id
	 * @throws Exception
	 */
	private function importedColumnIds(array $tableSchemes, array $tableIds): array {
		$exported = [];
		foreach ($tableSchemes as $tableScheme) {
			foreach (is_array($tableScheme['columns'] ?? null) ? $tableScheme['columns'] : [] as $column) {
				if (is_array($column) && is_int($column['id'] ?? null) && is_string($column['uuid'] ?? null)) {
					$exported[$column['id']] = $column['uuid'];
				}
			}
		}
		if ($exported === [] || $tableIds === []) {
			return [];
		}
		$byUuid = [];
		foreach ($this->columnMapper->findAllByTableIds($tableIds) as $column) {
			$byUuid[(string)$column->getUuid()] = $column->getId();
		}
		$map = [];
		foreach ($exported as $exportedId => $uuid) {
			if (isset($byUuid[$uuid])) {
				$map[$exportedId] = $byUuid[$uuid];
			}
		}
		return $map;
	}

	/**
	 * Sets the sidebar a detail page of a scheme carries. A column of a table the import added
	 * or changed is found by its uuid, a column of a table that stayed keeps its id, and a
	 * column that is not in the page's table leaves its tab. A page the scheme gives no
	 * sidebar keeps its own.
	 *
	 * @param array{pageType: string, entry?: array<string, mixed>, ...} $resolved the page as resolved from the scheme
	 * @param array<int, int> $columnIdMap imported column ids by exported id
	 * @throws Exception
	 */
	private function importSchemeSidebar(Page $page, Application $context, array $resolved, ?int $boundRelId, array $columnIdMap): void {
		if ($resolved['pageType'] !== Page::TYPE_DETAIL || !array_key_exists('sidebar', $resolved['entry'] ?? [])) {
			return;
		}
		$page->setSidebarList(PageSidebar::forImport($resolved['entry']['sidebar'], $this->schemeColumnMap($context, $boundRelId, $columnIdMap)));
	}

	/**
	 * @param int $contextId
	 * @param string $name
	 * @param string $iconName
	 * @param string $description
	 * @param array $nodes
	 * @param array $tables
	 * @param string $userId
	 * @param list<mixed>|null $menu the menu of the scheme, see {@see MenuService::readExported()}; null leaves the menu alone
	 * @param array<array-key, array<array-key, mixed>>|null $pages the pages of the scheme, see {@see self::resolveSchemePages()}; null leaves the pages alone
	 *
	 * @return array{context: Application, menuSkipped: list<array{index: int, title: ?string, reason: string}>} the application and the menu items the import skipped
	 *
	 * @throws BadRequestError
	 * @throws ContainerExceptionInterface
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws InternalError
	 * @throws MultipleObjectsReturnedException
	 * @throws NotFoundError
	 * @throws NotFoundExceptionInterface
	 * @throws PermissionError
	 */
	public function importScheme(int $contextId, string $name, string $iconName, string $description, array $nodes, array $tables, string $userId, ?array $menu = null, ?array $pages = null, ?array $settings = null): array {
		// Validate the structure of the columns and views arrays
		if (!isset($tables['addTables']) || !is_array($tables['addTables'])
			|| !isset($tables['modifyTables']) || !is_array($tables['modifyTables'])) {
			throw new BadRequestError('Invalid tables structure provided.');
		}
		foreach ($nodes as $index => $node) {
			if (isset($node['permissions'])) {
				$nodes[$index]['permissions'] = ContextNodeInput::toPermissions($node['permissions']);
			}
		}
		foreach ([...$tables['addTables'], ...$tables['modifyTables']] as $tableScheme) {
			if (!is_array($tableScheme)) {
				throw new BadRequestError('Invalid tables structure provided.');
			}
		}

		$tableService = \OCP\Server::get(TableService::class);
		$viewService = \OCP\Server::get(ViewService::class);
		$columnService = \OCP\Server::get(ColumnService::class);

		// everything that can refuse the import is checked before the first write
		foreach ($tables['addTables'] as $tableScheme) {
			$tableService->validateTableScheme($tableScheme);
		}
		$modifyUuids = [];
		foreach ($tables['modifyTables'] as $tableScheme) {
			if (!isset($tableScheme['uuid'])) {
				throw new BadRequestError('Table scheme must include a UUID for modification.');
			}
			$tableService->validateTableScheme($tableScheme);
			if (is_string($tableScheme['uuid']) && Uuid::isValid($tableScheme['uuid'])) {
				$modifyUuids[] = $tableScheme['uuid'];
			}
		}
		$tablesByUuid = [];
		foreach ($modifyUuids === [] ? [] : $this->tableMapper->findAllByUuids($modifyUuids) as $table) {
			$tablesByUuid[$table->getUuid()] = $table;
		}
		$tablesToModify = [];
		foreach (array_values($tables['modifyTables']) as $index => $tableScheme) {
			$table = is_string($tableScheme['uuid']) ? $tablesByUuid[$tableScheme['uuid']] ?? null : null;
			if ($table === null || !$this->permissionsService->canManageTable($table, $userId)) {
				throw new BadRequestError('The table ' . (is_string($tableScheme['uuid']) ? $tableScheme['uuid'] : 'at position ' . $index) . ' to modify is not here or cannot be managed by the user.');
			}
			$tablesToModify[] = [$table, $tableScheme];
		}

		if ($settings !== null) {
			$this->contextSettingsService->validateImport($settings);
		}

		$schemeNodes = $this->resolveSchemeNodes($this->applicationMapper->findById($contextId, $userId, false), $nodes, $tables['addTables'], $userId);
		if ($schemeNodes['unresolved'] !== []) {
			$first = $schemeNodes['unresolved'][0];
			$others = count($schemeNodes['unresolved']) - 1;
			throw new BadRequestError('Node ' . $first['index'] . ' of the scheme ' . $first['reason'] . '.'
				. ($others > 0 ? ' ' . $others . ' more nodes cannot be imported either.' : ''));
		}

		$addedIds = ['table' => [], 'view' => []];
		foreach ($tables['addTables'] as $tableScheme) {
			$table = $tableService->importTable($tableScheme, $userId);
			$addedIds['table'][(string)$table->getUuid()] = $table->getId();
			foreach ($tableScheme['columns'] as $columnData) {
				$columnService->importColumn($table, $columnData);
			}
			$newColumns = $columnService->findAllByTable($table->getId(), $userId, $table);
			$columnsMap = [];
			foreach ($newColumns as $column) {
				$columnsMap[$column->getUuid()] = $column;
			}
			foreach ($tableScheme['views'] as $viewData) {
				$viewData['viewSettings'] = ViewSettings::createFromInputArray($viewData['viewSettings'] ?? [], $columnsMap)->jsonSerialize();
				$viewData['columnSettings'] = ColumnSettings::createViewSettingsFromInputArray($viewData['columnSettings'], $columnsMap)->jsonSerialize();
				$viewData['sort'] = SortRuleSet::createFromInputArray($viewData['sort'], $columnsMap)->jsonSerialize();
				$viewData['filter'] = FilterSet::createFromInputArray($viewData['filter'], $columnsMap)->jsonSerialize();
				$view = $viewService->importView($table->getId(), $viewData, $userId);
				$addedIds['view'][(string)$view->getUuid()] = $view->getId();
			}
		}

		foreach ($tablesToModify as [$table, $tableScheme]) {
			$tableService->updateTableStructure($table->getId(), $tableScheme['columns'], $tableScheme['views'], $tableScheme['columnOrder'], $tableScheme['sort'], $userId);
		}
		$columnIdMap = $this->importedColumnIds(
			[...$tables['addTables'], ...array_map(static fn (array $modify): array => $modify[1], $tablesToModify)],
			[...array_values($addedIds['table']), ...array_map(static fn (array $modify): int => $modify[0]->getId(), $tablesToModify)],
		);

		$resolvedNodes = [];
		$nodeIds = [];
		foreach ($schemeNodes['resolved'] as $node) {
			$id = $node['id'] ?? $addedIds[$node['kind']][$node['uuid']];
			$nodeIds[$node['type'] . ':' . $node['uuid']] = $id;
			$resolvedNodes[] = [
				'id' => $id,
				'type' => $node['type'],
			] + ($node['permissions'] === null ? [] : ['permissions' => $node['permissions']])
				+ (is_string($nodes[$node['index']]['slug'] ?? null) ? ['slug' => $nodes[$node['index']]['slug']] : []);
		}

		// the application stays locked by update() until the caller's transaction ends, so
		// the pages are written in order with a delete of the application
		$context = $this->update($contextId, $userId, $name, $iconName, $description, $resolvedNodes, null, true);
		if ($settings !== null) {
			$this->contextSettingsService->import($contextId, $settings, $userId);
		}
		if ($pages === null && $menu === null) {
			return ['context' => $context, 'menuSkipped' => []];
		}
		$withNodes = $this->applicationMapper->findById($contextId, $userId);
		$schemePageIds = [];
		$importedPageIds = [];
		if ($pages !== null) {
			['pages' => $schemePages, 'skipped' => $skipped] = $this->resolveSchemePages($withNodes, array_values($pages), $nodeIds);
			foreach ($skipped as $skip) {
				$this->logger->warning('Skipping ' . ($skip['widgetIndex'] === null ? '' : 'widget ' . $skip['widgetIndex'] . ' of ') . 'page ' . $skip['pageIndex'] . ' of an imported scheme: ' . $skip['reason']);
			}
			$importedPageIds = $this->importSchemePages($withNodes, $schemePages, $columnIdMap);
			foreach ($schemePages as $position => $schemePage) {
				if ($schemePage['exportedSlug'] !== null && isset($importedPageIds[$position])) {
					$schemePageIds[$schemePage['exportedSlug']] = $importedPageIds[$position];
				}
			}
		}
		$menuSkipped = [];
		if ($menu !== null) {
			$pageIds = array_flip(array_map(static fn (array $page): string => (string)($page['slug'] ?? ''), $withNodes->getPages() ?? []));
			$menuSkipped = $this->menuService->import(
				$withNodes,
				$menu,
				fn (string $kind, string $uuid): ?int => $this->nodeRelId($withNodes, $kind, $nodeIds[($kind === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW) . ':' . $uuid] ?? null),
				static fn (string $slug): ?int => MenuService::addedPagePosition($slug) !== null
					? ($importedPageIds[MenuService::addedPagePosition($slug)] ?? null)
					: ($pageIds[$slug] ?? $schemePageIds[$slug] ?? null),
			);
			$this->logSkippedMenuItems($menuSkipped);
		}

		return ['context' => $pages !== null ? $this->applicationMapper->findById($contextId, $userId) : $context, 'menuSkipped' => $menuSkipped];
	}

	/**
	 * Nodes the application already has keep their slug. A new node takes the
	 * slug from the scheme when it is valid, unreserved and not taken by a
	 * relation that stays in the application, else it gets the default.
	 * A node the scheme lists more than once is imported once, with its last entry and at its place.
	 *
	 * @psalm-param list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}> $nodes
	 * @param array<int, array{id: int, node_id: int, node_type: int, permissions: int, slug: ?string}> $currentNodes the relations of the application by id
	 * @param array<string, true> $takenSlugs the slugs of the relations that stay
	 * @return list<array{id: int, type: int, permissions?: int, order?: int, slug?: string}>
	 */
	private function withImportableNodeSlugs(array $nodes, array $currentNodes, array $takenSlugs): array {
		$currentKeys = self::relationIdsByNodeKey($currentNodes);

		// the update takes every node only once, so a node listed more than once keeps its last entry, values and position
		$nodesByKey = [];
		foreach ($nodes as $node) {
			$key = ContextNodeInput::nodeKey($node['type'], $node['id']);
			unset($nodesByKey[$key]);
			$nodesByKey[$key] = $node;
		}

		$importableNodes = [];
		foreach ($nodesByKey as $key => $node) {
			$requestedSlug = $node['slug'] ?? null;
			unset($node['slug']);
			$slug = isset($currentKeys[$key]) ? null : self::availableNodeSlug($requestedSlug, $takenSlugs);
			if ($slug !== null) {
				$node['slug'] = $slug;
				$takenSlugs[$slug] = true;
			}
			$importableNodes[] = $node;
		}
		return $importableNodes;
	}
}
