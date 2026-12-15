<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTime;
use Exception;
use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Constants\ColumnType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\ArrayColumnSettings;
use OCA\Tables\Model\SelectionOptions;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\Title;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesColumn from ResponseDefinitions
 */
class ColumnService extends SuperService {
	// length of tables_columns.format and tables_formats.technical_name
	private const FORMAT_NAME_MAX_LENGTH = 64;

	/** @var array<int, int[]> Per-request cache of sorted column-id order, keyed by tableId. */
	private array $columnOrderCache = [];

	public function __construct(
		PermissionsService $permissionsService,
		LoggerInterface $logger,
		?string $userId,
		private readonly ColumnMapper $mapper,
		private readonly TableMapper $tableMapper,
		private readonly ViewService $viewService,
		private readonly RowService $rowService,
		private readonly ActivityManager $activityManager,
		private readonly NotificationHelper $notificationHelper,
		private readonly IL10N $l,
		private readonly UserHelper $userHelper,
		private readonly ColumnDtoValidator $columnDtoValidator,
		private readonly AuditLogServiceInterface $auditLogService,
		private readonly FormatService $formatService,
		private readonly FormatValueValidator $formatValueValidator,
		private readonly RowCellRelationMapper $rowCellRelationMapper,
	) {
		parent::__construct($logger, $userId, $permissionsService);
	}

