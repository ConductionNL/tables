<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ChildTablePermissionError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\SchemaImportConflictError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\TableSchemaService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Tables as JSON Schema 2020-12, for clients and tools that describe objects that way.
 *
 * @psalm-import-type TablesFormatPackItem from ResponseDefinitions
 * @psalm-import-type TablesSchemaImport from ResponseDefinitions
 * @psalm-import-type TablesSchemaChanges from ResponseDefinitions
 */
class TableSchemaController extends AOCSController {
	public const SCHEMA_CONTENT_TYPE = 'application/schema+json; charset=utf-8';

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly TableSchemaService $schemaService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Export a table as JSON Schema
	 *
	 * The schema describes a row in the object shape: one property per column, under the name the
	 * object shape gives the column, with the values the column holds as the object shape reads and
	 * writes them (a relation holds the row id of its target), and the row's metadata in @self,
	 * which is read-only and not required. A column that is not mandatory may hold null. Standard
	 * keywords carry what JSON Schema can express; the rest travels in x-tables-* keywords, so the
	 * export imports back without loss; @self becomes no column. The schema is the response itself, as
	 * application/schema+json without the OCS envelope and whatever the requested format, so its
	 * $id resolves to it.
	 *
	 * The target of a relation column is in x-tables-relation-target: its type (table or view) and
	 * uuid, the slugs of the application and of the target in it when the table and the target share
	 * exactly one application and the slugs were given (not the automatic application_<id>, table_<id> or
	 * view_<id>), and the uuid and technical name of its label column. A relation with one target is
	 * a uuid, a relation with several targets a list of unique uuids. What a delete does to linked
	 * rows, relationOnDelete and relationOnTargetDelete, is in x-tables-custom-settings, also when it
	 * unlinks.
	 *
	 * An array column is a list whose items describe one element as a column of the element type,
	 * with its format, and whose maxItems is the number of elements a cell can hold.
	 *
	 * A relation to a child table, created by importing a nested object or list of objects, holds
	 * the schema of the child table: a nested object for a relation with one target, a list of
	 * objects for one with several. x-tables-child-table has the uuid, title, description and emoji
	 * of the child table and the technical name of the column the relation shows. A child table
	 * the user cannot read, or one the relation is already nested in, is a reference as above.
	 *
	 * The schema describes rows as they are read without extend. A relation that a row listing
	 * extends holds the target row in the object shape, with its own @self, in place of the row id,
	 * which this schema does not describe.
	 *
	 * @param int $id Table ID
	 * @return JSONResponse<Http::STATUS_OK, array<string, mixed>, array{'Content-Type': string}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: JSON Schema of the table
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: Application::NODE_TYPE_TABLE, idParam: 'id')]
	public function export(int $id): JSONResponse|DataResponse {
		try {
			$response = new JSONResponse($this->schemaService->export($id, $this->userId), Http::STATUS_OK, ['Content-Type' => self::SCHEMA_CONTENT_TYPE]);
			// JSONResponse sets application/json after the headers it is given
			$response->addHeader('Content-Type', self::SCHEMA_CONTENT_TYPE);
			return $response;
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception|InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Create a table from a JSON Schema
	 *
	 * Accepts JSON Schema 2020-12 and draft-07. When an administrator imports, format definitions
	 * the schema carries are installed as custom formats when they are missing, and when one
	 * differs from an installed format, the administrator gets 409 with those formats and chooses
	 * with resolution[{technicalName}]=keep or replace. For anyone else no format is installed or
	 * changed and a warning says so. Columns whose format stays missing keep it and are broken.
	 *
	 * A relation target is resolved by uuid, then by the slugs of its application and of itself in it,
	 * and only to a table or view the user can read; a relation to the table the schema was exported
	 * from points at the new table. A target that does not resolve leaves the column without one and
	 * is listed in unresolvedRelations; an x-tables-relation-target that is no valid reference is
	 * refused. A property with x-tables-relation-target is a relation: a list holds several targets,
	 * a string one, also in a schema exported before relations could hold several targets. A
	 * relation unlinks when its x-tables-custom-settings have no relationOnDelete or
	 * relationOnTargetDelete; another value than unlink, cascade or restrict is refused.
	 * relationOnTargetDelete may only be cascade or restrict when the user may delete rows in the
	 * target.
	 *
	 * A nested object becomes a relation to one row of a new child table, a list of objects a
	 * relation to several; a list of strings, numbers or dates becomes an array column. A child
	 * table gets its title from x-tables-child-table, else from the property, else from the parent
	 * table and the property name. Deleting a row deletes its child rows, unless
	 * x-tables-custom-settings say otherwise. References within the schema, such as
	 * #/$defs/Address, are followed; objects nest at most 5 levels deep. The created child tables
	 * are in childTables, and columns of child tables are named by their path, such as
	 * address.street. When anything fails, nothing is created.
	 *
	 * @param array<string, mixed> $schema The JSON Schema of the table
	 * @param array<string, string> $resolution keep or replace, by technical name of a format
	 * @return DataResponse<Http::STATUS_OK, TablesSchemaImport, array{}>|DataResponse<Http::STATUS_CONFLICT, array{message: string, conflicts: list<TablesFormatPackItem>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Table created
	 * 400: The schema cannot be imported, with the property that is the reason
	 * 409: Formats would change and have no resolution
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function importAsNewTable(array $schema, array $resolution = []): DataResponse {
		try {
			return new DataResponse($this->schemaService->importAsNewTable($schema, $resolution, $this->userId));
		} catch (FormatImportConflictError $e) {
			return $this->conflictResponse($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Preview importing a JSON Schema into a table
	 *
	 * Shows the columns that would be added, changed and removed, the format definitions that would
	 * be installed or conflict, the columns that would be broken and the relations whose target would
	 * not resolve, without changing anything. Columns are matched by x-tables-uuid and otherwise by
	 * technical name. A relation delete behaviour the schema does not state is no change. Only for
	 * an administrator, whose import can change formats, does each format say how many columns use
	 * it and how many stored values would fail the changed definition (up to 1000); for anyone else
	 * columnsCount and failingValuesCount are null.
	 *
	 * A nested object or list of objects matched to a relation column applies to the child table
	 * the column points at: childTables.change shows what changes there, the same way. One matched
	 * to a relation to a table that is not its child table is refused. A new one creates a child
	 * table: childTables.create lists them and relations the relations to them. Changing a child
	 * table needs manage permission on it; without it the preview is refused.
	 *
	 * @param int $id Table ID
	 * @param array<string, mixed> $schema The JSON Schema of the table
	 * @return DataResponse<Http::STATUS_OK, TablesSchemaChanges, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: What the import would change
	 * 400: The schema cannot be imported, with the property that is the reason
	 * 403: No permissions, also on a child table the import would change
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: Application::NODE_TYPE_TABLE, idParam: 'id')]
	public function previewChanges(int $id, array $schema): DataResponse {
		try {
			return new DataResponse($this->schemaService->previewChanges($id, $schema, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (ChildTablePermissionError $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception|InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Import a JSON Schema into a table
	 *
	 * Applies what the preview shows: columns the schema has are changed and new ones are added.
	 * Columns it does not have are removed with their values, so removeColumns has to list exactly
	 * those columns: by technical name, and in child tables by path such as address.street, as the
	 * preview gives them; otherwise nothing changes and 409 lists them in removeColumns. Formats and relation targets are handled as when creating a
	 * table; a relation to the table the schema was exported from points at this table, and a
	 * relation column without x-tables-relation-target keeps the target it has. A relation with
	 * several targets cannot become one with a single target while a row holds more than one.
	 * An existing relation keeps its relationOnDelete and relationOnTargetDelete when the schema does
	 * not state them, as in a schema exported before relations had them. relationOnTargetDelete may
	 * only become cascade or restrict, or point at another target, when the user may delete rows in
	 * the target.
	 *
	 * Child tables are changed and created as the preview shows. The child table of a removed
	 * relation column stays. When anything fails, nothing is changed.
	 *
	 * @param int $id Table ID
	 * @param array<string, mixed> $schema The JSON Schema of the table
	 * @param array<string, string> $resolution keep or replace, by technical name of a format
	 * @param list<string> $removeColumns Technical names, or paths in child tables, of the columns the import removes, confirming their removal
	 * @return DataResponse<Http::STATUS_OK, TablesSchemaImport, array{}>|DataResponse<Http::STATUS_CONFLICT, array{message: string, conflicts: list<TablesFormatPackItem>, removeColumns: list<string>}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Table changed
	 * 400: The schema cannot be imported, with the property that is the reason
	 * 403: No permissions, also on a child table the import would change
	 * 404: Not found
	 * 409: Columns would be removed without being listed in removeColumns, or formats would change and have no resolution
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: Application::NODE_TYPE_TABLE, idParam: 'id')]
	public function importIntoTable(int $id, array $schema, array $resolution = [], array $removeColumns = []): DataResponse {
		try {
			return new DataResponse($this->schemaService->importIntoTable($id, $schema, $resolution, array_values(array_filter($removeColumns, is_string(...))), $this->userId));
		} catch (SchemaImportConflictError $e) {
			return new DataResponse([
				'message' => $e->removalConfirmed
					? $this->n->n('%n format in the schema differs from the installed one; choose to keep or replace it.', '%n formats in the schema differ from the installed ones; choose to keep or replace each.', count($e->conflicts))
					: $this->n->n('The import removes %n column with its values; list it in removeColumns to confirm.', 'The import removes %n columns with their values; list them in removeColumns to confirm.', count($e->removeColumns)),
				'conflicts' => $e->conflicts,
				'removeColumns' => $e->removeColumns,
			], Http::STATUS_CONFLICT);
		} catch (FormatImportConflictError $e) {
			// a format changed between the check and the installation
			return new DataResponse([...$this->conflictResponse($e)->getData(), 'removeColumns' => []], Http::STATUS_CONFLICT);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (ChildTablePermissionError $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception|InternalError $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @return DataResponse<Http::STATUS_CONFLICT, array{message: string, conflicts: list<TablesFormatPackItem>}, array{}>
	 */
	private function conflictResponse(FormatImportConflictError $e): DataResponse {
		return new DataResponse([
			'message' => $this->n->n('%n format in the schema differs from the installed one; choose to keep or replace it.', '%n formats in the schema differ from the installed ones; choose to keep or replace each.', count($e->conflicts)),
			'conflicts' => $e->conflicts,
		], Http::STATUS_CONFLICT);
	}
}
