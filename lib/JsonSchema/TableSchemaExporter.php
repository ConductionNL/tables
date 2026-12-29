<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\Table;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\RelationTargetService;
use OCP\DB\Exception;

/**
 * Describes a table as a JSON Schema 2020-12 object schema of a row in the object shape: one
 * property per column under the name the object shape gives the column, describing the values the
 * column holds as the object shape reads and writes them, and the row's metadata in @self, which
 * is read-only and not required, so a row to write validates without it. A column that is not
 * mandatory may hold null. Standard keywords carry what JSON Schema can express; the rest travels
 * in x-tables-* keywords, so an export imports back without loss.
 *
 * A relation to a child table holds the schema of the child table: as a nested object for one row,
 * as a list of objects for several. x-tables-child-table says which table it is. Such a property
 * describes a nested document to import, not the object shape, which reads the relation as row ids.
 *
 * The schema describes rows as they are read without extend: an extended relation holds the target
 * row in the object shape, with its own @self, in place of the row id, which it does not describe.
 *
 * @psalm-import-type TablesRelationTarget from ResponseDefinitions
 * @psalm-type ExportedChildTable = array{table: Table, schema: array<string, mixed>, labelColumn: ?string}
 */
class TableSchemaExporter {
	public const SCHEMA_DIALECT = 'https://json-schema.org/draft/2020-12/schema';

	/**
	 * Formats that JSON Schema defines as well. A column with format url exports as format uri, while
	 * its x-tables-format keeps the URL validation.
	 */
	public const STANDARD_FORMATS = [
		'email' => 'email',
		'uri' => 'uri',
		'url' => 'uri',
		'uuid' => 'uuid',
		'duration' => 'duration',
	];

	private const TIME_PATTERN = '^[0-9]{2}:[0-9]{2}$';
	/** a datetime as the object shape reads it, without an offset, or as it is written, with one */
	private const DATETIME_PATTERN = '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}(:[0-9]{2})?(Z|[+-][0-9]{2}:[0-9]{2})?$';

	public function __construct(
		private readonly FormatService $formatService,
	) {
	}

	/**
	 * @param Column[] $columns
	 * @param array<int, TablesRelationTarget> $relationTargets the targets of relation columns, by column id
	 * @param array<int, ExportedChildTable> $children the child tables of relation columns, by column id
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	public function export(Table $table, array $columns, string $schemaUrl, array $relationTargets = [], array $children = []): array {
		$object = $this->objectSchema($columns, $relationTargets, $children);
		// the row's metadata, which the object shape adds to every row of the table
		$object['properties'] = (object)[RowObjectInput::SELF_KEY => self::selfProperty(), ...(array)$object['properties']];

		$schema = [
			'$schema' => self::SCHEMA_DIALECT,
			'$id' => $schemaUrl,
			'title' => $table->getTitle(),
		];
		if ((string)$table->getDescription() !== '') {
			$schema['description'] = $table->getDescription();
		}
		$schema += $object;
		$schema['x-tables-table'] = array_filter([
			'uuid' => $table->getUuid(),
			'emoji' => $table->getEmoji(),
		], static fn (mixed $value): bool => $value !== null && $value !== '');
		return $schema;
	}

	/**
	 * The row's metadata as RowObjectSerializer returns it.
	 *
	 * @return array<string, mixed>
	 */
	private static function selfProperty(): array {
		$nullableString = ['type' => ['string', 'null']];
		$nullableDatetime = ['type' => ['string', 'null'], 'format' => 'date-time'];
		return [
			'type' => 'object',
			'readOnly' => true,
			'properties' => [
				'id' => ['type' => 'integer'],
				'uuid' => ['type' => ['string', 'null'], 'format' => 'uuid'],
				'tableId' => ['type' => 'integer'],
				'createdBy' => $nullableString,
				'createdAt' => $nullableDatetime,
				'updatedBy' => $nullableString,
				'updatedAt' => $nullableDatetime,
			],
			'required' => ['id', 'uuid', 'tableId', 'createdBy', 'createdAt', 'updatedBy', 'updatedAt'],
		];
	}

