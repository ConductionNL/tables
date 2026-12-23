<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\RelationTargetService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

class TableSchemaParserTest extends TestCase {
	private const EXPORT_FILE = __DIR__ . '/../../formats/table-schema-export.json';

	private TableSchemaParser $parser;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$reader = new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n);
		$this->parser = new TableSchemaParser($reader, $l10n);
	}

	public function testAnExportImportsBackAsTheSameColumns(): void {
		$parsed = $this->parser->parse(json_decode((string)file_get_contents(self::EXPORT_FILE), true, flags: JSON_THROW_ON_ERROR));

		$this->assertNotContains('@self', array_column($parsed->columns, 'technicalName'), 'the row metadata is no column');
		$this->assertCount(count(SchemaFixtures::columns()), $parsed->columns);

		$this->assertSame('Customers', $parsed->title);
		$this->assertSame('0192a6e4-0000-7000-8000-000000000007', $parsed->uuid);
		$this->assertSame('🏢', $parsed->emoji);
		$imported = array_column($parsed->columns, null, 'technicalName');
		foreach (SchemaFixtures::columns() as $original) {
			$column = $imported[$original->getTechnicalName()];
			$expected = self::importedShapeOf($original);
			if ($original->getType() === Column::TYPE_RELATION) {
				$expected['customSettings']['relationTarget'] = SchemaFixtures::relationTargets()[$original->getId()];
			}
			$actual = array_intersect_key($column, $expected);
			ksort($expected);
			ksort($actual);
			$this->assertSame($expected, $actual, $original->getTechnicalName());
		}

		$this->assertSame(100, $imported['name']['textMaxLength']);
		$this->assertSame('Full name', $imported['name']['description']);
		$this->assertSame('url,files', $imported['website']['textAllowedPattern']);
		$this->assertSame('^[1-4]', $imported['postcode']['textAllowedPattern']);
		$this->assertTrue($imported['email']['textUnique']);
		$this->assertSame([2, '€', 0.0], [$imported['revenue']['numberDecimals'], $imported['revenue']['numberPrefix'], $imported['revenue']['numberMin']]);
		$this->assertSame([0, 1.0], [$imported['employees']['numberDecimals'], $imported['employees']['numberDefault']]);
		$this->assertNull($imported['rating']['numberMax'], 'stars keep their own range');
		$this->assertSame([['id' => 1, 'label' => 'Lead'], ['id' => 2, 'label' => 'Customer']], $imported['status']['selectionOptions']);
		$this->assertSame('1', $imported['status']['selectionDefault']);
		$this->assertSame('[2]', $imported['sectors']['selectionDefault']);
		$this->assertSame('true', $imported['active']['selectionDefault']);
		$this->assertSame('today', $imported['since']['datetimeDefault']);
		$this->assertSame([false, true, true], [$imported['owner']['usergroupMultipleItems'], $imported['owner']['usergroupSelectUsers'], $imported['owner']['showUserStatus']]);
	}

	public function testARelationNeverTakesTheIdsOfAnotherInstance(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'contact' => [
				'type' => 'string',
				'x-tables-type' => 'relation',
				'x-tables-custom-settings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'bob', 'width' => 200],
			],
		]]);

		$this->assertSame(['width' => 200], $parsed->columns[0]['customSettings'], 'no target stated, so an import keeps the one a column has');
	}

	public function testARelationTargetIsReadAsAReference(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'company' => ['type' => 'string', 'x-tables-type' => 'relation', 'x-tables-relation-target' => ['type' => 'view', 'uuid' => 'u1', 'application' => 'crm', 'labelColumn' => ['technicalName' => 'name', 'uuid' => 5]]],
		]]);

		$this->assertSame(['type' => 'view', 'uuid' => 'u1', 'labelColumn' => ['technicalName' => 'name']], $parsed->columns[0]['customSettings']['relationTarget'], 'slugs only count in pairs');
	}

	public function testAnInvalidRelationTargetIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property contact has an x-tables-relation-target that is not a reference to a table or view.');

		$this->parser->parse(['type' => 'object', 'properties' => [
			'contact' => ['type' => 'string', 'x-tables-type' => 'relation', 'x-tables-relation-target' => ['type' => 'row', 'uuid' => 'x']],
		]]);
	}

	/**
	 * What an import has to restore of a column, as ColumnService::importColumn() takes it.
	 *
	 * @return array<string, mixed>
	 */
	private static function importedShapeOf(Column $column): array {
		$customSettings = RelationTargetService::withDeleteBehaviours($column, RelationTargetService::withoutTarget($column->getCustomSettingsArray()));
		$shape = [
			'uuid' => $column->getUuid(),
			'title' => $column->getTitle(),
			'description' => (string)$column->getDescription(),
			'type' => $column->getType(),
			'subtype' => $column->getType() === Column::TYPE_TEXT && $column->getSubtype() === '' ? Column::SUBTYPE_TEXT_LINE : $column->getSubtype(),
			'format' => $column->getFormat(),
			'mandatory' => (bool)$column->getMandatory(),
			'customSettings' => $customSettings,
		];
		return $shape + match ($column->getType()) {
			Column::TYPE_TEXT => [
				'textDefault' => $column->getTextDefault(),
				'textMaxLength' => $column->getTextMaxLength(),
				'textAllowedPattern' => $column->getTextAllowedPattern(),
				'textUnique' => (bool)$column->getTextUnique(),
			],
			Column::TYPE_NUMBER => [
				'numberDecimals' => $column->getNumberDecimals() ?? 0,
				'numberDefault' => $column->getNumberDefault(),
				'numberPrefix' => (string)$column->getNumberPrefix(),
				'numberSuffix' => (string)$column->getNumberSuffix(),
			] + ($column->getSubtype() === '' ? ['numberMin' => $column->getNumberMin(), 'numberMax' => $column->getNumberMax()] : []),
			Column::TYPE_SELECTION => [
				'selectionOptions' => $column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK ? null : $column->getSelectionOptionsArray(),
				'selectionDefault' => $column->getSelectionDefault(),
			],
			Column::TYPE_DATETIME => ['datetimeDefault' => (string)$column->getDatetimeDefault()],
			Column::TYPE_USERGROUP => [
				'usergroupDefault' => $column->getUsergroupDefaultArray(),
				'usergroupMultipleItems' => (bool)$column->getUsergroupMultipleItems(),
				'usergroupSelectUsers' => (bool)$column->getUsergroupSelectUsers(),
				'usergroupSelectGroups' => (bool)$column->getUsergroupSelectGroups(),
				'usergroupSelectTeams' => (bool)$column->getUsergroupSelectTeams(),
				'showUserStatus' => (bool)$column->getShowUserStatus(),
			],
			default => [],
		};
	}

	public function testAnExportCarriesThePackFormatItUses(): void {
		$parsed = $this->parser->parse(json_decode((string)file_get_contents(self::EXPORT_FILE), true, flags: JSON_THROW_ON_ERROR));

		$this->assertSame(['nl.postcode'], array_keys($parsed->formatDefinitions));
		$definition = $parsed->formatDefinitions['nl.postcode'];
		$this->assertSame(['Postal code (NL)', '1234 AB', '1.0.0'], [$definition->label, $definition->example, $definition->version]);
	}

	public function testMapsTheStandardKeywordsOfASchemaFromAnotherTool(): void {
		$parsed = $this->parser->parse([
			'$schema' => 'http://json-schema.org/draft-07/schema#',
			'title' => 'Contacts',
			'type' => 'object',
			'required' => ['fullName'],
			'properties' => [
				'fullName' => ['type' => 'string', 'maxLength' => 80],
				'homepage' => ['type' => 'string', 'format' => 'uri'],
				'mail' => ['type' => ['string', 'null'], 'format' => 'email'],
				'host' => ['type' => 'string', 'format' => 'hostname'],
				'bio' => ['type' => 'string', 'contentMediaType' => 'text/html'],
				'age' => ['type' => 'integer', 'minimum' => 0],
				'score' => ['type' => 'number'],
				'vip' => ['type' => 'boolean', 'default' => false],
				'level' => ['type' => 'string', 'enum' => ['bronze', 'silver', 'gold'], 'default' => 'silver'],
				'tags' => ['type' => 'array', 'items' => ['enum' => ['a', 'b']]],
				'born' => ['type' => 'string', 'format' => 'date'],
				'seen' => ['type' => 'string', 'format' => 'date-time'],
			],
		]);

		$columns = array_column($parsed->columns, null, 'technicalName');
		$this->assertSame(['full_name', 'homepage', 'mail', 'host', 'bio', 'age', 'score', 'vip', 'level', 'tags', 'born', 'seen'], array_keys($columns));
		$typeOf = static fn (string $name): string => $columns[$name]['type'] . '/' . $columns[$name]['subtype'] . ($columns[$name]['format'] === null ? '' : ' ' . $columns[$name]['format']);
		$this->assertSame('text/line', $typeOf('full_name'));
		$this->assertTrue($columns['full_name']['mandatory']);
		$this->assertSame('text/line uri', $typeOf('homepage'), 'a uri is a format, not a link');
		$this->assertSame('text/line email', $typeOf('mail'));
		$this->assertSame('text/line hostname', $typeOf('host'), 'an unknown format is kept');
		$this->assertSame('text/rich', $typeOf('bio'));
		$this->assertSame(['number/', 0, 0.0], [$typeOf('age'), $columns['age']['numberDecimals'], $columns['age']['numberMin']]);
		$this->assertSame(2, $columns['score']['numberDecimals']);
		$this->assertSame(['selection/check', 'false'], [$typeOf('vip'), $columns['vip']['selectionDefault']]);
		$this->assertSame(['selection/', '2'], [$typeOf('level'), $columns['level']['selectionDefault']]);
		$this->assertSame([['id' => 1, 'label' => 'a'], ['id' => 2, 'label' => 'b']], $columns['tags']['selectionOptions']);
		$this->assertSame('selection/multi', $typeOf('tags'));
		$this->assertSame('datetime/date', $typeOf('born'));
		$this->assertSame('datetime/', $typeOf('seen'));
	}

	/**
	 * @dataProvider refusedSchemas
	 * @param array<string, mixed> $property
	 */
	public function testRefusesWhatCannotBeImportedNamingTheProperty(array $property, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->parser->parse(['type' => 'object', 'properties' => ['address' => $property]]);
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function refusedSchemas(): array {
		$definition = ['technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234'];
		return [
			'an object without properties' => [['type' => 'object'], 'The property address is an object without properties, which cannot be imported.'],
			'a list of objects without properties' => [['type' => 'array', 'items' => ['type' => 'object']], 'The property address is a list of objects without properties, which cannot be imported.'],
			'an unknown subtype of a selection' => [['x-tables-type' => 'selection', 'x-tables-subtype' => 'tree'], 'The property address has the subtype tree, which columns of type selection do not have.'],
			'an unknown subtype of a datetime' => [['x-tables-type' => 'datetime', 'x-tables-subtype' => 'week'], 'columns of type datetime do not have'],
			'an unknown subtype of a usergroup' => [['x-tables-type' => 'usergroup', 'x-tables-subtype' => 'team'], 'columns of type usergroup do not have'],
			'an unknown subtype of a text' => [['x-tables-type' => 'text', 'x-tables-subtype' => 'nl.bsn'], 'The property address has the subtype nl.bsn, which columns of type text do not have.'],
			'a format on a long text' => [['x-tables-type' => 'text', 'x-tables-subtype' => 'long', 'x-tables-format' => 'email'], 'The property address has a format, which only text line and plain number columns and arrays of them can have.'],
			'a definition with a regex JavaScript cannot run' => [
				['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => [...$definition, 'rule' => ['match' => [['var' => 'value'], '^[0-9]++$']]]],
				'The rule of the format xx.code cannot be used',
			],
			'a definition for another format' => [
				['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'yy.code', 'x-tables-format-definition' => [...$definition, 'rule' => ['match' => [['var' => 'value'], '^[0-9]+$']]]],
				'The format definition of the property address is not for its format.',
			],
			'a definition of another column type' => [
				['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => [...$definition, 'type' => 'number', 'example' => '12', 'rule' => ['>' => [['var' => 'value'], 0]]]],
				'The format definition of the property address is not for its format.',
			],
			'a definition that is no object' => [['x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => 'xx.code'], 'The property address has an invalid x-tables-format-definition.'],
			// a reference is followed, see TableSchemaNestedTest
			'a reference to nothing' => [['$ref' => '#/$defs/address'], 'The property address refers to #/$defs/address, which the schema does not have.'],
			'a choice of schemas' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']]], 'The property address uses anyOf, which cannot be imported.'],
			'a constant' => [['const' => 'home'], 'The property address uses const, which cannot be imported.'],
			'a dynamic reference' => [['$dynamicRef' => '#node'], 'The property address uses $dynamicRef, which cannot be imported.'],
			'a negation' => [['not' => ['type' => 'string']], 'The property address uses not, which cannot be imported.'],
			'a choice of types' => [['type' => ['integer', 'string']], 'The property address has a type that cannot be imported.'],
			'a null x-tables-type' => [['type' => 'string', 'x-tables-type' => null], 'The property address has an unknown x-tables-type.'],
			'a null x-tables-subtype' => [['x-tables-type' => 'text', 'x-tables-subtype' => null], 'The property address has an invalid x-tables-subtype.'],
			'an unknown type' => [['type' => 'text'], 'The property address has a type that cannot be imported.'],
			'only null' => [['type' => 'null'], 'The property address has a type that cannot be imported.'],
			'an invalid uuid' => [['x-tables-type' => 'text', 'x-tables-uuid' => 'not-a-uuid'], 'The property address has an invalid x-tables-uuid.'],
			'settings that are no object' => [['x-tables-type' => 'relation', 'x-tables-custom-settings' => 'table'], 'The property address has an invalid x-tables-custom-settings.'],
			'decimals that are no integer' => [['x-tables-type' => 'number', 'x-tables-decimals' => '2'], 'The property address has an invalid x-tables-decimals.'],
			'negative decimals' => [['x-tables-type' => 'number', 'x-tables-decimals' => -1], 'The property address has an invalid x-tables-decimals.'],
			'a prefix that is no string' => [['x-tables-type' => 'number', 'x-tables-prefix' => 5], 'The property address has an invalid x-tables-prefix.'],
			'an option without a label' => [['x-tables-type' => 'selection', 'x-tables-options' => [['id' => 1]]], 'The property address has an invalid x-tables-options.'],
			'an option id twice' => [['x-tables-type' => 'selection', 'x-tables-options' => [['id' => 1, 'label' => 'a'], ['id' => 1, 'label' => 'b']]], 'The property address has an invalid x-tables-options.'],
			'a default that is no option' => [['x-tables-type' => 'selection', 'x-tables-options' => [['id' => 1, 'label' => 'a']], 'default' => 2], 'The default of the property address is not one of its options.'],
			'a list as default of a single selection' => [['x-tables-type' => 'selection', 'x-tables-options' => [['id' => 1, 'label' => 'a']], 'default' => [1]], 'The default of the property address is not one of its options.'],
			'a default that is no enum value' => [['type' => 'string', 'enum' => ['a', 'b'], 'default' => 'c'], 'The default of the property address is not one of its options.'],
			'a single default of a multiple selection' => [['x-tables-type' => 'selection', 'x-tables-subtype' => 'multi', 'x-tables-options' => [['id' => 1, 'label' => 'a']], 'default' => 1], 'The default of the property address is not one of its options.'],
			'a usergroup default without type' => [['x-tables-type' => 'usergroup', 'x-tables-usergroup' => ['default' => [['id' => 'alice']]]], 'The property address has an invalid x-tables-usergroup.'],
			'a usergroup flag that is no boolean' => [['x-tables-type' => 'usergroup', 'x-tables-usergroup' => ['selectUsers' => 'yes']], 'The property address has an invalid x-tables-usergroup.'],
			'link providers that are no list' => [['x-tables-type' => 'text', 'x-tables-subtype' => 'link', 'x-tables-link-providers' => 'url'], 'The property address has an invalid x-tables-link-providers.'],
			'a datetime default that is no string' => [['x-tables-type' => 'datetime', 'x-tables-default' => 0], 'The property address has an invalid x-tables-default.'],
		];
	}

	public function testRefusesTwoDifferentDefinitionsOfOneFormat(): void {
		$definition = ['technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234'];
		$property = static fn (string $pattern): array => ['x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => [...$definition, 'rule' => ['match' => [['var' => 'value'], $pattern]]]];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property work defines the format xx.code differently than another property.');

		$this->parser->parse(['type' => 'object', 'properties' => ['home' => $property('^[0-9]+$'), 'work' => $property('^[0-9]{4}$')]]);
	}

	public function testRefusesDefinitionsOfOneFormatThatDifferOnlyInValueTypes(): void {
		$definition = ['technicalName' => 'xx.count', 'label' => 'Count', 'type' => 'number', 'version' => '1.0.0', 'example' => '2'];
		$property = static fn (mixed $minimum): array => ['x-tables-type' => 'number', 'x-tables-format' => 'xx.count', 'x-tables-format-definition' => [...$definition, 'rule' => ['>' => [['var' => 'value'], $minimum]]]];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property work defines the format xx.count differently than another property.');

		$this->parser->parse(['type' => 'object', 'properties' => ['home' => $property(1), 'work' => $property('1')]]);
	}

	public function testAnEnumWithNullAndNoTypeIsASelection(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => ['size' => ['enum' => ['small', 'large', null], 'default' => null]]]);

		$this->assertSame([Column::TYPE_SELECTION, ''], [$parsed->columns[0]['type'], $parsed->columns[0]['subtype']]);
		$this->assertSame([['id' => 1, 'label' => 'small'], ['id' => 2, 'label' => 'large']], $parsed->columns[0]['selectionOptions']);
	}

	public function testATextColumnWithoutSubtypeImportsAsTextLine(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => ['nickname' => ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => '']]]);

		$this->assertSame(Column::SUBTYPE_TEXT_LINE, $parsed->columns[0]['subtype']);
	}

	public function testRefusesAnInvalidTableBlock(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The schema has an invalid x-tables-table.');

		$this->parser->parse(['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'x-tables-table' => ['emoji' => 5]]);
	}

	public function testRefusesAnotherDialect(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only JSON Schema 2020-12 and draft-07 can be imported.');

		$this->parser->parse(['$schema' => 'http://json-schema.org/draft-04/schema#', 'type' => 'object', 'properties' => ['a' => ['type' => 'string']]]);
	}

	public function testKeepsAnUnknownFormatOfATextColumn(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => ['bsn' => ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'nl.bsn', 'x-tables-broken' => true]]]);

		$this->assertSame(Column::TYPE_TEXT, $parsed->columns[0]['type']);
		$this->assertSame(Column::SUBTYPE_TEXT_LINE, $parsed->columns[0]['subtype']);
		$this->assertSame('nl.bsn', $parsed->columns[0]['format']);
		$this->assertSame([], $parsed->formatDefinitions);
	}

	public function testATablesExportTakesItsFormatFromXTablesFormatOnly(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => ['homepage' => ['type' => 'string', 'format' => 'uri', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line']]]);

		$this->assertNull($parsed->columns[0]['format']);
	}
}
