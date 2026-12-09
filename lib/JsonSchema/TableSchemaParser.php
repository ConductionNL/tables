<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\JsonSchema;

use OCA\Tables\Constants\ColumnType;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\PackFormat;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\IL10N;

/**
 * Reads a JSON Schema object schema, 2020-12 or draft-07, as a table.
 *
 * x-tables-type, x-tables-subtype and x-tables-format win over the standard keywords, so an export
 * imports back without loss. Schemas from other tools are mapped from their standard keywords: type,
 * format, enum, required, title, description, default, maxLength, pattern, minimum, maximum, items
 * and maxItems. A string with a format becomes a text line with that format, which is broken until a
 * format of that name is installed. A list of strings, numbers or dates becomes an array column.
 *
 * A nested object becomes a relation to one row of a child table, a list of objects a relation to a
 * list of them; the child table is read from the object as a table is. References within the schema,
 * such as #/$defs/Address, are followed. As references can repeat a part of the schema, a schema
 * describes at most MAX_CHILD_TABLES child tables and MAX_COLUMNS columns.
 */
class TableSchemaParser {
	private const SUPPORTED_DIALECTS = [
		'https://json-schema.org/draft/2020-12/schema',
		'http://json-schema.org/draft-07/schema',
	];
	private const TECHNICAL_NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';
	private const DEFAULT_NUMBER_DECIMALS = 2;
	/** How many levels of child tables a schema can nest */
	public const MAX_NESTING_DEPTH = 5;
	/** How many child tables a schema can describe, at all depths together */
	public const MAX_CHILD_TABLES = 50;
	/** How many columns a schema can describe, in the table and its child tables together */
	public const MAX_COLUMNS = 1000;
	/** How long the title of a table can be, as Service\ValueObject\Title takes it */
	private const MAX_TITLE_BYTES = 200;

	/**
	 * The subtypes each column type has; a Tables export can only state these.
	 */
	private const SUBTYPES = [
		Column::TYPE_TEXT => [Column::SUBTYPE_TEXT_LINE, 'long', 'rich', Column::SUBTYPE_TEXT_LINK],
		Column::TYPE_NUMBER => ['', 'stars', 'progress'],
		Column::TYPE_SELECTION => ['', 'multi', Column::SUBTYPE_SELECTION_CHECK],
		Column::TYPE_DATETIME => ['', Column::SUBTYPE_DATETIME_DATE, Column::SUBTYPE_DATETIME_TIME],
		Column::TYPE_USERGROUP => [''],
		Column::TYPE_RELATION => [''],
	];

	/** @var array<array-key, mixed> the schema being read, which references point into */
	private array $document = [];
	/** How many child tables and columns the schema being read has so far, which references can multiply */
	private int $childTableCount = 0;
	private int $columnCount = 0;

