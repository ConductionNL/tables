<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTime;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\Table;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ChildTablePermissionError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\SchemaImportConflictError;
use OCA\Tables\Formats\PackFormat;
use OCA\Tables\JsonSchema\ParsedTableSchema;
use OCA\Tables\JsonSchema\SchemaImportProgress;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\JsonSchema\TableSchemaPlan;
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
 * When an administrator imports, the format definitions a schema carries, in any of its tables,
 * are installed as custom formats when they are missing, and when one differs from an installed
 * format, the administrator chooses to keep or replace it. For anyone else nothing is installed or
 * changed and a warning says so. Core formats are never changed. Columns whose format stays missing
 * keep it and are broken. Relation targets travel as references, resolved once all columns exist;
 * one that does not resolve leaves its column without a target. Columns that an import into a table
 * would remove, from the table or from its child tables, are removed only when the caller confirms
 * them.
 *
 * A nested object or list of objects is a relation to a child table. An export holds the schema of
 * the child table in the relation; an import creates the child table, owned by the importing user
 * and in the application of its parent table when that is in exactly one, or changes the child
 * table the relation already points at. Columns of child tables are named by their path, such as
 * address.street. Everything an import does happens in one transaction.
 *
 * @psalm-import-type TablesFormatPackItem from ResponseDefinitions
 * @psalm-import-type TablesFormatPackImport from ResponseDefinitions
 * @psalm-import-type TablesSchemaImport from ResponseDefinitions
 * @psalm-import-type TablesSchemaChanges from ResponseDefinitions
 * @psalm-import-type TablesSchemaColumnChanges from ResponseDefinitions
 * @psalm-import-type TablesSchemaNewChildTable from ResponseDefinitions
 * @psalm-import-type TablesSchemaChildTableChanges from ResponseDefinitions
 * @psalm-import-type TablesSchemaChildRelation from ResponseDefinitions
 * @psalm-import-type TablesRelationTarget from ResponseDefinitions
 * @psalm-import-type ExportedChildTable from TableSchemaExporter
 * @psalm-import-type ColumnChanges from TableSchemaPlan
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
		private readonly PermissionsService $permissionsService,
		private readonly ContextService $contextService,
		private readonly ContextNodeRelationMapper $contextNodeRelationMapper,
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
		$nested = [$tableId => true];
		return $this->exporter->export($table, $columns, $this->schemaUrl($tableId), $this->relationTargets($columns, $userId), $this->childTables($columns, $userId, [$tableId => true], $nested));
	}

	/**
	 * Creates a table from the schema, and a child table for each nested object or list of objects.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param array<string, string> $resolutions keep or replace, by technical name of a format
	 * @return TablesSchemaImport
	 * @throws BadRequestError
	 * @throws FormatImportConflictError
	 * @throws InternalError
	 */
	public function importAsNewTable(array $schema, array $resolutions, string $userId): array {
		$parsed = $this->parse($schema);
		$this->assertUsableTitle($parsed->title);
		[$resolutions, $formatWarnings, $definitions] = $this->resolveFormats($parsed, $resolutions, $userId);

		return $this->inTransaction(function () use ($parsed, $resolutions, $definitions, $formatWarnings, $userId): array {
			$formatResult = $this->installFormats($definitions, $resolutions, $userId);
			$progress = new SchemaImportProgress();
			$table = $this->createTable($parsed, '', null, $userId, $progress);
			return [
				'table' => $this->tableService->find($table->getId(), false, $userId)->jsonSerialize(),
				'childTables' => $progress->childTables,
				'formats' => $formatResult,
				'brokenColumns' => $this->brokenColumns($parsed, []),
				'unresolvedRelations' => $this->attachRelationTargets($progress, $userId),
				'warnings' => [...$parsed->warnings, ...$progress->warnings, ...$formatWarnings],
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
		$parsed = $this->parse($schema, $this->columnService->findAllByTable($tableId, $userId, $table));
		$plan = $this->plan($table, $parsed, $userId);
		$this->assertUsableTitle($plan->title());
		$isAdmin = $this->groupManager->isAdmin($userId);
		// counting reads values in tables the caller may not see, and only an administrator's import changes formats
		$formats = $this->formatPackService->previewDefinitions($parsed->formatDefinitions, Format::SOURCE_CUSTOM, $isAdmin);
		$formatPlan = $this->formatPlan($parsed, $formats, [], $isAdmin);

		return [
			'title' => ['from' => $table->getTitle(), 'to' => $plan->title()],
			'description' => ['from' => (string)$table->getDescription(), 'to' => $plan->description()],
			'columns' => self::columnPreview($plan->changes),
			'childTables' => $this->childTablePreview($plan),
			'relations' => $this->relationPreview($plan),
			'formats' => $formats,
			'brokenColumns' => $this->brokenColumns($parsed, $formatPlan['installed']),
			'unresolvedRelations' => $this->unresolvableRelations($plan, $userId),
			'warnings' => [...$parsed->warnings, ...$this->planWarnings($plan), ...$formatPlan['warnings']],
			'hasChanges' => $plan->hasChanges()
				// only an administrator's import installs or changes formats
				|| ($isAdmin && array_filter($formats, static fn (array $item): bool => in_array($item['status'], [FormatPackService::STATUS_NEW, FormatPackService::STATUS_REFRESH, FormatPackService::STATUS_UPDATE, FormatPackService::STATUS_CONFLICT], true)) !== []),
		];
	}

	/**
	 * Imports the schema into the table: columns it has are changed and new ones are added, as the
	 * preview showed. The same goes for the child tables of relation columns that hold a nested
	 * object or list of objects; new ones are created. Columns it does not have are removed, with
	 * their values, only when the caller lists exactly those columns in $removeColumns, as the
	 * preview showed them: by technical name in the table, by path in its child tables.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param array<string, string> $resolutions keep or replace, by technical name of a format
	 * @param list<string> $removeColumns the paths of the columns the caller agrees to remove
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
		$parsed = $this->parse($schema, $this->columnService->findAllByTable($tableId, $userId, $table));

		return $this->inTransaction(function () use ($table, $parsed, $resolutions, $removeColumns, $userId): array {
			$plan = $this->plan($table, $parsed, $userId);
			$this->assertUsableTitle($plan->title());
			$removal = self::removals($plan);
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
			$this->tableService->update($table->getId(), $plan->title(), $parsed->emoji ?? $table->getEmoji(), $plan->description(), null, $userId);
			$progress = new SchemaImportProgress();
			$this->registerPlannedTables($plan, $progress);
			$this->applyAdditions($plan, $userId, $progress);
			$unresolved = [];
			$this->applyModifications($plan, $userId, $progress, $unresolved);
			$this->applyRemovals($plan, $userId);
			return [
				'table' => $this->tableService->find($table->getId(), false, $userId)->jsonSerialize(),
				'childTables' => $progress->childTables,
				'formats' => $formatResult,
				'brokenColumns' => $this->brokenColumns($parsed, []),
				'unresolvedRelations' => [...$unresolved, ...$this->attachRelationTargets($progress, $userId)],
				'warnings' => [...$parsed->warnings, ...$this->planWarnings($plan), ...$progress->warnings, ...$formatWarnings],
			];
		});
	}

	/**
	 * The paths of the columns the import would remove, in the table and its child tables.
	 *
	 * @return list<string>
	 */
	private static function removals(TableSchemaPlan $plan): array {
		$removal = array_map(static fn (Column $column): string => TableSchemaPlan::pathOf($plan->path, (string)$column->getTechnicalName()), $plan->changes['remove']);
		foreach ($plan->children as $child) {
			$removal = [...$removal, ...self::removals($child)];
		}
		return $removal;
	}

	/**
	 * What the import says about the columns it adds or changes, in the table, its child tables
	 * and the child tables it creates.
	 *
	 * @return list<string>
	 */
	private function planWarnings(TableSchemaPlan $plan): array {
		$warnings = $plan->changes['warnings'];
		foreach ($plan->create as $technicalName => $create) {
			$warnings = [...$warnings, ...$this->newTableWarnings($create['child'], TableSchemaPlan::pathOf($plan->path, $technicalName))];
		}
		foreach ($plan->children as $child) {
			$warnings = [...$warnings, ...$this->planWarnings($child)];
		}
		return $warnings;
	}

	/**
	 * What creating the table and its child tables says about their columns, as createTable() does.
	 *
	 * @return list<string>
	 */
	private function newTableWarnings(ParsedTableSchema $parsed, string $path): array {
		$warnings = [];
		foreach ($parsed->columns as $column) {
			$this->withoutUnusablePattern($column, TableSchemaPlan::pathOf($path, (string)$column['technicalName']), $warnings);
		}
		foreach ($parsed->children as $technicalName => $child) {
			$warnings = [...$warnings, ...$this->newTableWarnings($child, TableSchemaPlan::pathOf($path, $technicalName))];
		}
		return $warnings;
	}

	/**
	 * The schema read as tables, with columns a table can store: a column name that is reserved or
	 * too long gets another one, a uuid that two properties carry stays with the first, and every
	 * other column has to pass the checks that creating it would. The same goes for the child
	 * tables; the warnings name their columns by path.
	 *
	 * @param array<array-key, mixed> $schema
	 * @param list<Column> $existing the columns of the table the schema is imported into, whose
	 *                               names another name must not take either
	 * @throws BadRequestError naming the property
	 */
	private function parse(array $schema, array $existing = []): ParsedTableSchema {
		$parsed = $this->parser->parse($schema);
		$uuids = [];
		$warnings = [];
		$checked = $this->checkedTable($parsed, $existing, '', $uuids, $warnings);
		return new ParsedTableSchema(
			$checked->title,
			$checked->description,
			$checked->emoji,
			$checked->columns,
			$checked->formatDefinitions,
			$checked->uuid,
			$checked->children,
			$checked->labelColumn,
			$checked->hasTitle,
			$checked->hasDescription,
			$warnings,
		);
	}

	/**
	 * @param list<Column> $existing
	 * @param array<string, true> $uuids the column uuids of the schema so far
	 * @param list<string> $warnings
	 * @throws BadRequestError naming the property
	 */
	private function checkedTable(ParsedTableSchema $parsed, array $existing, string $path, array &$uuids, array &$warnings): ParsedTableSchema {
		$taken = [
			...array_map(strval(...), array_column($parsed->columns, 'technicalName')),
			...array_map(static fn (Column $column): string => (string)$column->getTechnicalName(), $existing),
		];
		$renamed = [];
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
				$renamed[$name] = $unique;
				$warnings[] = $this->l->t('The property %1$s becomes the column %2$s, as a column cannot have that technical name.', [TableSchemaPlan::pathOf($path, $name), $unique]);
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
				throw $this->badRequest($this->l->t('The property %1$s cannot be imported: %2$s', [TableSchemaPlan::pathOf($path, $name), $e->getMessage()]));
			}
			$columns[] = $column;
		}
		$children = [];
		foreach ($parsed->children as $technicalName => $child) {
			$technicalName = $renamed[$technicalName] ?? $technicalName;
			$children[$technicalName] = $this->checkedTable($child, [], TableSchemaPlan::pathOf($path, $technicalName), $uuids, $warnings);
		}
		$labelColumn = $parsed->labelColumn !== null ? ($renamed[$parsed->labelColumn] ?? $parsed->labelColumn) : null;
		return new ParsedTableSchema($parsed->title, $parsed->description, $parsed->emoji, $columns, $parsed->formatDefinitions, $parsed->uuid, $children, $labelColumn, $parsed->hasTitle, $parsed->hasDescription);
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
	 * What importing the schema changes in the table, and in the child tables of its relation
	 * columns that hold a nested object or list of objects. A nested property matched to a
	 * relation column without a target, or whose target is gone, gets a new child table.
	 *
	 * @param array<int, true> $planned the tables planned so far, which a child table cannot be again
	 * @throws BadRequestError
	 * @throws ChildTablePermissionError when a child table would change that the user cannot manage
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function plan(Table $table, ParsedTableSchema $parsed, string $userId, string $path = '', array &$planned = []): TableSchemaPlan {
		$planned[$table->getId()] = true;
		$changes = $this->columnChanges($table, $parsed, $userId, $path);
		$children = [];
		$create = [];
		foreach ($parsed->children as $technicalName => $child) {
			$childPath = TableSchemaPlan::pathOf($path, $technicalName);
			$column = $changes['matched'][$technicalName] ?? null;
			$childTable = $column !== null ? $this->existingChildTable($column, $childPath, $userId) : null;
			if ($childTable === null) {
				$create[$technicalName] = ['child' => $child, 'column' => $column];
				continue;
			}
			if (isset($planned[$childTable->getId()])) {
				throw $this->badRequest($this->l->t('The property %1$s describes a table that the import already changes for another property, which cannot be imported.', [$childPath]));
			}
			$childPlan = $this->plan($childTable, $child, $userId, $childPath, $planned);
			if ($childPlan->changesTable() && !$this->permissionsService->canManageTableById($childTable->getId(), $userId)) {
				throw new ChildTablePermissionError($this->l->t('The property %1$s describes the table %2$s, which you cannot manage, so the import cannot change it.', [$childPath, $childTable->getTitle()]));
			}
			$children[$technicalName] = $childPlan;
		}
		return new TableSchemaPlan($table, $parsed, $path, $changes, $children, $create);
	}

	/**
	 * The table a relation column matched to a nested property points at, or null when it points
	 * at none.
	 *
	 * @throws BadRequestError when it points at a view, or at a table that is not its child table
	 * @throws ChildTablePermissionError when the user cannot read it
	 * @throws InternalError
	 */
	private function existingChildTable(Column $column, string $path, string $userId): ?Table {
		$settings = $column->getCustomSettingsArray();
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		if (!is_numeric($targetId)) {
			return null;
		}
		if (($settings[Column::RELATION_TYPE] ?? null) !== Column::RELATION_TYPE_TABLE) {
			throw $this->badRequest($this->l->t('The property %1$s holds a nested object, while the column %2$s points at a view; only a table can hold a nested object.', [$path, $column->getTitle()]));
		}
		try {
			$table = $this->tableService->find((int)$targetId, true, $userId);
		} catch (NotFoundError) {
			return null;
		} catch (PermissionError) {
			throw new ChildTablePermissionError($this->l->t('The property %1$s describes a table you have no access to, so the import cannot change it.', [$path]));
		}
		// a nested object changes the table it describes, which a relation to a table of its own may not
		if (!$column->isChildRelation()) {
			throw $this->badRequest($this->l->t('The property %1$s holds a nested object, while the column %2$s is a relation to the table %3$s, which is not its child table.', [$path, $column->getTitle(), $table->getTitle()]));
		}
		return $table;
	}

	/**
	 * The columns of the schema matched to the columns of the table, by uuid and else by technical
	 * name, and what would change for each.
	 *
	 * An allowed pattern that the column could not use is not imported: the column keeps the
	 * pattern it has, a new column gets none, and a warning says so, naming the column by path.
	 *
	 * @return ColumnChanges
	 * @throws BadRequestError when a column would change its type
	 * @throws Exception
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function columnChanges(Table $table, ParsedTableSchema $parsed, string $userId, string $path = ''): array {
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
		$matchedColumns = [];
		$warnings = [];
		foreach ($parsed->columns as $incoming) {
			$name = (string)$incoming['technicalName'];
			$index = ($incoming['uuid'] === null ? null : $byUuid[(string)$incoming['uuid']] ?? null)
				?? $byTechnicalName[$name] ?? null;
			if ($index === null || isset($matched[$index])) {
				$add[] = $this->withoutUnusablePattern($incoming, TableSchemaPlan::pathOf($path, $name), $warnings);
				continue;
			}
			$matched[$index] = true;
			$column = $current[$index];
			$matchedColumns[$name] = $column;
			if ($incoming['type'] !== $column->getType()) {
				throw new BadRequestError($this->l->t('The property %1$s would change the column %2$s from %3$s to %4$s, which an import cannot do.', [$name, $column->getTitle(), $column->getType(), (string)$incoming['type']]));
			}
			if ($incoming['selectionOptionsFromEnum'] === true) {
				$incoming = self::withExistingOptionIds($incoming, $column);
			}
			$currentColumn = $currentParsed[$index];
			if ($column->getType() === Column::TYPE_RELATION && is_array($incoming['customSettings']) && is_array($currentColumn['customSettings'])) {
				$incoming['customSettings'] = RelationTargetService::withStoredDeleteBehaviours($incoming['customSettings'], $currentColumn['customSettings']);
			}
			// a nested property holds the child table instead of a reference to it, and a schema
			// without a relation target keeps the one the column has, so neither is a change
			if (is_array($currentColumn['customSettings']) && (isset($parsed->children[$name])
				|| !is_array($incoming['customSettings']) || !array_key_exists(RelationTargetService::REFERENCE, $incoming['customSettings']))) {
				unset($currentColumn['customSettings'][RelationTargetService::REFERENCE]);
			}
			if (!$this->hasUsablePattern($incoming)) {
				$warnings[] = $this->l->t('The allowed pattern of the property %1$s cannot be used, so the column %2$s keeps its own.', [TableSchemaPlan::pathOf($path, $name), $column->getTitle()]);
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
				$modify[] = ['name' => $name, 'column' => $column, 'to' => [...$incoming, 'technicalName' => $column->getTechnicalName(), 'format' => $incoming['format'] ?? ''], 'changes' => $differences];
			}
		}
		$remove = array_values(array_filter($current, static fn (Column $column, int $index): bool => !isset($matched[$index]), ARRAY_FILTER_USE_BOTH));
		return ['add' => $add, 'modify' => $modify, 'remove' => $remove, 'matched' => $matchedColumns, 'warnings' => $warnings];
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
	 * @param string $path the path of the column, which the warning names
	 * @param list<string> $warnings
	 * @return array<string, mixed>
	 */
	private function withoutUnusablePattern(array $column, string $path, array &$warnings): array {
		if ($this->hasUsablePattern($column)) {
			return $column;
		}
		$warnings[] = $this->l->t('The allowed pattern of the property %1$s cannot be used, so the new column has none.', [$path]);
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
	 * Creates the table with its columns and child tables. A child table is put in the application
	 * of its parent table, when the parent table is in exactly one.
	 *
	 * @param string $path the path of the relation column to the table; empty for the imported table
	 * @param ?ContextNodeRelation $parentPlace the place of the parent table in its application
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function createTable(ParsedTableSchema $parsed, string $path, ?ContextNodeRelation $parentPlace, string $userId, SchemaImportProgress $progress): Table {
		$table = $this->tableService->create($parsed->title, 'custom', $parsed->emoji, $parsed->description, $userId, $parsed->uuid);
		$this->registerImportedTable($parsed, $table, $progress);
		$place = null;
		if ($path !== '') {
			$progress->childTables[] = ['path' => $path, 'id' => $table->getId(), 'title' => $table->getTitle(), 'created' => true];
			$place = $parentPlace !== null ? $this->placeInApplication($table, $parentPlace, $userId, $progress) : null;
		}
		foreach ($parsed->columns as $column) {
			$column = $this->withoutUnusablePattern($column, TableSchemaPlan::pathOf($path, (string)$column['technicalName']), $progress->warnings);
			$columnId = $this->importColumn($table, $column, $path, $progress);
			$technicalName = (string)$column['technicalName'];
			if (isset($parsed->children[$technicalName])) {
				$this->createChildTable($parsed->children[$technicalName], TableSchemaPlan::pathOf($path, $technicalName), $columnId, $place, $userId, $progress);
			}
		}
		return $table;
	}

	/**
	 * Creates the child table and points the relation column at it once all tables exist.
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function createChildTable(ParsedTableSchema $child, string $path, int $columnId, ?ContextNodeRelation $parentPlace, string $userId, SchemaImportProgress $progress): void {
		$table = $this->createTable($child, $path, $parentPlace, $userId, $progress);
		$reference = ['type' => Column::RELATION_TYPE_TABLE, 'uuid' => $table->getUuid()];
		if ($child->labelColumn !== null) {
			$reference['labelColumn'] = ['technicalName' => $child->labelColumn];
		}
		$progress->relations[] = ['path' => $path, 'columnId' => $columnId, 'reference' => $reference];
	}

	/**
	 * Puts a new child table in the application of its parent table, with the same permissions,
	 * when the user can manage that application; otherwise a warning says so.
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function placeInApplication(Table $table, ContextNodeRelation $parentPlace, string $userId, SchemaImportProgress $progress): ?ContextNodeRelation {
		if (!$this->permissionsService->canManageContextById($parentPlace->getContextId(), $userId)) {
			$progress->warnings[] = $this->l->t('The table %1$s is not in the application of the table it belongs to, as you cannot manage that application.', [$table->getTitle()]);
			return null;
		}
		try {
			$place = $this->contextService->addNodeToContextById($parentPlace->getContextId(), $table->getId(), Application::NODE_TYPE_TABLE, $parentPlace->getPermissions(), $userId);
			$this->contextService->addNodeRelToPage($place);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		return $place;
	}

	/**
	 * The place of the table in its application, when it is in exactly one.
	 *
	 * @throws InternalError
	 */
	private function applicationPlace(int $tableId): ?ContextNodeRelation {
		try {
			$places = $this->contextNodeRelationMapper->findAllByNode(Application::NODE_TYPE_TABLE, $tableId);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		return count($places) === 1 ? $places[0] : null;
	}

	/**
	 * A relation to a table the schema was exported with points at the table it is imported as.
	 */
	private function registerImportedTable(ParsedTableSchema $parsed, Table $table, SchemaImportProgress $progress): void {
		foreach ([$parsed->uuid, $table->getUuid()] as $uuid) {
			if ($uuid !== null && $uuid !== '') {
				$progress->importedNodes[RelationTargetService::importedNodeKey(Column::RELATION_TYPE_TABLE, $uuid)] = $table->getId();
			}
		}
	}

	private function registerPlannedTables(TableSchemaPlan $plan, SchemaImportProgress $progress): void {
		$this->registerImportedTable($plan->parsed, $plan->table, $progress);
		foreach ($plan->children as $child) {
			$this->registerPlannedTables($child, $progress);
		}
	}

	/**
	 * Adds the new columns and creates the new child tables, in the table and its child tables,
	 * and changes the title and description of child tables.
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function applyAdditions(TableSchemaPlan $plan, string $userId, SchemaImportProgress $progress): void {
		$table = $plan->table;
		$parsed = $plan->parsed;
		if ($plan->path !== '') {
			if ($table->getTitle() !== $plan->title() || (string)$table->getDescription() !== $plan->description() || ($parsed->emoji !== null && $parsed->emoji !== $table->getEmoji())) {
				$this->tableService->update($table->getId(), $plan->title(), $parsed->emoji ?? $table->getEmoji(), $plan->description(), null, $userId);
			}
			$progress->childTables[] = ['path' => $plan->path, 'id' => $table->getId(), 'title' => $plan->title(), 'created' => false];
		}
		$place = $plan->create !== [] ? $this->applicationPlace($table->getId()) : null;
		foreach ($plan->changes['add'] as $column) {
			$columnId = $this->importColumn($table, $column, $plan->path, $progress);
			$technicalName = (string)$column['technicalName'];
			if (isset($plan->create[$technicalName])) {
				$this->createChildTable($plan->create[$technicalName]['child'], TableSchemaPlan::pathOf($plan->path, $technicalName), $columnId, $place, $userId, $progress);
			}
		}
		foreach ($plan->create as $technicalName => $create) {
			if ($create['column'] !== null) {
				$this->createChildTable($create['child'], TableSchemaPlan::pathOf($plan->path, $technicalName), $create['column']->getId(), $place, $userId, $progress);
			}
		}
		foreach ($plan->children as $child) {
			$this->applyAdditions($child, $userId, $progress);
		}
	}

	/**
	 * Changes the matched columns, in the table and its child tables. A relation column that holds
	 * a child table keeps pointing at it.
	 *
	 * @param list<string> $unresolved the paths of the columns whose target did not resolve
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function applyModifications(TableSchemaPlan $plan, string $userId, SchemaImportProgress $progress, array &$unresolved): void {
		foreach ($plan->changes['modify'] as $change) {
			$to = $this->withResolvedRelationTarget($change['to'], $change['column'], $userId, $progress->importedNodes, TableSchemaPlan::pathOf($plan->path, $change['name']), $unresolved);
			$this->columnService->update($change['column']->getId(), $userId, ColumnDto::createFromArray($to), allowMissingFormat: true);
		}
		foreach ($plan->children as $child) {
			$this->applyModifications($child, $userId, $progress, $unresolved);
		}
	}

	/**
	 * Removes the columns the schema does not have, in the table and its child tables. The child
	 * table of a removed relation column stays.
	 *
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function applyRemovals(TableSchemaPlan $plan, string $userId): void {
		foreach ($plan->changes['remove'] as $column) {
			$this->columnService->delete($column->getId(), false, $userId);
		}
		foreach ($plan->children as $child) {
			$this->applyRemovals($child, $userId);
		}
	}

	/**
	 * Creates the column without its relation target, which is attached once all tables exist. A
	 * new relation to a child table deletes the child rows with their row, unless the schema says
	 * otherwise.
	 *
	 * @param array<string, mixed> $column
	 * @return int the id of the column
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function importColumn(Table $table, array $column, string $tablePath, SchemaImportProgress $progress): int {
		$settings = is_array($column['customSettings']) ? $column['customSettings'] : [];
		if (self::isChildRelation($column)) {
			$settings += [Column::RELATION_ON_DELETE => Column::RELATION_DELETE_CASCADE];
		}
		$column['customSettings'] = RelationTargetService::withoutTarget($settings);
		$columnId = $this->columnService->importColumn($table, $this->withTimestamps($this->withFreeUuid($column)));
		$reference = RelationTargetService::referenceIn($settings);
		if ($reference !== null) {
			$progress->relations[] = ['path' => TableSchemaPlan::pathOf($tablePath, (string)$column['technicalName']), 'columnId' => $columnId, 'reference' => $reference];
		}
		return $columnId;
	}

	/**
	 * Whether the column, as the parser reads it, is a relation to a child table.
	 *
	 * @param array<string, mixed> $column
	 */
	private static function isChildRelation(array $column): bool {
		return $column['type'] === Column::TYPE_RELATION && is_array($column['customSettings'])
			&& ($column['customSettings'][Column::RELATION_CHILD_TABLE] ?? false) === true;
	}

	/**
	 * @return list<string> the paths of the columns whose target did not resolve
	 * @throws InternalError
	 */
	private function attachRelationTargets(SchemaImportProgress $progress, string $userId): array {
		$unresolved = [];
		foreach ($progress->relations as $relation) {
			if (!$this->relationTargetService->attach($relation['columnId'], $relation['reference'], $userId, $progress->importedNodes)) {
				$unresolved[] = $relation['path'];
			}
		}
		return $unresolved;
	}

	/**
	 * The changed column with the reference of its relation target resolved to ids. Without a
	 * reference, as for a relation that holds a child table, the column keeps its target.
	 *
	 * @param array<string, mixed> $to
	 * @param array<string, int> $importedNodes
	 * @param list<string> $unresolved the paths of the columns whose target did not resolve
	 * @return array<string, mixed>
	 * @throws InternalError
	 */
	private function withResolvedRelationTarget(array $to, Column $column, string $userId, array $importedNodes, string $path, array &$unresolved): array {
		if ($column->getType() !== Column::TYPE_RELATION || !is_array($to['customSettings'])) {
			return $to;
		}
		$hasReference = RelationTargetService::referenceIn($to['customSettings']) !== null;
		$to['customSettings'] = $this->relationTargetService->importSettings($to['customSettings'], $column->getCustomSettingsArray(), $userId, $importedNodes, $column->getTitle());
		if ($hasReference && !isset($to['customSettings'][Column::RELATION_TARGET_ID])) {
			$unresolved[] = $path;
		}
		return $to;
	}

	/**
	 * The paths of the relation columns whose target an import would not resolve: the ones it
	 * adds or changes, and those of the child tables it creates.
	 *
	 * @param ?array<string, true> $importedNodeKeys the tables of the schema, by importedNodeKey()
	 * @return list<string>
	 * @throws InternalError
	 */
	private function unresolvableRelations(TableSchemaPlan $plan, string $userId, ?array $importedNodeKeys = null): array {
		$importedNodeKeys ??= self::importedNodeKeys($plan->parsed);
		$columns = [...$plan->changes['add'], ...array_column($plan->changes['modify'], 'to')];
		$unresolvable = $this->unresolvableColumns($columns, $userId, $plan->path, $importedNodeKeys);
		foreach ($plan->create as $technicalName => $create) {
			$unresolvable = [...$unresolvable, ...$this->unresolvableInNewTable($create['child'], $userId, TableSchemaPlan::pathOf($plan->path, $technicalName), $importedNodeKeys)];
		}
		foreach ($plan->children as $child) {
			$unresolvable = [...$unresolvable, ...$this->unresolvableRelations($child, $userId, $importedNodeKeys)];
		}
		return $unresolvable;
	}

	/**
	 * @param array<string, true> $importedNodeKeys
	 * @return list<string>
	 * @throws InternalError
	 */
	private function unresolvableInNewTable(ParsedTableSchema $parsed, string $userId, string $path, array $importedNodeKeys): array {
		$unresolvable = $this->unresolvableColumns($parsed->columns, $userId, $path, $importedNodeKeys);
		foreach ($parsed->children as $technicalName => $child) {
			$unresolvable = [...$unresolvable, ...$this->unresolvableInNewTable($child, $userId, TableSchemaPlan::pathOf($path, $technicalName), $importedNodeKeys)];
		}
		return $unresolvable;
	}

	/**
	 * @param list<array<string, mixed>> $columns
	 * @param array<string, true> $importedNodeKeys
	 * @return list<string>
	 * @throws InternalError
	 */
	private function unresolvableColumns(array $columns, string $userId, string $path, array $importedNodeKeys): array {
		$unresolvable = [];
		foreach ($columns as $column) {
			$reference = is_array($column['customSettings']) ? RelationTargetService::referenceIn($column['customSettings']) : null;
			if ($reference !== null && !$this->relationTargetService->canResolve($reference, $userId, $importedNodeKeys)) {
				$unresolvable[] = TableSchemaPlan::pathOf($path, (string)$column['technicalName']);
			}
		}
		return $unresolvable;
	}

	/**
	 * The tables the schema was exported with, which an import creates or changes.
	 *
	 * @return array<string, true>
	 */
	private static function importedNodeKeys(ParsedTableSchema $parsed): array {
		$keys = $parsed->uuid !== null ? [RelationTargetService::importedNodeKey(Column::RELATION_TYPE_TABLE, $parsed->uuid) => true] : [];
		foreach ($parsed->children as $child) {
			$keys += self::importedNodeKeys($child);
		}
		return $keys;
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
	 * The child tables of the relation columns, each with its own child tables. A child table the
	 * user cannot read, one the columns are nested in already, one nested too deep, one the export
	 * already holds for another relation, or one past MAX_CHILD_TABLES is exported by reference, as
	 * other relations are; so the export stays as large as the tables are, however they relate.
	 *
	 * @param Column[] $columns
	 * @param array<int, true> $ancestors the ids of the tables the columns are nested in, their own table included
	 * @param array<int, true> $nested the ids of the tables the export holds so far, the exported table included
	 * @return array<int, ExportedChildTable> by column id
	 * @throws Exception
	 * @throws InternalError
	 */
	private function childTables(array $columns, string $userId, array $ancestors, array &$nested): array {
		if (count($ancestors) > TableSchemaParser::MAX_NESTING_DEPTH) {
			return [];
		}
		$children = [];
		foreach ($columns as $column) {
			$settings = $column->getCustomSettingsArray();
			$childId = $settings[Column::RELATION_TARGET_ID] ?? null;
			if (!$column->isChildRelation() || ($settings[Column::RELATION_TYPE] ?? null) !== Column::RELATION_TYPE_TABLE
				|| !is_numeric($childId) || isset($ancestors[(int)$childId]) || isset($nested[(int)$childId])
				|| count($nested) > TableSchemaParser::MAX_CHILD_TABLES) {
				continue;
			}
			try {
				$child = $this->tableService->find((int)$childId, true, $userId);
				$childColumns = $this->columnService->findAllByTable($child->getId(), $userId, $child);
			} catch (NotFoundError|PermissionError) {
				continue;
			}
			$nested[$child->getId()] = true;
			$children[$column->getId()] = [
				'table' => $child,
				'schema' => $this->exporter->objectSchema(
					$childColumns,
					$this->relationTargets($childColumns, $userId),
					$this->childTables($childColumns, $userId, $ancestors + [$child->getId() => true], $nested),
				),
				'labelColumn' => self::technicalNameOf($settings[Column::RELATION_LABEL_COLUMN] ?? null, $childColumns),
			];
		}
		return $children;
	}

	/**
	 * @param Column[] $columns
	 */
	private static function technicalNameOf(mixed $columnId, array $columns): ?string {
		foreach ($columns as $column) {
			if (is_numeric($columnId) && $column->getId() === (int)$columnId) {
				return $column->getTechnicalName();
			}
		}
		return null;
	}

	/**
	 * The paths of the columns whose format will not be installed after the import. The format of
	 * an array column is one for the type of its elements.
	 *
	 * @param list<string> $installed formats the import would install, which a preview does not yet have
	 * @return list<string>
	 * @throws InternalError
	 */
	private function brokenColumns(ParsedTableSchema $parsed, array $installed, string $path = ''): array {
		$broken = [];
		foreach ($parsed->columns as $column) {
			$formatName = $column['format'];
			$type = Column::storageTypeOf((string)$column['type'], (string)$column['subtype']) ?? (string)$column['type'];
			try {
				$usable = !is_string($formatName) || in_array($formatName, $installed, true) || $this->formatService->findUsableFormat($formatName, $type) !== null;
			} catch (Exception $e) {
				throw new InternalError($e->getMessage(), 0, $e);
			}
			if (!$usable) {
				$broken[] = TableSchemaPlan::pathOf($path, (string)$column['technicalName']);
			}
		}
		foreach ($parsed->children as $technicalName => $child) {
			$broken = [...$broken, ...$this->brokenColumns($child, $installed, TableSchemaPlan::pathOf($path, $technicalName))];
		}
		return $broken;
	}

	/**
	 * @param ColumnChanges $changes
	 * @return TablesSchemaColumnChanges
	 */
	private static function columnPreview(array $changes): array {
		return [
			'add' => array_map(self::summary(...), $changes['add']),
			'modify' => array_map(static fn (array $change): array => ['technicalName' => (string)$change['column']->getTechnicalName(), 'title' => $change['column']->getTitle(), 'changes' => $change['changes']], $changes['modify']),
			'remove' => array_map(static fn (Column $column): array => ['technicalName' => (string)$column->getTechnicalName(), 'title' => $column->getTitle(), 'type' => $column->getType(), 'subtype' => (string)$column->getSubtype()], $changes['remove']),
		];
	}

	/**
	 * The child tables the import would create and the ones it would change, at any depth.
	 *
	 * @return array{create: list<TablesSchemaNewChildTable>, change: list<TablesSchemaChildTableChanges>}
	 */
	private function childTablePreview(TableSchemaPlan $plan): array {
		$create = [];
		$change = [];
		foreach ($plan->create as $technicalName => $entry) {
			$create = [...$create, ...self::newChildTables($entry['child'], TableSchemaPlan::pathOf($plan->path, $technicalName))];
		}
		foreach ($plan->children as $child) {
			$change[] = [
				'path' => $child->path,
				'id' => $child->table->getId(),
				'title' => ['from' => $child->table->getTitle(), 'to' => $child->title()],
				'description' => ['from' => (string)$child->table->getDescription(), 'to' => $child->description()],
				'columns' => self::columnPreview($child->changes),
				'hasChanges' => $child->changesTable(),
			];
			$nested = $this->childTablePreview($child);
			$create = [...$create, ...$nested['create']];
			$change = [...$change, ...$nested['change']];
		}
		return ['create' => $create, 'change' => $change];
	}

	/**
	 * @return list<TablesSchemaNewChildTable>
	 */
	private static function newChildTables(ParsedTableSchema $child, string $path): array {
		$tables = [['path' => $path, 'title' => $child->title, 'columns' => array_map(self::summary(...), $child->columns)]];
		foreach ($child->children as $technicalName => $grandchild) {
			$tables = [...$tables, ...self::newChildTables($grandchild, TableSchemaPlan::pathOf($path, $technicalName))];
		}
		return $tables;
	}

	/**
	 * The relations to the child tables the import would create.
	 *
	 * @return list<TablesSchemaChildRelation>
	 */
	private function relationPreview(TableSchemaPlan $plan): array {
		$relations = [];
		foreach ($plan->create as $technicalName => $entry) {
			$relations = [...$relations, ...self::newRelations($plan->parsed, $technicalName, $entry['child'], TableSchemaPlan::pathOf($plan->path, $technicalName), $entry['column'])];
		}
		foreach ($plan->children as $child) {
			$relations = [...$relations, ...$this->relationPreview($child)];
		}
		return $relations;
	}

	/**
	 * A delete behaviour the schema does not state is the one an existing column has, and for a new
	 * relation to a child table cascade, as the import sets them.
	 *
	 * @param ?Column $existing the column the relation is, when it exists
	 * @return list<TablesSchemaChildRelation>
	 */
	private static function newRelations(ParsedTableSchema $parent, string $technicalName, ParsedTableSchema $child, string $path, ?Column $existing = null): array {
		$relations = [];
		foreach ($parent->columns as $column) {
			if ($column['technicalName'] !== $technicalName) {
				continue;
			}
			$settings = is_array($column['customSettings']) ? $column['customSettings'] : [];
			$relations[] = [
				'path' => $path,
				'title' => (string)$column['title'],
				'childTable' => $child->title,
				'multiple' => ($settings[Column::RELATION_MULTIPLE_ITEMS] ?? false) === true,
				'onDelete' => (string)($settings[Column::RELATION_ON_DELETE]
					?? ($existing?->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE) ?? Column::RELATION_DELETE_CASCADE)),
			];
		}
		foreach ($child->children as $name => $grandchild) {
			$relations = [...$relations, ...self::newRelations($child, $name, $grandchild, TableSchemaPlan::pathOf($path, $name))];
		}
		return $relations;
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

	private function schemaUrl(int $tableId): string {
		return $this->urlGenerator->linkToOCSRouteAbsolute('tables.TableSchema.export', ['id' => $tableId]);
	}

	private function badRequest(string $translatedMessage): BadRequestError {
		return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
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
