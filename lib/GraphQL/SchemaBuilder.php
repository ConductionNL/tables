<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCA\Tables\Vendor\GraphQL\Error\UserError;
use OCA\Tables\Vendor\GraphQL\Type\Definition\EnumType;
use OCA\Tables\Vendor\GraphQL\Type\Definition\ObjectType;
use OCA\Tables\Vendor\GraphQL\Type\Definition\ResolveInfo;
use OCA\Tables\Vendor\GraphQL\Type\Definition\Type;
use OCA\Tables\Vendor\GraphQL\Type\Schema;

/**
 * Builds the GraphQL schema of an application for a user: a field per table or view the
 * user can read, named after its slug, whose columns are named after their technical
 * names. A table or view the user cannot read is not in the schema.
 *
 * A slug is a technical name and so a GraphQL name as it is. A name that is no valid
 * GraphQL name, or that is taken, becomes table_{id} or view_{id}, and for a column
 * column_{id}; nodes are named in the order of their slugs and columns in the order of
 * their ids, so the names stay the same between requests.
 *
 * @psalm-import-type AggregateValue from AggregationService
 */
class SchemaBuilder {
	public const DATA_FIELDS = ['value', 'grouped', 'timeseries', 'distinct'];
	public const AGGREGATE_FIELDS = ['count', 'sum', 'avg', 'min', 'max'];
	public const DATA_FIELD_COMPLEXITY = 20;
	private const NAME_PATTERN = '/^[_A-Za-z][_0-9A-Za-z]*$/';
	private const RESERVED_ENUM_VALUES = ['true', 'false', 'null'];
	private const QUERY_FIELDS = ['application'];
	private const META_TIMES = ['createdAt' => Column::TYPE_META_CREATED_AT, 'updatedAt' => Column::TYPE_META_UPDATED_AT];
	private const GROUPED_TEXT_SUBTYPES = ['', Column::SUBTYPE_TEXT_LINE];

	private ?FilterType $filterType = null;
	private ?CellValueType $cellValueType = null;
	private ?EnumType $orderType = null;
	private ?EnumType $intervalType = null;
	private ?ObjectType $distinctValueType = null;

	public function __construct(
		private readonly AggregationService $aggregationService,
	) {
	}

	/**
	 * @param list<AggregateNode> $nodes the tables and views the user can read
	 */
	public function build(string $applicationName, string $applicationSlug, array $nodes, string $userId): Schema {
		$this->filterType = new FilterType();
		$this->cellValueType = new CellValueType();
		$this->orderType = new EnumType([
			'name' => 'TablesOrder',
			'description' => 'By the number of rows, ties by value, or by value; the group without a value comes last',
			'values' => array_map(static fn (AggregateOrder $order): array => ['value' => $order], array_combine(
				array_map(static fn (AggregateOrder $order): string => $order->value, AggregateOrder::cases()),
				AggregateOrder::cases(),
			)),
		]);
		$this->intervalType = new EnumType([
			'name' => 'TablesInterval',
			'description' => 'A day, an ISO week from Monday, a month or a year',
			'values' => AggregationService::INTERVALS,
		]);
		$this->distinctValueType = new ObjectType([
			'name' => 'TablesDistinctValue',
			'fields' => [
				'value' => ['type' => Type::nonNull(Type::string()), 'description' => 'The value as the column stores it: an option id, a user, group or team id, the row id of a target row, a text, a number or a date and time'],
				'label' => ['type' => Type::string(), 'description' => 'The label of a selection option, or the name of a user, group or team'],
				'type' => ['type' => Type::string(), 'description' => 'user, group or team for a usergroup column'],
				'count' => ['type' => Type::nonNull(Type::int()), 'description' => 'The number of rows that hold the value'],
			],
		]);

		$fields = [
			'application' => [
				'type' => Type::nonNull(new ObjectType([
					'name' => 'TablesApplication',
					'fields' => [
						'name' => Type::nonNull(Type::string()),
						'slug' => Type::nonNull(Type::string()),
					],
				])),
				'resolve' => static fn (): array => ['name' => $applicationName, 'slug' => $applicationSlug],
			],
		];
		foreach ($this->nameNodes($nodes) as $name => $node) {
			$fields[$name] = [
				'type' => Type::nonNull($this->nodeType($name, $node, $userId)),
				'description' => $node->title,
				'resolve' => static fn (): AggregateNode => $node,
			];
		}
		return new Schema(['query' => new ObjectType(['name' => 'Query', 'fields' => $fields])]);
	}