	public function __construct(
		private readonly FormatPackReader $formatReader,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @param array<array-key, mixed> $schema
	 * @throws BadRequestError naming the property that cannot be imported
	 */
	public function parse(array $schema): ParsedTableSchema {
		$this->assertSupportedDialect($schema['$schema'] ?? null);
		$properties = $schema['properties'] ?? null;
		if (($schema['type'] ?? 'object') !== 'object' || !is_array($properties) || $properties === []) {
			throw $this->badRequest($this->l->t('A table can only be imported from an object schema with properties.'));
		}

		$this->document = $schema;
		$this->childTableCount = 0;
		$this->columnCount = 0;
		try {
			return $this->table(
				$schema,
				self::nonEmptyString($schema['title'] ?? null) ?? $this->l->t('Imported table'),
				is_string($schema['description'] ?? null) ? $schema['description'] : '',
				is_array($schema['x-tables-table'] ?? null) ? $schema['x-tables-table'] : [],
				'',
				0,
				['#'],
			);
		} finally {
			$this->document = [];
		}
	}

	/**
	 * The columns of an object schema, and the child tables its nested objects and lists of
	 * objects become.
	 *
	 * @param array<array-key, mixed> $object
	 * @param ?array<array-key, mixed> $identity x-tables-table or x-tables-child-table; null for a child table of a schema from another tool
	 * @param string $path the names of the properties that lead to the object, each followed by a dot
	 * @param list<string> $references the references followed to reach the object
	 * @throws BadRequestError
	 */
	private function table(array $object, string $title, string $description, ?array $identity, string $path, int $depth, array $references, bool $hasTitle = true, bool $hasDescription = true): ParsedTableSchema {
		$properties = is_array($object['properties'] ?? null) ? $object['properties'] : [];
		$required = is_array($object['required'] ?? null) ? $object['required'] : [];

		$columns = [];
		$formatDefinitions = [];
		$technicalNames = [];
		$children = [];
		foreach ($properties as $name => $property) {
			$name = (string)$name;
			if (!is_array($property)) {
				throw $this->badRequest($this->l->t('The property %1$s is not a schema.', [$path . $name]));
			}
			if (++$this->columnCount > self::MAX_COLUMNS) {
				throw $this->badRequest($this->l->t('The schema has more than %1$s columns, counting those of child tables; the property %2$s is one too many.', [self::MAX_COLUMNS, $path . $name]));
			}
			[$property, $followed] = $this->withReferencesFollowed($path . $name, $property, $references);
			$technicalName = $this->uniqueTechnicalName($name, $technicalNames);
			$technicalNames[] = $technicalName;

			$nested = $this->nestedObject($path . $name, $property);
			if ($nested !== null) {
				$column = $this->childColumn($name, $path . $name, $property);
				$child = $this->childTable($name, $path . $name, $title, $property, $nested, $depth + 1, [...$references, ...$followed]);
				$children[$technicalName] = $child;
				$formatDefinitions = [...$formatDefinitions, ...$child->formatDefinitions];
			} else {
				$column = $this->column($name, $path . $name, $property);
				$definition = $this->formatDefinition($path . $name, $column['type'] === Column::TYPE_ARRAY ? $this->itemsOf($property) : $property, $column);
				if ($definition !== null) {
					$formatDefinitions[$definition->technicalName] = $definition;
				}
			}
			$column['technicalName'] = $technicalName;
			$column['mandatory'] = in_array($name, $required, true);
			$columns[] = $column;
		}

		$labelColumn = self::nonEmptyString($identity['labelColumn'] ?? null);
		if ($identity === null) {
			$labelColumn = self::firstTextLine($columns);
		}
		$uuid = $identity['uuid'] ?? null;
		return new ParsedTableSchema(
			$title,
			$description,
			self::nonEmptyString($identity['emoji'] ?? null),
			$columns,
			$formatDefinitions,
			is_string($uuid) && Uuid::isValid($uuid) ? $uuid : null,
			$children,
			$labelColumn,
			$hasTitle,
			$hasDescription,
		);
	}

	/**
	 * The object schema a property nests as a child table: the property itself for an object, its
	 * items for a list of objects. A property with another x-tables-type than relation nests none,
	 * as a link does.
	 *
	 * @param array<array-key, mixed> $property
	 * @return ?array<array-key, mixed>
	 * @throws BadRequestError for an object or list of objects without properties
	 */
	private function nestedObject(string $path, array $property): ?array {
		$declaredType = $property['x-tables-type'] ?? null;
		if ($declaredType !== null && $declaredType !== Column::TYPE_RELATION) {
			return null;
		}
		$isList = $this->jsonType($property) === 'array';
		$object = $isList ? $this->itemsOf($property) : $property;
		if ($this->jsonType($object) !== 'object') {
			return null;
		}
		// an exported child table without columns has no properties
		if ((is_array($object['properties'] ?? null) && $object['properties'] !== []) || is_array($property['x-tables-child-table'] ?? null)) {
			return $object;
		}
		if ($declaredType === null) {
			throw $this->badRequest($isList
				? $this->l->t('The property %1$s is a list of objects without properties, which cannot be imported.', [$path])
				: $this->l->t('The property %1$s is an object without properties, which cannot be imported.', [$path]));
		}
		return null;
	}

	/**
	 * The child table of a nested object or list of objects. Its title is the one of the export,
	 * else the title of the property, else, for a new child table, the title of the parent table
	 * with the property name. An existing child table keeps a title or description the schema
	 * does not give.
	 *
	 * @param array<array-key, mixed> $property
	 * @param array<array-key, mixed> $object
	 * @param list<string> $references
	 * @throws BadRequestError when it nests too deep, or its title is too long
	 */
	private function childTable(string $name, string $path, string $parentTitle, array $property, array $object, int $depth, array $references): ParsedTableSchema {
		if ($depth > self::MAX_NESTING_DEPTH) {
			throw $this->badRequest($this->l->t('The property %1$s nests objects more than %2$s levels deep, which cannot be imported.', [$path, self::MAX_NESTING_DEPTH]));
		}
		if (++$this->childTableCount > self::MAX_CHILD_TABLES) {
			throw $this->badRequest($this->l->t('The schema has more than %1$s nested objects and lists of objects, each a child table; the property %2$s is one too many.', [self::MAX_CHILD_TABLES, $path]));
		}
		$identity = is_array($property['x-tables-child-table'] ?? null) ? $property['x-tables-child-table'] : null;
		$title = self::tableTitle($identity['title'] ?? null)
			?? self::tableTitle($property['title'] ?? null)
			?? self::tableTitle($object['title'] ?? null);
		if ($title !== null && strlen($title) > self::MAX_TITLE_BYTES) {
			throw $this->badRequest($this->l->t('The property %1$s gives its table a title of more than %2$s bytes, which cannot be imported.', [$path, self::MAX_TITLE_BYTES]));
		}
		$description = $identity !== null
			? (self::nonEmptyString($identity['description'] ?? null) ?? '')
			: ($object !== $property ? self::nonEmptyString($object['description'] ?? null) : null);
		return $this->table(
			$object,
			$title ?? rtrim(mb_strcut($parentTitle . ' ' . $name, 0, self::MAX_TITLE_BYTES, 'UTF-8')),
			$description ?? '',
			$identity,
			$path . '.',
			$depth,
			$references,
			$title !== null,
			$description !== null,
		);
	}

	/**
	 * The relation column a nested object or list of objects becomes, to one row of the child
	 * table or to a list of them. Deleting a row deletes its child rows, unless the schema says
	 * otherwise.
	 *
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 * @throws BadRequestError
	 */
	private function childColumn(string $name, string $path, array $property): array {
		$column = $this->namedColumn($name, $property);
		if (isset($property['x-tables-type'])) {
			$this->declaredType($path, $property);
		}
		$column['type'] = Column::TYPE_RELATION;
		$column['subtype'] = '';
		$settings = is_array($column['customSettings']) ? $column['customSettings'] : [];
		$this->assertKnownDeleteBehaviours($path, $settings);
		$settings += [Column::RELATION_ON_DELETE => Column::RELATION_DELETE_CASCADE];
		unset($settings[Column::RELATION_MULTIPLE_ITEMS], $settings[Column::RELATION_CHILD_TABLE]);
		if ($this->jsonType($property) === 'array') {
			$settings[Column::RELATION_MULTIPLE_ITEMS] = true;
		}
		$settings[Column::RELATION_CHILD_TABLE] = true;
		$column['customSettings'] = $settings;
		return $column;
	}

	/**
	 * The property with a reference to another part of the schema replaced by what it points at,
	 * and the same for its items. Keywords next to a reference win over the ones it points at.
	 *
	 * @param array<array-key, mixed> $property
	 * @param list<string> $references the references followed to reach the property, which it cannot point at again
	 * @return array{array<array-key, mixed>, list<string>} the property and the references followed for it
	 * @throws BadRequestError
	 */
	private function withReferencesFollowed(string $path, array $property, array $references): array {
		[$property, $followed] = $this->followed($path, $property, $references);
		if (is_array($property['items'] ?? null)) {
			[$property['items'], $followedForItems] = $this->followed($path, $property['items'], [...$references, ...$followed]);
			$followed = [...$followed, ...$followedForItems];
		}
		return [$property, $followed];
	}

	/**
	 * @param array<array-key, mixed> $schema
	 * @param list<string> $references
	 * @return array{array<array-key, mixed>, list<string>}
	 * @throws BadRequestError for a reference outside the schema, to nothing, or to an object that holds it
	 */
	private function followed(string $path, array $schema, array $references): array {
		$followed = [];
		while (isset($schema['$ref'])) {
			$reference = $schema['$ref'];
			if (!is_string($reference) || !str_starts_with($reference, '#')) {
				throw $this->badRequest($this->l->t('The property %1$s refers to another schema, which cannot be imported; only references within the schema, such as #/$defs/Address, are followed.', [$path]));
			}
			if (in_array($reference, $references, true) || in_array($reference, $followed, true)) {
				throw $this->badRequest($this->l->t('The property %1$s refers to %2$s, which holds the property itself, so it cannot be imported.', [$path, $reference]));
			}
			$followed[] = $reference;
			$target = $this->pointedAt($reference);
			if ($target === null) {
				throw $this->badRequest($this->l->t('The property %1$s refers to %2$s, which the schema does not have.', [$path, $reference]));
			}
			unset($schema['$ref']);
			$schema = [...$target, ...$schema];
		}
		return [$schema, $followed];
	}

	/**
	 * The schema a JSON pointer within the document points at, such as #/$defs/Address.
	 *
	 * @return ?array<array-key, mixed>
	 */
	private function pointedAt(string $reference): ?array {
		$pointer = substr($reference, 1);
		if ($pointer === '') {
			return $this->document;
		}
		if (!str_starts_with($pointer, '/')) {
			return null;
		}
		$node = $this->document;
		foreach (explode('/', substr($pointer, 1)) as $token) {
			$token = str_replace(['~1', '~0'], ['/', '~'], rawurldecode($token));
			if (!is_array($node) || !array_key_exists($token, $node)) {
				return null;
			}
			$node = $node[$token];
		}
		return is_array($node) ? $node : null;
	}

	/**
	 * @param list<array<string, mixed>> $columns
	 */
	private static function firstTextLine(array $columns): ?string {
		foreach ($columns as $column) {
			if ($column['type'] === Column::TYPE_TEXT && $column['subtype'] === Column::SUBTYPE_TEXT_LINE) {
				return (string)$column['technicalName'];
			}
		}
		return null;
	}

	/**
	 * A title as a table takes it, without the white space around it; null when nothing is left.
	 */
	private static function tableTitle(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$title = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value) ?? trim($value);
		return $title !== '' ? $title : null;
	}

