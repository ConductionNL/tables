<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Model\WidgetStyle;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Stores the widgets of pages, settings included, and the node a data widget shows.
 * Callers check permissions; {@see self::insertAll()} and {@see self::syncPage()} run
 * in their own transaction.
 *
 * @psalm-import-type TablesWidget from ResponseDefinitions
 */
class WidgetService {
	use \OCP\AppFramework\Db\TTransactional;

	public function __construct(
		private readonly WidgetMapper $widgetMapper,
		private readonly ApplicationNodeRelationMapper $nodeRelMapper,
		private readonly IDBConnection $db,
		private readonly WidgetColumnGuard $columnGuard,
	) {
	}

	/**
	 * @param int[] $pageIds
	 * @return array<int, list<TablesWidget>> widgets by page id, in grid order
	 * @throws Exception
	 */
	public function findByPageIds(array $pageIds): array {
		$widgets = $this->widgetMapper->findByPageIds($pageIds);

		$byPage = [];
		foreach ($widgets as $widget) {
			$byPage[$widget->getPageId()][] = [
				'id' => $widget->getId(),
				'type' => $widget->getType(),
				'title' => $widget->getTitle(),
				'icon' => $widget->getIcon(),
				'description' => $widget->getDescription(),
				'gridX' => $widget->getGridX(),
				'gridY' => $widget->getGridY(),
				'gridWidth' => $widget->getGridWidth(),
				'gridHeight' => $widget->getGridHeight(),
				'settings' => $widget->getSettingsForResponse(),
				'source' => $widget->getNodeRelId() !== null ? ['nodeRelId' => $widget->getNodeRelId()] : null,
				'parentId' => $widget->getParentId(),
				'parentTab' => $widget->getParentTab(),
				'groups' => $widget->getGroupsList(),
				'style' => $widget->getStyleForResponse(),
			];
		}
		return $byPage;
	}

	/**
	 * Adds widgets to a page, in one transaction. Their ids are ignored; a widget in a tab
	 * names its tabs widget by its position in the list.
	 *
	 * @param list<WidgetInput> $widgets
	 * @return list<Widget>
	 * @throws BadRequestError when a widget names a tab it can't sit in, or a column
	 *                         setting names a column outside the widget's source
	 * @throws \InvalidArgumentException when a source is not a node of the application of the page
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function insertAll(int $pageId, array $widgets): array {
		GridWidgetTypes::validateParents($widgets);
		return $this->atomic(function () use ($pageId, $widgets): array {
			$this->assertSourcesOfPage($pageId, $widgets);
			$this->columnGuard->assertColumnsOfSources($widgets);
			return $this->saveAll($pageId, $widgets, []);
		}, $this->db);
	}

	/**
	 * @return int[]
	 * @throws Exception
	 */
	public function findIdsByPageId(int $pageId): array {
		return $this->widgetMapper->findIdsByPageId($pageId);
	}

	/**
	 * Makes the widgets of a page match the given list: widgets with an id are updated,
	 * widgets without one are inserted and widgets of the page that are not listed are
	 * deleted, in one transaction. The widgets of the page and the node relations shown
	 * are locked first, so the checks still hold when the writes run.
	 *
	 * @param list<WidgetInput> $widgets
	 * @return list<TablesWidget> the widgets of the page as stored, in grid order
	 * @throws BadRequestError when a widget names a tab it can't sit in, or a column
	 *                         setting names a column outside the widget's source
	 * @throws \InvalidArgumentException when an id is not one of a widget of the page, or a
	 *                                   source is not a node of the application of the page
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function syncPage(int $pageId, array $widgets): array {
		GridWidgetTypes::validateParents($widgets);
		return $this->atomic(function () use ($pageId, $widgets): array {
			$existing = [];
			foreach ($this->widgetMapper->findByPageIds([$pageId], true) as $widget) {
				$existing[$widget->getId()] = $widget;
			}
			$this->assertSourcesOfPage($pageId, $widgets);
			$this->columnGuard->assertColumnsOfSources($widgets);
			$listedIds = [];
			foreach ($widgets as $input) {
				if ($input->id === null) {
					continue;
				}
				if (!isset($existing[$input->id])) {
					throw new \InvalidArgumentException('Widget ' . $input->id . ' is not on page ' . $pageId);
				}
				$listedIds[] = $input->id;
			}
			$this->deleteByIds(array_values(array_diff(array_keys($existing), $listedIds)));

			$this->saveAll($pageId, $widgets, $existing);
			return $this->findByPageIds([$pageId])[$pageId] ?? [];
		}, $this->db);
	}

	/**
	 * Gives each imported widget without an id the id of an unchanged widget of the page:
	 * the same type, texts, place, settings, source and tab. A re-import then updates that
	 * widget in place, so it keeps its groups unless the import gives them, and its style
	 * when the import names none.
	 *
	 * @param list<WidgetInput> $inputs
	 * @return list<WidgetInput>
	 * @throws Exception
	 */
	public function keepUnchangedWidgets(int $pageId, array $inputs): array {
		$existing = [];
		foreach ($this->widgetMapper->findByPageIds([$pageId]) as $widget) {
			$existing[self::matchKey($widget->getType(), $widget->getTitle(), $widget->getIcon(), $widget->getDescription(), [$widget->getGridX(), $widget->getGridY(), $widget->getGridWidth(), $widget->getGridHeight()], $widget->getSettingsArray(), $widget->getNodeRelId(), $widget->getParentTab())][] = $widget;
		}
		foreach ($inputs as $index => $input) {
			if ($input->id !== null) {
				continue;
			}
			$key = self::matchKey($input->type, $input->title, $input->icon, $input->description, [$input->gridX, $input->gridY, $input->gridWidth, $input->gridHeight], $input->settings, $input->nodeRelId, $input->parentTab);
			$match = isset($existing[$key]) ? array_shift($existing[$key]) : null;
			if ($match === null) {
				continue;
			}
			$input = $input->withId($match->getId());
			if (!$input->hasStyle) {
				$style = WidgetStyle::fromStored($match->getStyle());
				$input = $input->withStyle($style->isEmpty() ? null : $style);
			}
			$inputs[$index] = $input;
		}
		return $inputs;
	}