	/**
	 * The object a row of the columns is, as a table or a child table exports it.
	 *
	 * @param Column[] $columns
	 * @param array<int, TablesRelationTarget> $relationTargets the targets of relation columns, by column id
	 * @param array<int, ExportedChildTable> $children the child tables of relation columns, by column id
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	public function objectSchema(array $columns, array $relationTargets = [], array $children = []): array {
		$properties = [];
		$required = [];
		foreach ($columns as $column) {
			$name = $column->objectShapeName();
			$property = $this->property($column, $relationTargets[$column->getId()] ?? null, $children[$column->getId()] ?? null);
			if ($column->getMandatory()) {
				$required[] = $name;
			} else {
				$property = self::nullable($property);
			}
			$properties[$name] = $property;
		}

		$object = ['type' => 'object', 'properties' => (object)$properties];
		if ($required !== []) {
			$object['required'] = $required;
		}
		$object['additionalProperties'] = false;
		return $object;
	}

	/**
	 * @param ?TablesRelationTarget $relationTarget
	 * @param ?ExportedChildTable $child
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function property(Column $column, ?array $relationTarget, ?array $child): array {
		$property = ['title' => $column->getTitle()];
		if ((string)$column->getDescription() !== '') {
			$property['description'] = $column->getDescription();
		}
		$property += match ($column->getType()) {
			Column::TYPE_TEXT => $this->textKeywords($column),
			Column::TYPE_NUMBER => $this->numberKeywords($column),
			Column::TYPE_SELECTION => $this->selectionKeywords($column),
			Column::TYPE_DATETIME => $this->datetimeKeywords($column),
			Column::TYPE_USERGROUP => $this->usergroupKeywords($column),
			Column::TYPE_RELATION => $child !== null ? $this->childKeywords($column, $child['schema']) : $this->relationKeywords($column),
			Column::TYPE_ARRAY => $this->arrayKeywords($column),
			default => [],
		};
		$property['x-tables-column-id'] = $column->getId();
		if ($column->getUuid() !== null) {
			$property['x-tables-uuid'] = $column->getUuid();
		}
		$property['x-tables-type'] = $column->getType();
		$property['x-tables-subtype'] = self::subtypeOf($column);
		// the target of a relation is stored by ids of this instance, so it travels as a reference;
		// who set it is a user of this instance, which an import replaces anyway
		$customSettings = RelationTargetService::withDeleteBehaviours($column, RelationTargetService::withoutTarget($column->getCustomSettingsArray()));
		if ($customSettings !== []) {
			$property['x-tables-custom-settings'] = $customSettings;
		}
		if ($column->getType() === Column::TYPE_RELATION && $child !== null) {
			$property['x-tables-child-table'] = $this->childTableKeywords($child);
		} elseif ($column->getType() === Column::TYPE_RELATION && $relationTarget !== null) {
			$property['x-tables-relation-target'] = $relationTarget;
		}
		return $property;
	}

	/**
	 * A text column stored without a subtype is a text line.
	 */
	private static function subtypeOf(Column $column): string {
		$subtype = (string)$column->getSubtype();
		return $column->getType() === Column::TYPE_TEXT && $subtype === '' ? Column::SUBTYPE_TEXT_LINE : $subtype;
	}

	/**
	 * The property with null as one more value it accepts.
	 *
	 * @param array<string, mixed> $property
	 * @return array<string, mixed>
	 */
	private static function nullable(array $property): array {
		if (is_string($property['type'] ?? null)) {
			$property['type'] = [$property['type'], 'null'];
		}
		if (is_array($property['enum'] ?? null)) {
			$property['enum'][] = null;
		}
		return $property;
	}

	/**
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function textKeywords(Column $column): array {
		if ($column->getSubtype() === Column::SUBTYPE_TEXT_LINK) {
			return $this->linkKeywords($column);
		}
		$keywords = ['type' => 'string'];
		if ($column->getSubtype() === 'rich') {
			$keywords['contentMediaType'] = 'text/html';
		}
		if ($column->getTextMaxLength() !== null) {
			$keywords['maxLength'] = $column->getTextMaxLength();
		}
		if ((string)$column->getTextDefault() !== '') {
			$keywords['default'] = $column->getTextDefault();
		}
		$keywords += $this->formatKeywords($column);
		$pattern = (string)$column->getTextAllowedPattern();
		if ($pattern !== '') {
			// only columns with a format enforce the allowed pattern, so only they promise it as pattern
			if ($column->getFormat() !== null && !$column->isBroken()) {
				$keywords['pattern'] = $pattern;
			}
			$keywords['x-tables-allowed-pattern'] = $pattern;
		}
		if ($column->getTextUnique()) {
			$keywords['x-tables-unique'] = true;
		}
		return $keywords;
	}

	/**
	 * Links are stored as {title, url, providerId}; the allowed pattern lists the providers.
	 *
	 * @return array<string, mixed>
	 */
	private function linkKeywords(Column $column): array {
		$keywords = [
			'type' => 'object',
			'properties' => [
				'title' => ['type' => 'string'],
				'url' => ['type' => 'string', 'format' => 'uri'],
				'providerId' => ['type' => 'string'],
			],
			'required' => ['url'],
		];
		$providers = (string)$column->getTextAllowedPattern();
		if ($providers !== '') {
			$keywords['x-tables-link-providers'] = explode(',', $providers);
		}
		return $keywords;
	}

