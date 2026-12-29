<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use JsonSerializable;
use OCA\Tables\Constants\ColumnType;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Model\SelectionOptions;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\ValueObject\ViewColumnInformation;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use ValueError;

/**
 * @psalm-suppress PropertyNotSetInConstructor
 *
 * @psalm-import-type TablesColumn from ResponseDefinitions
 *
 * @method string|null getUuid()
 * @method setUuid(?string $uuid)
 * @method getTitle(): string
 * @method setTitle(string $title)
 * @method getTechnicalName(): string
 * @method setTechnicalName(?string $technicalName)
 * @method getTableId(): int
 * @method setTableId(int $tableId)
 * @method getCreatedBy(): string
 * @method setCreatedBy(string $createdBy)
 * @method getCreatedByDisplayName(): string
 * @method setCreatedByDisplayName(string $displayName)
 * @method getCreatedAt(): string
 * @method setCreatedAt(string $createdAt)
 * @method getLastEditBy(): string
 * @method setLastEditBy(string $lastEditBy)
 * @method getLastEditByDisplayName(): string
 * @method setLastEditByDisplayName(string $displayName)
 * @method getLastEditAt(): string
 * @method setLastEditAt(string $lastEditAt)
 * @method setType(string $type)
 * @method getSubtype(): string
 * @method setSubtype(string $subtype)
 * @method getMandatory(): bool
 * @method setMandatory(?bool $mandatory)
 * @method getDescription(): string
 * @method setDescription(?string $description)
 * @method getNumberDefault(): float
 * @method setNumberDefault(?float $numberDefault)
 * @method getNumberMin(): float
 * @method setNumberMin(?float $numberMin)
 * @method getNumberMax(): float
 * @method setNumberMax(?float $numberMax)
 * @method getNumberDecimals(): int
 * @method setNumberDecimals(?int $numberDecimals)
 * @method getNumberPrefix(): string
 * @method setNumberPrefix(?string $numberPrefix)
 * @method getNumberSuffix(): string
 * @method setNumberSuffix(?string $numberSuffix)
 * @method getTextDefault(): string
 * @method setTextDefault(?string $textDefault)
 * @method getTextAllowedPattern(): string
 * @method setTextAllowedPattern(?string $textAllowedPattern)
 * @method getTextMaxLength(): int
 * @method setTextMaxLength(?int $textMaxLength)
 * @method getTextUnique(): bool
 * @method setTextUnique(?bool $textUnique)
 * @method string getSelectionOptions()
 * @method setSelectionOptions(?string $selectionOptions)
 * @method setSelectionDefault(?string $selectionDefault)
 * @method getSelectionDefault(): ?string
 * @method getDatetimeDefault(): string
 * @method setDatetimeDefault(?string $datetimeDefault)
 * @method getUsergroupDefault(): string
 * @method setUsergroupDefault(?string $usergroupDefaultArray)
 * @method getUsergroupMultipleItems(): bool
 * @method setUsergroupMultipleItems(?bool $usergroupMultipleItems)
 * @method getUsergroupSelectUsers(): bool
 * @method setUsergroupSelectUsers(?bool $usergroupSelectUsers)
 * @method getUsergroupSelectGroups(): bool
 * @method setUsergroupSelectGroups(?bool $usergroupSelectGroups)
 * @method getUsergroupSelectTeams(): bool
 * @method setUsergroupSelectTeams(?bool $usergroupSelectTeams)
 * @method getShowUserStatus(): bool
 * @method setShowUserStatus(?bool $showUserStatus)
 * @method getViewColumnInformation(): ViewColumnInformation
 * @method setViewColumnInformation(ViewColumnInformation $viewColumnInformation)
 * @method getCustomSettings(): ?string
 * @method setCustomSettings(?string $customSettings)
 * @method getFormat(): ?string
 * @method setFormat(?string $format)
 * @method isBroken(): bool
 * @method setBroken(bool $broken)
 * @method getFailingValuesCount(): ?int
 * @method setFailingValuesCount(?int $failingValuesCount)
 * @method getFailingValuesCountPending(): ?bool
 * @method setFailingValuesCountPending(?bool $failingValuesCountPending)
 * @method getFailingValuesCountGeneration(): ?int
 * @method setFailingValuesCountGeneration(?int $failingValuesCountGeneration)
 */