	/**
	 * @param list<AggregateNode> $nodes
	 * @return array<string, AggregateNode>
	 */
	public function nameNodes(array $nodes): array {
		usort($nodes, static fn (AggregateNode $a, AggregateNode $b): int => [$a->slug ?? '', $a->nodeType, $a->nodeId] <=> [$b->slug ?? '', $b->nodeType, $b->nodeId]);
		$named = [];
		foreach ($nodes as $node) {
			$name = $node->slug ?? '';
			if (!$this->isValidName($name) || isset($named[$name]) || in_array($name, self::QUERY_FIELDS, true)) {
				$name = ($node->nodeType === Application::NODE_TYPE_VIEW ? 'view_' : 'table_') . $node->nodeId;
			}
			$named[$name] = $node;
		}
		return $named;
	}

	/**
	 * A column named column_{id} after another column's id is named after its own id too,
	 * so that the name another column falls back to is never taken.
	 *
	 * @param Column[] $columns
	 * @return array<string, Column>
	 */
	public function nameColumns(array $columns): array {
		usort($columns, static fn (Column $a, Column $b): int => $a->getId() <=> $b->getId());
		$named = [];
		foreach ($columns as $column) {
			$name = RowObjectInputConverter::nameOf($column);
			$ownDefault = 'column_' . $column->getId();
			if (!$this->isValidName($name) || in_array($name, self::RESERVED_ENUM_VALUES, true) || isset(self::META_TIMES[$name]) || isset($named[$name])
				|| ($name !== $ownDefault && TechnicalNameValidator::isDefaultName($name, 'column_'))) {
				$name = $ownDefault;
			}
			$named[$name] = $column;
		}
		return $named;
	}

	private function isValidName(string $name): bool {
		return preg_match(self::NAME_PATTERN, $name) === 1 && !str_starts_with($name, '__');
	}

