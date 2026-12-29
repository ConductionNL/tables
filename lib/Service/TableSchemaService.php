<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTime;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\Table;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\SchemaImportConflictError;
use OCA\Tables\Formats\PackFormat;
use OCA\Tables\JsonSchema\ParsedTableSchema;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ValueObject\Title;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use Throwable;

/**
 * Exports tables as JSON Schema and imports JSON Schema as a new table or into an existing one.
 *
 * When an administrator imports, the format definitions a schema carries are installed as custom
 * formats when they are missing, and when one differs from an installed format, the administrator
 * chooses to keep or replace it. For anyone else nothing is installed or changed and a warning
 * says so. Core formats are never changed. Columns whose format stays missing keep it and are
 * broken. Relation targets travel as references, resolved once all columns exist; one that does
 * not resolve leaves its column without a target. Columns that an import into a table would
 * remove are removed only when the caller confirms them.
 *
 * @psalm-import-type TablesFormatPackItem from ResponseDefinitions
 * @psalm-import-type TablesFormatPackImport from ResponseDefinitions
 * @psalm-import-type TablesSchemaImport from ResponseDefinitions
 * @psalm-import-type TablesSchemaChanges from ResponseDefinitions
 * @psalm-import-type TablesRelationTarget from ResponseDefinitions
 */
class TableSchemaService {
	/** What a schema can change of a column; the type cannot change, as it decides how values are stored */
	private const COMPARED_FIELDS = [
		'title', 'description', 'subtype', 'format', 'mandatory',
		'textDefault', 'textAllowedPattern', 'textMaxLength', 'textUnique',
		'numberDefault', 'numberMin', 'numberMax', 'numberDecimals', 'numberPrefix', 'numberSuffix',
		'selectionOptions', 'selectionDefault', 'datetimeDefault',
		'usergroupDefault', 'usergroupMultipleItems', 'usergroupSelectUsers', 'usergroupSelectGroups', 'usergroupSelectTeams', 'showUserStatus',
		'customSettings',
	];

	public function __construct(
		private readonly TableService $tableService,
		private readonly ColumnService $columnService,
		private readonly ColumnMapper $columnMapper,
		private readonly FormatService $formatService,
		private readonly FormatPackService $formatPackService,
		private readonly TableSchemaExporter $exporter,
		private readonly TableSchemaParser $parser,
		private readonly IGroupManager $groupManager,
		private readonly ColumnDtoValidator $columnDtoValidator,
		private readonly FormatValueValidator $formatValueValidator,
		private readonly IDBConnection $db,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l,
		private readonly RelationTargetService $relationTargetService,
	) {
	}

	/**
	 * @return array<string, mixed>
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function export(int $tableId, string $userId): array {
		$table = $this->tableService->find($tableId, true, $userId);
		$columns = $this->columnService->findAllByTable($tableId, $userId, $table);
		return $this->exporter->export($table, $columns, $this->schemaUrl($tableId), $this->relationTargets($columns, $userId));
	}

	/**
	 * Creates a table from the schema.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param array<string, string> $resolutions keep or replace, by technical name of a format
	 * @return TablesSchemaImport
	 * @throws BadRequestError
	 * @throws FormatImportConflictError
	 * @throws InternalError
	 */
	public function importAsNewTable(array $schema, array $resolutions, string $userId): array {
		[$parsed, $columnWarnings] = $this->parse($schema);
		$this->assertUsableTitle($parsed->title);
		[$resolutions, $formatWarnings, $definitions] = $this->resolveFormats($parsed, $resolutions, $userId);
		$columns = [];
		foreach ($parsed->columns as $column) {
			$columns[] = $this->withoutUnusablePattern($column, $columnWarnings);
		}

		return $this->inTransaction(function () use ($parsed, $columns, $resolutions, $definitions, $columnWarnings, $formatWarnings, $userId): array {
			$formatResult = $this->installFormats($definitions, $resolutions, $userId);
			$table = $this->tableService->create($parsed->title, 'custom', $parsed->emoji, $parsed->description, $userId, $parsed->uuid);
			$relations = [];
			foreach ($columns as $column) {
				$relations += $this->importColumn($table, $column);
			}
			return [
				'table' => $this->tableService->find($table->getId(), false, $userId)->jsonSerialize(),
				'formats' => $formatResult,
				'brokenColumns' => $this->brokenColumns($parsed->columns, []),
				'unresolvedRelations' => $this->attachRelationTargets($relations, $userId, $this->importedTable($parsed, $table->getId())),
				'warnings' => [...$columnWarnings, ...$formatWarnings],
			];
		});
	}

