<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\MenuItem;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\MenuOrderEntry;
use OCA\Tables\Model\MenuTarget;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;

/**
 * The menu of an application. Every item opens something inside the application, so
 * all readers see the same menu; an item whose target is gone is left out.
 *
 * Every write checks that the user manages the application and that an item belongs
 * to it. Readers who cannot manage the application do not see items whose table or
 * view they cannot read.
 *
 * @psalm-import-type TablesMenuItem from ResponseDefinitions
 * @psalm-import-type TablesMenuSchemeTarget from ResponseDefinitions
 * @psalm-type TablesMenuExportItem = array{parent: ?int, title: ?string, displayTitle: string, icon: ?string, description: ?string, target: TablesMenuSchemeTarget|null, groups?: list<string>}
 */
class MenuService {
	use TTransactional;

	private const ITEM = 'a menu item';
	private const CHANGED_IN_BETWEEN = 'The menu was changed by another save in the meantime. Load it again and retry.';
	private const ADDED_PAGE_PREFIX = '#';
	private const START_PAGE_STAYS = 'The menu keeps an item that opens the start page. It can be moved and renamed, not deleted or pointed elsewhere.';

	public function __construct(
		private readonly ApplicationMapper $applicationMapper,
		private readonly ApplicationNodeRelationMapper $contextNodeRelMapper,
		private readonly MenuItemMapper $menuItemMapper,
		private readonly PermissionsService $permissionsService,
		private readonly TableMapper $tableMapper,
		private readonly ViewMapper $viewMapper,
		private readonly IDBConnection $dbc,
		private readonly IL10N $l10n,
		private readonly IGroupManager $groupManager,
		private readonly UserHelper $userHelper,
		private readonly PageMapper $pageMapper,
	) {
	}

	/**
	 * The menu of an application in display order, with the version of its order that
	 * {@see self::saveOrder()} expects. Readers who cannot manage the application do not
	 * see empty groups.
	 *
	 * @return array{menu: list<TablesMenuItem>, version: string}
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function findAll(int $contextId, string $userId): array {
		$context = $this->applicationMapper->findById($contextId, $userId);
		$manager = $this->permissionsService->canManageContext($context, $userId);
		$items = $this->menuItemMapper->findByContextId($contextId);
		if (!$manager) {
			$items = $this->itemsForGroupsOf($items, $userId);
		}
		$items = $this->visibleItems($context, $items, $manager);
		$menu = $this->serialize($context, $items, $manager);
		if (!$manager) {
			$menu = self::forReader($menu);
		}
		return ['menu' => $menu, 'version' => $this->version($items)];
	}

	/**
	 * Adds an item to the end of the menu. Without a target the item is a group, which
	 * needs a title. The target is checked in the transaction that saves the item.
	 *
	 * @return TablesMenuItem
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function create(int $contextId, ?string $title, ?string $icon, ?string $description, ?MenuTarget $target, string $userId): array {
		return $this->atomic(function () use ($contextId, $title, $icon, $description, $target, $userId): array {
			$this->lockApplication($contextId);
			$this->lockTarget($target);
			$context = $this->managedContext($contextId, $userId);
			$items = $this->menuItemMapper->findByContextId($contextId);
			if (count($items) >= MenuItem::MAX_ITEMS_PER_APPLICATION) {
				throw new BadRequestError('A menu holds at most ' . MenuItem::MAX_ITEMS_PER_APPLICATION . ' items.');
			}

			$item = $this->newItem($context, TextHelper::title($title, self::ITEM), IconHelper::optional($icon, self::ITEM), TextHelper::description($description, self::ITEM), $target === null ? null : $this->validateTarget($target, $context));
			$item->setOrder($items === [] ? 0 : max(array_map(static fn (MenuItem $item): int => $item->getOrder(), $items)) + 1);

			return $this->serializeOne($context, $this->menuItemMapper->insert($item));
		}, $this->dbc);
	}

	/**
	 * Changes the fields of an item. A null argument keeps the current value; an empty
	 * title, icon or description removes it, and an item without a title shows the title
	 * of what it opens. A target replaces the previous one and is checked in the
	 * transaction that saves it; a group that holds items cannot get one, and the only
	 * item that opens the start page keeps that target.
	 *
	 * @return TablesMenuItem
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function update(int $contextId, int $itemId, ?string $title, ?string $icon, ?string $description, ?MenuTarget $target, string $userId): array {
		return $this->atomic(function () use ($contextId, $itemId, $title, $icon, $description, $target, $userId): array {
			$this->lockApplication($contextId);
			$this->lockTarget($target);
			[$item, $context] = $this->getItem($contextId, $itemId, $userId);

			if ($title !== null) {
				$item->setTitle(TextHelper::title($title, self::ITEM));
			}
			if ($icon !== null) {
				$item->setIcon(IconHelper::optional($icon, self::ITEM));
			}
			if ($description !== null) {
				$item->setDescription(TextHelper::description($description, self::ITEM));
			}
			if ($target !== null) {
				foreach ($this->menuItemMapper->findByContextId($context->getId()) as $other) {
					if ($other->getParentId() === $itemId) {
						throw new BadRequestError('A group that holds items cannot open something. Move its items out first.');
					}
				}
				$newTarget = $this->validateTarget($target, $context);
				if (($newTarget['pageId'] ?? null) !== $item->getPageId() && $this->isOnlyStartPageItem($context, $item)) {
					throw new BadRequestError(self::START_PAGE_STAYS);
				}
				$item->setTarget($newTarget);
			}
			$this->assertValid($item);

			$this->menuItemMapper->update($item);
			return $this->serializeOne($context, $item);
		}, $this->dbc);
	}

	/**
	 * Limits an item to groups, or with null or an empty list shows it to everyone again.
	 * Every group must exist. The groups hide the item from who is in none of them; they
	 * never grant access to what it opens.
	 *
	 * @param mixed $groups list of group ids, or null
	 * @return TablesMenuItem
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function setGroups(int $contextId, int $itemId, mixed $groups, string $userId): array {
		$groups = GroupVisibility::normalize($groups);
		return $this->atomic(function () use ($contextId, $itemId, $groups, $userId): array {
			$this->lockApplication($contextId);
			[$item, $context] = $this->getItem($contextId, $itemId, $userId);
			// only a manager of the application learns whether a group exists
			foreach ($groups ?? [] as $groupId) {
				if (!$this->groupManager->groupExists($groupId)) {
					throw new BadRequestError('Group ' . $groupId . ' does not exist');
				}
			}
			$item->setGroupsList($groups);
			$this->menuItemMapper->update($item);
			return $this->serializeOne($context, $item);
		}, $this->dbc);
	}

	/**
	 * Takes a deleted group out of every item limited to it, in one transaction. An item
	 * whose last group goes stays hidden from members; its managers still see it.
	 *
	 * @throws Exception
	 */
	public function removeGroup(string $groupId): void {
		$this->atomic(function () use ($groupId): void {
			foreach ($this->menuItemMapper->findLimitedToGroup($groupId) as $item) {
				$groups = $item->getGroupsList();
				if ($groups === null || !in_array($groupId, $groups, true)) {
					continue;
				}
				$item->setGroupsList(GroupVisibility::without($groups, $groupId));
				$this->menuItemMapper->update($item);
			}
		}, $this->dbc);
	}