class Column extends EntitySuper implements JsonSerializable {
	// Meta column types
	public const TYPE_META_ID = -1;
	public const TYPE_META_CREATED_BY = -2;
	public const TYPE_META_UPDATED_BY = -3;
	public const TYPE_META_CREATED_AT = -4;
	public const TYPE_META_UPDATED_AT = -5;
	// In case a new one is added, add it to isValidMetaTypeId() as well.
	// When we drop PHP 8.0, we can switch to enums.

	public const TYPE_SELECTION = 'selection';
	public const TYPE_TEXT = 'text';
	public const TYPE_NUMBER = 'number';
	public const TYPE_DATETIME = 'datetime';
	public const TYPE_USERGROUP = 'usergroup';
	public const TYPE_RELATION = 'relation';
	public const TYPE_ARRAY = 'array';

	public const SUBTYPE_DATETIME_DATE = 'date';
	public const SUBTYPE_DATETIME_TIME = 'time';

	public const SUBTYPE_SELECTION_CHECK = 'check';
	public const SUBTYPE_SELECTION_MULTI = 'selection-multi';
	/** The subtype of a selection column that holds several options */
	public const SUBTYPE_MULTI = 'multi';

	public const SUBTYPE_TEXT_LINE = 'line';
	public const SUBTYPE_TEXT_LINK = 'link';

	public const META_ID_TITLE = 'id';

	/**
	 * The element types an array column can hold, by the array column's subtype: the type and
	 * subtype of its elements. The elements are stored in the cell table of their type.
	 */
	public const ARRAY_ELEMENT_TYPES = [
		'text-line' => [self::TYPE_TEXT, self::SUBTYPE_TEXT_LINE],
		'number' => [self::TYPE_NUMBER, ''],
		'datetime' => [self::TYPE_DATETIME, ''],
		'datetime-date' => [self::TYPE_DATETIME, self::SUBTYPE_DATETIME_DATE],
		'datetime-time' => [self::TYPE_DATETIME, self::SUBTYPE_DATETIME_TIME],
	];
	// the custom setting that limits how many elements an array cell can hold
	public const ARRAY_MAX_ITEMS = 'arrayMaxItems';
	public const ARRAY_DEFAULT_MAX_ITEMS = 100;
	public const ARRAY_MAX_ITEMS_LIMIT = 1000;

	public const RELATION_TYPE = 'relationType';
	public const RELATION_TARGET_ID = 'targetId';
	public const RELATION_LABEL_COLUMN = 'labelColumn';
	public const RELATION_TARGET_SET_BY = 'targetSetBy';
	// the custom setting that lets a relation hold a list of targets instead of one
	public const RELATION_MULTIPLE_ITEMS = 'relationMultipleItems';
	public const RELATION_TYPE_TABLE = 'table';
	public const RELATION_TYPE_VIEW = 'view';
	// the custom setting that tells what happens to the targets when a row holding the relation is deleted
	public const RELATION_ON_DELETE = 'relationOnDelete';
	// the custom setting that tells what happens to a row holding the relation when one of its targets is deleted
	public const RELATION_ON_TARGET_DELETE = 'relationOnTargetDelete';
	// the link to the deleted row disappears; the other row stays
	public const RELATION_DELETE_UNLINK = 'unlink';
	// the other row is deleted as well
	public const RELATION_DELETE_CASCADE = 'cascade';
	// the delete is refused while the link exists
	public const RELATION_DELETE_RESTRICT = 'restrict';
	public const RELATION_DELETE_BEHAVIOURS = [self::RELATION_DELETE_UNLINK, self::RELATION_DELETE_CASCADE, self::RELATION_DELETE_RESTRICT];
	// the custom setting that marks a relation to a table an import created for a nested object or list of objects
	public const RELATION_CHILD_TABLE = 'relationChildTable';

