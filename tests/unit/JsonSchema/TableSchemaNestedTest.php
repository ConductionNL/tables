<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\FormatService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Nested objects and lists of objects are relations to child tables, and lists of strings,
 * numbers and dates are array columns, also in schemas from other tools.
 */
class TableSchemaNestedTest extends TestCase {
	private TableSchemaParser $parser;
	private TableSchemaExporter $exporter;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->parser = new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n);
		$this->exporter = new TableSchemaExporter($this->createMock(FormatService::class));
	}

	/**
	 * @param array<string, mixed> $properties
	 * @return array<string, mixed>
	 */
	private static function schema(array $properties, array $extra = []): array {
		return ['title' => 'Customers', 'type' => 'object', 'properties' => $properties, ...$extra];
	}

	public function testANestedObjectIsARelationToOneRowOfAChildTable(): void {
		$parsed = $this->parser->parse(self::schema([
			'name' => ['type' => 'string'],
			'address' => ['type' => 'object', 'title' => 'Address', 'properties' => [
				'street' => ['type' => 'string', 'maxLength' => 100],
				'number' => ['type' => 'integer'],
			], 'required' => ['street']],
		]));

		$this->assertSame([Column::TYPE_RELATION, ''], [$parsed->columns[1]['type'], $parsed->columns[1]['subtype']]);
		// a new relation to a child table cascades, which the import sets; an existing one keeps what it has
		$this->assertSame([Column::RELATION_CHILD_TABLE => true], $parsed->columns[1]['customSettings']);
		$child = $parsed->children['address'];
		$this->assertSame('Address', $child->title);
		$this->assertSame(['street', 'number'], array_column($child->columns, 'technicalName'));
		$this->assertSame([true, false], array_column($child->columns, 'mandatory'));
		$this->assertSame(100, $child->columns[0]['textMaxLength']);
		$this->assertSame('street', $child->labelColumn, 'a child table of another tool shows its first text line');
	}

	public function testAListOfObjectsIsARelationToSeveralRowsOfAChildTable(): void {
		$parsed = $this->parser->parse(self::schema([
			'order_lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['quantity' => ['type' => 'integer']]]],
		]));

		$this->assertTrue($parsed->columns[0]['customSettings'][Column::RELATION_MULTIPLE_ITEMS]);
		$this->assertSame('Customers order_lines', $parsed->children['order_lines']->title, 'without a title the child table is named after its parent and the property');
		$this->assertNull($parsed->children['order_lines']->labelColumn);
	}

	public function testTheDeleteBehaviourOfTheSchemaWinsOverCascade(): void {
		$parsed = $this->parser->parse(self::schema([
			'address' => ['type' => 'object', 'properties' => ['street' => ['type' => 'string']], 'x-tables-custom-settings' => [Column::RELATION_ON_DELETE => Column::RELATION_DELETE_UNLINK]],
		]));

		$this->assertSame(Column::RELATION_DELETE_UNLINK, $parsed->columns[0]['customSettings'][Column::RELATION_ON_DELETE]);
	}

	public function testNestedObjectsNestAtMostFiveLevelsDeep(): void {
		$object = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
		for ($level = 1; $level < TableSchemaParser::MAX_NESTING_DEPTH; $level++) {
			$object = ['type' => 'object', 'properties' => ['inner' => $object]];
		}
		$parsed = $this->parser->parse(self::schema(['outer' => $object]));
		$this->assertArrayHasKey('inner', $parsed->children['outer']->children);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property outer.inner.inner.inner.inner.inner nests objects more than 5 levels deep');

		$this->parser->parse(self::schema(['outer' => ['type' => 'object', 'properties' => ['inner' => $object]]]));
	}

	public function testListsOfStringsNumbersAndDatesAreArrayColumns(): void {
		$parsed = $this->parser->parse(self::schema([
			'tags' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 20], 'maxItems' => 5],
			'emails' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'email']],
			'scores' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
			'weights' => ['type' => 'array', 'items' => ['type' => 'number']],
			'days' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
			'moments' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
		]));

		$columns = array_column($parsed->columns, null, 'technicalName');
		$this->assertSame(['text-line', 'text-line', 'number', 'number', 'datetime-date', 'datetime'], array_column($parsed->columns, 'subtype'));
		$this->assertSame([Column::TYPE_ARRAY], array_values(array_unique(array_column($parsed->columns, 'type'))));
		$this->assertSame([Column::ARRAY_MAX_ITEMS => 5], $columns['tags']['customSettings']);
		$this->assertSame(20, $columns['tags']['textMaxLength']);
		$this->assertSame('email', $columns['emails']['format']);
		$this->assertSame([0, 0.0], [$columns['scores']['numberDecimals'], $columns['scores']['numberMin']]);
		$this->assertSame(2, $columns['weights']['numberDecimals']);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function refusedLists(): array {
		return [
			'booleans' => [['type' => 'array', 'items' => ['type' => 'boolean']], 'The property codes is a list of boolean values, which an array column cannot hold.'],
			'lists' => [['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]], 'The property codes is a list of lists, which cannot be imported.'],
			'no item type' => [['type' => 'array'], 'The property codes is a list whose items have no type, which cannot be imported.'],
			'too many items' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5000], 'The property codes can hold from 1 to 1000 elements.'],
		];
	}

	/**
	 * @dataProvider refusedLists
	 * @param array<string, mixed> $property
	 */
	public function testAListAnArrayColumnCannotHoldIsRefused(array $property, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->parser->parse(self::schema(['codes' => $property]));
	}

	public function testANestedPropertyIsNamedByItsPath(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property address.flags is a list of boolean values');

		$this->parser->parse(self::schema(['address' => ['type' => 'object', 'properties' => ['flags' => ['type' => 'array', 'items' => ['type' => 'boolean']]]]]));
	}

	public function testReferencesWithinTheSchemaAreFollowed(): void {
		$parsed = $this->parser->parse(self::schema([
			'home' => ['$ref' => '#/$defs/Address', 'title' => 'Home address'],
			'offices' => ['type' => 'array', 'items' => ['$ref' => '#/$defs/Address']],
			'code' => ['$ref' => '#/definitions/Code'],
		], [
			'$defs' => ['Address' => ['type' => 'object', 'title' => 'Address', 'properties' => ['street' => ['type' => 'string']]]],
			'definitions' => ['Code' => ['type' => 'integer']],
		]));

		$this->assertSame('Home address', $parsed->columns[0]['title'], 'keywords next to a reference win');
		$this->assertSame('Home address', $parsed->children['home']->title);
		$this->assertSame('Address', $parsed->children['offices']->title);
		$this->assertSame(['street'], array_column($parsed->children['offices']->columns, 'technicalName'));
		$this->assertSame(Column::TYPE_NUMBER, $parsed->columns[2]['type']);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function refusedReferences(): array {
		return [
			'a cycle' => [['$ref' => '#/$defs/Person'], 'The property person.manager refers to #/$defs/Person, which holds the property itself, so it cannot be imported.'],
			'the schema itself' => [['$ref' => '#'], 'The property person refers to #, which holds the property itself'],
			'another document' => [['$ref' => 'https://example.org/person.json'], 'The property person refers to another schema, which cannot be imported'],
			'nothing' => [['$ref' => '#/$defs/Nobody'], 'The property person refers to #/$defs/Nobody, which the schema does not have.'],
		];
	}

	/**
	 * @dataProvider refusedReferences
	 * @param array<string, mixed> $property
	 */
	public function testAReferenceThatCannotBeFollowedIsRefused(array $property, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->parser->parse(self::schema(['person' => $property], ['$defs' => [
			'Person' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'manager' => ['$ref' => '#/$defs/Person']]],
		]]));
	}

	public function testTheFormatDefinitionsOfChildTablesAreRead(): void {
		$definition = ['technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234', 'rule' => ['match' => [['var' => 'value'], '^[0-9]+$']]];

		$parsed = $this->parser->parse(self::schema([
			'address' => ['type' => 'object', 'properties' => [
				'code' => ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => $definition],
			]],
		]));

		$this->assertSame(['xx.code'], array_keys($parsed->formatDefinitions));
		$this->assertSame('xx.code', $parsed->children['address']->columns[0]['format']);
	}

	public function testALinkAndAUsergroupAreNoChildTables(): void {
		$parsed = $this->parser->parse(self::schema([
			'site' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string']], 'x-tables-type' => 'text', 'x-tables-subtype' => 'link'],
			'owner' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']]], 'x-tables-type' => 'usergroup'],
		]));

		$this->assertSame([Column::TYPE_TEXT, Column::TYPE_USERGROUP], array_column($parsed->columns, 'type'));
		$this->assertSame([], $parsed->children);
	}

	private function table(int $id, string $title): Table {
		$table = new Table();
		$table->setId($id);
		$table->setUuid(sprintf('0192a6e4-0000-7000-8000-%012d', $id));
		$table->setTitle($title);
		$table->setDescription('');
		return $table;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function column(int $id, string $technicalName, string $type, array $settings = [], string $subtype = ''): Column {
		$column = new Column();
		$column->setId($id);
		$column->setUuid(sprintf('0192a6e4-0000-7000-8000-%012d', $id));
		$column->setTechnicalName($technicalName);
		$column->setTitle(ucfirst($technicalName));
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setMandatory(false);
		$column->setDescription('');
		$column->setCustomSettings(json_encode($settings));
		return $column;
	}

	public function testAChildTableExportsAsTheObjectOrListItHolds(): void {
		$addresses = $this->table(2, 'Addresses');
		$street = $this->column(11, 'street', Column::TYPE_TEXT, subtype: Column::SUBTYPE_TEXT_LINE);
		$street->setMandatory(true);
		$childSchema = $this->exporter->objectSchema([$street]);
		$childSettings = [Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => 2, Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_CHILD_TABLE => true];
		$address = $this->column(1, 'address', Column::TYPE_RELATION, $childSettings);
		$offices = $this->column(2, 'offices', Column::TYPE_RELATION, [...$childSettings, Column::RELATION_MULTIPLE_ITEMS => true]);
		$contact = $this->column(3, 'contact', Column::TYPE_RELATION, [Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => 9]);
		$child = ['table' => $addresses, 'schema' => $childSchema, 'labelColumn' => 'street'];

		$schema = json_decode(json_encode($this->exporter->export(
			$this->table(1, 'Customers'),
			[$address, $offices, $contact],
			SchemaFixtures::SCHEMA_URL,
			[3 => ['type' => 'table', 'uuid' => '0192a6e4-0000-7000-8000-000000000009']],
			[1 => $child, 2 => $child],
		)), true);
		$properties = $schema['properties'];

		$this->assertSame(['object', 'null'], $properties['address']['type'], 'not mandatory');
		$this->assertSame(['street'], $properties['address']['required']);
		$this->assertSame(['uuid' => '0192a6e4-0000-7000-8000-000000000002', 'title' => 'Addresses', 'labelColumn' => 'street'], $properties['address']['x-tables-child-table']);
		$this->assertArrayNotHasKey('x-tables-relation-target', $properties['address']);
		$this->assertSame([Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_CHILD_TABLE => true, Column::RELATION_ON_TARGET_DELETE => 'unlink'], $properties['address']['x-tables-custom-settings']);
		$this->assertSame([['array', 'null'], 'object'], [$properties['offices']['type'], $properties['offices']['items']['type']]);
		$this->assertSame(['type' => ['string', 'null'], 'format' => 'uuid'], [
			'type' => $properties['contact']['type'], 'format' => $properties['contact']['format'],
		], 'a relation that holds no child table is a reference');
		$this->assertSame('0192a6e4-0000-7000-8000-000000000009', $properties['contact']['x-tables-relation-target']['uuid']);

		$parsed = $this->parser->parse($schema);
		$this->assertSame(['address', 'offices'], array_keys($parsed->children));
		$this->assertSame('Addresses', $parsed->children['address']->title);
		$this->assertSame('0192a6e4-0000-7000-8000-000000000002', $parsed->children['address']->uuid);
		$this->assertSame('street', $parsed->children['offices']->labelColumn);
		$this->assertTrue($parsed->columns[1]['customSettings'][Column::RELATION_MULTIPLE_ITEMS]);
		$this->assertNotNull($parsed->columns[2]['customSettings']['relationTarget']);
	}

	public function testASchemaDescribesAtMostTheLimitOfChildTables(): void {
		$properties = [];
		for ($i = 0; $i < TableSchemaParser::MAX_CHILD_TABLES; $i++) {
			$properties['p' . $i] = ['$ref' => '#/$defs/Address'];
		}
		$defs = ['Address' => ['type' => 'object', 'properties' => ['street' => ['type' => 'string']]]];
		$this->assertCount(TableSchemaParser::MAX_CHILD_TABLES, $this->parser->parse(self::schema($properties, ['$defs' => $defs]))->children);

		$defs['Address']['properties']['owner'] = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The schema has more than 50 nested objects and lists of objects, each a child table; the property p25 is one too many.');

		$this->parser->parse(self::schema($properties, ['$defs' => $defs]));
	}

	public function testASchemaDescribesAtMostTheLimitOfColumns(): void {
		$fields = [];
		for ($i = 0; $i < 100; $i++) {
			$fields['f' . $i] = ['type' => 'string'];
		}
		$defs = ['Wide' => ['type' => 'object', 'properties' => $fields]];
		$properties = ['name' => ['type' => 'string']];
		for ($i = 0; $i < 9; $i++) {
			$properties['w' . $i] = ['$ref' => '#/$defs/Wide'];
		}
		$this->assertCount(9, $this->parser->parse(self::schema($properties, ['$defs' => $defs]))->children, '1000 columns can be imported');

		$properties['w9'] = ['$ref' => '#/$defs/Wide'];
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The schema has more than 1000 columns, counting those of child tables; the property w9.f89 is one too many.');

		$this->parser->parse(self::schema($properties, ['$defs' => $defs]));
	}

	public function testAChildTableTitleOfMoreThan200BytesIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property address gives its table a title of more than 200 bytes, which cannot be imported.');

		$this->parser->parse(self::schema([
			'address' => ['type' => 'object', 'title' => str_repeat('a', 201), 'properties' => ['street' => ['type' => 'string']]],
		]));
	}

	public function testATitleFromTheParentTableIsShortenedToFit(): void {
		$name = str_repeat('é', 120);
		$parsed = $this->parser->parse(self::schema([
			$name => ['type' => 'object', 'properties' => ['street' => ['type' => 'string']]],
		]));

		$title = array_values($parsed->children)[0]->title;
		$this->assertLessThanOrEqual(200, strlen($title));
		$this->assertStringStartsWith('Customers éé', $title);
		$this->assertTrue(mb_check_encoding($title, 'UTF-8'));
		$this->assertFalse(array_values($parsed->children)[0]->hasTitle);
	}

	public function testAChildTableTitleOfOnlyWhiteSpaceIsNoTitle(): void {
		$parsed = $this->parser->parse(self::schema([
			'address' => ['type' => 'object', 'title' => " \u{a0}", 'properties' => ['street' => ['type' => 'string']]],
		]));

		$this->assertSame('Customers address', $parsed->children['address']->title);
		$this->assertFalse($parsed->children['address']->hasTitle);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function combinedNestedObjects(): array {
		$object = ['type' => 'object', 'properties' => ['street' => ['type' => 'string']]];
		return [
			'an object with allOf' => [[...$object, 'allOf' => [['required' => ['street']]]], 'The property address uses allOf, which cannot be imported.'],
			'an object with oneOf' => [[...$object, 'oneOf' => [['required' => ['street']]]], 'The property address uses oneOf, which cannot be imported.'],
			'a list of objects with anyOf' => [['type' => 'array', 'items' => [...$object, 'anyOf' => [['required' => ['street']]]]], 'The property address uses anyOf, which cannot be imported.'],
			'a reference to an object with allOf' => [['$ref' => '#/$defs/Address'], 'The property address uses allOf, which cannot be imported.'],
		];
	}

	/**
	 * @dataProvider combinedNestedObjects
	 * @param array<string, mixed> $property
	 */
	public function testANestedObjectThatCombinesSchemasIsRefusedLikeAProperty(array $property, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->parser->parse(self::schema(['address' => $property], ['$defs' => [
			'Address' => ['type' => 'object', 'properties' => ['street' => ['type' => 'string']], 'allOf' => [['required' => ['street']]]],
		]]));
	}

	public function testAReferenceIsFollowedBeforeTheUnsupportedKeywordsAreRefused(): void {
		$parsed = $this->parser->parse(self::schema(['street' => ['$ref' => '#/$defs/Street']], ['$defs' => ['Street' => ['type' => 'string', 'maxLength' => 80]]]));

		$this->assertSame([Column::TYPE_TEXT, 80], [$parsed->columns[0]['type'], $parsed->columns[0]['textMaxLength']]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function codeProperty(string $pattern): array {
		return ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => [
			'technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234', 'rule' => ['match' => [['var' => 'value'], $pattern]],
		]];
	}

	public function testAFormatDefinedDifferentlyInAChildTableIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property address.code defines the format xx.code differently than another property.');

		$this->parser->parse(self::schema([
			'code' => self::codeProperty('^[0-9]+$'),
			'address' => ['type' => 'object', 'properties' => ['code' => self::codeProperty('^[0-9]{4}$')]],
		]));
	}

	public function testAFormatDefinedTheSameInAChildTableIsOneDefinition(): void {
		$parsed = $this->parser->parse(self::schema([
			'code' => self::codeProperty('^[0-9]+$'),
			'address' => ['type' => 'object', 'properties' => ['code' => self::codeProperty('^[0-9]+$')]],
		]));

		$this->assertSame(['xx.code'], array_keys($parsed->formatDefinitions));
	}

	public function testAPropertyOfAChildTableMayBeNullLikeAnyOther(): void {
		$parsed = $this->parser->parse(self::schema([
			'address' => ['type' => ['object', 'null'], 'properties' => ['number' => ['type' => ['integer', 'null']]]],
		]));

		$this->assertSame([Column::TYPE_NUMBER, false], [$parsed->children['address']->columns[0]['type'], $parsed->children['address']->columns[0]['mandatory']]);
	}
}