	/**
	 * Deletes an item. The items of a deleted group move to the top level. The only item
	 * that opens the start page cannot be deleted; it can be moved and renamed.
	 *
	 * @return TablesMenuItem the deleted item
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function delete(int $contextId, int $itemId, string $userId): array {
		return $this->atomic(function () use ($contextId, $itemId, $userId): array {
			$this->lockApplication($contextId);
			[$item, $context] = $this->getItem($contextId, $itemId, $userId);
			if ($this->isOnlyStartPageItem($context, $item)) {
				throw new BadRequestError(self::START_PAGE_STAYS);
			}
			$deleted = $this->serializeOne($context, $item);
			if ($item->isGroup()) {
				$this->menuItemMapper->clearParent($contextId, $item->getId());
			}
			$this->menuItemMapper->delete($item);
			return $deleted;
		}, $this->dbc);
	}

	/**
	 * Saves the order and grouping of the whole menu in one transaction. The list holds
	 * every item exactly once, in display order, each with the id of its group or null.
	 * Only top-level groups hold items, and a group comes before its items. A save based
	 * on another version than the current one is refused, whatever changed in between.
	 *
	 * @param list<MenuOrderEntry> $order
	 * @param string $version the version of the order the list was built from
	 * @return array{menu: list<TablesMenuItem>, version: string} the whole menu
	 * @throws BadRequestError
	 * @throws ConflictError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function saveOrder(int $contextId, array $order, string $version, string $userId): array {
		return $this->atomic(function () use ($contextId, $order, $version, $userId): array {
			$this->lockApplication($contextId);
			$context = $this->managedContext($contextId, $userId);
			$visible = $this->visibleItems($context, $this->menuItemMapper->findByContextId($context->getId()), true);
			if (!hash_equals($this->version($visible), $version)) {
				throw new ConflictError(self::CHANGED_IN_BETWEEN);
			}
			$items = [];
			foreach ($visible as $item) {
				$items[$item->getId()] = $item;
			}

			$parents = [];
			$positions = [];
			foreach ($order as $position => $entry) {
				$id = $entry->id;
				$parentId = $entry->parentId;
				if (!isset($items[$id])) {
					throw new BadRequestError('Menu item ' . $id . ' is not an item of application ' . $context->getId());
				}
				if (array_key_exists($id, $parents)) {
					throw new BadRequestError('Menu item ' . $id . ' is listed twice.');
				}
				$parents[$id] = $parentId;
				$positions[$id] = $position;
			}
			if (count($parents) !== count($items)) {
				throw new BadRequestError('The order lists every item of the menu.');
			}

			foreach ($parents as $id => $parentId) {
				if ($parentId !== null && ($items[$id]->isGroup() || !isset($positions[$parentId]) || $positions[$parentId] > $positions[$id] || !$items[$parentId]->isGroup() || $parents[$parentId] !== null)) {
					throw new BadRequestError('Menu item ' . $id . ' can only sit in a group at the top level listed before it, and groups cannot sit in a group.');
				}
			}

			$changed = [];
			foreach ($parents as $id => $parentId) {
				if ($items[$id]->getOrder() !== $positions[$id] || $items[$id]->getParentId() !== $parentId) {
					$changed[$id] = ['order' => $positions[$id], 'parentId' => $parentId];
					$items[$id]->setOrder($positions[$id]);
					$items[$id]->setParentId($parentId);
				}
			}
			$this->menuItemMapper->updatePositions($changed);
			$saved = array_map(static fn (int $id): MenuItem => $items[$id], array_keys($parents));
			return ['menu' => $this->serialize($context, $saved, true), 'version' => $this->version($saved)];
		}, $this->dbc);
	}

	/**
	 * The application, when the user manages it.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	private function managedContext(int $contextId, string $userId): Application {
		$context = $this->applicationMapper->findById($contextId, $userId);
		if (!$this->permissionsService->canManageContext($context, $userId)) {
			throw new PermissionError('Only who manages application ' . $contextId . ' can change its menu.');
		}
		return $context;
	}

	/**
	 * Whether the item opens the start page and no other item of the menu does.
	 *
	 * @throws Exception
	 */
	private function isOnlyStartPageItem(Application $context, MenuItem $item): bool {
		$startPageId = $this->startPageId($context);
		if ($startPageId === null || $item->getPageId() !== $startPageId) {
			return false;
		}
		foreach ($this->menuItemMapper->findByContextId($context->getId()) as $other) {
			if ($other->getId() !== $item->getId() && $other->getPageId() === $startPageId) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The menu as an export carries it: a page by its slug, a table or view by
	 * uuid, and the group of an item by the group's position in the exported menu. Each
	 * item keeps the title it shows, for a preview; an import reads only its own title.
	 * With a user who cannot manage the application, the menu is the one that user reads.
	 *
	 * @return list<TablesMenuExportItem>
	 * @throws Exception
	 */
	public function export(Application $context, ?string $userId = null): array {
		$items = $this->menuItemMapper->findByContextId($context->getId());
		$nodes = $context->getNodes() ?? [];
		$nodeIds = $this->nodeIdsByType($items, $nodes);
		$nodesById = [
			AppInfo::NODE_TYPE_TABLE => $this->tableMapper->findMany($nodeIds[AppInfo::NODE_TYPE_TABLE]),
			AppInfo::NODE_TYPE_VIEW => $this->viewMapper->findMany($nodeIds[AppInfo::NODE_TYPE_VIEW]),
		];
		$manager = $userId === null || $this->permissionsService->canManageContext($context, $userId);
		$menu = $this->serialize($context, $items, $manager, array_map(static fn (array $entities): array => array_map(static fn (Table|View $entity): ?string => $entity->getTitle(), $entities), $nodesById));
		if (!$manager) {
			$menu = self::forReader($menu);
		}
		$pages = $context->getPages() ?? [];
		$positions = [];
		$exported = [];
		foreach ($menu as $item) {
			$target = $item['target'];
			if (isset($target['pageId'])) {
				$slug = $pages[$target['pageId']]['slug'] ?? null;
				if (!is_string($slug)) {
					continue;
				}
				$target = ['page' => $slug];
			} elseif (isset($target['nodeRelId'])) {
				$node = $nodes[$target['nodeRelId']];
				$entity = $nodesById[$node['node_type']][$node['node_id']] ?? null;
				if ($entity === null) {
					continue;
				}
				$uuid = (string)$entity->getUuid();
				$target = $node['node_type'] === AppInfo::NODE_TYPE_TABLE ? ['table' => $uuid] : ['view' => $uuid];
			}
			$positions[$item['id']] = count($exported);
			$exported[] = [
				'parent' => $item['parentId'] === null ? null : ($positions[$item['parentId']] ?? null),
				'title' => $item['title'],
				'displayTitle' => $item['displayTitle'],
				'icon' => $item['icon'],
				'description' => $item['description'],
				'target' => $target,
			] + (($item['groups'] ?? null) !== null ? ['groups' => $item['groups']] : []);
		}
		return $exported;
	}

	/**
	 * Replaces the menu of an application with an exported one, as {@see self::readExported()}
	 * reads it, and returns the items it skipped. A menu of which no item is kept leaves the
	 * menu as it is. A menu that keeps items but none that opens the start page is refused,
	 * as the menu keeps such an item. Callers check permissions.
	 *
	 * @param list<mixed> $exported
	 * @param \Closure(string, string): ?int $nodeRelIdOf
	 * @param \Closure(string): ?int $pageIdOf
	 * @return list<array{index: int, title: ?string, reason: string}>
	 * @throws BadRequestError
	 * @throws Exception
	 */
	public function import(Application $context, array $exported, \Closure $nodeRelIdOf, \Closure $pageIdOf): array {
		['items' => $items, 'skipped' => $skipped] = $this->readExported($context, $exported, $nodeRelIdOf, $pageIdOf);
		if ($items === []) {
			return $skipped;
		}
		$refusal = $this->startPageRefusal($context, $items);
		if ($refusal !== null) {
			throw new BadRequestError(self::START_PAGE_STAYS, 0, null, $refusal);
		}

		$this->atomic(function () use ($context, $items): void {
			$this->menuItemMapper->deleteByContextId($context->getId());
			$idsByIndex = [];
			foreach ($items as $position => ['item' => $item, 'index' => $index, 'parent' => $parent]) {
				$item->setOrder($position);
				$item->setParentId($parent === null ? null : $idsByIndex[$parent]);
				$idsByIndex[$index] = $this->menuItemMapper->insert($item)->getId();
			}
		}, $this->dbc);

		return $skipped;
	}

	/**
	 * Why an import that keeps the given items is refused, translated: when the application
	 * has a start page and none of the items opens it. Null when the import may save them.
	 *
	 * @param list<array{item: MenuItem, entry: array<array-key, mixed>, index: int, parent: ?int}> $items
	 */
	private function startPageRefusal(Application $context, array $items): ?string {
		$startPageId = $this->startPageId($context);
		if ($items === [] || $startPageId === null) {
			return null;
		}
		foreach ($items as ['item' => $item]) {
			if ($item->getPageId() === $startPageId) {
				return null;
			}
		}
		return $this->l10n->t('The menu keeps an item that opens the start page. It can be moved and renamed, not deleted or pointed elsewhere.');
	}

	/**
	 * Reads an exported menu for an application. Every item is checked like the API
	 * checks it, and skipped, with the reason, when it fails or when its target did not
	 * come along. The reason is translated. An icon this instance does not have and a title or description that is
	 * too long are left out instead, except for the title of a group, which is cut short. Entries past the {@see MenuItem::MAX_ITEMS_PER_APPLICATION}th are not read
	 * and are skipped with one record for all of them. `$pageIdOf`
	 * gives the page of the application for the slug of an exported page, or null. `$nodeRelIdOf`
	 * gives the node relation for the kind (`table` or `view`) and uuid, or null. A resolver
	 * may throw a {@see BadRequestError} to skip the item with its own reason.
	 * An item sits in the group at the position it names when that group came before it
	 * and was kept; otherwise it moves to the top.
	 *
	 * @param list<mixed> $exported
	 * @param \Closure(string, string): ?int $nodeRelIdOf
	 * @param \Closure(string): ?int $pageIdOf
	 * @return array{items: list<array{item: MenuItem, entry: array<array-key, mixed>, index: int, parent: ?int}>, skipped: list<array{index: int, title: ?string, reason: string}>}
	 */
	public function readExported(Application $context, array $exported, \Closure $nodeRelIdOf, \Closure $pageIdOf): array {
		$items = [];
		$skipped = [];
		$groups = [];
		$exported = array_values($exported);
		foreach (array_slice($exported, 0, MenuItem::MAX_ITEMS_PER_APPLICATION) as $index => $entry) {
			try {
				if (!is_array($entry)) {
					throw new BadRequestError('It is not an object.', 0, null, $this->l10n->t('It is not a menu item.'));
				}
				$target = ($entry['target'] ?? null) === null ? null : $this->importedTarget($entry['target'], $context, $pageIdOf, $nodeRelIdOf);
				$title = self::importedOptional($this->importedText($entry, 'title'), TextHelper::TITLE_MAX_LENGTH, $target === null);
				if ($target === null && $title === null) {
					throw new BadRequestError('A group needs a title.', 0, null, $this->l10n->t('A group needs a title.'));
				}
				$item = $this->newItem($context, $title, self::importedIcon($this->importedText($entry, 'icon')), self::importedOptional($this->importedText($entry, 'description'), TextHelper::DESCRIPTION_MAX_LENGTH), $target);
				// a group this instance lacks is kept: the item stays hidden rather than shown to all
				$item->setGroupsList(GroupVisibility::imported($entry['groups'] ?? null));
			} catch (BadRequestError $e) {
				$skipped[] = ['index' => $index, 'title' => is_array($entry) ? self::importedTitle($entry) : null, 'reason' => $e->translatedMessage ?? $e->getMessage()];
				continue;
			}
			$parent = $entry['parent'] ?? null;
			$parent = !$item->isGroup() && is_int($parent) && isset($groups[$parent]) ? $parent : null;
			if ($item->isGroup()) {
				$groups[$index] = true;
			}
			$items[] = ['item' => $item, 'entry' => $entry, 'index' => $index, 'parent' => $parent];
		}
		$leftOut = count($exported) - MenuItem::MAX_ITEMS_PER_APPLICATION;
		if ($leftOut > 0) {
			$skipped[] = ['index' => MenuItem::MAX_ITEMS_PER_APPLICATION, 'title' => null, 'reason' => $this->l10n->t('A menu holds at most %1$s items. %2$s more were left out.', [MenuItem::MAX_ITEMS_PER_APPLICATION, $leftOut])];
		}
		return ['items' => $items, 'skipped' => $skipped];
	}

	/**
	 * The node relations of an application by kind (`table` or `view`) and the uuid of their
	 * table or view, for resolving the tables and views of an exported menu. A view uuid is
	 * unique per table only; when two views of the application share one, the first counts.
	 *
	 * @return array<string, array<string, int>>
	 * @throws Exception
	 */
	public function nodeRelIdsByUuid(Application $context): array {
		$relIdsByNode = [];
		foreach ($context->getNodes() ?? [] as $relId => $node) {
			$relIdsByNode[$node['node_type']][$node['node_id']] ??= (int)$relId;
		}
		$entities = [
			'table' => $this->tableMapper->findMany(array_keys($relIdsByNode[AppInfo::NODE_TYPE_TABLE] ?? [])),
			'view' => $this->viewMapper->findMany(array_keys($relIdsByNode[AppInfo::NODE_TYPE_VIEW] ?? [])),
		];
		$relIds = [];
		foreach ($entities as $kind => $byId) {
			$nodeType = $kind === 'table' ? AppInfo::NODE_TYPE_TABLE : AppInfo::NODE_TYPE_VIEW;
			foreach ($byId as $id => $entity) {
				$relIds[$kind][(string)$entity->getUuid()] ??= $relIdsByNode[$nodeType][$id];
			}
		}
		return $relIds;
	}

	/**
	 * The menu a scheme import into this application would save, as the preview shows it and
	 * as the import takes it back: a page target names the slug of the page of the application
	 * it stands for, or `#<position>` of a page the import adds, its position among the pages
	 * the import takes, which no slug can be, and shows the title it gets there, an item names its group by the group's position among the
	 * kept items, and only tables and views that are nodes of the application after the
	 * import count as having come along. Both come resolved, so that the menu and the pages
	 * of the preview agree. `refusal` says why the import of the menu would be refused, or
	 * is null.
	 *
	 * @param list<mixed> $menu
	 * @param array<string, ?int> $schemePageIds the page of the application for a page of the scheme by its slug in the scheme, null for a page the import adds
	 * @param array<string, ?int> $schemeNodes the tables and views that are nodes of the application after the import, by node type and uuid (`<type>:<uuid>`)
	 * @param array<string, int> $addedPagePositions the position of each page the import adds among the pages it takes, by its slug in the scheme
	 * @return array{to: list<array<array-key, mixed>>, skipped: list<array{index: int, title: ?string, reason: string}>, refusal: ?string}
	 */
	public function previewSchemeImport(Application $context, array $menu, array $schemePageIds, array $schemeNodes, array $addedPagePositions = []): array {
		['items' => $items, 'skipped' => $skipped] = $this->readExported(
			$context,
			$menu,
			static fn (string $kind, string $uuid): ?int => array_key_exists(($kind === 'view' ? AppInfo::NODE_TYPE_VIEW : AppInfo::NODE_TYPE_TABLE) . ':' . $uuid, $schemeNodes) ? 0 : null,
			// a page the import adds is not there yet; any id passes the check
			static fn (string $slug): ?int => array_key_exists($slug, $schemePageIds) ? ($schemePageIds[$slug] ?? 0) : null,
		);
		$pages = $context->getPages() ?? [];
		$positions = array_flip(array_column($items, 'index'));
		$entries = array_map(static function (array $item) use ($positions, $pages, $context, $addedPagePositions): array {
			$entry = ['parent' => $item['parent'] === null ? null : $positions[$item['parent']]] + $item['entry'];
			$pageId = $item['item']->getPageId();
			if ($pageId !== null && isset($pages[$pageId])) {
				$entry['target'] = ['page' => (string)$pages[$pageId]['slug']];
				$entry['displayTitle'] = $item['item']->getTitle() ?? $pages[$pageId]['title'] ?? $context->getName();
			} elseif ($pageId !== null && isset($addedPagePositions[$item['entry']['target']['page'] ?? ''])) {
				$entry['target'] = ['page' => self::ADDED_PAGE_PREFIX . $addedPagePositions[$item['entry']['target']['page']]];
			}
			return $entry;
		}, $items);
		return ['to' => $entries, 'skipped' => $skipped, 'refusal' => $this->startPageRefusal($context, $items)];
	}

	/**
	 * The position among the pages of a scheme import that a page target `#<position>` names,
	 * or null for a slug.
	 */
	public static function addedPagePosition(string $page): ?int {
		return preg_match('/^' . preg_quote(self::ADDED_PAGE_PREFIX, '/') . '(0|[1-9][0-9]*)$/', $page, $match) === 1 ? (int)$match[1] : null;
	}

	/**
	 * The target of an exported item as the API takes it. `{page}` (a slug), `{table}` and
	 * `{view}` are translated by the resolvers, which give pages and node relations of the
	 * application; `{url}` is checked like the API checks a target.
	 *
	 * @param \Closure(string): ?int $pageIdOf
	 * @param \Closure(string, string): ?int $nodeRelIdOf
	 * @return array{pageId: int}|array{nodeRelId: int}|array{url: string}
	 * @throws BadRequestError
	 */
	private function importedTarget(mixed $target, Application $context, \Closure $pageIdOf, \Closure $nodeRelIdOf): array {
		if (is_array($target) && count($target) === 1) {
			$kind = (string)array_key_first($target);
			$value = $target[$kind];
			if ($kind === 'page' && is_string($value)) {
				return ['pageId' => $pageIdOf($value) ?? throw new BadRequestError('The application has no page ' . $value . '.', 0, null, $this->l10n->t('The application has no page %s.', [$value]))];
			}
			if (($kind === 'table' || $kind === 'view') && is_string($value)) {
				return ['nodeRelId' => $nodeRelIdOf($kind, $value) ?? throw new BadRequestError('Its ' . $kind . ' ' . $value . ' is not part of the application.', 0, null, $kind === 'table'
					? $this->l10n->t('Its table is not part of the application.')
					: $this->l10n->t('Its view is not part of the application.'))];
			}
			if ($kind === 'url') {
				try {
					return $this->validateTarget(MenuTarget::fromArray($target), $context);
				} catch (BadRequestError $e) {
					throw new BadRequestError($e->getMessage(), 0, $e, $this->l10n->t('Its link is not an http or https address of at most %s characters.', [MenuItem::URL_MAX_LENGTH]));
				}
			}
		}
		throw new BadRequestError('Its target is not {page}, {table}, {view} or {url}.', 0, null, $this->l10n->t('It opens something other than a page, a table, a view or a link.'));
	}

	/**
	 * A text field of an exported item, or null when it is left out.
	 *
	 * @param array<array-key, mixed> $entry
	 * @throws BadRequestError
	 */
	private function importedText(array $entry, string $field): ?string {
		$value = $entry[$field] ?? null;
		if ($value !== null && !is_string($value)) {
			throw new BadRequestError('Its ' . $field . ' is not a text.', 0, null, match ($field) {
				'title' => $this->l10n->t('Its title is not a text.'),
				'icon' => $this->l10n->t('Its icon is not a text.'),
				default => $this->l10n->t('Its description is not a text.'),
			});
		}
		return $value;
	}

	/**
	 * An exported text, trimmed, or null when it is empty or too long. With `$cut` a text
	 * that is too long is cut to the length instead.
	 */
	private static function importedOptional(?string $text, int $maxLength, bool $cut = false): ?string {
		if ($cut && $text !== null) {
			$text = mb_substr(TextHelper::trim($text), 0, $maxLength);
		}
		try {
			return TextHelper::optional($text, $maxLength);
		} catch (\InvalidArgumentException) {
			return null;
		}
	}

	/**
	 * An exported icon name, or null when it is empty or this instance has no such icon.
	 */
	private static function importedIcon(?string $icon): ?string {
		$icon = trim((string)$icon);
		return $icon !== '' && IconHelper::isValid($icon) ? $icon : null;
	}

	/**
	 * @param array<array-key, mixed> $entry
	 */
	private static function importedTitle(array $entry): ?string {
		$title = $entry['displayTitle'] ?? $entry['title'] ?? null;
		return is_string($title) ? $title : null;
	}

	/**
	 * Locks the application as the first statement of a menu write, so the menu's rules
	 * are checked on what no other write changes meanwhile, and an item is never added to
	 * an application that is being deleted.
	 *
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function lockApplication(int $contextId): void {
		if (!$this->applicationMapper->lock($contextId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
	}

	/**
	 * Locks the node relation an item is about to open before the application is read,
	 * so a removal of that table or view either ends first and the item is refused, or
	 * waits and removes the item with it. A page is covered by the application lock,
	 * which its delete takes too.
	 *
	 * @throws Exception
	 */
	private function lockTarget(?MenuTarget $target): void {
		$nodeRelId = $target?->nodeRelId;
		if ($nodeRelId !== null) {
			$this->contextNodeRelMapper->lockByIds([$nodeRelId]);
		}
	}

	/**
	 * An item with its application, when the user manages the application. An item
	 * whose target is gone is not found, as it is left out of the menu.
	 *
	 * @return array{MenuItem, Application}
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	private function getItem(int $contextId, int $itemId, string $userId): array {
		$context = $this->managedContext($contextId, $userId);
		try {
			$item = $this->menuItemMapper->findById($itemId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Menu item ' . $itemId . ' does not exist', 0, $e);
		}
		if ($item->getContextId() !== $contextId) {
			throw new NotFoundError('Menu item ' . $itemId . ' does not exist');
		}
		if ($this->visibleItems($context, [$item], true) === []) {
			throw new NotFoundError('Menu item ' . $itemId . ' does not exist');
		}
		return [$item, $context];
	}

	/**
	 * The version of the order and grouping of the items the menu shows. It changes with
	 * every item added, deleted, moved, or hidden because its target is gone.
	 *
	 * @param list<MenuItem> $items in menu order
	 */
	private function version(array $items): string {
		return md5(json_encode(array_map(static fn (MenuItem $item): array => [$item->getId(), $item->getParentId(), $item->getOrder()], $items), JSON_THROW_ON_ERROR));
	}

	private function startPageId(Application $context): ?int {
		foreach ($context->getPages() ?? [] as $pageId => $page) {
			if (($page['page_type'] ?? null) === Page::TYPE_STARTPAGE) {
				return (int)$pageId;
			}
		}
		return null;
	}

	/**
	 * @param list<MenuItem> $items
	 * @param bool $manager whether the user manages the application
	 * @return list<MenuItem> the items the menu shows, see {@see self::displayTitles()}
	 * @throws Exception
	 */
	private function visibleItems(Application $context, array $items, bool $manager): array {
		$titles = $this->displayTitles($context, $items, $manager);
		return array_values(array_filter($items, static fn (MenuItem $item): bool => isset($titles[$item->getId()])));
	}

	/**
	 * @return TablesMenuItem
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function serializeOne(Application $context, MenuItem $item): array {
		return $this->serialize($context, [$item], true)[0] ?? throw new NotFoundError('Menu item ' . $item->getId() . ' does not exist');
	}

	/**
	 * @param list<MenuItem> $items
	 * @param bool $manager whether the user manages the application
	 * @param array<int, array<int, ?string>>|null $nodeTitles the titles of the tables and views of the items by node type and id, or null to load them
	 * @return list<TablesMenuItem> the items the menu shows, see {@see self::displayTitles()}
	 * @throws Exception
	 */
	private function serialize(Application $context, array $items, bool $manager, ?array $nodeTitles = null): array {
		$titles = $this->displayTitles($context, $items, $manager, $nodeTitles);
		$menu = [];
		foreach ($items as $item) {
			if (!isset($titles[$item->getId()])) {
				continue;
			}
			$menu[] = [
				'id' => $item->getId(),
				'contextId' => $item->getContextId(),
				'parentId' => $item->getParentId(),
				'title' => $item->getTitle(),
				'displayTitle' => $titles[$item->getId()],
				'icon' => $item->getIcon(),
				'description' => $item->getDescription(),
				'target' => $item->getTarget(),
				'groups' => $item->getGroupsList(),
			];
		}
		return $menu;
	}

	/**
	 * The title each item the menu shows, by item id: its own, else the title of the page,
	 * table, view or link it opens. A start page without a title shows the name of the
	 * application. The menu leaves out an item whose page, table or view is no longer
	 * part of the application or no longer exists, and, for who does not manage the
	 * application, an item whose table or view the application does not let them read.
	 *
	 * @param list<MenuItem> $items
	 * @param bool $manager whether the user manages the application
	 * @param array<int, array<int, ?string>>|null $nodeTitles the titles of the tables and views of the items by node type and id, or null to load them
	 * @return array<int, string>
	 * @throws Exception
	 */
	private function displayTitles(Application $context, array $items, bool $manager, ?array $nodeTitles = null): array {
		$pages = $context->getPages() ?? [];
		$nodes = $context->getNodes() ?? [];
		if (!$manager) {
			$nodes = array_filter($nodes, static fn (mixed $node): bool => is_array($node) && ((int)($node['permissions'] ?? 0) & AppInfo::PERMISSION_READ) !== 0);
		}
		if ($nodeTitles === null) {
			$nodeIds = $this->nodeIdsByType($items, $nodes);
			$nodeTitles = [
				AppInfo::NODE_TYPE_TABLE => $this->tableMapper->findIdToTitleMap($nodeIds[AppInfo::NODE_TYPE_TABLE]),
				AppInfo::NODE_TYPE_VIEW => $this->viewMapper->findIdToTitleMap($nodeIds[AppInfo::NODE_TYPE_VIEW]),
			];
		}

		$titles = [];
		foreach ($items as $item) {
			$pageId = $item->getPageId();
			$node = $this->nodeOf($item, $nodes);
			$targetTitle = match (true) {
				$pageId !== null => isset($pages[$pageId]) ? ($pages[$pageId]['title'] ?? $context->getName()) : null,
				$item->getNodeRelId() !== null => $node === null ? null : ($nodeTitles[$node['node_type']][$node['node_id']] ?? null),
				default => $item->getUrl() ?? '',
			};
			if ($targetTitle !== null) {
				$titles[$item->getId()] = $item->getTitle() ?? $targetTitle;
			}
		}
		return $titles;
	}

	/**
	 * The ids of the tables and views the items open, by node type.
	 *
	 * @param list<MenuItem> $items
	 * @param array<array-key, mixed> $nodes the nodes of the application by relation id
	 * @return array<int, list<int>>
	 */
	private function nodeIdsByType(array $items, array $nodes): array {
		$nodeIds = [AppInfo::NODE_TYPE_TABLE => [], AppInfo::NODE_TYPE_VIEW => []];
		foreach ($items as $item) {
			$node = $this->nodeOf($item, $nodes);
			if ($node !== null) {
				$nodeIds[$node['node_type']][] = $node['node_id'];
			}
		}
		return $nodeIds;
	}

	/**
	 * The menu as a reader who cannot manage the application sees it: without empty groups.
	 *
	 * @param list<TablesMenuItem> $menu
	 * @return list<TablesMenuItem>
	 */
	private static function forReader(array $menu): array {
		$parentIds = array_flip(array_filter(array_column($menu, 'parentId')));
		$menu = array_values(array_filter($menu, static fn (array $item): bool => $item['target'] !== null || isset($parentIds[$item['id']])));
		foreach ($menu as &$item) {
			unset($item['groups']);
		}
		return $menu;
	}

	/**
	 * The items a user who does not manage the application may see by their groups: an
	 * item without groups, or with a group the user is a member of, that does not open a
	 * page the user may not see, and is not inside a group item the user may not see. The groups come from the server, never from the request.
	 *
	 * @param list<MenuItem> $items
	 * @return list<MenuItem>
	 */
	private function itemsForGroupsOf(array $items, string $userId): array {
		$userGroupIds = $this->userHelper->getGroupIdsForUser($userId) ?? [];
		$contextId = $items === [] ? null : $items[0]->getContextId();
		$pageGroups = $contextId === null ? [] : $this->pageMapper->findGroupsByContextId($contextId);
		$hidden = [];
		foreach ($items as $item) {
			$pageId = $item->getPageId();
			$pageHidden = $pageId !== null && isset($pageGroups[$pageId])
				&& !GroupVisibility::allows(GroupVisibility::decode($pageGroups[$pageId]), $userGroupIds);
			if ($pageHidden || !GroupVisibility::allows($item->getGroupsList(), $userGroupIds)) {
				$hidden[$item->getId()] = true;
			}
		}
		return array_values(array_filter($items, static fn (MenuItem $item): bool => !isset($hidden[$item->getId()])
			&& ($item->getParentId() === null || !isset($hidden[$item->getParentId()]))));
	}

	/**
	 * @param array<array-key, mixed> $nodes the nodes of the application by relation id
	 * @return array{node_id: int, node_type: int}|null
	 */
	private function nodeOf(MenuItem $item, array $nodes): ?array {
		$nodeRelId = $item->getNodeRelId();
		return $nodeRelId === null ? null : ($nodes[$nodeRelId] ?? null);
	}

	/**
	 * @return array{pageId: int}|array{nodeRelId: int}|array{url: string}
	 * @throws BadRequestError
	 */
	private function validateTarget(MenuTarget $target, Application $context): array {
		if (($target->pageId !== null && !isset(($context->getPages() ?? [])[$target->pageId]))
			|| ($target->nodeRelId !== null && !isset(($context->getNodes() ?? [])[$target->nodeRelId]))) {
			throw new BadRequestError('The target of a menu item is {pageId} of a page or {nodeRelId} of a table or view of this application, or {url} of a link.');
		}
		return $target->toArray();
	}

	/**
	 * A new item of the application, checked like every item.
	 *
	 * @param array{pageId: int}|array{nodeRelId: int}|array{url: string}|null $target
	 * @throws BadRequestError
	 */
	private function newItem(Application $context, ?string $title, ?string $icon, ?string $description, ?array $target): MenuItem {
		$item = new MenuItem();
		$item->setContextId($context->getId());
		$item->setTitle($title);
		$item->setIcon($icon);
		$item->setDescription($description);
		if ($target !== null) {
			$item->setTarget($target);
		}
		$this->assertValid($item);
		return $item;
	}

	/**
	 * An item opens at most one thing, and a group needs a title.
	 *
	 * @throws BadRequestError
	 */
	private function assertValid(MenuItem $item): void {
		$targets = array_filter([$item->getPageId(), $item->getNodeRelId(), $item->getUrl()], static fn (mixed $target): bool => $target !== null);
		if (count($targets) > 1) {
			throw new BadRequestError('A menu item opens a page, a table or view, or a link, not more than one.');
		}
		if ($item->isGroup() && $item->getTitle() === null) {
			throw new BadRequestError('A group needs a title.');
		}
	}
}