	/**
	 * @param list<int> $position
	 * @param array<array-key, mixed> $settings
	 * @throws \JsonException
	 */
	private static function matchKey(string $type, ?string $title, ?string $icon, ?string $description, array $position, array $settings, ?int $nodeRelId, ?string $parentTab): string {
		return json_encode([$type, $title, $icon, $description, $position, self::sortedKeys($settings), $nodeRelId, $parentTab], JSON_THROW_ON_ERROR);
	}

	private static function sortedKeys(mixed $value): mixed {
		if (!is_array($value)) {
			return $value;
		}
		$value = array_map(self::sortedKeys(...), $value);
		if (!array_is_list($value)) {
			ksort($value);
		}
		return $value;
	}

	/**
	 * Inserts or updates each widget once: the widgets on the page first, so a widget in a
	 * tab is written with the id of its tabs widget.
	 *
	 * @param list<WidgetInput> $inputs
	 * @param array<int, Widget> $existing the widgets of the page by id
	 * @return list<Widget> the saved widgets in the order of `$inputs`
	 * @throws Exception
	 * @throws \JsonException
	 */
	private function saveAll(int $pageId, array $inputs, array $existing): array {
		$saved = [];
		foreach ([false, true] as $inTab) {
			foreach ($inputs as $index => $input) {
				if (($input->parentIndex !== null) !== $inTab) {
					continue;
				}
				// A new entity would not mark a field set to its default, such as a null title, as changed.
				$widget = $input->id === null ? new Widget() : $existing[$input->id];
				$widget->setPageId($pageId);
				$this->applyFields($widget, $input);
				$widget->setParentId($input->parentIndex === null ? null : $saved[$input->parentIndex]->getId());
				$widget->setParentTab($input->parentIndex === null ? null : $input->parentTab);
				$saved[$index] = $input->id === null ? $this->widgetMapper->insert($widget) : $this->widgetMapper->update($widget);
			}
		}
		ksort($saved);
		return array_values($saved);
	}

	/**
	 * Deletes the widgets of the given pages.
	 *
	 * @param int[] $pageIds
	 * @throws Exception
	 */
	public function deleteByPageIds(array $pageIds): void {
		$this->deleteByIds(array_map(static fn (Widget $widget): int => $widget->getId(), $this->widgetMapper->findByPageIds($pageIds)));
	}

	/**
	 * @param int[] $widgetIds
	 * @throws Exception
	 */
	public function deleteByIds(array $widgetIds): void {
		$this->widgetMapper->deleteByIds($widgetIds);
	}

	/**
	 * Unlinks every widget that shows one of the given node relations. The widgets stay.
	 * The relations stay locked until the caller's transaction ends, so a save can't
	 * point a widget at one of them in between.
	 *
	 * @param int[] $nodeRelIds
	 * @throws Exception
	 */
	public function deleteSourcesByNodeRelIds(array $nodeRelIds): void {
		$this->nodeRelMapper->lockByIds($nodeRelIds);
		$this->widgetMapper->clearNodeRelIds($nodeRelIds);
	}