	/**
	 * What importing the schema into the table would change, without changing anything.
	 *
	 * @param array<array-key, mixed> $schema
	 * @return TablesSchemaChanges
	 * @throws BadRequestError
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function previewChanges(int $tableId, array $schema, string $userId): array {
		$table = $this->tableService->find($tableId, true, $userId);
		$current = $this->columnService->findAllByTable($tableId, $userId, $table);
		[$parsed, $warnings] = $this->parse($schema, $current);
		[$title, $description] = $this->titleAndDescription($table, $schema, $parsed);
		$this->assertUsableTitle($title);
		$changes = $this->columnChanges($table, $parsed, $userId);
		$isAdmin = $this->groupManager->isAdmin($userId);
		// counting reads values in tables the caller may not see, and only an administrator's import changes formats
		$formats = $this->formatPackService->previewDefinitions($parsed->formatDefinitions, Format::SOURCE_CUSTOM, $isAdmin);
		$plan = $this->formatPlan($parsed, $formats, [], $isAdmin);

		return [
			'title' => ['from' => $table->getTitle(), 'to' => $title],
			'description' => ['from' => (string)$table->getDescription(), 'to' => $description],
			'columns' => [
				'add' => array_map(self::summary(...), $changes['add']),
				'modify' => array_map(static fn (array $change): array => ['technicalName' => $change['column']->getTechnicalName(), 'title' => $change['column']->getTitle(), 'changes' => $change['changes']], $changes['modify']),
				'remove' => array_map(static fn (Column $column): array => ['technicalName' => (string)$column->getTechnicalName(), 'title' => $column->getTitle(), 'type' => $column->getType(), 'subtype' => $column->getSubtype()], $changes['remove']),
			],
			'formats' => $formats,
			'brokenColumns' => $this->brokenColumns($parsed->columns, $plan['installed']),
			'unresolvedRelations' => $this->unresolvableRelations($parsed, [...$changes['add'], ...array_column($changes['modify'], 'to')], $userId),
			'warnings' => [...$warnings, ...$changes['warnings'], ...$plan['warnings']],
			'hasChanges' => $changes['add'] !== [] || $changes['modify'] !== [] || $changes['remove'] !== []
				|| $table->getTitle() !== $title || (string)$table->getDescription() !== $description
				// only an administrator's import installs or changes formats
				|| ($isAdmin && array_filter($formats, static fn (array $item): bool => in_array($item['status'], [FormatPackService::STATUS_NEW, FormatPackService::STATUS_REFRESH, FormatPackService::STATUS_UPDATE, FormatPackService::STATUS_CONFLICT], true)) !== []),
		];
	}

	/**
	 * Imports the schema into the table: columns it has are changed and new ones are added. Columns
	 * it does not have are removed, with their values, only when the caller lists exactly those
	 * columns in $removeColumns, as the preview showed them.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param array<string, string> $resolutions keep or replace, by technical name of a format
	 * @param list<string> $removeColumns technical names of the columns the caller agrees to remove
	 * @return TablesSchemaImport
	 * @throws BadRequestError
	 * @throws Exception
	 * @throws SchemaImportConflictError when the removals are not confirmed or formats have no resolution
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function importIntoTable(int $tableId, array $schema, array $resolutions, array $removeColumns, string $userId): array {
		$table = $this->tableService->find($tableId, true, $userId);
		[$parsed, $columnWarnings] = $this->parse($schema, $this->columnService->findAllByTable($tableId, $userId, $table));
		[$title, $description] = $this->titleAndDescription($table, $schema, $parsed);
		$this->assertUsableTitle($title);

		return $this->inTransaction(function () use ($table, $parsed, $title, $description, $resolutions, $removeColumns, $columnWarnings, $userId): array {
			$changes = $this->columnChanges($table, $parsed, $userId);
			$removal = array_map(static fn (Column $column): string => (string)$column->getTechnicalName(), $changes['remove']);
			$confirmed = array_values(array_unique(array_filter($removeColumns, is_string(...))));
			sort($confirmed);
			$expected = $removal;
			sort($expected);
			// nothing to remove needs no confirmation, whatever the caller listed
			$removalConfirmed = $expected === [] || $confirmed === $expected;
			try {
				[$resolutions, $formatWarnings, $definitions] = $this->resolveFormats($parsed, $resolutions, $userId);
			} catch (FormatImportConflictError $e) {
				throw new SchemaImportConflictError($e->conflicts, $removal, $removalConfirmed);
			}
			if (!$removalConfirmed) {
				throw new SchemaImportConflictError([], $removal, false);
			}

			$formatResult = $this->installFormats($definitions, $resolutions, $userId);
			$this->tableService->update($table->getId(), $title, $parsed->emoji ?? $table->getEmoji(), $description, null, $userId);
			$importedTable = $this->importedTable($parsed, $table->getId());
			$relations = [];
			foreach ($changes['add'] as $column) {
				$relations += $this->importColumn($table, $column);
			}
			$unresolved = [];
			foreach ($changes['modify'] as $change) {
				$to = $this->withResolvedRelationTarget($change['to'], $change['column'], $userId, $importedTable, $unresolved);
				$this->columnService->update($change['column']->getId(), $userId, ColumnDto::createFromArray($to), allowMissingFormat: true);
			}
			foreach ($changes['remove'] as $column) {
				$this->columnService->delete($column->getId(), false, $userId);
			}
			return [
				'table' => $this->tableService->find($table->getId(), false, $userId)->jsonSerialize(),
				'formats' => $formatResult,
				'brokenColumns' => $this->brokenColumns($parsed->columns, []),
				'unresolvedRelations' => [...$unresolved, ...$this->attachRelationTargets($relations, $userId, $importedTable)],
				'warnings' => [...$columnWarnings, ...$changes['warnings'], ...$formatWarnings],
			];
		});
	}

	/**
	 * The schema read as a table, with columns a table can store: a column name that is reserved or
	 * too long gets another one, a uuid that two properties carry stays with the first, and every
	 * other column has to pass the checks that creating it would.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param list<Column> $existing the columns of the table the schema is imported into, whose
	 *                               names another name must not take either
	 * @return array{0: ParsedTableSchema, 1: list<string>} the parsed schema and the warnings
	 * @throws BadRequestError naming the property
	 */
	private function parse(array $schema, array $existing = []): array {
		$parsed = $this->parser->parse($schema);
		$warnings = [];
		$taken = [
			...array_map(strval(...), array_column($parsed->columns, 'technicalName')),
			...array_map(static fn (Column $column): string => (string)$column->getTechnicalName(), $existing),
		];
		$uuids = [];
		$columns = [];
		foreach ($parsed->columns as $column) {
			$name = (string)$column['technicalName'];
			if (in_array($name, ColumnDtoValidator::RESERVED_TECHNICAL_NAMES, true) || TechnicalNameValidator::isTooLong($name)) {
				$base = rtrim(substr($name, 0, TechnicalNameValidator::MAX_LENGTH - 20), '_') . '_column';
				$unique = $base;
				for ($i = 2; in_array($unique, $taken, true); $i++) {
					$unique = $base . '_' . $i;
				}
				$taken[] = $unique;
				$column['technicalName'] = $unique;
				$warnings[] = $this->l->t('The property %1$s becomes the column %2$s, as a column cannot have that technical name.', [$name, $unique]);
			}
			if ($column['uuid'] !== null) {
				if (isset($uuids[$column['uuid']])) {
					$column['uuid'] = null;
				} else {
					$uuids[$column['uuid']] = true;
				}
			}
			try {
				$this->columnDtoValidator->validate(ColumnDto::createFromArray($column), true);
			} catch (BadRequestError $e) {
				throw $this->badRequest($this->l->t('The property %1$s cannot be imported: %2$s', [$name, $e->getMessage()]));
			}
			$columns[] = $column;
		}
		return [new ParsedTableSchema($parsed->title, $parsed->description, $parsed->emoji, $columns, $parsed->formatDefinitions, $parsed->uuid), $warnings];
	}