	/**
	 * @return Column[]
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function findAllByTable(int $tableId, ?string $userId = null, ?Table $table = null): array {
		if ($this->permissionsService->canReadColumnsByTableId($tableId, $userId)) {
			try {
				$columns = $this->enhanceColumns($this->mapper->findAllByTable($tableId));

				// Apply table-level default column order when set.
				// Use a per-request cache to avoid a redundant DB fetch when the
				// caller did not pass the Table entity and the TableMapper cache
				// is cold (e.g. CLI/migration paths with $userId = '').
				if (!array_key_exists($tableId, $this->columnOrderCache)) {
					$entity = $table ?? $this->tableMapper->find($tableId);
					$this->columnOrderCache[$tableId] = $entity->getColumnOrderArray();
				}
				$columnOrder = $this->columnOrderCache[$tableId];
				if (!empty($columnOrder)) {
					$indexed = [];
					foreach ($columns as $column) {
						$indexed[$column->getId()] = $column;
					}
					$ordered = [];
					foreach ($columnOrder as $id) {
						if (isset($indexed[$id])) {
							$ordered[] = $indexed[$id];
							unset($indexed[$id]);
						}
					}
					// append any columns not listed in the order (e.g. newly added)
					foreach ($indexed as $column) {
						$ordered[] = $column;
					}
					return $ordered;
				}

				return $columns;
			} catch (\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new PermissionError('no read access to table id = ' . $tableId);
		}
	}

	/**
	 * @throws InternalError
	 * @throws PermissionError
	 * @return Column[]
	 */
	public function findAllByManagedView(View $view, string $userId): array {
		if ($this->permissionsService->canManageView($view, $userId)) {
			try {
				return $this->enhanceColumns($this->mapper->findAllByTable($view->getTableId()), $view);
			} catch (\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new PermissionError('no manage access to view id = ' . $view->getId());
		}
	}

	/**
	 * @param int $viewId
	 * @param string|null $userId
	 * @return Column[]
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function findAllByView(int $viewId, ?string $userId = null): array {
		// No need to check for columns outside the view since they cannot be addressed
		try {
			$view = $this->viewService->find($viewId, true, $userId);
		} catch (InternalError|MultipleObjectsReturnedException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (PermissionError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new PermissionError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		$viewColumns = $this->mapper->findAll($view->getColumnIds());

		return $this->enhanceColumns($viewColumns, $view);
	}

	/**
	 * @param Column[] $columns
	 * @return TablesColumn[]
	 */
	public function formatColumns(array $columns): array {
		return array_map(fn (Column $item) => $item->jsonSerialize(), $columns);
	}

	/**
	 * @param Column[] $columns
	 * @return array
	 */
	public function formatColumnsForPublicShare(array $columns): array {
		return array_map(static function (Column $column): array {
			$columnData = $column->jsonSerialize();
			unset($columnData['tableId']);
			unset($columnData['createdBy']);
			unset($columnData['createdByDisplayName']);
			unset($columnData['lastEditBy']);
			unset($columnData['lastEditByDisplayName']);
			return $columnData;
		}, $columns);
	}

	/**
	 * @throws NotFoundError
	 * @throws InternalError
	 * @throws PermissionError
	 */
	public function find(int $id, ?string $userId = null): Column {
		try {
			/** @var Column $column */
			$column = $this->mapper->find($id);

			// security
			if (!$this->permissionsService->canReadColumnsByTableId($column->getTableId(), $userId)) {
				throw new PermissionError('PermissionError: can not read column with id ' . $id);
			}

			return $this->enhanceColumn($column);
		} catch (DoesNotExistException $e) {
			$this->logger->warning($e->getMessage());
			throw new NotFoundError($e->getMessage());
		} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * @noinspection DuplicatedCode
	 *
	 * @param string|null $userId
	 * @param int|null $tableId
	 * @param int|null $viewId
	 * @param ColumnDto $columnDto
	 * @param array $selectedViewIds
	 * @return Column
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws PermissionError|NotFoundError
	 */
	public function create(
		?string $userId,
		?int $tableId,
		?int $viewId,
		ColumnDto $columnDto,
		array $selectedViewIds = [],
	):Column {
		if (ColumnType::tryFrom($columnDto->getType()) === null) {
			throw new BadRequestError('Column type ' . $columnDto->getType() . ' does not exist.');
		}
		$this->columnDtoValidator->validate($columnDto, true);
		$columnTitle = $this->normalizeTitle($columnDto->getTitle(), true);
		if ($columnTitle === null) {
			throw new BadRequestError('Title is missing.');
		}

		// security
		if ($viewId) {
			try {
				$view = $this->viewService->find($viewId, true, $userId);
			} catch (InternalError|MultipleObjectsReturnedException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (PermissionError $e) {
				throw new PermissionError('Can not load given view, no permission.');
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			try {
				$table = $this->tableMapper->find($view->getTableId());
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} elseif ($tableId) {
			try {
				$table = $this->tableMapper->find($tableId);
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		} else {
			throw new InternalError('Cannot create column without table or view in context');
		}

		if (!$this->permissionsService->canCreateColumns($table, $userId)) {
			throw new PermissionError('create column for the table id = ' . $table->getId() . ' is not allowed.');
		}

		// Add number to title to avoid duplicate
		$columns = $this->mapper->findAllByTable($table->getId());
		$i = 1;
		$newTitle = $columnTitle;
		while (true) {
			$found = false;
			foreach ($columns as $column) {
				if ($column->getTitle() === $newTitle) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				break;
			}
			$newTitle = $columnTitle . ' (' . $i . ')';
			$i++;
		}

		$this->validateCustomSettings($columnDto->getCustomSettings());

		$item = Column::fromDto($columnDto);
		$this->assertArrayColumnIsValid($item);
		$this->assertFormatFitsColumn($item, true);
		$this->assertAllowedPatternIsUsable($item);
		$item->setTitle($newTitle);
		$item->setTableId($table->getId());
		$item->setCustomSettings($this->authorizeRelationTarget($item->getCustomSettings(), $userId));
		$this->assertMayConstrainTargetDeletes($item, null, $userId);
		$this->updateMetadata($item, $userId, true);

		try {
			$entity = $this->mapper->insert($item);
		} catch (\OCP\DB\Exception $e) {
			$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
		}
		if ($entity->getTechnicalName() === null || $entity->getTechnicalName() === '') {
			$entity->setTechnicalName($this->buildDefaultTechnicalName($entity->getId()));
			try {
				$entity = $this->mapper->update($entity);
			} catch (\OCP\DB\Exception $e) {
				$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
			} catch (Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		}
		if (isset($view) && $view) {
			// Add columns to view(s)
			$this->viewService->addColumnToView($view, $entity, $userId);
		}
		foreach ($selectedViewIds as $viewId) {
			try {
				$view = $this->viewService->find($viewId);
			} catch (InternalError|MultipleObjectsReturnedException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			} catch (PermissionError) {
				throw new PermissionError('Can not add column to view, no permission.');
			} catch (DoesNotExistException $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}

			$this->viewService->addColumnToView($view, $entity, $userId);
		}

		$this->activityManager->triggerEvent(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $entity,
			subject: ActivityManager::SUBJECT_COLUMN_CREATE,
			author: $userId ?? $this->userId,
		);
		$this->notificationHelper->sendNotification(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $entity,
			subject: ActivityManager::SUBJECT_COLUMN_CREATE,
			author: $userId ?? $this->userId,
		);

		return $this->enhanceColumn($entity);
	}

	/**
	 * @noinspection DuplicatedCode
	 * @param int $columnId
	 * @param int|null $tableId
	 * @param string|null $userId
	 * @param ColumnDto $columnDto
	 * @return Column
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function update(
		int $columnId,
		?string $userId,
		ColumnDto $columnDto,
		bool $allowMissingFormat = false,
	):Column {
		try {
			/** @var Column $item */
			$item = $this->mapper->find($columnId);

			// security
			if (!$this->permissionsService->canUpdateColumnsByTableId($item->getTableId())) {
				throw new PermissionError('update column id = ' . $columnId . ' is not allowed.');
			}
			$this->columnDtoValidator->validate($columnDto);
			$title = $this->normalizeTitle($columnDto->getTitle(), false);
			$previousType = $item->getType();
			$previousStorageType = $item->getStorageType();
			$previousFormat = $item->getFormat();
			$previousAllowedPattern = $item->getTextAllowedPattern();
			$wasMultiRelation = $item->isMultiRelation();
			$previousMaxItems = $item->isArrayColumn() ? $item->getArrayMaxItems() : null;

			if ($title !== null) {
				$item->setTitle($title);
			}
			if ($columnDto->getTechnicalName() !== null) {
				$item->setTechnicalName($columnDto->getTechnicalName());
			}
			if ($columnDto->getType() !== null) {
				$item->setType($columnDto->getType());
			}
			if ($columnDto->getSubtype() !== null) {
				$item->setSubtype($columnDto->getSubtype());
			}
			$this->assertStorageIsKept($item, $previousType, $previousStorageType);
			$requestedFormat = $columnDto->getFormat();
			if ($requestedFormat !== null) {
				$item->setFormat($requestedFormat === '' ? null : $requestedFormat);
			} elseif ($item->getFormat() !== null && !Column::acceptsFormat($item->getType(), $item->getSubtype())) {
				// a format kept from before a change of type or subtype no longer applies
				$item->setFormat(null);
			}
			// a column whose format went missing can still be edited, as long as it keeps that format
			$this->assertFormatFitsColumn($item, $item->getFormat() !== $previousFormat || $item->getType() !== $previousType, $allowMissingFormat);
			if ($columnDto->getNumberPrefix() !== null) {
				$item->setNumberPrefix($columnDto->getNumberPrefix());
			}
			if ($columnDto->getNumberSuffix() !== null) {
				$item->setNumberSuffix($columnDto->getNumberSuffix());
			}
			if ($columnDto->isMandatory() !== null) {
				$item->setMandatory($columnDto->isMandatory());
			}
			$item->setDescription($columnDto->getDescription());
			$item->setTextDefault($columnDto->getTextDefault());
			$item->setTextAllowedPattern($columnDto->getTextAllowedPattern());
			$item->setTextMaxLength($columnDto->getTextMaxLength());
			$item->setTextUnique($columnDto->getTextUnique());
			$item->setNumberDefault($columnDto->getNumberDefault());
			$item->setNumberMin($columnDto->getNumberMin());
			$item->setNumberMax($columnDto->getNumberMax());
			$item->setNumberDecimals($columnDto->getNumberDecimals());
			if ($columnDto->getSelectionOptions() !== null || $columnDto->getSelectionDefault() !== null) {
				$selectionOptions = SelectionOptions::createFromInputJsonString(
					$columnDto->getSelectionOptions(),
					$columnDto->getSelectionDefault(),
				);
				$selectionOptions->assignServerManagedUuids($item->getSelectionOptionsCollection());
				$item->setSelectionOptionsCollection($selectionOptions);
			}
			$item->setDatetimeDefault($columnDto->getDatetimeDefault());

			if ($columnDto->getUsergroupDefault() !== null) {
				$item->setUsergroupDefault($columnDto->getUsergroupDefault());
			}
			$item->setUsergroupMultipleItems($columnDto->getUsergroupMultipleItems());
			$item->setUsergroupSelectUsers($columnDto->getUsergroupSelectUsers());
			$item->setUsergroupSelectGroups($columnDto->getUsergroupSelectGroups());
			$item->setUsergroupSelectTeams($columnDto->getUsergroupSelectTeams());
			$item->setShowUserStatus($columnDto->getShowUserStatus());
			$this->validateCustomSettings($columnDto->getCustomSettings());
			$storedSettings = $item->getCustomSettings();
			$item->setCustomSettings($this->authorizeRelationTarget($columnDto->getCustomSettings(), $userId, $storedSettings));
			$this->assertMayConstrainTargetDeletes($item, $storedSettings, $userId);
			$this->assertArrayColumnIsValid($item);
			$switchesTargetCount = $item->getType() === Column::TYPE_RELATION && $item->isMultiRelation() !== $wasMultiRelation;
			if ($switchesTargetCount && $wasMultiRelation) {
				$this->assertHoldsOneTargetPerRow($item);
			}
			$checksValuesDifferently = $item->getType() !== $previousType
				|| $item->getFormat() !== $previousFormat
				|| (string)$item->getTextAllowedPattern() !== (string)$previousAllowedPattern;
			if ($checksValuesDifferently) {
				$this->assertAllowedPatternIsUsable($item);
			}
			$lowersMaxItems = $previousMaxItems !== null && $item->isArrayColumn() && $item->getArrayMaxItems() < $previousMaxItems;

			$this->updateMetadata($item, $userId);
			try {
				$updatedColumn = $this->mapper->update($item);
				if ($switchesTargetCount) {
					// the targets a row holds become a list of one, or the one target of the row
					$this->rowCellRelationMapper->setPositionForColumn($updatedColumn->getId(), $updatedColumn->isMultiRelation() ? 0 : null);
				}
				// stored values are kept when they fail the new criteria; the count tells how many do:
				// the values (elements of an array) that fail the format, plus the array cells that
				// hold more elements than a lowered limit allows. When one of the counts fails there
				// is no count: the other one alone would be too low
				$failingValuesCount = $checksValuesDifferently ? $this->countFailingValues($updatedColumn) : null;
				if ($lowersMaxItems) {
					$cellsOverTheLimit = $this->countCellsOverTheLimit($updatedColumn);
					$failingValuesCount = $failingValuesCount === false || $cellsOverTheLimit === false ? false : ($failingValuesCount ?? 0) + $cellsOverTheLimit;
				}
				if ($checksValuesDifferently || $lowersMaxItems) {
					$updatedColumn->setFailingValuesCount($failingValuesCount === false ? null : $failingValuesCount);
				}

				$this->activityManager->triggerEvent(
					objectType: ActivityManager::TABLES_OBJECT_COLUMN,
					object: $updatedColumn,
					subject: ActivityManager::SUBJECT_COLUMN_UPDATE,
					author: $userId ?? $this->userId,
				);
				$this->notificationHelper->sendNotification(
					objectType: ActivityManager::TABLES_OBJECT_COLUMN,
					object: $updatedColumn,
					subject: ActivityManager::SUBJECT_COLUMN_UPDATE,
					author: $userId ?? $this->userId,
				);

				return $this->enhanceColumn($updatedColumn);
			} catch (\OCP\DB\Exception $e) {
				$this->handleColumnPersistDbException($e, static::class . ' - ' . __FUNCTION__);
			}
		} catch (BadRequestError|PermissionError|NotFoundError $e) {
			throw $e;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage());
			throw new InternalError($e->getMessage());
		}
	}

	/**
	 * Validate custom settings
	 *
	 * @param string|null $customSettings JSON encoded custom settings
	 * @throws BadRequestError
	 */
	private function validateCustomSettings(?string $customSettings): void {
		if ($customSettings === null) {
			return;
		}

		$settings = json_decode($customSettings, true);
		if (!is_array($settings)) {
			return;
		}

		if (isset($settings['width'])) {
			$width = $settings['width'];
			if (!is_numeric($width) || $width < 50 || $width > 1000) {
				$translatedMessage = $this->l->t('Column width must be between %1$s and %2$s.', [50, 1000]);
				throw new BadRequestError(
					$translatedMessage,
					0,
					null,
					$translatedMessage
				);
			}
		}

		if (isset($settings[Column::RELATION_MULTIPLE_ITEMS]) && !is_bool($settings[Column::RELATION_MULTIPLE_ITEMS])) {
			$translatedMessage = $this->l->t('Multiple relation targets must be a boolean value.');
			throw new BadRequestError(
				$translatedMessage,
				0,
				null,
				$translatedMessage
			);
		}

		if (isset($settings[Column::RELATION_CHILD_TABLE]) && !is_bool($settings[Column::RELATION_CHILD_TABLE])) {
			$translatedMessage = $this->l->t('A relation to a child table must be marked with a boolean value.');
			throw new BadRequestError(
				$translatedMessage,
				0,
				null,
				$translatedMessage
			);
		}

		$this->assertKnownRelationDeleteBehaviours($settings);

		if (isset($settings['showPreview']) && !is_bool($settings['showPreview'])) {
			$translatedMessage = $this->l->t('Show preview must be a boolean value.');
			throw new BadRequestError(
				$translatedMessage,
				0,
				null,
				$translatedMessage
			);
		}

		if (isset($settings['imagePreviewSize'])) {
			$size = $settings['imagePreviewSize'];
			if (!is_numeric($size) || $size < 32 || $size > 192) {
				$translatedMessage = $this->l->t('Image preview size must be between %1$s and %2$s.', [32, 192]);
				throw new BadRequestError(
					$translatedMessage,
					0,
					null,
					$translatedMessage
				);
			}
		}
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @throws BadRequestError when a delete behaviour of a relation is not unlink, cascade or restrict
	 */
	private function assertKnownRelationDeleteBehaviours(array $settings): void {
		foreach ([Column::RELATION_ON_DELETE, Column::RELATION_ON_TARGET_DELETE] as $deleteSetting) {
			if (array_key_exists($deleteSetting, $settings) && !in_array($settings[$deleteSetting], Column::RELATION_DELETE_BEHAVIOURS, true)) {
				$translatedMessage = $this->l->t('%1$s must be one of %2$s.', [$deleteSetting, implode(', ', Column::RELATION_DELETE_BEHAVIOURS)]);
				throw new BadRequestError(
					$translatedMessage,
					0,
					null,
					$translatedMessage
				);
			}
		}
	}

	/**
	 * An array column holds elements of a known type, at most the number a cell can hold,
	 * and has no default value.
	 *
	 * @throws BadRequestError
	 */
	private function assertArrayColumnIsValid(Column $column): void {
		if (!$column->isArrayColumn()) {
			return;
		}
		try {
			ArrayColumnSettings::createFromInput($column->getSubtype(), $column->getCustomSettingsArray());
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage(), 0, $e);
		}
		$defaults = [$column->getTextDefault(), $column->getNumberDefault(), $column->getDatetimeDefault()];
		foreach ($defaults as $default) {
			if ($default !== null && $default !== '') {
				throw new BadRequestError('Array columns have no default value.');
			}
		}
	}

	/**
	 * A relation can hold a single target again only when no row holds more than one.
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function assertHoldsOneTargetPerRow(Column $column): void {
		try {
			$hasSeveralTargets = $this->rowCellRelationMapper->hasRowWithSeveralTargets($column->getId());
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		if ($hasSeveralTargets) {
			$translatedMessage = $this->l->t('The relation cannot hold a single target, because some rows hold more than one. Remove the extra targets first.');
			throw new BadRequestError($translatedMessage, 0, null, $translatedMessage);
		}
	}

	/**
	 * The values of a column stay in the cell table they are stored in: a column cannot become an
	 * array column or stop being one, and an array column keeps the storage type of its elements.
	 *
	 * @throws BadRequestError
	 */
	private function assertStorageIsKept(Column $column, string $previousType, string $previousStorageType): void {
		$wasArray = $previousType === Column::TYPE_ARRAY;
		if ($wasArray !== $column->isArrayColumn()) {
			throw new BadRequestError('A column cannot become an array column, nor can an array column change its type.');
		}
		if (!$wasArray) {
			return;
		}
		if (!isset(Column::ARRAY_ELEMENT_TYPES[$column->getSubtype()]) || $column->getStorageType() !== $previousStorageType) {
			throw new BadRequestError('The elements of an array column can only change to a type that is stored the same way.');
		}
	}

	/**
	 * Only text line and plain number columns, and arrays of them, can have a format, and a newly
	 * set format has to be installed, enabled and meant for the type the column stores. Only
	 * imports may set a format that is not installed, so nothing is lost; the column is then broken.
	 *
	 * @throws BadRequestError
	 */
	private function assertFormatFitsColumn(Column $column, bool $formatIsNew, bool $allowMissingFormat = false): void {
		$format = $column->getFormat();
		if ($format === null) {
			return;
		}
		if (!Column::acceptsFormat($column->getType(), $column->getSubtype())) {
			$translatedMessage = $this->l->t('Only text line and plain number columns can have a format.');
			throw new BadRequestError($translatedMessage, 0, null, $translatedMessage);
		}
		if ($formatIsNew && !$allowMissingFormat && $this->formatService->findUsableFormat($format, $column->getStorageType()) === null) {
			$translatedMessage = $this->l->t('There is no format %1$s for columns of type %2$s.', [$format, $column->getStorageType()]);
			throw new BadRequestError($translatedMessage, 0, null, $translatedMessage);
		}
	}

	/**
	 * The count is only informative and the column is already stored, so a failure to count is
	 * logged and leaves the count out instead of failing the update.
	 *
	 * @return int|null|false null when the column has no format to check, false when the count failed
	 */
	private function countFailingValues(Column $column): int|null|false {
		try {
			return $this->formatValueValidator->countFailingValues($column);
		} catch (Exception $e) {
			$this->logger->error('Could not count the values of column ' . $column->getId() . ' that fail its criteria', ['exception' => $e]);
			return false;
		}
	}

	/**
	 * Like countFailingValues(): a failure to count the array cells over a lowered limit is logged
	 * and leaves the count out.
	 *
	 * @return int|false false when the count failed
	 */
	private function countCellsOverTheLimit(Column $column): int|false {
		try {
			return $this->formatValueValidator->countCellsOverTheLimit($column);
		} catch (Exception $e) {
			$this->logger->error('Could not count the cells of column ' . $column->getId() . ' that hold more elements than allowed', ['exception' => $e]);
			return false;
		}
	}

	/**
	 * Text columns with a format, and arrays of text whose elements have one, check values
	 * against their allowed pattern, so it has to compile.
	 *
	 * @throws BadRequestError
	 */
	private function assertAllowedPatternIsUsable(Column $column): void {
		$allowedPattern = (string)$column->getTextAllowedPattern();
		if ($column->getStorageType() !== Column::TYPE_TEXT || $column->getFormat() === null || $allowedPattern === '') {
			return;
		}
		$this->formatValueValidator->assertPatternIsUsable($allowedPattern);
	}

	/**
	 * An import does not fail on an allowed pattern the browser and the server would read
	 * differently: the column is kept without it.
	 */
	private function dropUnusableAllowedPattern(Table $table, Column $column): void {
		try {
			$this->assertAllowedPatternIsUsable($column);
		} catch (BadRequestError) {
			$column->setTextAllowedPattern(null);
			$this->logger->warning('Imported column ' . $column->getTitle() . ' of table ' . $table->getId() . ' lost its allowed pattern, which cannot be used to check values.');
		}
	}

	private function hasRelationTarget(array $settings): bool {
		return !empty($settings[Column::RELATION_TYPE])
			&& !empty($settings[Column::RELATION_TARGET_ID])
			&& !empty($settings[Column::RELATION_LABEL_COLUMN]);
	}

	/**
	 * @return array{type: string, targetId: int, labelColumn: int}|null
	 */
	private function parseRelationTarget(?string $customSettings): ?array {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		if (!is_array($settings) || !$this->hasRelationTarget($settings)) {
			return null;
		}

		return [
			'type' => (string)$settings[Column::RELATION_TYPE],
			'targetId' => (int)$settings[Column::RELATION_TARGET_ID],
			'labelColumn' => (int)$settings[Column::RELATION_LABEL_COLUMN],
		];
	}

	private function setRelationTargetAuthor(?string $customSettings, ?string $userId): ?string {
		if ($customSettings === null) {
			return null;
		}
		$settings = json_decode($customSettings, true);
		if (!is_array($settings)) {
			return $customSettings;
		}

		unset($settings[Column::RELATION_TARGET_SET_BY]);
		if ((string)$userId !== '' && $this->hasRelationTarget($settings)) {
			$settings[Column::RELATION_TARGET_SET_BY] = $userId;
		}

		return json_encode($settings, JSON_THROW_ON_ERROR);
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function authorizeRelationTarget(?string $customSettings, ?string $userId, ?string $storedSettings = null): ?string {
		$target = $this->parseRelationTarget($customSettings);
		if ($target !== null && $target === $this->parseRelationTarget($storedSettings)) {
			return $this->setRelationTargetAuthor($customSettings, $this->getRelationTargetAuthor($storedSettings));
		}
		if ($target !== null) {
			$this->assertCanReadRelationTarget($target['type'], $target['targetId'], $target['labelColumn'], $userId);
		}
		return $this->setRelationTargetAuthor($customSettings, $userId);
	}

	/**
	 * A relation that cascades or restricts when its targets are deleted decides over deletes
	 * in the target, so only a user who may delete rows there may set it or point it elsewhere.
	 * It is not checked again when the user loses that permission later.
	 *
	 * @throws PermissionError
	 */
	private function assertMayConstrainTargetDeletes(Column $column, ?string $storedSettings, ?string $userId): void {
		if ($column->getType() !== Column::TYPE_RELATION) {
			return;
		}
		$behaviour = $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE);
		$target = $this->parseRelationTarget($column->getCustomSettings());
		if ($behaviour === Column::RELATION_DELETE_UNLINK || $target === null) {
			return;
		}
		if ($storedSettings !== null) {
			$stored = new Column();
			$stored->setType(Column::TYPE_RELATION);
			$stored->setCustomSettings($storedSettings);
			$storedTarget = $this->parseRelationTarget($storedSettings);
			if ($stored->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE) === $behaviour
				&& $storedTarget !== null
				&& [$storedTarget['type'], $storedTarget['targetId']] === [$target['type'], $target['targetId']]) {
				return;
			}
		}
		if (!$this->permissionsService->canDeleteRowsInRelationTarget($target['type'], $target['targetId'], $userId)) {
			throw new PermissionError($this->l->t('The relation column "%1$s" may only cascade or restrict when its targets are deleted if you may delete rows in its target.', [$column->getTitle()]));
		}
	}

	private function getRelationTargetAuthor(?string $customSettings): ?string {
		$settings = $customSettings !== null ? json_decode($customSettings, true) : null;
		return is_array($settings) && isset($settings[Column::RELATION_TARGET_SET_BY]) ? (string)$settings[Column::RELATION_TARGET_SET_BY] : null;
	}

	/**
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertCanReadRelationTarget(string $relationType, int $targetId, int $labelColumnId, ?string $userId): void {
		if (!in_array($relationType, [Column::RELATION_TYPE_TABLE, Column::RELATION_TYPE_VIEW], true)) {
			throw new BadRequestError('Unknown relation type ' . $relationType . '.');
		}
		if (!$this->permissionsService->canReadRelationTarget($relationType, $targetId, $userId)) {
			throw new PermissionError('No permission to use ' . $relationType . ' ' . $targetId . ' as relation target.');
		}

		if ($relationType === Column::RELATION_TYPE_VIEW) {
			$view = $this->viewService->find($targetId, true, $userId);
			if (!in_array($labelColumnId, $view->getColumnIds(), true)) {
				throw new BadRequestError('Relation label column does not belong to the relation target.');
			}
			return;
		}

		try {
			$labelColumn = $this->mapper->find($labelColumnId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception) {
			throw new BadRequestError('Relation label column does not belong to the relation target.');
		}
		if ($labelColumn->getTableId() !== $targetId) {
			throw new BadRequestError('Relation label column does not belong to the relation target.');
		}
	}

	private function normalizeTitle(?string $title, bool $required): ?string {
		if ($title === null) {
			if ($required) {
				throw new BadRequestError('Title is missing.');
			}
			return null;
		}

		try {
			return (string)new Title($title);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage(), 0, $e);
		}
	}

	private function updateMetadata(Column $column, ?string $userId, bool $setCreateData = false): void {
		if ($userId) {
			$column->setLastEditBy($userId);
		} else {
			if ($this->userId) {
				$column->setLastEditBy($this->userId);
			} else {
				$e = new Exception('Could not update LastEditBy, no user id given.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		$time = new DateTime();
		$column->setLastEditAt($time->format('Y-m-d H:i:s'));

		if ($setCreateData) {
			$column->setCreatedAt($time->format('Y-m-d H:i:s'));
			if ($userId) {
				$column->setCreatedBy($userId);
			} else {
				if ($this->userId) {
					$column->setCreatedBy($this->userId);
				} else {
					$e = new Exception('Could not update CreatedBy, no user id given.');
					$this->logger->error($e->getMessage(), ['exception' => $e]);
				}
			}
		}
	}

	/**
	 * @param int $id
	 * @param bool $skipRowCleanup
	 * @param null|string $userId
	 * @return Column
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function delete(int $id, bool $skipRowCleanup = false, ?string $userId = null): Column {
		try {
			/** @var Column $item */
			$item = $this->mapper->find($id);
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// security
		if (!$this->permissionsService->canDeleteColumnsByTableId($item->getTableId(), $userId)) {
			throw new PermissionError('delete column id = ' . $id . ' is not allowed.');
		}

		if (!$skipRowCleanup) {
			try {
				$this->rowService->deleteColumnDataFromRows($item);
			} catch (InternalError $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			try {
				$table = $this->tableMapper->find($item->getTableId());
			} catch (DoesNotExistException|MultipleObjectsReturnedException|\OCP\DB\Exception $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
		}

		try {
			$this->mapper->delete($item);
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$this->activityManager->triggerEvent(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $item,
			subject: ActivityManager::SUBJECT_COLUMN_DELETE,
			author: $userId ?? $this->userId,
		);
		$this->notificationHelper->sendNotification(
			objectType: ActivityManager::TABLES_OBJECT_COLUMN,
			object: $item,
			subject: ActivityManager::SUBJECT_COLUMN_DELETE,
			author: $userId ?? $this->userId,
		);

		if (!$skipRowCleanup) {
			$this->viewService->deleteColumnDataFromViews($id, $table);
			$this->auditLogService->log(Operation::ColumnDeleted, 'Column with ID: %s of table with ID: %s was deleted', [
				'columnId' => $id,
				'tableId' => $item->getTableId(),
			]);
		}

		return $this->enhanceColumn($item);
	}

	/**
	 * @param int|null $tableId
	 * @param int|null $viewId
	 * @param array $titles example ['Test column 1', 'And so on', '3rd column title']
	 * @param array $dataTypes example ['datetime', 'number', 'text']
	 * @param string|null $userId
	 * @param bool $createUnknownColumns
	 * @param int $countCreatedColumns
	 * @param int $countMatchingColumns
	 * @return array with column object or null for given columns
	 * @throws DoesNotExistException
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function findOrCreateColumnsByTitleForTableAsArray(?int $tableId, ?int $viewId, array $titles, array $dataTypes, ?string $userId, bool $createUnknownColumns, int &$countCreatedColumns, int &$countMatchingColumns): array {
		$result = [];

		$userId ??= $this->userId;
		if ($viewId) {
			$allColumns = $this->findAllByView($viewId, $userId);
		} elseif ($tableId) {
			$allColumns = $this->findAllByTable($tableId, $userId);
		} else {
			$e = new Exception('Either tableId nor viewId is given.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$i = -1;
		foreach ($titles as $title) {
			$i++;
			foreach ($allColumns as $column) {
				if ($column->getTitle() === $title) {
					$result[$i] = $column;
					$countMatchingColumns++;
					continue 2;
				}
				$result[$i] = '';
			}
			$result[$i] ??= '';
			// if column was not found
			if ($result[$i] === '' && $createUnknownColumns && $dataTypes[$i]['type'] !== Column::TYPE_META_ID) {
				$description = $this->l->t('This column was automatically created by the import service.');
				$result[$i] = $this->create(
					$userId,
					$tableId,
					$viewId,
					new ColumnDto(
						title: $title,
						type: $dataTypes[$i]['type'],
						subtype: $dataTypes[$i]['subtype'] ?? '',
						mandatory: false,
						description: $description,
						numberDecimals: $dataTypes[$i]['number_decimals'] ?? null,
						numberPrefix: $dataTypes[$i]['number_prefix'] ?? null,
						numberSuffix: $dataTypes[$i]['number_suffix'] ?? null,
						selectionDefault: $dataTypes[$i]['selection_default'] ?? null
					),
				);
				$countCreatedColumns++;
			}
		}
		return $this->enhanceColumns($result);
	}

	/**
	 * @param int $tableId
	 * @param string|null $userId
	 * @return int
	 * @throws PermissionError
	 */
	public function getColumnsCount(int $tableId, ?string $userId = null): int {
		if ($this->permissionsService->canReadColumnsByTableId($tableId, $userId)) {
			return $this->mapper->countColumns($tableId);
		} else {
			throw new PermissionError('no read access for counting to table id = ' . $tableId);
		}
	}

	/**
	 * add some basic values related to this column in context
	 *
	 * $userId can be set or ''
	 * @param Column $column
	 *
	 * @return Column
	 */
	private function enhanceColumn(Column $column, ?ViewColumnInformation $viewColumnInformation = null): Column {
		// add created by display name for UI usage
		$column->setCreatedByDisplayName($this->userHelper->getUserDisplayName($column->getCreatedBy()));
		$column->setLastEditByDisplayName($this->userHelper->getUserDisplayName($column->getLastEditBy()));
		$format = $column->getFormat();
		$column->setBroken($format !== null && $this->formatService->findUsableFormat($format, $column->getStorageType()) === null);

		if ($viewColumnInformation) {
			$column->setViewColumnInformation($viewColumnInformation);
		}

		return $column;
	}

	private function enhanceColumns(?array $columns, ?View $view = null): array {
		if ($columns === null) {
			return [];
		}

		foreach ($columns as $column) {
			if ($column instanceof Column) {
				$this->enhanceColumn($column, $view?->findColumnSettingsForColumn($column->getId()));
			}
		}
		return $columns;
	}

	/**
	 * @param Table $table
	 * @param array $column
	 *
	 * @return int
	 *
	 * @throws InternalError
	 * @throws BadRequestError when a relation has an unknown delete behaviour
	 * @throws PermissionError when a relation would cascade or restrict deletes in a target where the user may not delete rows
	 */
	public function importColumn(Table $table, array $column): int {
		if ($column['type'] === Column::TYPE_RELATION && is_array($column['customSettings'] ?? null)) {
			$this->assertKnownRelationDeleteBehaviours($column['customSettings']);
		}
		$item = new Column();
		if (isset($column['uuid'])) {
			$uuid = (string)$column['uuid'];
			if ($uuid === '') {
				$uuid = null;
			} elseif (!Uuid::isValid($uuid)) {
				throw new \InvalidArgumentException('Invalid UUID provided');
			}
		}
		$item->setUuid($uuid ?? null);
		$item->setTableId($table->getId());
		$item->setTitle($column['title']);
		$item->setTechnicalName($column['technicalName'] ?? null);
		$item->setCreatedBy($table->getOwnership());
		$item->setCreatedAt($column['createdAt']);
		$item->setLastEditBy($table->getOwnership());
		$item->setLastEditAt($column['lastEditAt']);
		$item->setType($column['type']);
		$item->setSubtype($column['subtype']);
		// an imported format is kept even when it is not installed here, which leaves the column broken;
		// a name longer than any format's technical name cannot be stored and names no format anywhere
		$format = $column['format'] ?? null;
		$keepsFormat = is_string($format) && $format !== '' && mb_strlen($format) <= self::FORMAT_NAME_MAX_LENGTH
			&& Column::acceptsFormat((string)$column['type'], (string)$column['subtype']);
		$item->setFormat($keepsFormat ? $format : null);
		$item->setMandatory($column['mandatory']);
		$item->setDescription($column['description']);
		$item->setNumberDefault($column['numberDefault']);
		$item->setNumberMin($column['numberMin']);
		$item->setNumberMax($column['numberMax']);
		$item->setNumberDecimals($column['numberDecimals']);
		$item->setNumberPrefix($column['numberPrefix']);
		$item->setNumberSuffix($column['numberSuffix']);
		$item->setTextDefault($column['textDefault']);
		$item->setTextAllowedPattern($column['textAllowedPattern']);
		$item->setTextMaxLength($column['textMaxLength']);
		$item->setTextUnique($column['textUnique']);
		$item->setSelectionOptionsCollection(SelectionOptions::createFromInputArray($column['selectionOptions'], $column['selectionDefault']));
		$item->setDatetimeDefault($column['datetimeDefault']);
		$item->setUsergroupDefault(json_encode($column['usergroupDefault']));
		$item->setUsergroupMultipleItems($column['usergroupMultipleItems']);
		$item->setUsergroupSelectUsers($column['usergroupSelectUsers']);
		$item->setUsergroupSelectGroups($column['usergroupSelectGroups']);
		$item->setUsergroupSelectTeams($column['usergroupSelectTeams']);
		$item->setShowUserStatus($column['showUserStatus']);
		$item->setCustomSettings($this->setRelationTargetAuthor(json_encode($column['customSettings']) ?: null, $this->userId));
		$this->assertMayConstrainTargetDeletes($item, null, $this->userId);
		// an array column of an unknown element type could not be read or written
		$this->assertArrayColumnIsValid($item);
		$this->dropUnusableAllowedPattern($table, $item);

		try {
			$newColumn = $this->mapper->insert($item);
			if ($newColumn->getTechnicalName() === null || $newColumn->getTechnicalName() === '') {
				$newColumn->setTechnicalName($this->buildDefaultTechnicalName($newColumn->getId()));
				$newColumn = $this->mapper->update($newColumn);
			}
		} catch (BadRequestError $e) {
			throw $e;
		} catch (\OCP\DB\Exception $e) {
			$this->handleColumnPersistDbException($e, 'importColumn insert error');
		} catch (\Exception $e) {
			$this->logger->error('importColumn insert error: ' . $e->getMessage());
			throw new InternalError('importColumn insert error: ' . $e->getMessage());
		}
		return $newColumn->getId();
	}

	private function buildDefaultTechnicalName(int $columnId): string {
		return 'column_' . $columnId;
	}

	/**
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function handleColumnPersistDbException(\OCP\DB\Exception $e, string $context): never {
		if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			throw new BadRequestError('Technical name must be unique in the table.');
		}

		$this->logger->error($e->getMessage(), ['exception' => $e]);
		throw new InternalError($context . ': ' . $e->getMessage());
	}
}