	private static function nonEmptyString(mixed $value): ?string {
		return is_string($value) && $value !== '' ? $value : null;
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertSupportedDialect(mixed $dialect): void {
		if ($dialect === null) {
			return;
		}
		$dialect = is_string($dialect) ? rtrim($dialect, '#') : '';
		if (!in_array($dialect, self::SUPPORTED_DIALECTS, true)) {
			throw $this->badRequest($this->l->t('Only JSON Schema 2020-12 and draft-07 can be imported.'));
		}
	}

	/**
	 * The title, description, uuid and custom settings of the column a property describes.
	 *
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function namedColumn(string $name, array $property): array {
		$column = self::emptyColumn();
		$column['title'] = self::nonEmptyString($property['title'] ?? null) ?? $name;
		$column['description'] = is_string($property['description'] ?? null) ? $property['description'] : '';
		if (is_string($property['x-tables-uuid'] ?? null) && Uuid::isValid($property['x-tables-uuid'])) {
			$column['uuid'] = $property['x-tables-uuid'];
		}
		if (is_array($property['x-tables-custom-settings'] ?? null)) {
			$column['customSettings'] = RelationTargetService::withoutTarget($property['x-tables-custom-settings']);
		}
		return $column;
	}

	/**
	 * @param string $path the name of the property, after the names of the properties it is nested in
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 * @throws BadRequestError
	 */
	private function column(string $name, string $path, array $property): array {
		$column = $this->namedColumn($name, $property);
		[$type, $subtype] = isset($property['x-tables-type'])
			? $this->declaredType($path, $property)
			: $this->inferredType($path, $property);
		$column['type'] = $type;
		$column['subtype'] = $subtype;
		$isDeclared = isset($property['x-tables-type']);
		if ($type === Column::TYPE_ARRAY) {
			$column['format'] = $this->formatOf($path, $this->itemsOf($property), $type, $subtype, $isDeclared);
			return $this->arrayDetails($path, $column, $property);
		}
		$column['format'] = $this->formatOf($path, $property, $type, $subtype, $isDeclared);

		return match ($type) {
			Column::TYPE_TEXT => $this->textDetails($column, $property),
			Column::TYPE_NUMBER => $this->numberDetails($column, $property),
			Column::TYPE_SELECTION => $this->selectionDetails($column, $property),
			Column::TYPE_DATETIME => $this->datetimeDetails($column, $property),
			Column::TYPE_USERGROUP => $this->usergroupDetails($column, $property),
			Column::TYPE_RELATION => $this->relationDetails($path, $column, $property),
			default => $column,
		};
	}

	/**
	 * The elements of an array are described by items as a column of the element type, and how
	 * many a cell can hold by the custom setting, else by maxItems, else by the default.
	 *
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 * @throws BadRequestError when maxItems is more than an array column can hold
	 */
	private function arrayDetails(string $name, array $column, array $property): array {
		[$elementType, $elementSubtype] = Column::ARRAY_ELEMENT_TYPES[(string)$column['subtype']];
		$items = $this->itemsOf($property);
		$element = $column;
		$element['subtype'] = $elementSubtype;
		$element = match ($elementType) {
			Column::TYPE_TEXT => $this->textDetails($element, $items),
			Column::TYPE_NUMBER => $this->numberDetails($element, $items),
			Column::TYPE_DATETIME => $this->datetimeDetails($element, $items),
			default => $element,
		};
		$element['subtype'] = $column['subtype'];
		$settings = is_array($element['customSettings']) ? $element['customSettings'] : [];
		if (!isset($settings[Column::ARRAY_MAX_ITEMS]) && is_int($property['maxItems'] ?? null)) {
			if ($property['maxItems'] < 1 || $property['maxItems'] > Column::ARRAY_MAX_ITEMS_LIMIT) {
				throw $this->badRequest($this->l->t('The property %1$s holds at most %2$s items, while an array column holds from 1 to %3$s.', [$name, $property['maxItems'], Column::ARRAY_MAX_ITEMS_LIMIT]));
			}
			$settings[Column::ARRAY_MAX_ITEMS] = $property['maxItems'];
		}
		$settings[Column::ARRAY_MAX_ITEMS] ??= Column::ARRAY_DEFAULT_MAX_ITEMS;
		$element['customSettings'] = $settings;
		return $element;
	}

	/**
	 * @param array<array-key, mixed> $property
	 * @return array<array-key, mixed>
	 */
	private function itemsOf(array $property): array {
		return is_array($property['items'] ?? null) ? $property['items'] : [];
	}

	/**
	 * The target of a relation travels as a reference in the custom settings, null when the
	 * schema states none, until an import resolves it. A relation that is a list holds several
	 * targets, any other one target, also when its custom settings say otherwise; a schema
	 * exported before relations could hold several targets imports as one target. What a delete
	 * does to linked rows travels in the custom settings; a schema without it unlinks.
	 *
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 * @throws BadRequestError when a delete behaviour is not unlink, cascade or restrict
	 */
	private function relationDetails(string $name, array $column, array $property): array {
		$settings = is_array($column['customSettings']) ? $column['customSettings'] : [];
		$this->assertKnownDeleteBehaviours($name, $settings);
		unset($settings[Column::RELATION_MULTIPLE_ITEMS]);
		if ($this->jsonType($property) === 'array') {
			$settings[Column::RELATION_MULTIPLE_ITEMS] = true;
		}
		$settings[RelationTargetService::REFERENCE] = RelationTargetService::referenceIn([RelationTargetService::REFERENCE => $property['x-tables-relation-target'] ?? null]);
		$column['customSettings'] = $settings;
		return $column;
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @throws BadRequestError when a delete behaviour is not unlink, cascade or restrict
	 */
	private function assertKnownDeleteBehaviours(string $name, array $settings): void {
		foreach ([Column::RELATION_ON_DELETE, Column::RELATION_ON_TARGET_DELETE] as $deleteSetting) {
			if (array_key_exists($deleteSetting, $settings) && !in_array($settings[$deleteSetting], Column::RELATION_DELETE_BEHAVIOURS, true)) {
				throw $this->badRequest($this->l->t('The property %1$s has an unknown %2$s, which can be %3$s.', [$name, $deleteSetting, implode(', ', Column::RELATION_DELETE_BEHAVIOURS)]));
			}
		}
	}

	/**
	 * The type and subtype a Tables export states.
	 *
	 * @param array<array-key, mixed> $property
	 * @return array{string, string}
	 * @throws BadRequestError
	 */
	private function declaredType(string $name, array $property): array {
		$type = $property['x-tables-type'];
		$subtype = $property['x-tables-subtype'] ?? '';
		if (!is_string($type) || ColumnType::tryFrom($type) === null || !is_string($subtype)) {
			throw $this->badRequest($this->l->t('The property %1$s has an unknown x-tables-type.', [$name]));
		}
		$subtypes = $type === Column::TYPE_ARRAY ? array_keys(Column::ARRAY_ELEMENT_TYPES) : (self::SUBTYPES[$type] ?? []);
		if (!in_array($subtype, $subtypes, true)) {
			throw $this->badRequest($this->l->t('The property %1$s has the subtype %2$s, which columns of type %3$s do not have.', [$name, $subtype, $type]));
		}
		return [$type, $subtype];
	}

	/**
	 * The type and subtype standard keywords describe.
	 *
	 * @param array<array-key, mixed> $property
	 * @return array{string, string}
	 * @throws BadRequestError
	 */
	private function inferredType(string $name, array $property): array {
		$type = $this->jsonType($property);
		$format = is_string($property['format'] ?? null) ? $property['format'] : null;
		if (isset($property['enum']) && in_array($type, ['string', 'integer', 'number'], true)) {
			return [Column::TYPE_SELECTION, ''];
		}
		// a reference to rows of a table or view, one or a list of them
		if (isset($property['x-tables-relation-target']) && in_array($type, ['string', 'array'], true)) {
			return [Column::TYPE_RELATION, ''];
		}
		return match ($type) {
			'string' => match ($format) {
				'date-time' => [Column::TYPE_DATETIME, ''],
				'date' => [Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE],
				'time' => [Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_TIME],
				null => [Column::TYPE_TEXT, ($property['contentMediaType'] ?? null) === 'text/html' ? 'rich' : Column::SUBTYPE_TEXT_LINE],
				default => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE],
			},
			'integer', 'number' => [Column::TYPE_NUMBER, ''],
			'boolean' => [Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK],
			'array' => $this->inferredListType($name, $property),
			'object' => throw $this->badRequest($this->l->t('The property %1$s is an object without properties, which cannot be imported.', [$name])),
			default => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE],
		};
	}