	/**
	 * The column's format, its standard JSON Schema format, and for custom and pack formats their
	 * definition, so the export can be imported where that format is not installed. A broken column
	 * exports its format without a definition.
	 *
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function formatKeywords(Column $column): array {
		$formatName = $column->getFormat();
		if ($formatName === null) {
			return [];
		}
		$keywords = [];
		if (isset(self::STANDARD_FORMATS[$formatName])) {
			$keywords['format'] = self::STANDARD_FORMATS[$formatName];
		}
		$keywords['x-tables-format'] = $formatName;
		$format = $this->formatService->findUsableFormat($formatName, $column->getType());
		if ($format === null) {
			$keywords['x-tables-broken'] = true;
			return $keywords;
		}
		if ($format->getExample() !== null) {
			$keywords['examples'] = [$this->exampleValue($format)];
		}
		if (!$format->isShippedWithTables()) {
			$keywords['x-tables-format-definition'] = [
				'technicalName' => $format->getTechnicalName(),
				'label' => $format->getLabel(),
				'example' => $format->getExample(),
				'type' => $format->getType(),
				'rule' => $format->getRuleAsArray(),
				'version' => $format->getVersion(),
			];
		}
		return $keywords;
	}

	private function exampleValue(Format $format): string|float|int {
		$example = (string)$format->getExample();
		if ($format->getType() !== Column::TYPE_NUMBER || !is_numeric($example)) {
			return $example;
		}
		return str_contains($example, '.') ? (float)$example : (int)$example;
	}

	/**
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function numberKeywords(Column $column): array {
		$decimals = $column->getNumberDecimals() ?? 0;
		$keywords = ['type' => $decimals === 0 ? 'integer' : 'number'];
		$minimum = $column->getNumberMin();
		$maximum = $column->getNumberMax();
		if ($column->getSubtype() === 'stars') {
			[$minimum, $maximum] = [0, 5];
		} elseif ($column->getSubtype() === 'progress') {
			[$minimum, $maximum] = [0, 100];
		}
		if ($minimum !== null) {
			$keywords['minimum'] = $this->number($minimum, $decimals);
		}
		if ($maximum !== null) {
			$keywords['maximum'] = $this->number($maximum, $decimals);
		}
		if ($column->getNumberDefault() !== null) {
			$keywords['default'] = $this->number($column->getNumberDefault(), $decimals);
		}
		$keywords += $this->formatKeywords($column);
		$keywords['x-tables-decimals'] = $decimals;
		if ((string)$column->getNumberPrefix() !== '') {
			$keywords['x-tables-prefix'] = $column->getNumberPrefix();
		}
		if ((string)$column->getNumberSuffix() !== '') {
			$keywords['x-tables-suffix'] = $column->getNumberSuffix();
		}
		return $keywords;
	}

	private function number(float|int $value, int $decimals): float|int {
		return $decimals === 0 ? (int)round($value) : (float)$value;
	}

	/**
	 * Selections hold option ids, so enum lists the ids and x-tables-options their labels.
	 *
	 * @return array<string, mixed>
	 */
	private function selectionKeywords(Column $column): array {
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			$keywords = ['type' => 'boolean'];
			if ($column->getSelectionDefault() !== null && $column->getSelectionDefault() !== '') {
				$keywords['default'] = $column->getSelectionDefault() === 'true';
			}
			return $keywords;
		}

