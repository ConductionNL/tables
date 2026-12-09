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
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\FormatService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * What a delete does to the rows a relation links travels in x-tables-custom-settings, also when
 * it unlinks, imports back as it was, and is unlink for a new column from a schema exported
 * before relations had it.
 */
class TableSchemaRelationDeleteBehaviourTest extends TestCase {
	private const EXPORT_FILE = __DIR__ . '/../../formats/table-schema-export.json';
	private const TARGET = [
		'type' => 'table',
		'uuid' => '0192a6e4-0000-7000-8000-000000000003',
		'labelColumn' => ['uuid' => '0192a6e4-0000-7000-8000-000000000012', 'technicalName' => 'full_name'],
	];
	private const BEHAVIOURS = [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict'];

	private TableSchemaExporter $exporter;
	private TableSchemaParser $parser;

	protected function setUp(): void {
		$this->exporter = new TableSchemaExporter($this->createMock(FormatService::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->parser = new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n);
	}

	public function testTheDeleteBehavioursAreExportedInTheCustomSettings(): void {
		$owner = $this->export($this->relation(1, 'owner', self::BEHAVIOURS))['owner'];

		$this->assertSame(self::BEHAVIOURS, $owner['x-tables-custom-settings']);
		$this->assertSame(self::TARGET, $owner['x-tables-relation-target']);
	}

	public function testARelationThatUnlinksStatesItInTheExport(): void {
		$reviewer = $this->export($this->relation(3, 'reviewer', []))['reviewer'];

		$this->assertSame([Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink'], $reviewer['x-tables-custom-settings']);
	}

	public function testAnExportImportsBackWithItsDeleteBehaviours(): void {
		$properties = $this->export(
			$this->relation(1, 'owner', self::BEHAVIOURS),
			$this->relation(2, 'parents', [Column::RELATION_MULTIPLE_ITEMS => true, Column::RELATION_ON_DELETE => 'restrict', Column::RELATION_ON_TARGET_DELETE => 'cascade']),
			$this->relation(3, 'reviewer', []),
		);

		$parsed = $this->parser->parse(['type' => 'object', 'properties' => $properties]);

		$columns = array_column($parsed->columns, null, 'technicalName');
		$this->assertSame(self::BEHAVIOURS + ['relationTarget' => self::TARGET], $columns['owner']['customSettings']);
		$this->assertSame(
			[Column::RELATION_ON_DELETE => 'restrict', Column::RELATION_ON_TARGET_DELETE => 'cascade', Column::RELATION_MULTIPLE_ITEMS => true, 'relationTarget' => self::TARGET],
			$columns['parents']['customSettings'],
		);
		$this->assertSame([Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationTarget' => self::TARGET], $columns['reviewer']['customSettings']);
	}

	public function testANewColumnFromAnExportFromBeforeTheDeleteBehavioursUnlinks(): void {
		$schema = json_decode((string)file_get_contents(self::EXPORT_FILE), true, flags: JSON_THROW_ON_ERROR);
		unset($schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_DELETE], $schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_TARGET_DELETE]);
		$parsed = $this->parser->parse($schema);

		$contact = new Column();
		$contact->setType(Column::TYPE_RELATION);
		$contact->setCustomSettings(json_encode(array_column($parsed->columns, null, 'technicalName')['contact']['customSettings']));
		$this->assertSame(Column::RELATION_DELETE_UNLINK, $contact->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_UNLINK, $contact->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testAnUnknownDeleteBehaviourIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property owner has an unknown relationOnTargetDelete, which can be unlink, cascade, restrict.');

		$this->parser->parse(['type' => 'object', 'properties' => [
			'owner' => ['type' => 'string', 'format' => 'uuid', 'x-tables-type' => 'relation', 'x-tables-custom-settings' => [Column::RELATION_ON_TARGET_DELETE => 'trash']],
		]]);
	}

	private function relation(int $id, string $technicalName, array $settings): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle(ucfirst($technicalName));
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode(['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice'] + $settings));
		return $column;
	}

	/**
	 * @return array<string, array<string, mixed>> the exported properties, by name
	 */
	private function export(Column ...$columns): array {
		$targets = [];
		foreach ($columns as $column) {
			$targets[$column->getId()] = self::TARGET;
		}
		$schema = $this->exporter->export(SchemaFixtures::table(), $columns, SchemaFixtures::SCHEMA_URL, $targets);
		return json_decode(json_encode($schema['properties']), true);
	}
}