	/**
	 * A list of options is a multiple selection; a list of strings, numbers or dates is an array
	 * column of that element type.
	 *
	 * @param array<array-key, mixed> $property
	 * @return array{string, string}
	 * @throws BadRequestError for elements an array column cannot hold
	 */
	private function inferredListType(string $name, array $property): array {
		$items = $this->itemsOf($property);
		if (is_array($items['enum'] ?? null)) {
			return [Column::TYPE_SELECTION, 'multi'];
		}
		$elementType = $this->jsonType($items);
		$subtype = match ($elementType) {
			'string' => match ($items['format'] ?? null) {
				'date-time' => 'datetime',
				'date' => 'datetime-date',
				'time' => 'datetime-time',
				default => 'text-line',
			},
			'integer', 'number' => 'number',
			default => null,
		};
		if ($subtype !== null) {
			return [Column::TYPE_ARRAY, $subtype];
		}
		throw $this->badRequest(match ($elementType) {
			null => $this->l->t('The property %1$s is a list whose items have no type, which cannot be imported.', [$name]),
			'array' => $this->l->t('The property %1$s is a list of lists, which cannot be imported.', [$name]),
			'object' => $this->l->t('The property %1$s is a list of objects without properties, which cannot be imported.', [$name]),
			default => $this->l->t('The property %1$s is a list of %2$s values, which an array column cannot hold.', [$name, $elementType]),
		});
	}