	/**
	 * The subtype a column needs to have a format, per column type that supports formats.
	 */
	private const FORMAT_SUBTYPES = [
		self::TYPE_TEXT => self::SUBTYPE_TEXT_LINE,
		self::TYPE_NUMBER => '',
	];

	protected ?string $uuid = null;
	protected ?string $title = null;
	protected ?string $technicalName = null;
	protected ?int $tableId = null;
	protected ?string $createdBy = null;
	protected ?string $createdAt = null;
	protected ?string $lastEditBy = null;
	protected ?string $lastEditAt = null;
	protected ?string $type = null;
	protected ?string $subtype = null;
	// technical name of the format the column's values are checked against
	protected ?string $format = null;
	protected ?bool $mandatory = null;
	protected ?string $description = null;
	protected ?int $orderWeight = null; // Deprecated

	// type number
	protected ?float $numberDefault = null;
	protected ?float $numberMin = null;
	protected ?float $numberMax = null;
	protected ?int $numberDecimals = null;
	protected ?string $numberPrefix = null;
	protected ?string $numberSuffix = null;

	// type text
	protected ?string $textDefault = null;
	protected ?string $textAllowedPattern = null;
	protected ?int $textMaxLength = null;
	protected ?bool $textUnique = null;

	// type selection
	protected ?string $selectionOptions = null;
	protected ?string $selectionDefault = null;

	// type datetime
	protected ?string $datetimeDefault = null;

	// type usergroup
	protected ?string $usergroupDefault = null;
	protected ?bool $usergroupMultipleItems = null;
	protected ?bool $usergroupSelectUsers = null;
	protected ?bool $usergroupSelectGroups = null;
	protected ?bool $usergroupSelectTeams = null;
	protected ?bool $showUserStatus = null;
	protected ?string $customSettings = null;
	// how many stored values failed the format, plus for an array the cells over its limit, when a
	// background job last counted them; null when there was nothing to check or no count
	protected ?int $failingValuesCount = null;
	protected ?bool $failingValuesCountPending = null;
	// raised each time the column is marked pending; a count is only stored for the mark it was made for
	protected ?int $failingValuesCountGeneration = null;

	// virtual properties
	protected ?string $createdByDisplayName = null;
	protected ?string $lastEditByDisplayName = null;
	protected ?ViewColumnInformation $viewColumnInformation = null;
	// a column whose format is not installed, enabled and meant for its type
	protected bool $broken = false;

	protected const VIRTUAL_PROPERTIES = ['createdByDisplayName', 'lastEditByDisplayName', 'viewColumnInformation', 'broken'];

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('uuid', 'string');
		$this->addType('tableId', 'integer');
		$this->addType('mandatory', 'boolean');

		// type number
		$this->addType('numberDecimals', 'integer');
		$this->addType('numberMin', 'float');
		$this->addType('numberMax', 'float');
		$this->addType('numberDefault', 'float');

		// type text
		$this->addType('textMaxLength', 'integer');
		$this->addType('textUnique', 'boolean');

		// // type usergroup
		$this->addType('usergroupMultipleItems', 'boolean');
		$this->addType('usergroupSelectUsers', 'boolean');
		$this->addType('usergroupSelectGroups', 'boolean');
		$this->addType('usergroupSelectTeams', 'boolean');
		$this->addType('showUserStatus', 'boolean');

		$this->addType('customSettings', 'string');
		$this->addType('format', 'string');

		$this->addType('selectionOptions', 'string');

