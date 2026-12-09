<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Carries the target of a relation column across instances.
 *
 * A relation column stores its target and label column by ids, which only mean something on the
 * instance that has them. Exports replace them by a reference: the uuid of the target, the slugs of
 * the application and of the target in it when the column's table and the target share exactly one
 * application, and the uuid and technical name of the label column. An import resolves the
 * reference by uuid, then by the slugs, and only to a target the importing user can read and in
 * which it finds the label column; an unresolved target leaves the column without one.
 *
 * The automatic slugs (application_<id>, table_<id>, view_<id>) are made of ids of one instance
 * too, so a reference carries only slugs that were given.
 *
 * @psalm-import-type TablesRelationTarget from ResponseDefinitions
 */
class RelationTargetService {
	/** The key of the reference in exported custom settings */
	public const REFERENCE = 'relationTarget';

	/** The keys of custom settings that hold instance-local ids, or who set them */
	private const TARGET_SETTINGS = [
		Column::RELATION_TYPE,
		Column::RELATION_TARGET_ID,
		Column::RELATION_LABEL_COLUMN,
		Column::RELATION_TARGET_SET_BY,
	];

	/** The keys of custom settings that say what a delete does to linked rows */
	private const DELETE_SETTINGS = [
		Column::RELATION_ON_DELETE,
		Column::RELATION_ON_TARGET_DELETE,
	];