	/**
	 * The title and description the table gets: what the schema states, and otherwise what the
	 * table has, so a schema without them does not rename the table or clear its description.
	 *
	 * @param array<array-key, mixed> $schema
	 * @return array{0: string, 1: string}
	 */
	private function titleAndDescription(Table $table, array $schema, ParsedTableSchema $parsed): array {
		$title = is_string($schema['title'] ?? null) && $schema['title'] !== '' ? $parsed->title : $table->getTitle();
		$description = is_string($schema['description'] ?? null) ? $parsed->description : (string)$table->getDescription();
		return [$title, $description];
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertUsableTitle(string $title): void {
		try {
			new Title($title);
		} catch (\InvalidArgumentException $e) {
			throw $this->badRequest($this->l->t('The title of the schema cannot be the title of a table: %1$s', [$e->getMessage()]));
		}
	}

	/**
	 * Installs the definitions, and has the formats read again afterwards.
	 *
	 * @param array<string, PackFormat> $definitions
	 * @param array<string, string> $resolutions
	 * @return TablesFormatPackImport
	 * @throws BadRequestError
	 * @throws Exception
	 * @throws FormatImportConflictError
	 * @throws InternalError
	 */
	private function installFormats(array $definitions, array $resolutions, string $userId): array {
		$result = $this->formatPackService->importDefinitions($definitions, Format::SOURCE_CUSTOM, $resolutions, $userId);
		$this->formatService->forgetEnabledFormats();
		return $result;
	}

	/**
	 * The resolutions for the format definitions of the schema, and the definitions to install.
	 * Only administrators install formats: for anyone else a missing format stays missing and
	 * an installed one is kept. Also what the import says about the formats. Stored values are
	 * only counted for the conflicts an administrator still has to choose for.
	 *
	 * @param array<string, string> $resolutions
	 * @return array{0: array<string, string>, 1: list<string>, 2: array<string, PackFormat>} the resolutions, the warnings and the definitions to install
	 * @throws BadRequestError when a definition that would be installed is not a valid format
	 * @throws FormatImportConflictError when an administrator has not chosen for every conflict
	 * @throws InternalError
	 */
	private function resolveFormats(ParsedTableSchema $parsed, array $resolutions, string $userId): array {
		$isAdmin = $this->groupManager->isAdmin($userId);
		try {
			$items = $this->formatPackService->previewDefinitions($parsed->formatDefinitions, Format::SOURCE_CUSTOM, false);
			$plan = $this->formatPlan($parsed, $items, $resolutions, $isAdmin);
			if ($plan['unresolved'] !== []) {
				// only an administrator has unresolved formats, and sees what replacing them does
				$unresolvedNames = array_column($plan['unresolved'], 'technicalName');
				throw new FormatImportConflictError($this->formatPackService->previewDefinitions(
					array_intersect_key($parsed->formatDefinitions, array_flip($unresolvedNames)),
					Format::SOURCE_CUSTOM,
				));
			}
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		return [$plan['resolutions'], $plan['warnings'], $plan['definitions']];
	}

	/**
	 * What an import does with each format definition of the schema, for the preview and the import
	 * alike: only administrators install a missing format or change an installed one, and the
	 * definitions they install have to be valid formats.
	 *
	 * @param list<TablesFormatPackItem> $items
	 * @param array<string, string> $resolutions
	 * @return array{resolutions: array<string, string>, warnings: list<string>, definitions: array<string, PackFormat>, unresolved: list<TablesFormatPackItem>, installed: list<string>}
	 * @throws BadRequestError when a definition that would be installed is not a valid format
	 */
	private function formatPlan(ParsedTableSchema $parsed, array $items, array $resolutions, bool $isAdmin): array {
		/** @var array<string, PackFormat> $definitions */
		$definitions = $parsed->formatDefinitions;
		$warnings = [];
		$unresolved = [];
		$installed = [];
		foreach ($items as $item) {
			$technicalName = $item['technicalName'];
			if ($item['status'] === FormatPackService::STATUS_CORE) {
				$warnings[] = $this->l->t('Tables ships the format %1$s, so the definition in the schema is not used.', [$technicalName]);
			} elseif ($item['status'] === FormatPackService::STATUS_NEW) {
				if ($isAdmin) {
					$installed[] = $technicalName;
				} else {
					unset($definitions[$technicalName]);
					$warnings[] = $this->l->t('The format %1$s is not installed, so the columns with it are broken. Ask an administrator to import the schema or install the format.', [$technicalName]);
				}
			} elseif ($item['status'] === FormatPackService::STATUS_REFRESH) {
				// a newer label, example and version for the same rule: installed without a choice, as from a pack
				if ($isAdmin) {
					$installed[] = $technicalName;
				} else {
					unset($definitions[$technicalName]);
					$warnings[] = $this->l->t('The format %1$s in the schema differs from the installed one, which is used. Ask an administrator to import the changed format.', [$technicalName]);
				}
			} elseif (in_array($item['status'], [FormatPackService::STATUS_UPDATE, FormatPackService::STATUS_CONFLICT], true)) {
				if (!$isAdmin) {
					$resolutions[$technicalName] = FormatPackService::RESOLUTION_KEEP;
					$warnings[] = $this->l->t('The format %1$s in the schema differs from the installed one, which is used. Ask an administrator to import the changed format.', [$technicalName]);
				} elseif (!isset($resolutions[$technicalName])) {
					$unresolved[] = $item;
				}
			}
		}
		foreach ($items as $item) {
			$technicalName = $item['technicalName'];
			$installs = in_array($technicalName, $installed, true)
				|| ($isAdmin && ($resolutions[$technicalName] ?? null) === FormatPackService::RESOLUTION_REPLACE);
			if ($installs && isset($definitions[$technicalName])) {
				try {
					$this->formatService->assertValidDefinition($definitions[$technicalName]);
				} catch (BadRequestError $e) {
					throw $this->badRequest($this->l->t('The format %1$s in the schema cannot be installed: %2$s', [$technicalName, $e->getMessage()]));
				}
			}
		}
		return ['resolutions' => $resolutions, 'warnings' => $warnings, 'definitions' => $definitions, 'unresolved' => $unresolved, 'installed' => $installed];
	}

	/**
	 * The columns of the schema matched to the columns of the table, by uuid and else by technical
	 * name, and what would change for each.
	 *
	 * An allowed pattern that the column could not use is not imported: the column keeps the
	 * pattern it has, a new column gets none, and a warning says so.
	 *
	 * @return array{add: list<array<string, mixed>>, modify: list<array{column: Column, to: array<string, mixed>, changes: array<string, array{from: mixed, to: mixed}>}>, remove: list<Column>, warnings: list<string>}
	 * @throws BadRequestError when a column would change its type
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function columnChanges(Table $table, ParsedTableSchema $parsed, string $userId): array {
		$current = $this->columnService->findAllByTable($table->getId(), $userId, $table);
		// read the table back through the parser as a client would send it, so both sides are compared in the same shape
		$export = json_decode(json_encode($this->exporter->export($table, $current, $this->schemaUrl($table->getId()), $this->relationTargets($current, $userId)), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
		// the installed definitions are not compared here, and are not checked again either
		foreach ($export['properties'] as $name => $property) {
			unset($export['properties'][$name]['x-tables-format-definition']);
		}
		$currentParsed = $this->parser->parse($export)->columns;

		$byUuid = [];
		$byTechnicalName = [];
		foreach ($current as $index => $column) {
			if ((string)$column->getUuid() !== '') {
				$byUuid[(string)$column->getUuid()] = $index;
			}
			$byTechnicalName[(string)$column->getTechnicalName()] = $index;
		}

		$add = [];
		$modify = [];
		$matched = [];
		$warnings = [];
		foreach ($parsed->columns as $incoming) {
			$index = ($incoming['uuid'] === null ? null : $byUuid[(string)$incoming['uuid']] ?? null)
				?? $byTechnicalName[(string)$incoming['technicalName']] ?? null;
			if ($index === null || isset($matched[$index])) {
				$add[] = $this->withoutUnusablePattern($incoming, $warnings);
				continue;
			}
			$matched[$index] = true;
			$column = $current[$index];
			if ($incoming['type'] !== $column->getType()) {
				throw new BadRequestError($this->l->t('The property %1$s would change the column %2$s from %3$s to %4$s, which an import cannot do.', [(string)$incoming['technicalName'], $column->getTitle(), $column->getType(), (string)$incoming['type']]));
			}
			if ($incoming['selectionOptionsFromEnum'] === true) {
				$incoming = self::withExistingOptionIds($incoming, $column);
			}
			$currentColumn = $currentParsed[$index];
			if ($column->getType() === Column::TYPE_RELATION && is_array($incoming['customSettings']) && is_array($currentColumn['customSettings'])) {
				$incoming['customSettings'] = RelationTargetService::withStoredDeleteBehaviours($incoming['customSettings'], $currentColumn['customSettings']);
			}
			// a schema without a relation target keeps the one the column has, so it is no change
			if (is_array($currentColumn['customSettings']) && (!is_array($incoming['customSettings']) || !array_key_exists(RelationTargetService::REFERENCE, $incoming['customSettings']))) {
				unset($currentColumn['customSettings'][RelationTargetService::REFERENCE]);
			}
			if (!$this->hasUsablePattern($incoming)) {
				$warnings[] = $this->l->t('The allowed pattern of the property %1$s cannot be used, so the column %2$s keeps its own.', [(string)$incoming['technicalName'], $column->getTitle()]);
				$incoming['textAllowedPattern'] = $currentColumn['textAllowedPattern'];
			}
			$differences = [];
			foreach (self::COMPARED_FIELDS as $field) {
				if (self::comparable($field, $currentColumn[$field]) !== self::comparable($field, $incoming[$field])) {
					$differences[$field] = ['from' => $currentColumn[$field], 'to' => $incoming[$field]];
				}
			}
			if ($differences !== []) {
				// an empty format removes it, where null would leave it as it is
				$modify[] = ['column' => $column, 'to' => [...$incoming, 'technicalName' => $column->getTechnicalName(), 'format' => $incoming['format'] ?? ''], 'changes' => $differences];
			}
		}
		$remove = array_values(array_filter($current, static fn (Column $column, int $index): bool => !isset($matched[$index]), ARRAY_FILTER_USE_BOTH));
		return ['add' => $add, 'modify' => $modify, 'remove' => $remove, 'warnings' => $warnings];
	}

	/**
	 * Options read from an enum, numbered by position, with the ids of the column's options with
	 * the same label instead, so stored values and filters keep their meaning. A new label gets an
	 * id above the highest the column has; the ids of options the enum no longer has are not
	 * given to another label.
	 *
	 * @param array<string, mixed> $incoming
	 * @return array<string, mixed>
	 */
	private static function withExistingOptionIds(array $incoming, Column $column): array {
		$existing = $column->getSelectionOptionsArray() ?? [];
		$nextId = max([0, ...array_map(static fn (array $option): int => (int)$option['id'], $existing)]) + 1;
		$idsByLabel = [];
		foreach ($existing as $option) {
			$idsByLabel[(string)$option['label']] ??= (int)$option['id'];
		}

		$newIds = [];
		$options = [];
		/** @var list<array{id: int, label: string}> $incomingOptions */
		$incomingOptions = $incoming['selectionOptions'] ?? [];
		foreach ($incomingOptions as $option) {
			$id = $idsByLabel[$option['label']] ?? $nextId++;
			unset($idsByLabel[$option['label']]);
			$newIds[$option['id']] = $id;
			$options[] = ['id' => $id, 'label' => $option['label']];
		}
		$incoming['selectionOptions'] = $options;

		$default = $incoming['selectionDefault'] ?? null;
		if (is_string($default) && $default !== '') {
			$defaultIds = json_decode($default, true);
			$incoming['selectionDefault'] = is_array($defaultIds)
				? json_encode(array_map(static fn (mixed $id): int => $newIds[(int)$id], $defaultIds))
				: (string)$newIds[(int)$default];
		}
		return $incoming;
	}

	/**
	 * A field of a parsed column as it is compared: strictly, so that null differs from 0, false
	 * and an empty string, but with lists of settings independent of their key order, and with an
	 * empty text default or allowed pattern (an empty list of link providers is one) read as none,
	 * as Tables reads them.
	 */
	private static function comparable(string $field, mixed $value): mixed {
		if (($field === 'textDefault' || $field === 'textAllowedPattern') && $value === '') {
			return null;
		}
		return is_array($value) ? self::sortedByKey($value) : $value;
	}

	/**
	 * @param array<array-key, mixed> $value
	 * @return array<array-key, mixed>
	 */
	private static function sortedByKey(array $value): array {
		if (!array_is_list($value)) {
			ksort($value);
		}
		return array_map(static fn (mixed $item): mixed => is_array($item) ? self::sortedByKey($item) : $item, $value);
	}

	/**
	 * A new column without an allowed pattern it could not use, which ColumnService::importColumn
	 * would leave out as well, with a warning that says so.
	 *
	 * @param array<string, mixed> $column
	 * @param list<string> $warnings
	 * @return array<string, mixed>
	 */
	private function withoutUnusablePattern(array $column, array &$warnings): array {
		if ($this->hasUsablePattern($column)) {
			return $column;
		}
		$warnings[] = $this->l->t('The allowed pattern of the property %1$s cannot be used, so the new column has none.', [(string)$column['technicalName']]);
		$column['textAllowedPattern'] = null;
		return $column;
	}

	/**
	 * Whether a text column, or an array of text, with a format could use the allowed pattern, as
	 * ColumnService checks when the column changes.
	 *
	 * @param array<string, mixed> $column
	 */
	private function hasUsablePattern(array $column): bool {
		$pattern = $column['textAllowedPattern'] ?? null;
		// an array of text lines checks its elements against the pattern as well
		$storageType = Column::storageTypeOf((string)$column['type'], (string)$column['subtype']);
		if ($storageType !== Column::TYPE_TEXT || !is_string($column['format'] ?? null) || !is_string($pattern) || $pattern === '') {
			return true;
		}
		try {
			$this->formatValueValidator->assertPatternIsUsable($pattern);
			return true;
		} catch (BadRequestError) {
			return false;
		}
	}

	/**
	 * Creates the column without its relation target, which is attached once all columns exist.
	 *
	 * @param array<string, mixed> $column
	 * @return array<string, array{columnId: int, reference: TablesRelationTarget}> the reference to attach, by technical name
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function importColumn(Table $table, array $column): array {
		$reference = RelationTargetService::referenceOfColumn($column);
		$settings = is_array($column['customSettings']) ? $column['customSettings'] : [];
		$column['customSettings'] = RelationTargetService::withoutTarget($settings);
		$columnId = $this->columnService->importColumn($table, $this->withTimestamps($this->withFreeUuid($column)));
		return $reference !== null ? [(string)$column['technicalName'] => ['columnId' => $columnId, 'reference' => $reference]] : [];
	}

	/**
	 * @param array<string, array{columnId: int, reference: TablesRelationTarget}> $relations
	 * @param array<string, int> $importedTable
	 * @return list<string> the technical names of the columns whose target did not resolve
	 * @throws InternalError
	 */
	private function attachRelationTargets(array $relations, string $userId, array $importedTable): array {
		$unresolved = [];
		foreach ($relations as $technicalName => $relation) {
			if (!$this->relationTargetService->attach($relation['columnId'], $relation['reference'], $userId, $importedTable)) {
				$unresolved[] = (string)$technicalName;
			}
		}
		return $unresolved;
	}

	/**
	 * The changed column with the reference of its relation target resolved to ids.
	 *
	 * @param array<string, mixed> $to
	 * @param array<string, int> $importedTable
	 * @param list<string> $unresolved the technical names of the columns whose target did not resolve
	 * @return array<string, mixed>
	 * @throws InternalError
	 */
	private function withResolvedRelationTarget(array $to, Column $column, string $userId, array $importedTable, array &$unresolved): array {
		if ($column->getType() !== Column::TYPE_RELATION || !is_array($to['customSettings'])) {
			return $to;
		}
		$hasReference = RelationTargetService::referenceIn($to['customSettings']) !== null;
		$to['customSettings'] = $this->relationTargetService->importSettings($to['customSettings'], $column->getCustomSettingsArray(), $userId, $importedTable, $column->getTitle());
		if ($hasReference && !isset($to['customSettings'][Column::RELATION_TARGET_ID])) {
			$unresolved[] = (string)$column->getTechnicalName();
		}
		return $to;
	}

	/**
	 * The technical names of the relation columns an import would add or change whose target it
	 * would not resolve.
	 *
	 * @param list<array<string, mixed>> $importedColumns the columns the import would add, and the changed ones as they would be
	 * @return list<string>
	 * @throws InternalError
	 */
	private function unresolvableRelations(ParsedTableSchema $parsed, array $importedColumns, string $userId): array {
		$importedTable = array_map(static fn (): bool => true, $this->importedTable($parsed, 0));
		$unresolvable = [];
		foreach ($importedColumns as $column) {
			$reference = RelationTargetService::referenceOfColumn($column);
			if ($reference !== null && !$this->relationTargetService->canResolve($reference, $userId, $importedTable)) {
				$unresolvable[] = (string)$column['technicalName'];
			}
		}
		return $unresolvable;
	}

	/**
	 * A relation to the table the schema was exported from points at the table it is imported as.
	 *
	 * @return array<string, int>
	 */
	private function importedTable(ParsedTableSchema $parsed, int $tableId): array {
		return $parsed->uuid !== null ? [RelationTargetService::importedNodeKey(Column::RELATION_TYPE_TABLE, $parsed->uuid) => $tableId] : [];
	}

	/**
	 * @param Column[] $columns
	 * @return array<int, TablesRelationTarget> by column id
	 * @throws InternalError
	 */
	private function relationTargets(array $columns, string $userId): array {
		$targets = [];
		foreach ($columns as $column) {
			$reference = $this->relationTargetService->reference($column, $userId);
			if ($reference !== null) {
				$targets[$column->getId()] = $reference;
			}
		}
		return $targets;
	}

	/**
	 * The technical names of the columns whose format will not be installed after the import. The
	 * format of an array column is one for the type of its elements.
	 *
	 * @param list<array<string, mixed>> $columns
	 * @param list<string> $installed formats the import would install, which a preview does not yet have
	 * @return list<string>
	 * @throws InternalError
	 */
	private function brokenColumns(array $columns, array $installed): array {
		$broken = [];
		foreach ($columns as $column) {
			$formatName = $column['format'];
			$type = Column::storageTypeOf((string)$column['type'], (string)$column['subtype']) ?? (string)$column['type'];
			try {
				$usable = !is_string($formatName) || in_array($formatName, $installed, true) || $this->formatService->findUsableFormat($formatName, $type) !== null;
			} catch (Exception $e) {
				throw new InternalError($e->getMessage(), 0, $e);
			}
			if (!$usable) {
				$broken[] = (string)$column['technicalName'];
			}
		}
		return $broken;
	}

	/**
	 * Column uuids are unique across all tables, so a schema imported next to its own table gets new ones.
	 *
	 * @param array<string, mixed> $column
	 * @return array<string, mixed>
	 */
	private function withFreeUuid(array $column): array {
		if ($column['uuid'] === null) {
			return $column;
		}
		try {
			$this->columnMapper->findByUuid((string)$column['uuid']);
			$column['uuid'] = null;
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
		}
		return $column;
	}

	/**
	 * @param array<string, mixed> $column
	 * @return array<string, mixed>
	 */
	private function withTimestamps(array $column): array {
		$now = (new DateTime())->format('Y-m-d H:i:s');
		return [...$column, 'createdAt' => $now, 'lastEditAt' => $now];
	}

	/**
	 * @param array<string, mixed> $column
	 * @return array{technicalName: string, title: string, type: string, subtype: string}
	 */
	private static function summary(array $column): array {
		return ['technicalName' => (string)$column['technicalName'], 'title' => (string)$column['title'], 'type' => (string)$column['type'], 'subtype' => (string)$column['subtype']];
	}

	private function badRequest(string $translatedMessage): BadRequestError {
		return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
	}

	private function schemaUrl(int $tableId): string {
		return $this->urlGenerator->linkToOCSRouteAbsolute('tables.TableSchema.export', ['id' => $tableId]);
	}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 * @throws InternalError
	 */
	private function inTransaction(callable $work): mixed {
		$this->db->beginTransaction();
		try {
			$result = $work();
			$this->db->commit();
			return $result;
		} catch (Throwable $e) {
			$this->db->rollBack();
			if ($e instanceof BadRequestError || $e instanceof FormatImportConflictError || $e instanceof SchemaImportConflictError
				|| $e instanceof InternalError || $e instanceof NotFoundError || $e instanceof PermissionError) {
				throw $e;
			}
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}
}