	/**
	 * The format a Tables export states in x-tables-format, for an array in its items; for other
	 * schemas the format keyword of a text line or of the elements of a list of strings. A format that is not installed leaves the column
	 * broken.
	 *
	 * @param array<array-key, mixed> $property
	 * @throws BadRequestError
	 */
	private function formatOf(string $name, array $property, string $type, string $subtype, bool $isDeclared): ?string {
		$isTextLine = $type === Column::TYPE_TEXT || ($type === Column::TYPE_ARRAY && $subtype === 'text-line');
		$format = $isDeclared
			? ($property['x-tables-format'] ?? null)
			: ($isTextLine ? ($property['format'] ?? null) : null);
		if ($format === null || $format === '') {
			return null;
		}
		if (!is_string($format)) {
			throw $this->badRequest($this->l->t('The property %1$s has an invalid x-tables-format.', [$name]));
		}
		if (!Column::acceptsFormat($type, $subtype)) {
			throw $this->badRequest($this->l->t('The property %1$s has a format, which only text line and plain number columns and arrays of them can have.', [$name]));
		}
		return $format;
	}

	/**
	 * The JSON type of a property, ignoring null in a list such as ["string", "null"].
	 *
	 * @param array<array-key, mixed> $property
	 */
	private function jsonType(array $property): ?string {
		$type = $property['type'] ?? null;
		if (is_array($type)) {
			$type = array_values(array_filter($type, static fn (mixed $item): bool => $item !== 'null'))[0] ?? null;
		}
		return is_string($type) ? $type : null;
	}