	public function __construct(
		private readonly TableMapper $tableMapper,
		private readonly ViewMapper $viewMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ContextMapper $contextMapper,
		private readonly ContextNodeRelationMapper $contextNodeRelationMapper,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * The custom settings of the column as an export carries them: the target by reference
	 * instead of by ids.
	 *
	 * @param ?int $applicationId the application being exported, whose slugs a target in it gets
	 * @return array<string, mixed>
	 * @throws InternalError
	 */
	public function exportSettings(Column $column, ?string $userId, ?int $applicationId = null): array {
		$settings = self::withDeleteBehaviours($column, self::withoutTarget($column->getCustomSettingsArray()));
		$reference = $this->reference($column, $userId, $applicationId);
		if ($reference !== null) {
			$settings[self::REFERENCE] = $reference;
		}
		return $settings;
	}

	/**
	 * The portable reference to the target of a relation column, or null when it has none.
	 *
	 * The uuid is always there. The slugs and the label column only when the user can read the
	 * target, so an export tells no more about a target than its user may see.
	 *
	 * @param ?int $applicationId the application being exported, whose slugs a target in it gets
	 * @return ?TablesRelationTarget
	 * @throws InternalError
	 */
	public function reference(Column $column, ?string $userId, ?int $applicationId = null): ?array {
		if ($column->getType() !== Column::TYPE_RELATION) {
			return null;
		}
		$settings = $column->getCustomSettingsArray();
		$type = $settings[Column::RELATION_TYPE] ?? null;
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		if (!in_array($type, [Column::RELATION_TYPE_TABLE, Column::RELATION_TYPE_VIEW], true) || !is_numeric($targetId)) {
			return null;
		}
		$uuid = $this->uuidOf($type, (int)$targetId);
		if ($uuid === null) {
			return null;
		}

		$reference = ['type' => $type, 'uuid' => $uuid];
		if (!$this->permissionsService->canReadRelationTarget($type, (int)$targetId, $userId)) {
			return $reference;
		}
		$reference += $this->applicationSlugs($column->getTableId(), $type, (int)$targetId, $userId, $applicationId);
		$labelColumn = $this->labelColumnReference($settings[Column::RELATION_LABEL_COLUMN] ?? null);
		if ($labelColumn !== null) {
			$reference['labelColumn'] = $labelColumn;
		}
		return $reference;
	}

	/**
	 * Custom settings of a relation as an export carries them: what a delete does to linked rows
	 * is stated, also when it unlinks, so that an import can tell it from an export without it.
	 *
	 * @param array<array-key, mixed> $settings
	 * @return array<array-key, mixed>
	 */
	public static function withDeleteBehaviours(Column $column, array $settings): array {
		if ($column->getType() !== Column::TYPE_RELATION) {
			return $settings;
		}
		foreach (self::DELETE_SETTINGS as $deleteSetting) {
			$settings[$deleteSetting] = $column->getRelationDeleteBehaviour($deleteSetting);
		}
		return $settings;
	}

	/**
	 * Imported custom settings of an existing relation, which keeps what a delete does to linked
	 * rows where the import does not state it: it comes from an export that did not have it yet.
	 *
	 * @param array<array-key, mixed> $incoming
	 * @param array<array-key, mixed> $stored
	 * @return array<array-key, mixed>
	 */
	public static function withStoredDeleteBehaviours(array $incoming, array $stored): array {
		return $incoming + array_intersect_key($stored, array_flip(self::DELETE_SETTINGS));
	}

	/**
	 * Custom settings without the target, as a column is created by an import before its
	 * reference is resolved.
	 *
	 * @param array<array-key, mixed> $settings
	 * @return array<array-key, mixed>
	 */
	public static function withoutTarget(array $settings): array {
		foreach ([...self::TARGET_SETTINGS, self::REFERENCE] as $key) {
			unset($settings[$key]);
		}
		return $settings;
	}

	/**
	 * The reference in imported custom settings, when it is a valid one.
	 *
	 * @param array<array-key, mixed> $settings
	 * @return ?TablesRelationTarget
	 */
	public static function referenceIn(array $settings): ?array {
		$reference = $settings[self::REFERENCE] ?? null;
		if (!is_array($reference)
			|| !in_array($reference['type'] ?? null, [Column::RELATION_TYPE_TABLE, Column::RELATION_TYPE_VIEW], true)
			|| !is_string($reference['uuid'] ?? null) || $reference['uuid'] === '') {
			return null;
		}

		$valid = ['type' => $reference['type'], 'uuid' => $reference['uuid']];
		if (self::isGivenSlugPair($reference['application'] ?? null, $reference['node'] ?? null)) {
			$valid['application'] = $reference['application'];
			$valid['node'] = $reference['node'];
		}
		$labelColumn = is_array($reference['labelColumn'] ?? null) ? $reference['labelColumn'] : [];
		$validLabelColumn = array_filter([
			'uuid' => $labelColumn['uuid'] ?? null,
			'technicalName' => $labelColumn['technicalName'] ?? null,
		], self::isSlug(...));
		if ($validLabelColumn !== []) {
			$valid['labelColumn'] = $validLabelColumn;
		}
		return $valid;
	}

	/**
	 * The reference in an imported column, when it is a relation column with a valid one.
	 *
	 * @param array<array-key, mixed> $column a column as a scheme carries it, with its type and custom settings
	 * @return ?TablesRelationTarget
	 */
	public static function referenceOfColumn(array $column): ?array {
		if (($column['type'] ?? null) !== Column::TYPE_RELATION || !is_array($column['customSettings'] ?? null)) {
			return null;
		}
		return self::referenceIn($column['customSettings']);
	}

	/**
	 * The key of a node created by an import, by the uuid the import gave it.
	 *
	 * @param 'table'|'view' $type
	 */
	public static function importedNodeKey(string $type, string $uuid): string {
		return $type . ':' . $uuid;
	}

	/**
	 * Custom settings an import sets on an existing column: the reference resolved to ids, or no
	 * target when it does not resolve. Settings without a reference come from an export that did
	 * not have one yet; their ids cannot be trusted, so the column keeps the target it has. Settings
	 * without a delete behaviour keep the stored one.
	 *
	 * @param array<array-key, mixed> $incoming
	 * @param array<array-key, mixed> $stored
	 * @param array<string, int> $importedNodes ids of the nodes the import created, by importedNodeKey()
	 * @param string $columnTitle the title of the column, which a refusal names
	 * @return array<array-key, mixed>
	 * @throws InternalError
	 * @throws BadRequestError when the relation would cascade or restrict in a target where the user may not delete rows
	 */
	public function importSettings(array $incoming, array $stored, string $userId, array $importedNodes = [], string $columnTitle = ''): array {
		$settings = self::withStoredDeleteBehaviours(self::withoutTarget($incoming), $stored);
		if (!array_key_exists(self::REFERENCE, $incoming)) {
			$settings += array_intersect_key($stored, array_flip(self::TARGET_SETTINGS));
		} else {
			$reference = self::referenceIn($incoming);
			$resolved = $reference !== null ? $this->resolve($reference, $userId, $importedNodes) : null;
			$settings = $resolved !== null ? $settings + $resolved : $settings;
		}
		$this->assertMayConstrainTargetDeletes($settings, $stored, $columnTitle, $userId);
		return $settings;
	}

	/**
	 * A relation that cascades or restricts when its targets are deleted decides over deletes in
	 * the target, so an import may only set it, or point it elsewhere, for a user who may delete
	 * rows there.
	 *
	 * @param array<array-key, mixed> $settings the imported settings, with the target as ids
	 * @param array<array-key, mixed> $stored the settings the column has, empty for a new column
	 * @throws BadRequestError
	 */
	private function assertMayConstrainTargetDeletes(array $settings, array $stored, string $columnTitle, string $userId): void {
		$behaviour = self::targetDeleteBehaviour($settings);
		$type = $settings[Column::RELATION_TYPE] ?? null;
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		if ($behaviour === Column::RELATION_DELETE_UNLINK || !is_string($type) || !is_numeric($targetId)) {
			return;
		}
		$unchanged = self::targetDeleteBehaviour($stored) === $behaviour
			&& ($stored[Column::RELATION_TYPE] ?? null) === $type
			&& (int)($stored[Column::RELATION_TARGET_ID] ?? 0) === (int)$targetId;
		if (!$unchanged && !$this->permissionsService->canDeleteRowsInRelationTarget($type, (int)$targetId, $userId)) {
			$message = 'The relation column "' . $columnTitle . '" may only cascade or restrict when its targets are deleted if you may delete rows in its target.';
			throw new BadRequestError($message, 0, null, $message);
		}
	}

	/**
	 * @param array<array-key, mixed> $settings
	 */
	private static function targetDeleteBehaviour(array $settings): string {
		$behaviour = $settings[Column::RELATION_ON_TARGET_DELETE] ?? null;
		return in_array($behaviour, Column::RELATION_DELETE_BEHAVIOURS, true) ? $behaviour : Column::RELATION_DELETE_UNLINK;
	}

	/**
	 * Points a column an import created at the target its reference resolves to, set by the
	 * importing user. Without a resolved target the column keeps none. A relation that cascades
	 * or restricts when its targets are deleted needs a user who may delete rows in the target.
	 *
	 * @param TablesRelationTarget $reference
	 * @param array<string, int> $importedNodes ids of the nodes the import created, by importedNodeKey()
	 * @return bool whether the target resolved
	 * @throws InternalError
	 * @throws BadRequestError when the relation cascades or restricts in a target where the user may not delete rows
	 */
	public function attach(int $columnId, array $reference, string $userId, array $importedNodes = []): bool {
		$resolved = $this->resolve($reference, $userId, $importedNodes);
		if ($resolved === null) {
			return false;
		}
		try {
			$column = $this->columnMapper->find($columnId);
			$settings = self::withoutTarget($column->getCustomSettingsArray()) + $resolved;
			$settings[Column::RELATION_TARGET_SET_BY] = $userId;
			$this->assertMayConstrainTargetDeletes($settings, [], (string)$column->getTitle(), $userId);
			$column->setCustomSettings(json_encode($settings, JSON_THROW_ON_ERROR));
			$this->columnMapper->update($column);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception|\JsonException $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		return true;
	}

	/**
	 * Whether an import would resolve the reference, counting the nodes it would create.
	 *
	 * @param TablesRelationTarget $reference
	 * @param array<string, true> $importedNodeKeys the nodes the import would create, by importedNodeKey()
	 * @throws InternalError
	 */
	public function canResolve(array $reference, string $userId, array $importedNodeKeys = []): bool {
		// the label column of a node the import creates is not there yet, an export of it has it
		return isset($importedNodeKeys[self::importedNodeKey($reference['type'], $reference['uuid'])])
			|| $this->resolve($reference, $userId) !== null;
	}

	/**
	 * The ids the reference resolves to: the target and its label column. Without the label column
	 * a relation has no target (RelationService, ColumnService), so it does not resolve then.
	 *
	 * @param TablesRelationTarget $reference
	 * @param array<string, int> $importedNodes ids of the nodes the import created, by importedNodeKey()
	 * @return ?array{relationType: 'table'|'view', targetId: int, labelColumn: int}
	 * @throws InternalError
	 */
	public function resolve(array $reference, string $userId, array $importedNodes = []): ?array {
		$targetId = $this->resolveTarget($reference, $userId, $importedNodes);
		if ($targetId === null) {
			return null;
		}
		$labelColumnId = $this->resolveLabelColumn($reference['labelColumn'] ?? [], $reference['type'], $targetId);
		if ($labelColumnId === null) {
			return null;
		}
		return [Column::RELATION_TYPE => $reference['type'], Column::RELATION_TARGET_ID => $targetId, Column::RELATION_LABEL_COLUMN => $labelColumnId];
	}

	/**
	 * The target by the node the import created for it, by uuid, and else by the slugs; each
	 * only when the user can read it.
	 *
	 * @param TablesRelationTarget $reference
	 * @param array<string, int> $importedNodes
	 * @throws InternalError
	 */
	private function resolveTarget(array $reference, string $userId, array $importedNodes): ?int {
		$type = $reference['type'];
		$candidates = [
			$importedNodes[self::importedNodeKey($type, $reference['uuid'])] ?? null,
			$this->idByUuid($type, $reference['uuid']),
		];
		foreach ($candidates as $candidate) {
			if ($candidate !== null && $this->permissionsService->canReadRelationTarget($type, $candidate, $userId)) {
				return $candidate;
			}
		}
		if (!self::isGivenSlugPair($reference['application'] ?? null, $reference['node'] ?? null)) {
			return null;
		}
		return $this->idBySlugs($type, $reference['application'], $reference['node'], $userId);
	}

	/**
	 * The one readable node with the slug in an application with the slug that the user can
	 * access; when there are several, the reference is ambiguous and resolves to none.
	 *
	 * @param 'table'|'view' $type
	 * @throws InternalError
	 */
	private function idBySlugs(string $type, string $applicationSlug, string $nodeSlug, string $userId): ?int {
		try {
			$relations = $this->contextNodeRelationMapper->findAllByApplicationSlug($applicationSlug, $nodeSlug, self::nodeType($type));
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		$found = [];
		foreach ($relations as $relation) {
			if ($this->canAccessApplication($relation->getContextId(), $userId)
				&& $this->permissionsService->canReadRelationTarget($type, $relation->getNodeId(), $userId)) {
				$found[$relation->getNodeId()] = true;
			}
		}
		return count($found) === 1 ? (int)array_key_first($found) : null;
	}

	/**
	 * The label column among the columns of the target, by uuid and else by technical name.
	 *
	 * @param array{uuid?: string, technicalName?: string} $labelColumn
	 * @param 'table'|'view' $type
	 * @throws InternalError
	 */
	private function resolveLabelColumn(array $labelColumn, string $type, int $targetId): ?int {
		if ($labelColumn === []) {
			return null;
		}
		try {
			$columns = $type === Column::RELATION_TYPE_TABLE
				? $this->columnMapper->findAllByTable($targetId)
				: $this->columnMapper->findAll($this->viewMapper->find($targetId)->getColumnIds());
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		foreach (['uuid' => 'getUuid', 'technicalName' => 'getTechnicalName'] as $key => $getter) {
			if (!isset($labelColumn[$key])) {
				continue;
			}
			foreach ($columns as $column) {
				if ($column->$getter() === $labelColumn[$key]) {
					return $column->getId();
				}
			}
		}
		return null;
	}

	/**
	 * The slugs of the application the column's table and the target share: the exported
	 * application when the target is in it, else the one application both are in, among the
	 * applications the user can access. None or several give no slugs.
	 *
	 * @param 'table'|'view' $type
	 * @return array{application?: string, node?: string}
	 * @throws InternalError
	 */
	private function applicationSlugs(int $sourceTableId, string $type, int $targetId, ?string $userId, ?int $applicationId): array {
		try {
			$targetPlaces = [];
			foreach ($this->contextNodeRelationMapper->findAllByNode(self::nodeType($type), $targetId) as $relation) {
				$targetPlaces[$relation->getContextId()] = $relation;
			}
			if ($applicationId !== null && isset($targetPlaces[$applicationId])) {
				$shared = [$applicationId];
			} else {
				$sourceApplications = array_map(
					static fn (ContextNodeRelation $relation): int => $relation->getContextId(),
					$this->contextNodeRelationMapper->findAllByNode(Application::NODE_TYPE_TABLE, $sourceTableId),
				);
				$shared = array_values(array_filter(
					array_unique(array_intersect(array_keys($targetPlaces), $sourceApplications)),
					fn (int $contextId): bool => $this->canAccessApplication($contextId, $userId),
				));
			}
			if (count($shared) !== 1) {
				return [];
			}
			$application = $this->contextMapper->findById($shared[0]);
		} catch (Exception|NotFoundError $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		$slugs = ['application' => $application->getSlug(), 'node' => $targetPlaces[$shared[0]]->getSlug()];
		return self::isGivenSlugPair($slugs['application'], $slugs['node']) ? $slugs : [];
	}

	/**
	 * @return ?array{uuid?: string, technicalName?: string}
	 * @throws InternalError
	 */
	private function labelColumnReference(mixed $labelColumnId): ?array {
		if (!is_numeric($labelColumnId)) {
			return null;
		}
		try {
			$column = $this->columnMapper->find((int)$labelColumnId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		$reference = array_filter([
			'uuid' => $column->getUuid(),
			'technicalName' => $column->getTechnicalName(),
		], self::isSlug(...));
		return $reference !== [] ? $reference : null;
	}

	/**
	 * @param 'table'|'view' $type
	 * @throws InternalError
	 */
	private function uuidOf(string $type, int $targetId): ?string {
		try {
			$uuid = $type === Column::RELATION_TYPE_TABLE
				? $this->tableMapper->find($targetId)->getUuid()
				: $this->viewMapper->find($targetId)->getUuid();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
		return is_string($uuid) && $uuid !== '' ? $uuid : null;
	}

	/**
	 * @param 'table'|'view' $type
	 * @throws InternalError
	 */
	private function idByUuid(string $type, string $uuid): ?int {
		try {
			return $type === Column::RELATION_TYPE_TABLE
				? $this->tableMapper->findByUuid($uuid)->getId()
				: $this->viewMapper->findByUuid($uuid)?->getId();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}

	private function canAccessApplication(int $contextId, ?string $userId): bool {
		try {
			return $this->permissionsService->canAccessContextById($contextId, $userId);
		} catch (NotFoundError) {
			return false;
		}
	}

	/**
	 * @param 'table'|'view' $type
	 */
	private static function nodeType(string $type): int {
		return $type === Column::RELATION_TYPE_TABLE ? Application::NODE_TYPE_TABLE : Application::NODE_TYPE_VIEW;
	}

	/**
	 * Whether both are slugs and neither has the automatic form, which is made of ids of one instance.
	 *
	 * @psalm-assert-if-true non-empty-string $application
	 * @psalm-assert-if-true non-empty-string $node
	 */
	private static function isGivenSlugPair(mixed $application, mixed $node): bool {
		return self::isSlug($application) && self::isSlug($node)
			&& !Context::isDefaultSlug($application) && !ContextNodeRelation::isDefaultSlug($node);
	}

	/**
	 * @psalm-assert-if-true non-empty-string $value
	 */
	private static function isSlug(mixed $value): bool {
		return is_string($value) && $value !== '';
	}
}
