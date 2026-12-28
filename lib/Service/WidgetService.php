<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Stores the widgets of pages, settings included, and the node a data widget shows.
 * Callers check permissions; {@see self::insertAll()} and {@see self::syncPage()} run
 * in their own transaction.
 *
 * @psalm-import-type TablesWidgetSettingValue from Widget
 * @psalm-import-type TablesWidget from ResponseDefinitions
 */
class WidgetService {
	use \OCP\AppFramework\Db\TTransactional;

	public function __construct(
		private readonly WidgetMapper $widgetMapper,
		private readonly ContextNodeRelationMapper $nodeRelMapper,
		private readonly PageMapper $pageMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly GridWidgetTypes $widgetTypes,
		private readonly IDBConnection $db,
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
	 * @throws BadRequestError when a widget names a tab it can't sit in
	 * @throws \InvalidArgumentException when a source is not a node of the application of the page
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function insertAll(int $pageId, array $widgets): array {
		GridWidgetTypes::validateParents($widgets);
		return $this->atomic(function () use ($pageId, $widgets): array {
			$this->assertSourcesOfPage($pageId, $widgets);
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
	 * @throws BadRequestError when a widget names a tab it can't sit in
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
	 * Empties every widget setting in the application that names one of the given pages,
	 * so a widget whose form page is deleted asks for another one. The widgets stay.
	 *
	 * @param int[] $pageIds
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function clearPageReferences(int $contextId, array $pageIds): void {
		$deleted = array_map(strval(...), $pageIds);
		foreach ($this->widgetMapper->findByPageIds($this->pageMapper->getPageIdsForContext($contextId), true) as $widget) {
			$settings = $widget->getSettingsArray();
			$isChanged = false;
			foreach ($this->widgetTypes->pageSettingNames($widget->getType()) as $name) {
				if (in_array($settings[$name] ?? null, $deleted, true)) {
					$settings[$name] = '';
					$isChanged = true;
				}
			}
			if ($isChanged) {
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
		$this->assertPageReferencesOfPage($pageId, $widgets);
		$this->assertColumnReferences($pageId, $widgets);
	}

	/**
	 * Each column a widget names is a column of the required type in the table of the page
	 * the widget names with it, so a form widget links new rows through its own form's table.
	 * On a detail page a relation column must point at the table of that detail page, so the
	 * open row it links to is a row of the table the relation names.
	 *
	 * @param list<WidgetInput> $widgets
	 * @throws \InvalidArgumentException
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function assertColumnReferences(int $pageId, array $widgets): void {
		$detailTableId = null;
		foreach ($widgets as $widget) {
			foreach ($this->widgetTypes->columnReferences($widget->type, $widget->settings) as $reference) {
				if ($reference['ownPage']) {
					$reference['pageId'] = $pageId;
				}
				if ($reference['pageId'] === null) {
					throw new \InvalidArgumentException('Column ' . $reference['columnId'] . ' needs a page whose table it is a column of');
				}
				$tableId = $this->tableIdOfPage($reference['pageId']);
				try {
					$column = $this->columnMapper->find($reference['columnId']);
				} catch (DoesNotExistException) {
					$column = null;
				}
				if ($column === null || $tableId === null || $column->getTableId() !== $tableId || $column->getType() !== $reference['columnType']) {
					throw new \InvalidArgumentException('Column ' . $reference['columnId'] . ' is not a ' . $reference['columnType'] . ' column of the table of page ' . $reference['pageId']);
				}
				if ($column->getType() !== Column::TYPE_RELATION) {
					continue;
				}
				$detailTableId ??= $this->detailTableIdOfPage($pageId);
				$target = $column->getCustomSettingsArray();
				if ($detailTableId !== 0 && (($target[Column::RELATION_TYPE] ?? null) !== Column::RELATION_TYPE_TABLE || (int)($target[Column::RELATION_TARGET_ID] ?? 0) !== $detailTableId)) {
					throw new \InvalidArgumentException('Column ' . $reference['columnId'] . ' does not point at the table of detail page ' . $pageId);
				}
			}
		}
	}

	/**
	 * The table a detail page is open on, or 0 when the page is not a detail page.
	 *
	 * @throws Exception
	 */
	private function detailTableIdOfPage(int $pageId): int {
		try {
			$isDetail = $this->pageMapper->findById($pageId)->getPageType() === Page::TYPE_DETAIL;
		} catch (DoesNotExistException) {
			return 0;
		}
		return $isDetail ? ($this->tableIdOfPage($pageId) ?? -1) : 0;
	}

	/**
	 * @throws Exception
	 */
	private function tableIdOfPage(int $pageId): ?int {
		try {
			$nodeRelId = $this->pageMapper->findById($pageId)->getNodeRelId();
			$relation = $nodeRelId === null ? null : $this->nodeRelMapper->findById($nodeRelId);
		} catch (DoesNotExistException) {
			return null;
		}
		return $relation !== null && $relation->getNodeType() === Application::NODE_TYPE_TABLE ? $relation->getNodeId() : null;
	}

	/**
	 * @param list<WidgetInput> $widgets
	 * @throws \InvalidArgumentException when a widget names a page that is not a page of the
	 *                                   required type in the application of the page
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function assertPageReferencesOfPage(int $pageId, array $widgets): void {
		$byType = [];
		foreach ($widgets as $widget) {
			foreach ($this->widgetTypes->pageReferences($widget->type, $widget->settings) as $reference) {
				$byType[$reference['pageType']][$reference['pageId']] = true;
			}
		}
		foreach ($byType as $pageType => $ids) {
			$ids = array_keys($ids);
			$foreign = array_diff($ids, $this->pageMapper->filterIdsOfPageContextByType($pageId, $ids, (string)$pageType));
			if ($foreign !== []) {
				throw new \InvalidArgumentException('Page ' . implode(', ', $foreign) . ' is not a ' . $pageType . ' page of the application of page ' . $pageId);
			}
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
	}
}