	/**
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function textDetails(array $column, array $property): array {
		if (is_int($property['maxLength'] ?? null)) {
			$column['textMaxLength'] = $property['maxLength'];
		}
		if (is_string($property['default'] ?? null)) {
			$column['textDefault'] = $property['default'];
		}
		$column['textUnique'] = ($property['x-tables-unique'] ?? false) === true;
		if ($column['subtype'] === Column::SUBTYPE_TEXT_LINK) {
			$providers = $property['x-tables-link-providers'] ?? null;
			$column['textAllowedPattern'] = is_array($providers) ? implode(',', array_filter($providers, is_string(...))) : null;
			return $column;
		}
		$pattern = $property['x-tables-allowed-pattern'] ?? $property['pattern'] ?? null;
		if (is_string($pattern)) {
			$column['textAllowedPattern'] = $pattern;
		}
		return $column;
	}

	/**
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function numberDetails(array $column, array $property): array {
		$decimals = $property['x-tables-decimals'] ?? null;
		$column['numberDecimals'] = is_int($decimals) ? $decimals : ($this->jsonType($property) === 'integer' ? 0 : self::DEFAULT_NUMBER_DECIMALS);
		// stars and progress have their own fixed range
		if ($column['subtype'] === '') {
			$column['numberMin'] = self::numberOrNull($property['minimum'] ?? null);
			$column['numberMax'] = self::numberOrNull($property['maximum'] ?? null);
		}
		$column['numberDefault'] = self::numberOrNull($property['default'] ?? null);
		$column['numberPrefix'] = is_string($property['x-tables-prefix'] ?? null) ? $property['x-tables-prefix'] : '';
		$column['numberSuffix'] = is_string($property['x-tables-suffix'] ?? null) ? $property['x-tables-suffix'] : '';
		return $column;
	}

	/**
	 * Option ids and labels come from x-tables-options; otherwise every enum value becomes an
	 * option with that value as its label.
	 *
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function selectionDetails(array $column, array $property): array {
		$default = $property['default'] ?? null;
		if ($column['subtype'] === Column::SUBTYPE_SELECTION_CHECK) {
			$column['selectionOptions'] = null;
			$column['selectionDefault'] = is_bool($default) ? ($default ? 'true' : 'false') : null;
			return $column;
		}

		$options = $this->options($property);
		$column['selectionOptions'] = $options;
		$idOf = static function (mixed $value) use ($options, $property): ?int {
			if (isset($property['x-tables-options'])) {
				return is_int($value) ? $value : null;
			}
			foreach ($options as $option) {
				if ($option['label'] === (string)$value) {
					return $option['id'];
				}
			}
			return null;
		};
		if ($column['subtype'] === 'multi') {
			$ids = is_array($default) ? array_values(array_filter(array_map($idOf, $default), is_int(...))) : [];
			$column['selectionDefault'] = $ids === [] ? null : json_encode($ids);
		} else {
			$id = $default === null ? null : $idOf($default);
			$column['selectionDefault'] = $id === null ? null : (string)$id;
		}
		return $column;
	}

	/**
	 * @param array<array-key, mixed> $property
	 * @return list<array{id: int, label: string}>
	 */
	private function options(array $property): array {
		if (is_array($property['x-tables-options'] ?? null)) {
			$options = [];
			foreach ($property['x-tables-options'] as $option) {
				if (is_array($option) && is_int($option['id'] ?? null) && is_scalar($option['label'] ?? null)) {
					$options[] = ['id' => $option['id'], 'label' => (string)$option['label']];
				}
			}
			return $options;
		}
		$values = $property['enum'] ?? $property['items']['enum'] ?? [];
		$options = [];
		foreach (is_array($values) ? array_values($values) : [] as $index => $value) {
			if (is_scalar($value)) {
				$options[] = ['id' => $index + 1, 'label' => (string)$value];
			}
		}
		return $options;
	}

