<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Checks that every `column` setting of a widget, every condition of its filter groups, and
 * every setting or flat filter that names a field by technical name or id, names a column of
 * the widget's source: a column of its table, or a column its view shows. A filter or field
 * may also name a meta column (id, creator, dates).
 */
class WidgetColumnGuard {
	public function __construct(
		private readonly GridWidgetTypes $types,
		private readonly ApplicationNodeRelationMapper $nodeRelMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
		private readonly RowQueryResolver $resolver = new RowQueryResolver(),
	) {
	}

	/**
	 * How an error names a widget: by its title, else by its place in the list.
	 */
	private static function label(int $index, WidgetInput $widget): string {
		return $widget->title !== null && $widget->title !== '' ? 'Widget "' . $widget->title . '"' : 'Widget ' . $index;
	}

	/**
	 * @return list<Column>
	 * @throws Exception
	 */
	private function columnsOf(int $nodeRelId): array {
		try {
			$relation = $this->nodeRelMapper->findById($nodeRelId);
			return $relation->getNodeType() === AppInfo::NODE_TYPE_VIEW
				? array_values($this->columnMapper->findAll(array_values(array_map('intval', $this->viewMapper->find($relation->getNodeId())->getColumnsArray()))))
				: array_values($this->columnMapper->findAllByTable($relation->getNodeId()));
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
	}

	/**
	 * @param list<WidgetInput> $widgets
	 * @throws BadRequestError when a column setting names a column outside the source, or
	 *                         the widget has no source
	 * @throws Exception
	 */
	public function assertColumnsOfSources(array $widgets): void {
		$columnsBySource = [];
		$fieldsBySource = [];
		foreach ($widgets as $index => $widget) {
			$named = [];
			foreach ($this->types->columnSettings($widget->type) as $name) {
				if (is_int($widget->settings[$name] ?? null)) {
					$named[] = [$name, $widget->settings[$name]];
				}
			}
			foreach ($this->types->filterSettings($widget->type) as $name) {
				foreach (self::filterColumnIds($widget->settings[$name] ?? null) as $columnId) {
					if (!Column::isValidMetaTypeId($columnId)) {
						$named[] = [$name, $columnId];
					}
				}
			}
			foreach ($this->types->namedFields($widget->type, $widget->settings) as [$name, $field]) {
				if ($widget->nodeRelId === null) {
					throw new BadRequestError(self::label($index, $widget) . ' names the field ' . $field . ' in ' . $name . ' but has no source.');
				}
				$fieldsBySource[$widget->nodeRelId] ??= $this->fieldsOf($widget->nodeRelId);
				if (!in_array($field, $fieldsBySource[$widget->nodeRelId], true)) {
					throw new BadRequestError(self::label($index, $widget) . ' names the field ' . $field . ' in ' . $name . ', which is not a column of its source.');
				}
			}
			foreach ($named as [$name, $columnId]) {
				if ($widget->nodeRelId === null) {
					throw new BadRequestError(self::label($index, $widget) . ' names column ' . $columnId . ' in ' . $name . ' but has no source.');
				}
				$columnsBySource[$widget->nodeRelId] ??= $this->columnIdsOf($widget->nodeRelId);
				if (!in_array($columnId, $columnsBySource[$widget->nodeRelId], true)) {
					throw new BadRequestError(self::label($index, $widget) . ' names column ' . $columnId . ' in ' . $name . ', which is not a column of its source.');
				}
			}
			foreach ($this->types->filterSettings($widget->type) as $name) {
				$groups = $widget->settings[$name] ?? null;
				if ($widget->nodeRelId === null || !is_array($groups) || $groups === []) {
					continue;
				}
				// The widget types have checked the shape of a filter setting before this guard runs
				/** @var list<list<array{columnId: int, operator: string, value: mixed}>> $groups */
				try {
					$this->resolver->assertFilterGroupsFit($groups, $this->columnsOf($widget->nodeRelId));
				} catch (BadRequestError $e) {
					throw new BadRequestError(self::label($index, $widget) . ', ' . $name . ': ' . $e->getMessage(), 0, $e);
				}
			}
		}
	}

	/**
	 * @return list<int>
	 */
	private static function filterColumnIds(mixed $filter): array {
		$ids = [];
		foreach (is_array($filter) ? $filter : [] as $group) {
			foreach (is_array($group) ? $group : [] as $condition) {
				if (is_array($condition) && is_int($condition['columnId'] ?? null)) {
					$ids[] = $condition['columnId'];
				}
			}
		}
		return $ids;
	}

	/**
	 * The names a setting may use for a field of the source: the meta fields, and the id and
	 * technical name of every column of the table, or of every column the view shows.
	 *
	 * @return list<string>
	 * @throws Exception
	 */
	public function fieldsOf(int $nodeRelId): array {
		$fields = array_keys(RowQueryResolver::META_FIELDS);
		try {
			$relation = $this->nodeRelMapper->findById($nodeRelId);
			$columns = $relation->getNodeType() === AppInfo::NODE_TYPE_VIEW
				? $this->columnMapper->findAll(array_values(array_map('intval', $this->viewMapper->find($relation->getNodeId())->getColumnsArray())))
				: $this->columnMapper->findAllByTable($relation->getNodeId());
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return $fields;
		}
		foreach ($columns as $column) {
			$fields[] = (string)$column->getId();
			if ((string)$column->getTechnicalName() !== '') {
				$fields[] = (string)$column->getTechnicalName();
			}
		}
		return $fields;
	}

	/**
	 * @return list<int>
	 * @throws Exception
	 */
	private function columnIdsOf(int $nodeRelId): array {
		try {
			$relation = $this->nodeRelMapper->findById($nodeRelId);
			if ($relation->getNodeType() === AppInfo::NODE_TYPE_VIEW) {
				return array_values(array_map('intval', $this->viewMapper->find($relation->getNodeId())->getColumnsArray()));
			}
			return array_values(array_map('intval', $this->columnMapper->findAllIdsByTable($relation->getNodeId())));
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
	}
}
