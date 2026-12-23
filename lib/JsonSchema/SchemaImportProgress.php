<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\JsonSchema;

use OCA\Tables\ResponseDefinitions;

/**
 * What an import of a schema has done so far, across the table and its child tables.
 *
 * @psalm-import-type TablesRelationTarget from ResponseDefinitions
 * @psalm-import-type TablesSchemaChildTableImport from ResponseDefinitions
 */
final class SchemaImportProgress {
	/** @var array<string, int> the ids of the tables the import created or changed, by RelationTargetService::importedNodeKey() */
	public array $importedNodes = [];
	/** @var list<array{path: string, columnId: int, reference: TablesRelationTarget}> the relations to point at their target once all tables exist */
	public array $relations = [];
	/** @var list<TablesSchemaChildTableImport> */
	public array $childTables = [];
	/** @var list<string> */
	public array $warnings = [];
}