		$this->addType('broken', 'boolean');
		$this->addType('failingValuesCount', 'integer');
		$this->addType('failingValuesCountPending', 'boolean');
		$this->addType('failingValuesCountGeneration', 'integer');
	}

	public static function isValidMetaTypeId(int $metaTypeId): bool {
		return in_array($metaTypeId, [
			self::TYPE_META_ID,
			self::TYPE_META_CREATED_BY,
			self::TYPE_META_UPDATED_BY,
			self::TYPE_META_CREATED_AT,
			self::TYPE_META_UPDATED_AT,
		], true);
	}

	public static function supportsFormats(string $type): bool {
		return isset(self::FORMAT_SUBTYPES[$type]);
	}

	/**
	 * Whether columns of this type and subtype can have a format: text lines and plain numbers,
	 * and arrays of them, whose format applies to every element.
	 */
	public static function acceptsFormat(string $type, string $subtype): bool {
		if ($type === self::TYPE_ARRAY) {
			$elementType = self::ARRAY_ELEMENT_TYPES[$subtype] ?? null;
			return $elementType !== null && self::acceptsFormat($elementType[0], $elementType[1]);
		}
		return self::supportsFormats($type) && self::FORMAT_SUBTYPES[$type] === $subtype;
	}

	public function isArrayColumn(): bool {
		return $this->type === self::TYPE_ARRAY;
	}

	/**
	 * Whether the column is a relation that holds a list of targets instead of one.
	 */
	public function isMultiRelation(): bool {
		return $this->type === self::TYPE_RELATION
			&& ($this->getCustomSettingsArray()[self::RELATION_MULTIPLE_ITEMS] ?? false) === true;
	}

	/**
	 * Whether the column is a relation to a child table, which a JSON Schema export holds as a
	 * nested object or list of objects.
	 */
	public function isChildRelation(): bool {
		return $this->type === self::TYPE_RELATION
			&& ($this->getCustomSettingsArray()[self::RELATION_CHILD_TABLE] ?? false) === true;
	}

	/**
	 * What a relation does when a row on one side of it is deleted, by the setting for that side:
	 * unlink when the setting is missing or unknown.
	 *
	 * @param self::RELATION_ON_DELETE|self::RELATION_ON_TARGET_DELETE $setting
	 * @return 'unlink'|'cascade'|'restrict'
	 */
	public function getRelationDeleteBehaviour(string $setting): string {
		$behaviour = $this->getCustomSettingsArray()[$setting] ?? null;
		return in_array($behaviour, self::RELATION_DELETE_BEHAVIOURS, true) ? $behaviour : self::RELATION_DELETE_UNLINK;
	}

	/**
	 * Whether a cell of the column holds a list of elements in order, stored as a cell per
	 * element with its position: array columns and relations with several targets.
	 */
	public function holdsList(): bool {
		return $this->isArrayColumn() || $this->isMultiRelation();
	}

	/**
	 * The type whose cell table holds the values of a column of this type and subtype: the element
	 * type for an array, null for an array of an unknown element type.
	 */
	public static function storageTypeOf(string $type, string $subtype): ?string {
		return $type === self::TYPE_ARRAY ? (self::ARRAY_ELEMENT_TYPES[$subtype][0] ?? null) : $type;
	}

	/**
	 * The type whose cell table holds the column's values: the element type for an array column.
	 *
	 * @throws ValueError
	 */
	public function getStorageType(): string {
		return $this->isArrayColumn() ? $this->getElementColumn()->getType() : $this->getType();
	}

	/**
	 * A copy of an array column that describes one of its elements: the element's type and
	 * subtype, with the array column's id, title, format and other settings. For a relation
	 * with several targets it is the relation as it holds one target.
	 *
	 * @throws ValueError when the column is no array column of a known element type, nor a relation with several targets
	 */
	public function getElementColumn(): self {
		if ($this->isMultiRelation()) {
			$elementColumn = clone $this;
			$settings = $this->getCustomSettingsArray();
			unset($settings[self::RELATION_MULTIPLE_ITEMS]);
			$elementColumn->customSettings = json_encode($settings, JSON_THROW_ON_ERROR);
			return $elementColumn;
		}
		$elementType = $this->isArrayColumn() ? (self::ARRAY_ELEMENT_TYPES[(string)$this->subtype] ?? null) : null;
		if ($elementType === null) {
			throw new ValueError('Column ' . (string)$this->id . ' is no array column of a known element type.');
		}
		$elementColumn = clone $this;
		$elementColumn->type = $elementType[0];
		$elementColumn->subtype = $elementType[1];
		// uniqueness is not checked per element
		$elementColumn->textUnique = false;
		return $elementColumn;
	}

	/**
	 * How many elements a cell of an array column can hold; a relation holds at most the
	 * default number of targets.
	 */
	public function getArrayMaxItems(): int {
		if (!$this->isArrayColumn()) {
			return self::ARRAY_DEFAULT_MAX_ITEMS;
		}
		$maxItems = $this->getCustomSettingsArray()[self::ARRAY_MAX_ITEMS] ?? null;
		return is_int($maxItems) ? $maxItems : self::ARRAY_DEFAULT_MAX_ITEMS;
	}

	public function setter(string $name, array $args): void {
		if ($name === 'uuid') {
			// null asks for a new uuid, so it must not become an empty one
			$this->setOrAssignUuid($args[0] === null ? null : (string)$args[0]);
			return;
		}

		parent::setter($name, $args);
	}

	private function setOrAssignUuid(?string $uuid): void {
		if ($this->uuid !== null) {
			throw new \RuntimeException('This column already has a UUID, they are immutable');
		}
		if ($uuid === null) {
			$this->applyUuid(Uuid::v7()->toRfc4122());
			return;
		}
		$this->applyUuid($uuid);
	}

	private function applyUuid(string $uuid): void {
		$this->uuid = $uuid;
		$this->markFieldUpdated('uuid');
	}

	public static function fromDto(ColumnDto $data): self {
		$column = new self();
		$column->setOrAssignUuid($data->getUuid());
		$column->setTitle($data->getTitle());
		$column->setTechnicalName($data->getTechnicalName());
		$column->setType($data->getType());
		$column->setSubtype($data->getSubtype() ?? '');
		$column->setFormat($data->getFormat() === '' ? null : $data->getFormat());
		$column->setMandatory($data->isMandatory() ?? false);
		$column->setDescription($data->getDescription() ?? '');
		$column->setTextDefault($data->getTextDefault());
		$column->setTextAllowedPattern($data->getTextAllowedPattern());
		$column->setTextMaxLength($data->getTextMaxLength());
		$column->setTextUnique($data->getTextUnique());
		$column->setNumberDefault($data->getNumberDefault());
		$column->setNumberMin($data->getNumberMin());
		$column->setNumberMax($data->getNumberMax());
		$column->setNumberDecimals($data->getNumberDecimals());
		$column->setNumberPrefix($data->getNumberPrefix() ?? '');
		$column->setNumberSuffix($data->getNumberSuffix() ?? '');
		$selectionOptions = SelectionOptions::createFromInputJsonString($data->getSelectionOptions() ?? '[]', $data->getSelectionDefault(), true);
		$selectionOptions->assignServerManagedUuids();
		$column->setSelectionOptionsCollection($selectionOptions);
		$column->setDatetimeDefault($data->getDatetimeDefault());
		$column->setUsergroupDefault($data->getUsergroupDefault());
		$column->setUsergroupMultipleItems($data->getUsergroupMultipleItems());
		$column->setUsergroupSelectUsers($data->getUsergroupSelectUsers());
		$column->setUsergroupSelectGroups($data->getUsergroupSelectGroups());
		$column->setUsergroupSelectTeams($data->getUsergroupSelectTeams());
		$column->setShowUserStatus($data->getShowUserStatus());
		$column->setCustomSettings($data->getCustomSettings());
		return $column;
	}

	/**
	 * The name of the column's property in the object shape of a row: its technical
	 * name, or column_<id> for a column without one.
	 */
	public function objectShapeName(): string {
		$technicalName = $this->getTechnicalName();
		return $technicalName !== null && $technicalName !== '' ? $technicalName : 'column_' . $this->getId();
	}

	public function getUsergroupDefaultArray():array {
		$default = $this->getUsergroupDefault();
		if ($default !== '' && $default !== null) {
			return \json_decode($default, true) ?? [];
		} else {
			return [];
		}
	}

	public function setUsergroupDefaultArray(array $array):void {
		$json = \json_encode($array);
		$this->setUsergroup($json);
	}

	public function getSelectionOptionsCollection(): SelectionOptions {
		return SelectionOptions::createFromInputJsonString($this->getSelectionOptions() ?? '[]', $this->getSelectionDefault(), true);
	}

	public function setSelectionOptionsCollection(SelectionOptions $selectionOptions): void {
		$this->setSelectionOptions(json_encode($selectionOptions->jsonSerialize()));
		$this->setSelectionDefault($selectionOptions->defaultSerialized());
	}

	public function getSelectionOptionsArray(): ?array {
		return $this->getSelectionOptionsCollection()->jsonSerialize();
	}

	/**
	 * @psalm-return TablesColumn
	 */
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'uuid' => $this->uuid,
			'tableId' => $this->tableId ?? 0,
			'title' => $this->title ?? '',
			'technicalName' => $this->technicalName,
			'createdBy' => $this->createdBy ?? '',
			'createdByDisplayName' => $this->createdByDisplayName,
			'createdAt' => $this->createdAt ?? '',
			'lastEditBy' => $this->lastEditBy ?? '',
			'lastEditByDisplayName' => $this->lastEditByDisplayName,
			'lastEditAt' => $this->lastEditAt ?? '',
			'viewColumnInformation' => $this->viewColumnInformation?->jsonSerialize(),
			'type' => $this->type ?? '',
			'subtype' => $this->subtype ?? '',
			'format' => $this->format,
			'broken' => $this->broken,
			'failingValuesCount' => $this->failingValuesCount,
			'failingValuesCountPending' => $this->failingValuesCountPending ?? false,
			'mandatory' => $this->mandatory,
			'description' => $this->description,

			// type number
			'numberDefault' => $this->numberDefault,
			'numberMin' => $this->numberMin,
			'numberMax' => $this->numberMax,
			'numberDecimals' => $this->numberDecimals,
			'numberPrefix' => $this->numberPrefix ?? '',
			'numberSuffix' => $this->numberSuffix ?? '',

			// type text
			'textDefault' => $this->textDefault,
			'textAllowedPattern' => $this->textAllowedPattern,
			'textMaxLength' => $this->textMaxLength,
			'textUnique' => $this->textUnique,

			// type selection
			'selectionOptions' => $this->getSelectionOptionsArray(),
			'selectionDefault' => $this->selectionDefault,

			// type datetime
			'datetimeDefault' => $this->datetimeDefault,

			// type usergroup
			'usergroupDefault' => $this->getUsergroupDefaultArray(),
			'usergroupMultipleItems' => $this->usergroupMultipleItems,
			'usergroupSelectUsers' => $this->usergroupSelectUsers,
			'usergroupSelectGroups' => $this->usergroupSelectGroups,
			'usergroupSelectTeams' => $this->usergroupSelectTeams,
			'showUserStatus' => $this->showUserStatus,
			'customSettings' => $this->getCustomSettingsArray() ?: [],
		];
	}

	public function getCustomSettingsArray(): array {
		return json_decode((string)$this->customSettings, true) ?: [];
	}

	/**
	 * @throws ValueError
	 */
	public function getType(): string {
		return ColumnType::from($this->type)->value;
	}
}