		$options = array_map(
			static fn (array $option): array => ['id' => (int)$option['id'], 'label' => (string)$option['label']],
			$column->getSelectionOptionsArray() ?? [],
		);
		$ids = array_column($options, 'id');
		$default = $column->getSelectionDefault();
		if ($column->getSubtype() === 'multi') {
			$keywords = ['type' => 'array', 'items' => ['type' => 'integer', 'enum' => $ids], 'uniqueItems' => true];
			$defaultIds = json_decode((string)$default, true);
			if (is_array($defaultIds) && $defaultIds !== []) {
				$keywords['default'] = array_map(intval(...), $defaultIds);
			}
		} else {
			$keywords = ['type' => 'integer', 'enum' => $ids];
			if (is_numeric($default)) {
				$keywords['default'] = (int)$default;
			}
		}
		$keywords['x-tables-options'] = $options;
		return $keywords;
	}

	/**
	 * Datetimes read as ISO 8601 without an offset and can be written with one, dates read as
	 * YYYY-MM-DD and times as HH:MM. JSON Schema's date-time format requires an offset, so a
	 * datetime is described by a pattern.
	 *
	 * @return array<string, mixed>
	 */
	private function datetimeKeywords(Column $column): array {
		$keywords = match ($column->getSubtype()) {
			Column::SUBTYPE_DATETIME_DATE => ['type' => 'string', 'format' => 'date'],
			Column::SUBTYPE_DATETIME_TIME => ['type' => 'string', 'pattern' => self::TIME_PATTERN],
			default => ['type' => 'string', 'pattern' => self::DATETIME_PATTERN],
		};
		if ((string)$column->getDatetimeDefault() !== '') {
			$keywords['x-tables-default'] = $column->getDatetimeDefault();
		}
		return $keywords;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function usergroupKeywords(Column $column): array {
		$keywords = [
			'type' => 'array',
			'items' => [
				'type' => 'object',
				'properties' => ['id' => ['type' => 'string'], 'type' => ['type' => 'integer']],
				'required' => ['id', 'type'],
			],
		];
		if (!$column->getUsergroupMultipleItems()) {
			$keywords['maxItems'] = 1;
		}
		$keywords['x-tables-usergroup'] = [
			'multipleItems' => (bool)$column->getUsergroupMultipleItems(),
			'selectUsers' => (bool)$column->getUsergroupSelectUsers(),
			'selectGroups' => (bool)$column->getUsergroupSelectGroups(),
			'selectTeams' => (bool)$column->getUsergroupSelectTeams(),
			'showUserStatus' => (bool)$column->getShowUserStatus(),
			'default' => $column->getUsergroupDefaultArray(),
		];
		return $keywords;
	}

	/**
	 * Arrays read as the list of their elements in order; items describes one element as a
	 * column of the element type, with its format.
	 *
	 * @return array<string, mixed>
	 * @throws Exception
	 */
	private function arrayKeywords(Column $column): array {
		$elementColumn = $column->getElementColumn();
		$items = match ($elementColumn->getType()) {
			Column::TYPE_TEXT => $this->textKeywords($elementColumn),
			Column::TYPE_NUMBER => $this->numberKeywords($elementColumn),
			Column::TYPE_DATETIME => $this->datetimeKeywords($elementColumn),
			default => [],
		};
		return ['type' => 'array', 'items' => $items, 'maxItems' => $column->getArrayMaxItems()];
	}

	/**
	 * A relation to a child table holds the object of the child row, or a list of them.
	 *
	 * @param array<string, mixed> $childSchema
	 * @return array<string, mixed>
	 */
	private function childKeywords(Column $column, array $childSchema): array {
		if (!$column->isMultiRelation()) {
			return $childSchema;
		}
		return ['type' => 'array', 'items' => $childSchema, 'maxItems' => $column->getArrayMaxItems()];
	}

	/**
	 * The child table a relation holds: its uuid, title, description and emoji, and the
	 * technical name of the column the relation shows.
	 *
	 * @param ExportedChildTable $child
	 * @return array<string, string>
	 */
	private function childTableKeywords(array $child): array {
		$table = $child['table'];
		return array_filter([
			'uuid' => $table->getUuid(),
			'title' => $table->getTitle(),
			'description' => $table->getDescription(),
			'emoji' => $table->getEmoji(),
			'labelColumn' => $child['labelColumn'],
		], static fn (mixed $value): bool => is_string($value) && $value !== '');
	}

	/**
	 * A relation holds the row id of its target row, and a relation with several targets the list
	 * of the row ids of its targets, as the object shape reads and writes them without extend. Where
	 * they point travels in x-tables-relation-target.
	 *
	 * @return array<string, mixed>
	 */
	private function relationKeywords(Column $column): array {
		$target = ['type' => 'integer'];
		if (!$column->isMultiRelation()) {
			return $target;
		}
		return ['type' => 'array', 'items' => $target, 'uniqueItems' => true, 'maxItems' => $column->getArrayMaxItems()];
	}
}