	private function nodeType(string $name, AggregateNode $node, string $userId): ObjectType {
		$columns = $this->nameColumns($node->columns);
		$columnsById = [];
		foreach ($columns as $column) {
			$columnsById[$column->getId()] = $column;
		}

		$columnEnum = $this->columnEnum($name . '_Column', 'A column, whose values are counted', $columns);
		$numberEnum = $this->columnEnum($name . '_NumberColumn', 'A number column', array_filter($columns, $this->isNumber(...)));
		$rangeEnum = $this->columnEnum($name . '_RangeColumn', 'A number or date and time column', array_filter($columns, fn (Column $column): bool => $this->isNumber($column) || $this->isDatetime($column)));
		$groupEnum = $this->columnEnum($name . '_GroupColumn', 'A column whose values form groups', array_filter($columns, $this->isGroupable(...)));
		$timeEnum = $this->columnEnum($name . '_TimeColumn', 'A date or date and time column, or the time a row was created or last updated', array_filter($columns, $this->isTimeline(...)), self::META_TIMES);

		$aggregateFields = fn (): array => $this->aggregateFields($columnsById, $columnEnum, $numberEnum, $rangeEnum);
		$aggregatesType = new ObjectType(['name' => $name . '_Aggregates', 'fields' => $aggregateFields]);
		$groupType = new ObjectType([
			'name' => $name . '_Group',
			'fields' => fn (): array => [
				'key' => ['type' => Type::string(), 'description' => 'The value of the group as the column stores it, null for the rows without a value'],
				'label' => ['type' => Type::string(), 'description' => 'The label of a selection option, or the name of a user, group or team'],
				'type' => ['type' => Type::string(), 'description' => 'user, group or team for a usergroup column'],
			] + $aggregateFields(),
		]);
		$bucketType = new ObjectType([
			'name' => $name . '_Bucket',
			'fields' => fn (): array => [
				'start' => ['type' => Type::nonNull(Type::string()), 'description' => 'The first day of the period, YYYY-MM-DD in the timezone'],
				'end' => ['type' => Type::nonNull(Type::string()), 'description' => 'The first day after the period'],
			] + $aggregateFields(),
		]);

		$targetArgs = [
			'filter' => ['type' => $this->filterType, 'description' => 'The filter of the rows listing'],
			'search' => ['type' => Type::string(), 'description' => 'The search of the rows listing'],
		];
		$complexity = static fn (int $childrenComplexity): int => self::DATA_FIELD_COMPLEXITY + $childrenComplexity;
		$fields = [
			'value' => [
				'type' => $aggregatesType,
				'description' => 'The aggregates of the rows the filter and search select; null when the aggregation fails, with the reason in errors',
				'args' => $targetArgs,
				'complexity' => $complexity,
				'resolve' => fn (AggregateNode $node, array $args, mixed $context, ResolveInfo $info): array => $this->guard(function () use ($node, $args, $info, $userId): array {
					$target = $this->target($node, $args, $userId);
					return $this->aggregationService->value($target, $this->measureColumns($target, $info));
				}),
			],
			'timeseries' => [
				'type' => Type::listOf(Type::nonNull($bucketType)),
				'description' => 'The aggregates per period of a date or time, from the first to the last period with rows, or from and to, with the periods without rows. Rows without a value are left out. Null when the aggregation fails, with the reason in errors.',
				'args' => $targetArgs + [
					'column' => ['type' => Type::nonNull($timeEnum)],
					'interval' => ['type' => Type::nonNull($this->intervalType)],
					'timezone' => ['type' => Type::string(), 'description' => 'An IANA timezone, defaults to the timezone of the user'],
					'from' => ['type' => Type::string(), 'description' => 'The first day, YYYY-MM-DD in the timezone'],
					'to' => ['type' => Type::string(), 'description' => 'The last day, YYYY-MM-DD in the timezone'],
				],
				'complexity' => $complexity,
				'resolve' => fn (AggregateNode $node, array $args, mixed $context, ResolveInfo $info): array => $this->guard(function () use ($node, $args, $info, $userId): array {
					$target = $this->target($node, $args, $userId);
					$columnId = (int)$args['column'];
					return $this->aggregationService->timeseries(
						$target,
						$columnId < 0 ? $columnId : $target->column($columnId),
						(string)$args['interval'],
						$this->aggregationService->timezoneFor($userId, $args['timezone'] ?? null),
						$args['from'] ?? null,
						$args['to'] ?? null,
						$this->measureColumns($target, $info),
					);
				}),
			],
		];
		if ($groupEnum !== null) {
			$groupArgs = $targetArgs + [
				'orderBy' => ['type' => Type::nonNull($this->orderType), 'defaultValue' => AggregateOrder::COUNT_DESC],
				'limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => AggregationService::DEFAULT_GROUPS, 'description' => 'At most ' . AggregationService::MAX_GROUPS],
			];
			$fields['grouped'] = [
				'type' => Type::listOf(Type::nonNull($groupType)),
				'description' => 'The aggregates per value of a column. A row counts in the group of each value it holds, so on a column with several values per row the groups can hold more rows than there are. A row without a value has the default of a text line, selection or number column, as the filter of the rows listing reads it; without a default it is in the group null. Null when the aggregation fails, with the reason in errors.',
				'args' => ['by' => ['type' => Type::nonNull($groupEnum)]] + $groupArgs,
				'complexity' => $complexity,
				'resolve' => fn (AggregateNode $node, array $args, mixed $context, ResolveInfo $info): array => $this->guard(function () use ($node, $args, $info, $userId): array {
					$target = $this->target($node, $args, $userId);
					return $this->aggregationService->grouped($target, $target->column((int)$args['by']), $this->measureColumns($target, $info), $args['orderBy'], (int)$args['limit']);
				}),
			];
			$fields['distinct'] = [
				'type' => Type::listOf(Type::nonNull($this->distinctValueType)),
				'description' => 'The values of a column with the number of rows that hold them; rows without a value are left out. Null when the aggregation fails, with the reason in errors.',
				'args' => ['column' => ['type' => Type::nonNull($groupEnum)]] + $groupArgs,
				'complexity' => $complexity,
				'resolve' => fn (AggregateNode $node, array $args): array => $this->guard(function () use ($node, $args, $userId): array {
					$target = $this->target($node, $args, $userId);
					$groups = $this->aggregationService->grouped($target, $target->column((int)$args['column']), [], $args['orderBy'], (int)$args['limit'], true);
					return array_map(static fn (array $group): array => [
						'value' => $group['key'],
						'label' => $group['label'],
						'type' => $group['type'],
						'count' => $group['rows'],
					], $groups);
				}),
			];
		}

		return new ObjectType([
			'name' => $name . '_Node',
			'description' => $node->title,
			'fields' => $fields,
		]);
	}