	/**
	 * Marks every link on the given pages that points at the given target as broken, so
	 * no widget opens a page, table or view that is gone from the application, and the
	 * page can still be saved while its owner repairs the link.
	 *
	 * @param int[] $pageIds the pages of the application
	 * @param 'page'|'table'|'view' $kind
	 * @throws Exception
	 */
	public function markLinksBroken(array $pageIds, string $kind, string $target): void {
		foreach ($this->widgetMapper->findByPageIds($pageIds, true) as $widget) {
			$settings = $widget->getSettingsArray();
			$hasRemoved = false;
			$settings = GridWidgetTypes::mapLinks($settings, static function (array $link) use ($kind, $target, &$hasRemoved): array {
				if ($link['kind'] !== $kind || $link['target'] !== $target || GridWidgetTypes::isBroken($link)) {
					return $link;
				}
				$hasRemoved = true;
				return GridWidgetTypes::broken($link);
			});
			if ($hasRemoved) {
				$widget->setSettingsArray($settings);
				$this->widgetMapper->update($widget);
			}
		}
	}

	/**
	 * @param list<WidgetInput> $widgets
	 * @throws \InvalidArgumentException when one is not a node of the application of the page
	 * @throws Exception
	 */
	private function assertSourcesOfPage(int $pageId, array $widgets): void {
		$nodeRelIds = array_values(array_unique(array_filter(array_map(static fn (WidgetInput $widget): ?int => $widget->nodeRelId, $widgets), static fn (?int $id): bool => $id !== null)));
		$foreign = array_diff($nodeRelIds, $this->nodeRelMapper->filterIdsOfPageContext($pageId, $nodeRelIds));
		if ($foreign !== []) {
			throw new \InvalidArgumentException('Node relation ' . implode(', ', $foreign) . ' is not part of the application of page ' . $pageId);
		}
	}

	/**
	 * @throws \JsonException
	 */
	private function applyFields(Widget $widget, WidgetInput $input): void {
		$widget->setType($input->type);
		$widget->setTitle($input->title);
		$widget->setIcon($input->icon);
		$widget->setDescription($input->description);
		$widget->setGridX($input->gridX);
		$widget->setGridY($input->gridY);
		$widget->setGridWidth($input->gridWidth);
		$widget->setGridHeight($input->gridHeight);
		$widget->setSettingsArray($input->settings);
		$widget->setNodeRelId($input->nodeRelId);
		$widget->setStyle($input->style === null ? null : json_encode($input->style, JSON_THROW_ON_ERROR));
		if ($input->hasGroups) {
			$widget->setGroupsList($input->groups);
		}
	}

	/**
	 * Limits a widget of a page to groups, or with null shows it to everyone again.
	 *
	 * @param list<string>|null $groups
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function setGroups(int $pageId, int $widgetId, ?array $groups): void {
		try {
			$widget = $this->widgetMapper->findById($widgetId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Widget ' . $widgetId . ' does not exist', 0, $e);
		}
		if ($widget->getPageId() !== $pageId) {
			throw new NotFoundError('Widget ' . $widgetId . ' does not exist');
		}
		$widget->resetUpdatedFields();
		$widget->setGroupsList($groups);
		$this->widgetMapper->update($widget);
	}

	/**
	 * Takes a deleted group out of every widget limited to it; a widget whose last group
	 * goes stays hidden from members. The caller holds the transaction.
	 *
	 * @throws Exception
	 */
	public function removeGroup(string $groupId): void {
		foreach ($this->widgetMapper->findLimitedToGroup($groupId) as $widget) {
			$groups = $widget->getGroupsList();
			if ($groups === null || !in_array($groupId, $groups, true)) {
				continue;
			}
			$widget->resetUpdatedFields();
			$widget->setGroupsList(GroupVisibility::without($groups, $groupId));
			$this->widgetMapper->update($widget);
		}
	}

	/**
	 * The widgets a member who does not manage the application may see: without groups or
	 * with one of the member's groups, and not inside a widget the member may not see.
	 * The groups are left out of the result.
	 *
	 * @param list<TablesWidget> $widgets
	 * @param array<array-key, string> $userGroupIds
	 * @return list<TablesWidget>
	 */
	public static function forMember(array $widgets, array $userGroupIds): array {
		$hidden = [];
		foreach ($widgets as $widget) {
			if (!GroupVisibility::allows($widget['groups'] ?? null, $userGroupIds)) {
				$hidden[$widget['id']] = true;
			}
		}
		// a child of a hidden widget is hidden too, at any depth; a container may come after its
		// children in grid order, so the loop runs until a pass hides nothing more
		do {
			$before = count($hidden);
			foreach ($widgets as $widget) {
				if ($widget['parentId'] !== null && isset($hidden[$widget['parentId']])) {
					$hidden[$widget['id']] = true;
				}
			}
		} while (count($hidden) !== $before);
		$visible = [];
		foreach ($widgets as $widget) {
			if (!isset($hidden[$widget['id']])) {
				unset($widget['groups']);
				$visible[] = $widget;
			}
		}
		return $visible;
	}
}
