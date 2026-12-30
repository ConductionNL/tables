<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\Errors\RowValidationError;
use OCA\Tables\Helper\ConversionHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Model\RowExtension;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowObjectInput;
use OCA\Tables\Model\RowShape;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ContactService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationCellService;
use OCA\Tables\Service\RowAuditService;
use OCA\Tables\Service\RowLockService;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowObjectXmlShaper;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowRelationExtender;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesRow from ResponseDefinitions
 * @psalm-import-type TablesPublicRow from ResponseDefinitions
 * @psalm-import-type TablesRowPage from ResponseDefinitions
 * @psalm-import-type TablesRowAuditPage from ResponseDefinitions
 * @psalm-import-type TablesRowObject from ResponseDefinitions
 * @psalm-import-type TablesRowObjectPage from ResponseDefinitions
 * @psalm-import-type TablesRowValidationError from ResponseDefinitions
 * @psalm-import-type TablesRowLock from ResponseDefinitions
 * @psalm-import-type TablesRowInputValue from ResponseDefinitions
 * @psalm-import-type TablesRowSelfInput from ResponseDefinitions
 * @psalm-import-type TablesRowCellInput from ResponseDefinitions
 * @psalm-import-type RelationTargets from RowRelationExtender
 */
class RowOCSController extends AOCSController {

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		protected RowService $rowService,
		private readonly TableService $tableService,
		private readonly ViewService $viewService,
		private readonly FederationService $federationService,
		private readonly ApplicationService $contextService,
		private readonly PermissionsService $permissionsService,
		private readonly RowObjectSerializer $rowObjectSerializer,
		private readonly RowObjectXmlShaper $rowObjectXmlShaper,
		private readonly RowQueryResolver $rowQueryResolver,
		private readonly RowRelationExtender $rowRelationExtender,
		private readonly RowLockService $rowLockService,
		private readonly ContactService $contactService,
		private readonly RowAuditService $rowAuditService,
		private readonly CalendarItemService $calendarItemService,
		private readonly AggregateService $aggregateService,
		private readonly RelationCellService $relationCellService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Create a new row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to create a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param string|array<string, TablesRowInputValue|TablesRowSelfInput|null> $data The values of the row: keyed by column id, or with shape "object" keyed by technical name, as the object shape reads a row: a relation as the row id or the label of its target, where labels are checked before row ids and the first row with a matching label wins, so an integer is always a row id and a numeric string is tried as a label first, and an empty string clears it; a datetime as ISO 8601 to the minute, in the instance timezone when it has no offset (as it is read, or as YYYY-MM-DD HH:MM) and converted to it when it has one; a text as a string; a number with at most the decimals of its column (none when it sets none), stars as a whole number from 0 to 5 and progress from 0 to 100; a link as {title, url, providerId}, with the URL as title when it has none or an empty one, or as an http or https URL, with a provider the column allows (a column that allows none takes the provider "url"); a file as the id of a node, where {accessible: false}, as a file the user may not open reads, keeps the stored file; a new row gets the default of every column it leaves out, while a column given with an empty value stays empty; an @self block is ignored
	 * @param 'cells'|'object'|null $shape The shape of the data and of the returned row, defaults to "cells". The data is sent as JSON or form data; in an XML response a row in the object shape has an element per column, see the shape of getRow
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: Invalid request parameters or an unknown shape (nothing is written then), or with shape "object" the values that cannot be stored, per technical name; in XML errors has an element per technical name, by the rules of the object shape
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_CREATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function createRow(string $nodeCollection, int $nodeId, mixed $data, ?string $shape = null): DataResponse {
		try {
			$rowShape = RowShape::fromRequest($shape);
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		if (!is_array($data)) {
			return $this->handleBadRequestError(new BadRequestError('Cannot create row: data input is invalid.'));
		}

		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $viewId = null;
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			$tableId = $nodeId;
		} elseif ($iNodeType === Application::NODE_TYPE_VIEW) {
			$viewId = $nodeId;
		}

		if ($rowShape === RowShape::Object) {
			try {
				$newRowData = new RowObjectInput($data);
			} catch (\InvalidArgumentException $e) {
				return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
			}
		} else {
			$newRowData = new RowDataInput();
			foreach ($data as $key => $value) {
				$newRowData->add((int)$key, $value);
			}
		}

		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->createRow($table, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->createRow($view, $data) + ['uuid' => null]);
			}
			$response = new DataResponse($this->shapeRow($this->rowService->create($tableId, $viewId, $newRowData), $rowShape));
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
		} catch (RowValidationError $e) {
			return $this->rowValidationError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List the rows of a table or a view
	 *
	 * Filters, search and sort apply to the columns the table or view shows and to the meta
	 * fields, which every row carries; on a view they narrow its own filter, never widen it.
	 * Filter values and the search term are compared as given, placeholders such as @me only
	 * work in the view's own filter. Each row says who holds its edit lock: lock in the cells
	 * shape, lockedBy and lockedUntil in @self in the object shape.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to list the rows of a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param string|null $page The page to return, an integer of at least 1, defaults to 1
	 * @param string|null $offset The number of rows to skip, an alternative to page
	 * @param string|null $limit The number of rows per page, an integer of at least 1, defaults to 25, a limit above 500 is lowered to 500
	 * @param string|null $sort Comma separated technical names, column ids or meta fields (id, createdBy, createdAt, updatedBy, updatedAt), a minus sorts descending. A relation sorts by the value of the label column of its target row, as that column stores it (by the target row id when the labels of its target may not be read), and a relation without a target, or whose target no longer exists, as an empty cell; for a relation to a view only the rows inside the view count, a target outside it sorts as an empty cell. Defaults to the sort of the table or view
	 * @param string|null $search Words to look for in the text cells and the selection labels, and, once the search index of the table is built, the display names in user and group cells. A row matches when each word begins a word in one of these cells; when the search also holds words shorter than three characters or common words of the instance language, the search has to be written as given in one text cell or selection label, or its other words have to begin words in the row's user and group cells. A search in a script written without spaces (such as Chinese, Japanese or Thai), or in a table whose index is not built yet, looks for the text as written anywhere in a text cell or selection label
	 * @param string|null $fields Comma separated technical names or column ids of the columns to return, the metadata of a row is always returned
	 * @param array<string, string|array<string, string|list<string>>>|null $filter Filters as filter[field]=value or filter[field][operator]=value, all of which must match; an operator given a list (filter[field][operator][]=value, more than once) must match each value. A deep object in the query string (for example filter[age][is-greater-than]=30&filter[name]=jane), shown as a string because the API description cannot express nested query parameters. field is a technical name, a column id or a meta field; operator is one of the view filter operators that fit the field's type (without one: is-equal, or contains-item on multi-value columns; long and rich text need an operator such as contains); a value is compared as given and written as the column stores it: a decimal number; a row id for relations and id; YYYY-MM-DD HH:MM for date and time columns, YYYY-MM-DD for date columns, HH:MM for time columns; YYYY-MM-DD with an optional HH:MM or HH:MM:SS, after a space or a T, for createdAt and updatedAt, in UTC unless the time ends in Z or an offset such as +02:00 (written %2B02:00 in the query string, where + means a space), an exact moment, so compare those with is-greater-than and is-lower-than rather than is-equal; an option id for selections; true or false for checkboxes; a user, group or team id for usergroup columns, where is-equal matches a cell that holds only that id, whether as a user, a group or a team (an empty cell counts as the column default), and is-not-equal every other row
	 * @param 'cells'|'object'|null $shape The shape of the returned rows, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name and null without a value: datetimes with the offset of the instance timezone, links as {title, url, providerId}, relations as the row id of the target row (null when it no longer exists), files, as in the cells shape, as {id, name, mimetype}, or as {accessible: false} without name or id when the user may not open the file or it no longer exists, checkboxes as true or false (the column default when the row has no value), selections as the id of their option and multiple selections as a list of option ids, and the metadata in @self, with its times in UTC. In XML a row is an element holding <self/>, with the metadata as attributes and an attribute without a value left out, and an element per column named by its technical name; a name that is not an ASCII XML name (a letter or _, then letters, digits, _, . or -), or is element or self, becomes <element name="...">, which holds the value in <value> unless it is a list or an object, so there a scalar and an object with only a value property look the same (no column type gives such an object). null is an empty element with nil="true", unprefixed because xsi:nil would need a namespace declaration; an empty string or list is an empty element without it. Booleans are true and false, a list has an <element> per item and an object a child element per property, by the same rules
	 * @param string|null $extend Comma separated names of relation columns among the returned fields, as the object shape names them (the technical name, or column_{id} for a column without one), whose target rows are returned in place of their value: the whole target row in the object shape with its own @self, one level deep, so the relations of the target stay row ids; with the columns the user sees in the target table or view. Only a target the user can read is returned: a row of a target table the user can read, or a row inside a target view the user can read. Any other value stays as it is without extend. In the cells shape the value of the cell becomes the target; in XML a target is shaped as a row, with <self/> and an element per column
	 * @param string|null $filterGroups Groups of conditions as a view stores its filter, as JSON: [[{"columnId": 3, "operator": "is-equal", "value": "x"}]]. The conditions of a group all hold, and a row matches when one group does; the filter parameter applies on top
	 * @return DataResponse<Http::STATUS_OK, TablesRowPage|TablesRowObjectPage, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Rows returned
	 * 400: Invalid query parameters, an extend that names a field that is no returned relation column, or the table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function getRows(
		string $nodeCollection,
		int $nodeId,
		?string $page = null,
		?string $offset = null,
		?string $limit = null,
		?string $sort = null,
		?string $search = null,
		?string $fields = null,
		mixed $filter = null,
		?string $shape = null,
		?string $extend = null,
		?string $filterGroups = null,
	): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Listing rows is not supported for federated tables and views yet.');
			}
			try {
				$query = RowListQuery::createFromRequest($page, $offset, $limit, $sort, $search, $fields, $filter, $extend, $filterGroups);
				$rowShape = RowShape::fromRequest($shape);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}

			$found = $this->rowService->findPage($query, $tableId, $viewId, $this->userId);
			$targets = $this->rowRelationExtender->findTargets($found['rows'], $found['extendColumnIds'], $this->userId);
			$rowIds = array_values(array_map(static fn (Row2 $row): int => (int)$row->getId(), $found['rows']));
			$locks = $this->rowLockService->findActiveForRows($rowIds);
			$results = [];
			if ($rowShape === RowShape::Object) {
				foreach ($this->rowObjects($found['rows'], $targets) as $index => $row) {
					$results[] = $this->withLockInObject($row, $locks[$rowIds[$index]] ?? null);
				}
			} else {
				foreach ($this->rowsInCells($found['rows'], $targets) as $index => $row) {
					$results[] = $row + ['lock' => ($locks[$rowIds[$index]] ?? null)?->jsonSerialize()];
				}
			}
			$response = new DataResponse([
				'results' => $results,
				'total' => $found['total'],
				'limit' => $query->limit,
				'page' => $query->getPage(),
				'pages' => max(1, (int)ceil($found['total'] / $query->limit)),
			]);
			return $rowShape === RowShape::Object
				? $this->inResponseFormat($response, fn (array $page): array => ['results' => $this->rowObjectXmlShaper->shapeRows($page['results'])] + $page)
				: $response;
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] One number over the rows of a table or a view
	 *
	 * Counts the rows that match, or gives the sum, average, lowest or highest value of one
	 * number column over them. Only rows the user may read count; on a view its own filter
	 * applies and the filter given here narrows it.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to aggregate the rows of a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param 'count'|'sum'|'avg'|'min'|'max' $aggregate What to compute, defaults to count
	 * @param string|null $field Technical name or column id of the column to compute over, required for every aggregate but count
	 * @param string|null $search Words to look for, as for the rows listing
	 * @param array<string, string|array<string, string>>|null $filter Filters as for the rows listing
	 * @param string|null $groupBy One or two comma separated technical names, column ids or meta fields; with it the value is given per group of rows instead of once
	 * @param 'day'|'week'|'month'|'year'|null $bucket Puts the dates of the first groupBy field in buckets, for a timeseries
	 * @param string|null $filterGroups Groups of conditions as a view stores its filter, as JSON: [[{"columnId": 3, "operator": "is-equal", "value": "x"}]]. The conditions of a group all hold, and a row counts when one group does; the filter parameter applies on top
	 * @return DataResponse<Http::STATUS_OK, array{aggregate: string, field: ?string, value: int|float|null, rows: int, format: ?array{prefix: string, suffix: string, decimals: ?int}}|array{aggregate: string, field: ?string, groupBy: list<string>, bucket: ?string, groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Value returned
	 * 400: Invalid query parameters, or the table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/aggregate', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)'])]
	public function aggregate(
		string $nodeCollection,
		int $nodeId,
		string $aggregate = AggregateService::COUNT,
		?string $field = null,
		?string $search = null,
		mixed $filter = null,
		?string $groupBy = null,
		?string $bucket = null,
		?string $filterGroups = null,
	): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Aggregating rows is not supported for federated tables and views yet.');
			}
			if ($groupBy !== null) {
				return new DataResponse($this->aggregateService->grouped($tableId, $viewId, $filter, $search, $this->userId, $aggregate, $field, explode(',', $groupBy), $bucket, $filterGroups));
			}
			return new DataResponse($this->aggregateService->value($tableId, $viewId, $filter, $search, $this->userId, $aggregate, $field, $filterGroups));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to get a row from a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row
	 * @param 'cells'|'object'|null $shape The shape of the returned row, defaults to "cells". With "object" a row is one object with a property per column, in the column order of the table or view, keyed by its technical name and null without a value: datetimes with the offset of the instance timezone, links as {title, url, providerId}, relations as the row id of the target row (null when it no longer exists), files, as in the cells shape, as {id, name, mimetype}, or as {accessible: false} without name or id when the user may not open the file or it no longer exists, checkboxes as true or false (the column default when the row has no value), selections as the id of their option and multiple selections as a list of option ids, and the metadata in @self, with its times in UTC. In XML a row is an element holding <self/>, with the metadata as attributes and an attribute without a value left out, and an element per column named by its technical name; a name that is not an ASCII XML name (a letter or _, then letters, digits, _, . or -), or is element or self, becomes <element name="...">, which holds the value in <value> unless it is a list or an object, so there a scalar and an object with only a value property look the same (no column type gives such an object). null is an empty element with nil="true", unprefixed because xsi:nil would need a namespace declaration; an empty string or list is an empty element without it. Booleans are true and false, a list has an <element> per item and an object a child element per property, by the same rules
	 * @param string|null $extend Comma separated names of relation columns whose target rows are returned in place of their value, see the extend of getRows
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned, with its edit lock in lock, null when the row is not locked; with shape "object" in lockedBy and lockedUntil of @self
	 * 400: An unknown shape, an extend that names a field that is no relation column, or the table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function getRow(string $nodeCollection, int $nodeId, int $rowId, ?string $shape = null, ?string $extend = null): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			try {
				$rowShape = RowShape::fromRequest($shape);
				$extension = RowExtension::createFromRequest($extend);
			} catch (\InvalidArgumentException $e) {
				throw new BadRequestError($e->getMessage());
			}
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Getting a single row is not supported for federated tables and views.');
			}
			$row = $this->rowService->findInNode($rowId, $tableId, $viewId, $this->userId);
			$extendColumnIds = $this->rowQueryResolver->resolveExtension($extension, array_values($row->getColumnsByAlias()));
			$targets = $this->rowRelationExtender->findTargets([$row], $extendColumnIds, $this->userId);
			$shaped = $this->shapeRow($row, $rowShape, $targets);
			$lock = $this->rowLockService->findActive($rowId);
			if ($rowShape === RowShape::Object) {
				$shaped = $this->withLockInObject($shaped, $lock);
			} else {
				$shaped['lock'] = $lock?->jsonSerialize();
			}
			$response = new DataResponse($shaped);
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get the audit trail of a row in a table or a view
	 *
	 * Every create, update and delete of the row, newest first, with the user, the time and
	 * the changed cells with their old and new value, keyed by column id. Through a view only
	 * the changes to the columns of that view are returned, and an update that changed none of
	 * them is left out. The trail of a deleted row stays readable through its table.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to read the trail through a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row
	 * @param int $page The page to return, at least 1, defaults to 1
	 * @param int $limit The number of entries per page, at least 1, defaults to 25, a limit above 100 is lowered to 100
	 * @return DataResponse<Http::STATUS_OK, TablesRowAuditPage, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Entries returned
	 * 400: Invalid page or limit
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/audit', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function getRowAudit(string $nodeCollection, int $nodeId, int $rowId, int $page = 1, int $limit = RowAuditService::DEFAULT_LIMIT): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			return new DataResponse($this->rowAuditService->findPage($rowId, $tableId, $viewId, $this->userId, $page, $limit));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Update a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to update a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row to update
	 * @param string|list<TablesRowCellInput>|array<string, TablesRowInputValue|TablesRowSelfInput|null> $data The values to change: an object keyed by column id as for row create, or a list of objects with a columnId and a value, or with shape "object" an object keyed by technical name, as the object shape reads a row: a relation as the row id or the label of its target, where labels are checked before row ids and the first row with a matching label wins, so an integer is always a row id and a numeric string is tried as a label first, and an empty string clears it; a datetime as ISO 8601 to the minute, in the instance timezone when it has no offset (as it is read, or as YYYY-MM-DD HH:MM) and converted to it when it has one; a text as a string; a number with at most the decimals of its column (none when it sets none), stars as a whole number from 0 to 5 and progress from 0 to 100; a link as {title, url, providerId}, with the URL as title when it has none or an empty one, or as an http or https URL, with a provider the column allows (a column that allows none takes the provider "url"). A value that is the one its cell is read as is left as it is, so a row can be written back as it was read; to keep a change made by someone else since the row was read, either send only the properties that change, or send the @self block as it was read: when its updatedAt is not the time the row was last changed, nothing is written and the response is 409. The id and uuid in @self are ignored
	 * @param 'cells'|'object'|null $shape The shape of the data and of the returned row, defaults to "cells". The data is sent as JSON or form data; in an XML response a row in the object shape has an element per column, see the shape of getRow
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 *
	 * 200: Row updated
	 * 400: Invalid request parameters or an unknown shape (nothing is written then), or with shape "object" the values that cannot be stored, per technical name; in XML errors has an element per technical name, by the rules of the object shape
	 * 403: No permissions
	 * 404: Not found
	 * 409: With shape "object", the row was changed after the updatedAt given in @self
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function updateRow(string $nodeCollection, int $nodeId, int $rowId, mixed $data, ?string $shape = null): DataResponse {
		try {
			$rowShape = RowShape::fromRequest($shape);
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
		if (is_string($data)) {
			$data = json_decode($data, true);
		}
		if (!is_array($data)) {
			return $this->handleBadRequestError(new BadRequestError('Cannot update row: data input is invalid.'));
		}
		try {
			$values = $rowShape === RowShape::Object ? new RowObjectInput($data) : $data;
		} catch (\InvalidArgumentException $e) {
			return $this->handleBadRequestError(new BadRequestError($e->getMessage()));
		}
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->updateRow($table, $rowId, $data) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$this->refuseObjectShapeOnFederation($rowShape);
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->updateRow($view, $rowId, $data) + ['uuid' => null]);
			}
			$response = new DataResponse($this->shapeRow($this->rowService->updateSet($rowId, $viewId, $values, $this->userId, $tableId), $rowShape));
			return $rowShape === RowShape::Object ? $this->inResponseFormat($response, $this->rowObjectXmlShaper->shapeRow(...)) : $response;
		} catch (ConflictError $e) {
			return $this->handleConflictError($e);
		} catch (RowValidationError $e) {
			return $this->rowValidationError($e);
		} catch (RowLockedError $e) {
			return $this->handleRowLockedError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Take the edit lock of a row
	 *
	 * The lock is advisory: other users still read the row, but their saves are refused with 423
	 * until the lock expires or is released. Taking a lock the user already holds renews it.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is reached through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int|null $seconds How long the lock holds, defaults to 300, capped at the admin maximum (app config row_lock_max_seconds, 3600 by default)
	 * @return DataResponse<Http::STATUS_OK, TablesRowLock, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Lock taken
	 * 400: Invalid seconds
	 * 403: No permissions
	 * 404: Not found
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/lock', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function lockRow(string $nodeCollection, int $nodeId, int $rowId, ?int $seconds = null): DataResponse {
		return $this->lockResponse(fn () => new DataResponse($this->rowLockService->take($nodeId, $rowId, $this->userId, $seconds, $this->lockNodeType($nodeCollection))->jsonSerialize()));
	}

	/**
	 * [api v2] Extend the edit lock of a row held by the user
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is reached through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int|null $seconds How long the lock holds from now, defaults to 300, capped at the admin maximum
	 * @return DataResponse<Http::STATUS_OK, TablesRowLock, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Lock extended
	 * 400: Invalid seconds
	 * 403: No permissions
	 * 404: Not found, or the row is not locked
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/lock', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function extendRowLock(string $nodeCollection, int $nodeId, int $rowId, ?int $seconds = null): DataResponse {
		return $this->lockResponse(fn () => new DataResponse($this->rowLockService->extend($nodeId, $rowId, $this->userId, $seconds, $this->lockNodeType($nodeCollection))->jsonSerialize()));
	}

	/**
	 * [api v2] Release the edit lock of a row
	 *
	 * The holder and the managers of the table may release a lock. Releasing a row that is not
	 * locked succeeds.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is reached through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, array{lock: null}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Lock released
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: Not found
	 * 423: The row is locked by another user and the user does not manage the table
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[UserRateLimit(limit: 60, period: 60)]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/lock', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function unlockRow(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		return $this->lockResponse(function () use ($nodeCollection, $nodeId, $rowId): DataResponse {
			$this->rowLockService->release($nodeId, $rowId, $this->userId, $this->lockNodeType($nodeCollection));
			return new DataResponse(['lock' => null]);
		});
	}

	/**
	 * [api v2] Delete a row in a table or a view
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether to delete a row on a table or view
	 * @param int $nodeId The identifier of the targeted table or view
	 * @param int $rowId The identifier of the row to delete
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 *
	 * 200: Row deleted
	 * 403: No permissions
	 * 404: Not found
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_DELETE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function deleteRow(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $viewId = null;
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			$tableId = $nodeId;
		} elseif ($iNodeType === Application::NODE_TYPE_VIEW) {
			$viewId = $nodeId;
		}
		try {
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				$table = $this->tableService->find($nodeId, true);
				return new DataResponse($this->federationService->deleteRow($table, $rowId) + ['uuid' => null]);
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				$view = $this->viewService->find($nodeId, false, $this->userId);
				return new DataResponse($this->federationService->deleteRow($view, $rowId) + ['uuid' => null]);
			}
			return new DataResponse($this->rowService->delete($rowId, $viewId, $this->userId, $tableId)->jsonSerialize());
		} catch (RowLockedError $e) {
			return $this->handleRowLockedError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List the rows of a table or view of a context, both addressed by slug
	 *
	 * The user needs read access to the table or view, directly or through a context.
	 *
	 * @param string $contextSlug The slug of the context: lowercase letters, digits and underscores, starting with a letter
	 * @param string $nodeSlug The slug of the table or view within the context, by the same rule
	 * @param int|null $limit Limit the number of returned rows
	 * @param int|null $offset Skip this number of rows
	 * @return DataResponse<Http::STATUS_OK, list<TablesRow>|list<TablesPublicRow>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Rows returned; for a federated table or view, the rows of the remote link share, without tableId, createdBy and lastEditBy
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextSlug}/{nodeSlug}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextSlug}/{nodeSlug}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN], postfix: 'application')]
	public function indexContextRows(string $contextSlug, string $nodeSlug, ?int $limit = null, ?int $offset = null): DataResponse {
		try {
			[$nodeType, $nodeId] = $this->resolveContextNode($contextSlug, $nodeSlug, Application::PERMISSION_READ);
			[$tableId, $viewId] = $this->splitNodeId($nodeType, $nodeId);
			if ($tableId !== null && $this->federationService->isNodeFederated($tableId, 'table')) {
				return new DataResponse($this->federationService->getRows($this->tableService->find($tableId, true), $limit, $offset));
			}
			if ($viewId !== null && $this->federationService->isNodeFederated($viewId, 'view')) {
				return new DataResponse($this->federationService->getRows($this->viewService->find($viewId, false, $this->userId), $limit, $offset));
			}
			$rows = $viewId !== null
				? $this->rowService->findAllByView($viewId, $this->userId, $limit, $offset)
				: $this->rowService->findAllByTable((int)$tableId, $this->userId, $limit, $offset);
			return new DataResponse($this->rowService->formatRows($rows));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get a row of a table or view of a context, both addressed by slug
	 *
	 * The user needs read access to the table or view, directly or through a context.
	 *
	 * @param string $contextSlug The slug of the context: lowercase letters, digits and underscores, starting with a letter
	 * @param string $nodeSlug The slug of the table or view within the context, by the same rule
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned
	 * 400: The table or view is federated
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'], postfix: 'application')]
	public function showContextRow(string $contextSlug, string $nodeSlug, int $rowId): DataResponse {
		try {
			[$nodeType, $nodeId] = $this->resolveContextNode($contextSlug, $nodeSlug, Application::PERMISSION_READ);
			[$tableId, $viewId] = $this->splitNodeId($nodeType, $nodeId);
			if ($this->isFederated($tableId, $viewId)) {
				throw new BadRequestError('Getting a single row is not supported for federated tables and views.');
			}
			return new DataResponse($this->rowService->findInNode($rowId, $tableId, $viewId, $this->userId)->jsonSerialize());
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Create a row in a table or view of a context, both addressed by slug
	 *
	 * The user needs create access to the table or view, directly or through a context.
	 *
	 * @param string $contextSlug The slug of the context: lowercase letters, digits and underscores, starting with a letter
	 * @param string $nodeSlug The slug of the table or view within the context, by the same rule
	 * @param string|array<string, mixed> $data An array containing the column identifiers and their values
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Row returned; for a federated table or view, the row of the remote link share, without tableId, createdBy and lastEditBy
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextSlug}/{nodeSlug}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN])]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextSlug}/{nodeSlug}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN], postfix: 'application')]
	public function createContextRow(string $contextSlug, string $nodeSlug, mixed $data): DataResponse {
		try {
			[$nodeType, $nodeId] = $this->resolveContextNode($contextSlug, $nodeSlug, Application::PERMISSION_CREATE);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
		return $this->createRow($this->nodeCollection($nodeType), $nodeId, $data);
	}

	/**
	 * [api v2] Update a row in a table or view of a context, both addressed by slug
	 *
	 * The user needs update access to the table or view, directly or through a context.
	 *
	 * @param string $contextSlug The slug of the context: lowercase letters, digits and underscores, starting with a letter
	 * @param string $nodeSlug The slug of the table or view within the context, by the same rule
	 * @param int $rowId The identifier of the row to update
	 * @param string|array<string, mixed> $data An array containing the column identifiers and their values
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 *
	 * 200: Row updated; for a federated table or view, the row of the remote link share, without tableId, createdBy and lastEditBy
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: Not found
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'], postfix: 'application')]
	public function updateContextRow(string $contextSlug, string $nodeSlug, int $rowId, mixed $data): DataResponse {
		try {
			[$nodeType, $nodeId] = $this->resolveContextNode($contextSlug, $nodeSlug, Application::PERMISSION_UPDATE);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
		// the cells shape has no updatedAt to conflict with, but the row can be locked
		/** @var DataResponse<Http::STATUS_OK, TablesRow|TablesRowObject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}> $response */
		$response = $this->updateRow($this->nodeCollection($nodeType), $nodeId, $rowId, $data);
		return $response;
	}

	/**
	 * [api v2] Delete a row in a table or view of a context, both addressed by slug
	 *
	 * The user needs delete access to the table or view, directly or through a context.
	 *
	 * @param string $contextSlug The slug of the context: lowercase letters, digits and underscores, starting with a letter
	 * @param string $nodeSlug The slug of the table or view within the context, by the same rule
	 * @param int $rowId The identifier of the row to delete
	 * @return DataResponse<Http::STATUS_OK, TablesRow|TablesPublicRow, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>
	 *
	 * 200: Row deleted; for a federated table or view, the row of the remote link share, without tableId, createdBy and lastEditBy
	 * 403: No permissions
	 * 404: Not found
	 * 423: The row is locked by another user, who is named in lock
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/contexts/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/applications/{contextSlug}/{nodeSlug}/{rowId}', requirements: ['contextSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'nodeSlug' => TechnicalNameValidator::ROUTE_PATTERN, 'rowId' => '(\d+)'], postfix: 'application')]
	public function deleteContextRow(string $contextSlug, string $nodeSlug, int $rowId): DataResponse {
		try {
			[$nodeType, $nodeId] = $this->resolveContextNode($contextSlug, $nodeSlug, Application::PERMISSION_DELETE);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
		return $this->deleteRow($this->nodeCollection($nodeType), $nodeId, $rowId);
	}

	/**
	 * Resolves a node of an application by slug and runs the checks that
	 * PermissionMiddleware runs before the id routes: a node the user cannot
	 * access is not found, a missing row permission is forbidden.
	 *
	 * @return array{0: int, 1: int} the node type and the node id
	 * @throws NotFoundError|PermissionError|InternalError|\OCP\DB\Exception
	 */
	private function resolveContextNode(string $contextSlug, string $nodeSlug, int $permission): array {
		$nodeRelation = $this->contextService->resolveNode($contextSlug, $nodeSlug, $this->userId);
		$nodeType = $nodeRelation->getNodeType();
		$nodeId = $nodeRelation->getNodeId();

		if (!$this->permissionsService->canAccessNodeById($nodeType, $nodeId, $this->userId)) {
			throw new NotFoundError('The application ' . $contextSlug . ' has no table or view with the slug ' . $nodeSlug . '.');
		}
		$isView = $nodeType === Application::NODE_TYPE_VIEW;
		$isAllowed = match ($permission) {
			Application::PERMISSION_CREATE => $this->permissionsService->canCreateRowsById($nodeType, $nodeId, $this->userId),
			Application::PERMISSION_UPDATE => $isView
				? $this->permissionsService->canUpdateRowsByViewId($nodeId, $this->userId)
				: $this->permissionsService->canUpdateRowsByTableId($nodeId, $this->userId),
			Application::PERMISSION_DELETE => $isView
				? $this->permissionsService->canDeleteRowsByViewId($nodeId, $this->userId)
				: $this->permissionsService->canDeleteRowsByTableId($nodeId, $this->userId),
			default => true,
		};
		if (!$isAllowed) {
			throw new PermissionError('You are not allowed to change rows of the table or view ' . $nodeSlug . '.');
		}
		return [$nodeType, $nodeId];
	}

	/**
	 * @return array{0: ?int, 1: ?int} the table id and the view id, one of them null
	 */
	private function splitNodeId(int $nodeType, int $nodeId): array {
		return match ($nodeType) {
			Application::NODE_TYPE_TABLE => [$nodeId, null],
			Application::NODE_TYPE_VIEW => [null, $nodeId],
			default => [null, null],
		};
	}

	/**
	 * The collection name of the id routes for a node type, so a slug route
	 * runs the same create, update and delete as its id route.
	 *
	 * @return 'tables'|'views'
	 */
	private function nodeCollection(int $nodeType): string {
		return $nodeType === Application::NODE_TYPE_VIEW ? 'views' : 'tables';
	}

	/**
	 * OCS answers in XML unless the format parameter or else the Accept header asks for JSON.
	 */
	private function isXmlResponse(): bool {
		return $this->request->getFormat() !== 'json';
	}

	/**
	 * @param RelationTargets $targets the targets of extended relations
	 * @return TablesRow|TablesRowObject
	 * @throws InternalError
	 */
	private function shapeRow(Row2 $row, RowShape $rowShape, array $targets = []): array {
		if ($rowShape === RowShape::Cells) {
			return $this->rowsInCells([$row], $targets)[0];
		}
		return $this->rowRelationExtender->extendObjects([$this->rowObjectSerializer->serialize($row)], [$row], $targets)[0];
	}

	/**
	 * @return 'table'|'view'
	 */
	private function lockNodeType(string $nodeCollection): string {
		return $nodeCollection === 'views' ? 'view' : 'table';
	}

	/**
	 * A row in the object shape with the holder and end of its lock in @self.
	 *
	 * @param TablesRowObject $row
	 * @return TablesRowObject
	 */
	private function withLockInObject(array $row, ?RowLock $lock): array {
		$serialized = $lock?->jsonSerialize();
		$row['@self']['lockedBy'] = $serialized['userId'] ?? null;
		$row['@self']['lockedUntil'] = $serialized['expiresAt'] ?? null;
		return $row;
	}

	/**
	 * @param Row2[] $rows
	 * @param RelationTargets $targets
	 * @return list<TablesRow>
	 */
	private function rowsInCells(array $rows, array $targets): array {
		$cellTargets = $this->isXmlResponse()
			? array_map(fn (array $targetsOfColumn): array => array_map($this->rowObjectXmlShaper->shapeRow(...), $targetsOfColumn), $targets)
			: $targets;
		return array_values(array_map(
			fn (Row2 $row): array => $this->rowRelationExtender->extendCells(
				$this->calendarItemService->resolveCells(
					$this->contactService->resolveCells($row->jsonSerialize(), $this->contactColumnIds($row), $this->userId),
					$this->calendarColumnIds($row),
					$this->userId,
				),
				$cellTargets,
			),
			$rows,
		));
	}

	/**
	 * @param Row2[] $rows
	 * @param RelationTargets $targets
	 * @return list<TablesRowObject>
	 * @throws InternalError
	 */
	private function rowObjects(array $rows, array $targets = []): array {
		$rows = array_values($rows);
		return $this->rowRelationExtender->extendObjects($this->rowObjectSerializer->serializeAll($rows), $rows, $targets);
	}

	/**
	 * @return DataResponse<Http::STATUS_BAD_REQUEST, TablesRowValidationError, array{}>
	 */
	private function rowValidationError(RowValidationError $e): DataResponse {
		return $this->inResponseFormat($this->handleRowValidationError($e), $this->rowObjectXmlShaper->shapeValidationError(...));
	}

	/**
	 * The response in the format OCS renders: for XML, its data, which is in the object
	 * shape, is replaced by the form RowObjectXmlShaper gives it. The declared data type of
	 * the response describes the JSON form, so it does not describe the data then.
	 *
	 * @template TResponse of DataResponse
	 * @param TResponse $response
	 * @param \Closure(mixed): array<array-key, mixed> $shapeForXml
	 * @return TResponse
	 */
	private function inResponseFormat(DataResponse $response, \Closure $shapeForXml): DataResponse {
		if ($this->isXmlResponse()) {
			$response->setData($shapeForXml($response->getData()));
		}
		return $response;
	}

	/**
	 * @throws BadRequestError when a federated table or view is written in the object shape
	 */
	private function refuseObjectShapeOnFederation(RowShape $rowShape): void {
		if ($rowShape === RowShape::Object) {
			throw new BadRequestError('The object shape is not supported for federated tables and views.');
		}
	}

	/**
	 * @template T of DataResponse
	 * @param \Closure(): T $action
	 * @return T|DataResponse<Http::STATUS_LOCKED, array{message: string, lock: TablesRowLock}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	private function lockResponse(\Closure $action): DataResponse {
		try {
			return $action();
		} catch (RowLockedError $e) {
			return $this->handleRowLockedError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @return list<int>
	 */
	private function contactColumnIds(Row2 $row): array {
		$columnIds = [];
		foreach ($row->getColumnsByAlias() as $column) {
			if ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_CONTACT) {
				$columnIds[] = $column->getId();
			}
		}
		return $columnIds;
	}

	/**
	 * @return list<int>
	 */
	private function calendarColumnIds(Row2 $row): array {
		$columnIds = [];
		foreach ($row->getColumnsByAlias() as $column) {
			if ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_CALENDAR) {
				$columnIds[] = $column->getId();
			}
		}
		return $columnIds;
	}

	/**
	 * @param 'tables'|'views' $nodeCollection
	 * @return array{0: ?int, 1: ?int} the table id and the view id, one of them is null
	 */
	private function splitNode(string $nodeCollection, int $nodeId): array {
		$iNodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		if ($iNodeType === Application::NODE_TYPE_TABLE) {
			return [$nodeId, null];
		}
		if ($iNodeType === Application::NODE_TYPE_VIEW) {
			return [null, $nodeId];
		}
		return [null, null];
	}

	private function isFederated(?int $tableId, ?int $viewId): bool {
		if ($tableId !== null) {
			return $this->federationService->isNodeFederated($tableId, 'table');
		}
		return $viewId !== null && $this->federationService->isNodeFederated($viewId, 'view');
	}

	/**
	 * [api v2] Point the relation cell of a row at another row
	 *
	 * @param int $tableId The table that holds the row and the relation column
	 * @param int $rowId The row whose relation cell is set
	 * @param int $columnId The relation column
	 * @param int $target The id of the row the cell points at, a row of the column's target
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Relation set, the row is returned
	 * 400: Not a relation column, or the target is not a row of its target
	 * 403: No permission to update rows of the table
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, type: Application::NODE_TYPE_TABLE, idParam: 'tableId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/tables/{tableId}/rows/{rowId}/relations/{columnId}', requirements: ['tableId' => '(\d+)', 'rowId' => '(\d+)', 'columnId' => '(\d+)'])]
	public function setRelation(int $tableId, int $rowId, int $columnId, int $target): DataResponse {
		return $this->writeRelation($tableId, $rowId, $columnId, $target);
	}

	/**
	 * [api v2] Clear the relation cell of a row; neither row is deleted
	 *
	 * @param int $tableId The table that holds the row and the relation column
	 * @param int $rowId The row whose relation cell is cleared
	 * @param int $columnId The relation column
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Relation cleared, the row is returned
	 * 400: Not a relation column, or the column is mandatory
	 * 403: No permission to update rows of the table
	 * 404: Not found
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, type: Application::NODE_TYPE_TABLE, idParam: 'tableId')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/tables/{tableId}/rows/{rowId}/relations/{columnId}', requirements: ['tableId' => '(\d+)', 'rowId' => '(\d+)', 'columnId' => '(\d+)'])]
	public function clearRelation(int $tableId, int $rowId, int $columnId): DataResponse {
		return $this->writeRelation($tableId, $rowId, $columnId, null);
	}

	/**
	 * @return DataResponse<Http::STATUS_OK, TablesRow, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, array{message: string}|TablesRowValidationError, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	private function writeRelation(int $tableId, int $rowId, int $columnId, ?int $target): DataResponse {
		try {
			$row = $this->relationCellService->set($tableId, $rowId, $columnId, $target, $this->userId);
			return new DataResponse($this->shapeRow($row, RowShape::Cells));
		} catch (RowValidationError $e) {
			return $this->rowValidationError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}
}