	/**
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function datetimeDetails(array $column, array $property): array {
		$default = $property['x-tables-default'] ?? null;
		$column['datetimeDefault'] = is_string($default) ? $default : '';
		return $column;
	}

	/**
	 * @param array<string, mixed> $column
	 * @param array<array-key, mixed> $property
	 * @return array<string, mixed>
	 */
	private function usergroupDetails(array $column, array $property): array {
		$settings = is_array($property['x-tables-usergroup'] ?? null) ? $property['x-tables-usergroup'] : [];
		$column['usergroupMultipleItems'] = ($settings['multipleItems'] ?? false) === true;
		$column['usergroupSelectUsers'] = ($settings['selectUsers'] ?? true) === true;
		$column['usergroupSelectGroups'] = ($settings['selectGroups'] ?? false) === true;
		$column['usergroupSelectTeams'] = ($settings['selectTeams'] ?? false) === true;
		$column['showUserStatus'] = ($settings['showUserStatus'] ?? false) === true;
		$column['usergroupDefault'] = is_array($settings['default'] ?? null) ? array_values($settings['default']) : [];
		return $column;
	}

	/**
	 * The definition the schema carries for the format a column names, checked as a pack format is.
	 *
	 * @param array<array-key, mixed> $property
	 * @param array<string, mixed> $column
	 * @throws BadRequestError
	 */
	private function formatDefinition(string $name, array $property, array $column): ?PackFormat {
		$definition = $property['x-tables-format-definition'] ?? null;
		if (!is_array($definition)) {
			return null;
		}
		$formatName = $column['format'];
		if (!is_string($formatName) || ($definition['technicalName'] ?? null) !== $formatName) {
			throw $this->badRequest($this->l->t('The format definition of the property %1$s is not for its format.', [$name]));
		}
		$rule = $definition['rule'] ?? null;
		if (!is_array($rule)) {
			throw $this->badRequest($this->l->t('The format %1$s needs a rule.', [$formatName]));
		}
		/** @var array<string, mixed> $rule */
		return $this->formatReader->readFormat($formatName, $definition, $rule);
	}