	/**
	 * @param array<int, Column> $columnsById
	 */
	private function aggregateFields(array $columnsById, ?EnumType $columnEnum, ?EnumType $numberEnum, ?EnumType $rangeEnum): array {
		$fields = [
			'count' => [
				'type' => Type::nonNull(Type::int()),
				'description' => 'The number of rows, or with a column the number of rows with a value in it, counting the default of a text line, selection or number column for a row without a value',
				'args' => $columnEnum === null ? [] : ['column' => ['type' => $columnEnum]],
				'resolve' => static fn (array $value, array $args): int => isset($args['column']) ? $value['columns'][$args['column']]['count'] : $value['rows'],
			],
		];
		if ($numberEnum !== null) {
			$fields['sum'] = [
				'type' => Type::float(),
				'description' => 'The sum of the values of a number column, null without values',
				'args' => ['column' => ['type' => Type::nonNull($numberEnum)]],
				'resolve' => static fn (array $value, array $args): ?float => $value['columns'][$args['column']]['sum'],
			];
			$fields['avg'] = [
				'type' => Type::float(),
				'description' => 'The average of the values of a number column, null without values',
				'args' => ['column' => ['type' => Type::nonNull($numberEnum)]],
				'resolve' => static function (array $value, array $args): ?float {
					$aggregate = $value['columns'][$args['column']];
					return $aggregate['count'] === 0 ? null : (float)$aggregate['sum'] / $aggregate['count'];
				},
			];
		}
		if ($rangeEnum !== null) {
			foreach (['min' => 'lowest', 'max' => 'highest'] as $function => $word) {
				$fields[$function] = [
					'type' => $this->cellValueType,
					'description' => 'The ' . $word . ' value of a number or date and time column, null without values',
					'args' => ['column' => ['type' => Type::nonNull($rangeEnum)]],
					'resolve' => function (array $value, array $args) use ($function, $columnsById): float|string|null {
						$stored = $value['columns'][$args['column']][$function];
						if ($stored === null) {
							return null;
						}
						return $this->isNumber($columnsById[$args['column']]) ? (float)$stored : $stored;
					},
				];
			}
		}
		return $fields;
	}

	/**
	 * @param array<string, Column> $columns
	 * @param array<string, int> $metaFields
	 */
	private function columnEnum(string $name, string $description, array $columns, array $metaFields = []): ?EnumType {
		$values = [];
		foreach ($columns as $valueName => $column) {
			$values[$valueName] = ['value' => $column->getId(), 'description' => $column->getTitle()];
		}
		foreach ($metaFields as $valueName => $metaId) {
			$values[$valueName] = ['value' => $metaId];
		}
		return $values === [] ? null : new EnumType(['name' => $name, 'description' => $description, 'values' => $values]);
	}

	private function isNumber(Column $column): bool {
		return $column->getType() === Column::TYPE_NUMBER;
	}

	private function isDatetime(Column $column): bool {
		return $column->getType() === Column::TYPE_DATETIME;
	}

	private function isTimeline(Column $column): bool {
		return $this->isDatetime($column) && in_array((string)$column->getSubtype(), ['', Column::SUBTYPE_DATETIME_DATE], true);
	}

	private function isGroupable(Column $column): bool {
		return match ($column->getType()) {
			Column::TYPE_TEXT => in_array((string)$column->getSubtype(), self::GROUPED_TEXT_SUBTYPES, true),
			Column::TYPE_SELECTION, Column::TYPE_USERGROUP, Column::TYPE_DATETIME, Column::TYPE_NUMBER, Column::TYPE_RELATION, Column::TYPE_ARRAY => true,
			default => false,
		};
	}

	/**
	 * @param array{filter?: mixed, search?: ?string} $args
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws \OCA\Tables\Errors\InternalError
	 */
	private function target(AggregateNode $node, array $args, string $userId): AggregateTarget {
		return $this->aggregationService->resolveTarget($node->tableId(), $node->viewId(), $args['filter'] ?? null, $args['search'] ?? null, $userId);
	}

	/**
	 * The columns whose values the aggregate fields below the field ask for.
	 *
	 * @return list<Column>
	 */
	private function measureColumns(AggregateTarget $target, ResolveInfo $info): array {
		$columnIds = [];
		$selection = $info->getFieldSelectionWithAliases();
		foreach (self::AGGREGATE_FIELDS as $function) {
			foreach ($selection[$function] ?? [] as $alias) {
				$column = $alias['args']['column'] ?? null;
				foreach (is_array($column) ? $column : [$column] as $columnId) {
					if ($columnId !== null) {
						$columnIds[(int)$columnId] = true;
					}
				}
			}
		}
		return array_map($target->column(...), array_keys($columnIds));
	}

	/**
	 * Runs a resolver and reports what the client did wrong as a GraphQL error. A table or
	 * view that is gone or no longer readable is reported without telling which.
	 *
	 * @template T
	 * @param callable(): T $resolve
	 * @return T
	 */
	private function guard(callable $resolve): mixed {
		try {
			return $resolve();
		} catch (BadRequestError|\InvalidArgumentException $e) {
			throw new UserError($e->getMessage(), 0, $e);
		} catch (NotFoundError|PermissionError $e) {
			throw new UserError('This table or view cannot be read.', 0, $e);
		}
	}
}
