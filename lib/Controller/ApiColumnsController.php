<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Constants\ColumnType;
use OCA\Tables\Db\Column;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\ArrayColumnSettings;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ShareService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesColumn from ResponseDefinitions
 */
class ApiColumnsController extends ACommonColumnsOCSController {

	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		ColumnService $service,
		IL10N $n,
		string $userId,
		protected ShareService $shareService,
	) {
		parent::__construct($request, $logger, $n, $userId);
		$this->service = $service;
	}

	/**
	 * [api v2] Get all columns for a table or a view
	 *
	 * Return an empty array if no columns were found
	 *
	 * @param int $nodeId Node ID
	 * @param 'table'|'view' $nodeType Node type
	 * @return DataResponse<Http::STATUS_OK, list<TablesColumn>,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: View deleted
	 * 400: Invalid input arguments
	 *
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_READ)]
	public function index(int $nodeId, string $nodeType): DataResponse {
		try {
			$columns = $this->getColumnsFromTableOrView($nodeType, $nodeId);

			return new DataResponse($this->service->formatColumns($columns));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
	}

	/**
	 * [api v2] Get a column object
	 *
	 * @param int $id Column ID
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column returned
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	public function show(int $id): DataResponse {
		try {
			return new DataResponse($this->service->find($id)->jsonSerialize());
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}

	/**
	 * [api v2] Delete a column
	 *
	 * Removes the column's cells, its place in views and the column itself in one
	 * transaction.
	 *
	 * @param int $id Column ID
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column deleted
	 * 403: No permissions
	 * 404: Not found
	 * 409: A relation column labels its rows with this column
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function destroy(int $id): DataResponse {
		try {
			$this->service->assertNotARelationLabel($id, $this->userId);
			return new DataResponse($this->service->delete($id, false, $this->userId)->jsonSerialize());
		} catch (ConflictError $e) {
			return $this->handleConflictError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}

	/**
	 * [api v2] Update a number column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param float|null $numberDefault Default value for new rows
	 * @param int|null $numberDecimals Decimals
	 * @param string|null $numberPrefix Prefix
	 * @param string|null $numberSuffix Suffix
	 * @param float|null $numberMin Min
	 * @param float|null $numberMax Max
	 * @param 'progress'|'stars'|null $subtype Subtype of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a number column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateNumberColumn(int $id, ?string $title = null, ?string $technicalName = null, ?float $numberDefault = null, ?int $numberDecimals = null, ?string $numberPrefix = null, ?string $numberSuffix = null, ?float $numberMin = null, ?float $numberMax = null, ?string $subtype = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		$unreadable = $this->unreadableNumberSetting();
		if ($unreadable !== null) {
			return $this->handleBadRequestError(new BadRequestError($unreadable . ' must be a number.'));
		}
		return $this->updateOfType($id, ColumnType::NUMBER, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			subtype: $subtype,
			mandatory: $mandatory,
			description: $description,
			numberDefault: $numberDefault,
			numberMin: $numberMin,
			numberMax: $numberMax,
			numberDecimals: $numberDecimals,
			numberPrefix: $numberPrefix,
			numberSuffix: $numberSuffix,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a text column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $textDefault Default
	 * @param string|null $textAllowedPattern Allowed regex pattern
	 * @param int|null $textMaxLength Max raw text length
	 * @param bool|null $textUnique Whether the text value must be unique
	 * @param string|null $subtype Subtype of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a text column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateTextColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $textDefault = null, ?string $textAllowedPattern = null, ?int $textMaxLength = null, ?bool $textUnique = null, ?string $subtype = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		return $this->updateOfType($id, ColumnType::TEXT, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			subtype: $subtype,
			mandatory: $mandatory,
			description: $description,
			textDefault: $textDefault,
			textAllowedPattern: $textAllowedPattern,
			textMaxLength: $textMaxLength,
			textUnique: $textUnique,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a selection column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $selectionOptions Json array{id: int, label: string} with options that can be selected, eg [{"id": 1, "label": "first"},{"id": 2, "label": "second"}]
	 * @param string|null $selectionDefault Json int|list<int> for default selected option(s), eg 5 or ["1", "8"]
	 * @param string|null $subtype Subtype of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a selection column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateSelectionColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $selectionOptions = null, ?string $selectionDefault = null, ?string $subtype = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		return $this->updateOfType($id, ColumnType::SELECTION, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			subtype: $subtype,
			mandatory: $mandatory,
			description: $description,
			selectionOptions: $selectionOptions,
			selectionDefault: $selectionDefault,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a datetime column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param 'today'|'now'|null $datetimeDefault For a subtype 'date' you can set 'today'. For a main type or subtype 'time' you can set to 'now'.
	 * @param string|null $subtype Subtype of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a datetime column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateDatetimeColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $datetimeDefault = null, ?string $subtype = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		return $this->updateOfType($id, ColumnType::DATETIME, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			subtype: $subtype,
			mandatory: $mandatory,
			description: $description,
			datetimeDefault: $datetimeDefault,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a usergroup column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $usergroupDefault Json array{id: string, type: int}, eg [{"id": "admin", "type": 0}, {"id": "user1", "type": 0}]
	 * @param bool|null $usergroupMultipleItems Whether you can select multiple users or/and groups
	 * @param bool|null $usergroupSelectUsers Whether you can select users
	 * @param bool|null $usergroupSelectGroups Whether you can select groups
	 * @param bool|null $usergroupSelectTeams Whether you can select teams
	 * @param bool|null $showUserStatus Whether to show the user's status
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a usergroup column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateUsergroupColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $usergroupDefault = null, ?bool $usergroupMultipleItems = null, ?bool $usergroupSelectUsers = null, ?bool $usergroupSelectGroups = null, ?bool $usergroupSelectTeams = null, ?bool $showUserStatus = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		return $this->updateOfType($id, ColumnType::PEOPLE, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			mandatory: $mandatory,
			description: $description,
			usergroupDefault: $usergroupDefault,
			usergroupMultipleItems: $usergroupMultipleItems,
			usergroupSelectUsers: $usergroupSelectUsers,
			usergroupSelectGroups: $usergroupSelectGroups,
			usergroupSelectTeams: $usergroupSelectTeams,
			showUserStatus: $showUserStatus,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a tag column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a tag column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateTagColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $description = null, ?bool $mandatory = null, array $customSettings = []): DataResponse {
		return $this->updateOfType($id, ColumnType::TAG, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			mandatory: $mandatory,
			description: $description,
			customSettings: json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a json column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a json column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateJsonColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $description = null, ?bool $mandatory = null, ?array $customSettings = null): DataResponse {
		return $this->updateOfType($id, ColumnType::JSON, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			mandatory: $mandatory,
			description: $description,
			customSettings: $customSettings === null ? null : json_encode($customSettings),
		));
	}

	/**
	 * [api v2] Update a file column
	 *
	 * @param int $id Column ID
	 * @param string|null $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $description Description
	 * @param bool|null $mandatory Is mandatory
	 * @param array<string, mixed> $customSettings Custom settings for the column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column updated
	 * 400: Invalid request data, or the column is not a file column
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, type: 'column', idParam: 'id')]
	public function updateFileColumn(int $id, ?string $title = null, ?string $technicalName = null, ?string $description = null, ?bool $mandatory = null, ?array $customSettings = null): DataResponse {
		return $this->updateOfType($id, ColumnType::FILE, new ColumnDto(
			title: $title,
			technicalName: $technicalName,
			mandatory: $mandatory,
			description: $description,
			customSettings: $customSettings === null ? null : json_encode($customSettings),
		));
	}

	/**
	 * The first number setting the request sends that is not a number, or null. The framework
	 * casts such a value to 0 before the controller sees it, so the raw request is read.
	 */
	private function unreadableNumberSetting(): ?string {
		foreach (['numberDefault' => false, 'numberMin' => false, 'numberMax' => false, 'numberDecimals' => true] as $name => $wholeNumber) {
			$value = $this->request->getParam($name);
			if ($value === null || $value === '') {
				continue;
			}
			$valid = $wholeNumber ? filter_var($value, FILTER_VALIDATE_INT) !== false : is_numeric($value);
			if (!$valid) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * The fields the request sends as null, as opposed to leaving them out.
	 *
	 * @return list<string>
	 */
	private function sentAsNull(): array {
		return array_values(array_map('strval', array_keys(array_filter($this->request->getParams(), static fn (mixed $value): bool => $value === null))));
	}

	/**
	 * Updates a column through the route of its own type; a route of another type is refused.
	 * A field the request leaves out keeps its stored value; a setting sent as null is cleared.
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 */
	private function updateOfType(int $id, ColumnType $type, ColumnDto $columnDto): DataResponse {
		try {
			$column = $this->service->find($id);
			if ($column->getType() !== $type->value) {
				throw new BadRequestError('Column ' . $id . ' is not a ' . $type->value . ' column.');
			}
			return new DataResponse($this->service->update($id, $this->userId, $columnDto->keepingUnsentFrom($column, $this->sentAsNull()))->jsonSerialize());
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		}
	}

	/**
	 * [api v2] Create new numbered column
	 *
	 * Specify a subtype to use any special numbered column
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param float|null $numberDefault Default value for new rows
	 * @param int|null $numberDecimals Decimals
	 * @param string|null $numberPrefix Prefix
	 * @param string|null $numberSuffix Suffix
	 * @param float|null $numberMin Min
	 * @param float|null $numberMax Max
	 * @param 'progress'|'stars'|null $subtype Subtype for the new column
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 * @param string|null $valueFormat Technical name of the format that values are checked against
	 *
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	public function createNumberColumn(int $baseNodeId, string $title, ?string $technicalName, ?float $numberDefault, ?int $numberDecimals, ?string $numberPrefix, ?string $numberSuffix, ?float $numberMin, ?float $numberMax, ?string $subtype = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = [], ?string $valueFormat = null): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::NUMBER->value,
					subtype: $subtype,
					mandatory: $mandatory,
					description: $description,
					numberDefault: $numberDefault,
					numberMin: $numberMin,
					numberMax: $numberMax,
					numberDecimals: $numberDecimals,
					numberPrefix: $numberPrefix,
					numberSuffix: $numberSuffix,
					customSettings: json_encode($customSettings),
					format: $valueFormat,
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new text column
	 *
	 * Specify a subtype to use any special text column
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $textDefault Default
	 * @param string|null $textAllowedPattern Allowed regex pattern
	 * @param int|null $textMaxLength Max raw text length
	 * @param bool|null $textUnique Whether the text value must be unique, if
	 *                              column is a text
	 *
	 * @param 'line'|'link'|'long'|'rich'|'contact'|'calendar'|null $subtype Subtype for the new column; 'contact' holds the vCard UID of a contact, and a row read returns the contact as the reader sees it; 'calendar' holds the iCalendar UID of an event or task, and a row read returns the item as the reader sees it
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 *
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 * @param string|null $valueFormat Technical name of the format that values are checked against
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	public function createTextColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $textDefault, ?string $textAllowedPattern, ?int $textMaxLength, ?bool $textUnique = false, ?string $subtype = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = [], ?string $valueFormat = null): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::TEXT->value,
					subtype: $subtype,
					mandatory: $mandatory,
					description: $description,
					textDefault: $textDefault,
					textAllowedPattern: $textAllowedPattern,
					textMaxLength: $textMaxLength,
					textUnique: $textUnique,
					customSettings: json_encode($customSettings),
					format: $valueFormat,
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new selection column
	 *
	 * Specify a subtype to use any special selection column
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string $selectionOptions Json array{id: int, label: string} with
	 *                                 options that can be selected, eg [{"id": 1, "label": "first"},{"id":
	 *                                 2, "label": "second"}]
	 * @param string|null $selectionDefault Json int|list<int> for default
	 *                                      selected option(s), eg 5 or ["1", "8"]
	 *
	 * @param 'progress'|'stars'|null $subtype Subtype for the new column
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 *
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	public function createSelectionColumn(int $baseNodeId, string $title, ?string $technicalName, string $selectionOptions, ?string $selectionDefault, ?string $subtype = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::SELECTION->value,
					subtype: $subtype,
					mandatory: $mandatory,
					description: $description,
					selectionOptions: $selectionOptions,
					selectionDefault: $selectionDefault,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new datetime column
	 *
	 * Specify a subtype to use any special datetime column
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param 'today'|'now'|null $datetimeDefault For a subtype 'date' you can
	 *                                            set 'today'. For a main type or subtype 'time' you can set to 'now'.
	 *
	 * @param 'progress'|'stars'|null $subtype Subtype for the new column
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 *
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	public function createDatetimeColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $datetimeDefault, ?string $subtype = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::DATETIME->value,
					subtype: $subtype,
					mandatory: $mandatory,
					description: $description,
					datetimeDefault: $datetimeDefault,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new usergroup column
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name of the column
	 * @param string|null $usergroupDefault Json array{id: string, type: int},
	 *                                      eg [{"id": "admin", "type": 0}, {"id": "user1", "type": 0}]
	 * @param boolean $usergroupMultipleItems Whether you can select multiple
	 *                                        users or/and groups
	 *
	 * @param boolean $usergroupSelectUsers Whether you can select users
	 * @param boolean $usergroupSelectGroups Whether you can select groups
	 * @param boolean $usergroupSelectTeams Whether you can select teams
	 * @param boolean $showUserStatus Whether to show the user's status
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 *
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	public function createUsergroupColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $usergroupDefault, ?bool $usergroupMultipleItems = null, ?bool $usergroupSelectUsers = null, ?bool $usergroupSelectGroups = null, ?bool $usergroupSelectTeams = null, ?bool $showUserStatus = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::PEOPLE->value,
					mandatory: $mandatory,
					description: $description,
					usergroupDefault: $usergroupDefault,
					usergroupMultipleItems: $usergroupMultipleItems,
					usergroupSelectUsers: $usergroupSelectUsers,
					usergroupSelectGroups: $usergroupSelectGroups,
					usergroupSelectTeams: $usergroupSelectTeams,
					showUserStatus: $showUserStatus,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new tag column
	 *
	 * Cells of a tag column hold Nextcloud system tags, as a list of tag ids.
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name, generated from the id when not given
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function createTagColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::TAG->value,
					mandatory: $mandatory,
					description: $description,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new json column
	 *
	 * A cell of a json column holds one JSON value (an object, a list or a
	 * scalar), stored as text. The column is never offered for filter, sort
	 * or search. A value that does not parse as JSON, or whose JSON text is
	 * longer than 60000 bytes, is refused with 400.
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name, generated from the id when not given
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function createJsonColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::JSON->value,
					mandatory: $mandatory,
					description: $description,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new file column
	 *
	 * Cells of a file column hold the id of one node in Files. A user may only store a file
	 * they can read, and reading a row gives name and mime type only to those who may read it.
	 * `customSettings.acceptedMimeTypes` limits the accepted types, as full mime types or
	 * groups such as `image/*`.
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param string|null $technicalName Technical name, generated from the id when not given
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 * @param boolean $mandatory Is mandatory
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function createFileColumn(int $baseNodeId, string $title, ?string $technicalName, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = []): DataResponse {
		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::FILE->value,
					mandatory: $mandatory,
					description: $description,
					customSettings: json_encode($customSettings),
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}

	/**
	 * [api v2] Create new array column
	 *
	 * Cells of an array column hold a list of values of one element type, in order and with
	 * duplicates. The elements are validated as values of that type, and against the column's
	 * format, which text line and number elements can have.
	 *
	 * @param int $baseNodeId Context of the column creation
	 * @param string $title Title
	 * @param 'text-line'|'number'|'datetime'|'datetime-date'|'datetime-time' $subtype Type of the elements
	 * @param string|null $technicalName Technical name, generated from the id when not given
	 * @param int|null $numberDecimals Decimals of number elements
	 * @param string|null $description Description
	 * @param list<int>|null $selectedViewIds View IDs where this columns
	 *                                        should be added
	 * @param boolean $mandatory Is mandatory: a cell needs at least one element
	 * @param 'table'|'view' $baseNodeType Context type of the column creation
	 * @param array<string, mixed> $customSettings Custom settings for the
	 *                                             column, such as arrayMaxItems, the number of elements a cell can hold (1 to 1000, 100 when not given)
	 * @param string|null $valueFormat Technical name of the format that every element is checked against
	 *
	 * @return DataResponse<Http::STATUS_OK, TablesColumn,
	 *     array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND,
	 *     array{message: string}, array{}>
	 *
	 * 200: Column created
	 * 400: Invalid request data
	 * 403: No permission
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: AppInfo::PERMISSION_MANAGE, typeParam: 'baseNodeType', idParam: 'baseNodeId', typeDefault: 'table')]
	#[UserRateLimit(limit: 20, period: 60)]
	public function createArrayColumn(int $baseNodeId, string $title, string $subtype, ?string $technicalName = null, ?int $numberDecimals = null, ?string $description = null, ?array $selectedViewIds = [], bool $mandatory = false, string $baseNodeType = 'table', array $customSettings = [], ?string $valueFormat = null): DataResponse {
		try {
			$arraySettings = ArrayColumnSettings::createFromInput($subtype, $customSettings);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		if ($numberDecimals !== null && $arraySettings->elementType !== ColumnType::NUMBER->value) {
			return new DataResponse(['message' => 'numberDecimals only applies to number elements.'], Http::STATUS_BAD_REQUEST);
		}

		$tableId = $baseNodeType === 'table' ? $baseNodeId : null;
		$viewId = $baseNodeType === 'view' ? $baseNodeId : null;
		try {
			$column = $this->service->create(
				$this->userId,
				$tableId,
				$viewId,
				new ColumnDto(
					title: $title,
					technicalName: $technicalName,
					type: ColumnType::ARRAY->value,
					subtype: $arraySettings->elementType,
					mandatory: $mandatory,
					description: $description,
					numberDecimals: $numberDecimals,
					customSettings: json_encode($customSettings),
					format: $valueFormat,
				),
				$selectedViewIds
			);
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError $e) {
			return $this->handleError($e);
		}
		return new DataResponse($column->jsonSerialize());
	}
}