	/**
	 * The property name as technical name when it is one, otherwise in snake case, so a schema
	 * from another tool keeps its names readable.
	 *
	 * @param list<string> $taken
	 */
	private function uniqueTechnicalName(string $name, array $taken): string {
		$technicalName = $name;
		if (preg_match(self::TECHNICAL_NAME_PATTERN, $technicalName) !== 1) {
			$technicalName = strtolower((string)preg_replace(['/([a-z0-9])([A-Z])/', '/[^A-Za-z0-9]+/'], ['$1_$2', '_'], $name));
			$technicalName = trim($technicalName, '_');
			if (preg_match('/^[a-z]/', $technicalName) !== 1) {
				$technicalName = 'column_' . $technicalName;
			}
		}
		$unique = $technicalName;
		for ($i = 2; in_array($unique, $taken, true); $i++) {
			$unique = $technicalName . '_' . $i;
		}
		return $unique;
	}

	private static function numberOrNull(mixed $value): ?float {
		return is_int($value) || is_float($value) ? (float)$value : null;
	}

	/**
	 * A column as ColumnService::importColumn() takes it, before the property fills it in.
	 *
	 * @return array<string, mixed>
	 */
	private static function emptyColumn(): array {
		return [
			'uuid' => null,
			'title' => '',
			'technicalName' => null,
			'type' => Column::TYPE_TEXT,
			'subtype' => Column::SUBTYPE_TEXT_LINE,
			'format' => null,
			'mandatory' => false,
			'description' => '',
			'numberDefault' => null,
			'numberMin' => null,
			'numberMax' => null,
			'numberDecimals' => null,
			'numberPrefix' => '',
			'numberSuffix' => '',
			'textDefault' => null,
			'textAllowedPattern' => null,
			'textMaxLength' => null,
			'textUnique' => false,
			'selectionOptions' => [],
			'selectionDefault' => null,
			'datetimeDefault' => '',
			'usergroupDefault' => [],
			'usergroupMultipleItems' => false,
			'usergroupSelectUsers' => false,
			'usergroupSelectGroups' => false,
			'usergroupSelectTeams' => false,
			'showUserStatus' => false,
			'customSettings' => [],
		];
	}

	private function badRequest(string $translatedMessage): BadRequestError {
		return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
	}
}
