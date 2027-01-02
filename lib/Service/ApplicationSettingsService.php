<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationSetting;
use OCA\Tables\Db\ApplicationSettingMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * @psalm-import-type TablesApplicationSettings from ResponseDefinitions
 *
 * Settings of an application: every member reads them, only its managers write the schema and
 * the values, and values are checked against the schema before they are stored.
 */
class ApplicationSettingsService {
	use TTransactional;

	private const SCALAR_TYPES = ['string', 'integer', 'number', 'boolean', 'array', 'object'];

	public function __construct(
		private readonly ApplicationSettingMapper $mapper,
		private readonly PermissionsService $permissions,
		private readonly ApplicationMapper $applicationMapper,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @return TablesApplicationSettings
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	public function get(int $contextId, string $userId): array {
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application not found');
		}
		$setting = $this->find($contextId);
		return [
			'contextId' => $contextId,
			'schema' => $setting?->getSchemaObject() ?? new \stdClass(),
			'values' => $setting?->getValuesObject() ?? new \stdClass(),
		];
	}

	/**
	 * @param array<string, mixed> $schema
	 * @return TablesApplicationSettings
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function setSchema(int $contextId, array $schema, string $userId): array {
		$this->assertManager($contextId, $userId);
		$this->assertValidSchema($schema);
		return $this->whileLocked($contextId, function () use ($contextId, $schema, $userId): array {
			$setting = $this->find($contextId) ?? $this->newSetting($contextId);
			try {
				$this->assertValuesMatch($setting->getValuesArray(), $schema, false);
			} catch (BadRequestError $e) {
				throw new BadRequestError('The schema does not fit the stored settings: ' . $e->getMessage(), 0, $e);
			}
			$setting->setSettingsSchema(json_encode($schema, JSON_THROW_ON_ERROR));
			$setting->setLastEditBy($userId);
			return $this->save($setting)->jsonSerialize();
		});
	}

	/**
	 * Saves the given values over the stored ones: a setting that is not given keeps its
	 * value, and a null removes it, so managers who save different settings do not
	 * overwrite each other.
	 *
	 * @param array<string, mixed> $values
	 * @return TablesApplicationSettings
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function setValues(int $contextId, array $values, string $userId): array {
		$this->assertManager($contextId, $userId);
		return $this->whileLocked($contextId, function () use ($contextId, $values, $userId): array {
			$setting = $this->find($contextId) ?? $this->newSetting($contextId);
			$values = array_filter(array_replace($setting->getValuesArray(), $values), static fn (mixed $value): bool => $value !== null);
			$this->assertValuesMatch($values, $setting->getSchemaArray());
			$setting->setSettingValues(json_encode((object)$values, JSON_THROW_ON_ERROR));
			$setting->setLastEditBy($userId);
			return $this->save($setting)->jsonSerialize();
		});
	}

	/**
	 * Runs a read, check and write of the settings in a transaction that holds the lock on the
	 * application, the one its delete takes, so writes of the same application wait for each
	 * other and none writes settings of an application that is deleted meanwhile.
	 *
	 * @template T
	 * @param \Closure(): T $write
	 * @return T
	 * @throws NotFoundError when the application is gone
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function whileLocked(int $contextId, \Closure $write): mixed {
		try {
			return $this->atomic(function () use ($contextId, $write): mixed {
				if (!$this->applicationMapper->lock($contextId)) {
					throw new NotFoundError('Application not found');
				}
				return $write();
			}, $this->db);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}

	/**
	 * The settings as an export of the application carries them. Preferences are personal
	 * and never part of it.
	 *
	 * @return array{schema: array<string, mixed>, values: array<string, mixed>}
	 * @throws InternalError
	 */
	public function export(int $contextId): array {
		$setting = $this->find($contextId);
		return [
			'schema' => $setting?->getSchemaArray() ?? [],
			'values' => $setting?->getValuesArray() ?? [],
		];
	}

	/**
	 * The settings of an application as a scheme or an account export writes
	 * them: every JSON object in them, also an empty one, stays an object.
	 *
	 * @return array{schema: \stdClass, values: \stdClass}
	 * @throws InternalError
	 */
	public function exportObjects(int $contextId): array {
		$setting = $this->find($contextId);
		return [
			'schema' => $setting?->getSchemaObject() ?? new \stdClass(),
			'values' => $setting?->getValuesObject() ?? new \stdClass(),
		];
	}

	/**
	 * Checks exported settings before anything is written: the schema must be valid and the
	 * values must match it.
	 *
	 * @return array{schema: array<string, mixed>, values: array<string, mixed>}
	 * @throws BadRequestError
	 */
	public function validateImport(mixed $settings): array {
		if (!is_array($settings) || !is_array($settings['schema'] ?? []) || !is_array($settings['values'] ?? [])) {
			throw new BadRequestError('The settings of a scheme must hold a schema and values as objects');
		}
		/** @var array<string, mixed> $schema */
		$schema = $settings['schema'] ?? [];
		/** @var array<string, mixed> $values */
		$values = $settings['values'] ?? [];
		if ($schema !== []) {
			$this->assertValidSchema($schema);
		}
		$this->assertValuesMatch($values, $schema);
		return ['schema' => $schema, 'values' => $values];
	}

	/**
	 * Replaces the settings of an application with imported ones, as its manager; empty
	 * settings remove them.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function import(int $contextId, mixed $settings, string $userId): void {
		$this->assertManager($contextId, $userId);
		$validated = $this->validateImport($settings);
		$this->whileLocked($contextId, fn () => $this->store($contextId, $validated, $userId));
	}

	/**
	 * Stores the settings of an application that is being created by an import, inside its
	 * transaction, where the importing user is the owner.
	 *
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function restore(int $contextId, mixed $settings, string $userId): void {
		$this->store($contextId, $this->validateImport($settings), $userId);
	}

	/**
	 * @param array{schema: array<string, mixed>, values: array<string, mixed>} $settings
	 * @throws InternalError
	 */
	private function store(int $contextId, array $settings, string $userId): void {
		if ($settings['schema'] === [] && $settings['values'] === []) {
			$this->deleteForContext($contextId);
			return;
		}
		$setting = $this->find($contextId) ?? $this->newSetting($contextId);
		$setting->setSettingsSchema(json_encode($settings['schema'], JSON_THROW_ON_ERROR));
		$setting->setSettingValues(json_encode($settings['values'], JSON_THROW_ON_ERROR));
		$setting->setLastEditBy($userId);
		$this->save($setting);
	}

	/**
	 * Removes the settings of an application; called inside the transaction that deletes it.
	 *
	 * @throws InternalError
	 */
	public function deleteForContext(int $contextId): void {
		try {
			$this->mapper->deleteByContextId($contextId);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}

	/**
	 * A member who may not see the application gets "not found", a member who may see it but
	 * not manage it gets "permission denied".
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertManager(int $contextId, string $userId): void {
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application not found');
		}
		if (!$this->permissions->canManageContextById($contextId, $userId)) {
			throw new PermissionError('Only managers of the application can change its settings');
		}
	}

	/**
	 * @param array<string, mixed> $schema
	 * @throws BadRequestError
	 */
	private function assertValidSchema(array $schema): void {
		if (($schema['type'] ?? 'object') !== 'object') {
			throw new BadRequestError('The settings schema must describe an object');
		}
		$properties = $schema['properties'] ?? [];
		if (!is_array($properties)) {
			throw new BadRequestError('The properties of the settings schema must be an object');
		}
		foreach ($properties as $name => $property) {
			$type = is_array($property) ? ($property['type'] ?? null) : null;
			if (!is_string($name) || !in_array($type, self::SCALAR_TYPES, true)) {
				throw new BadRequestError('Setting ' . $name . ' needs one of the types ' . implode(', ', self::SCALAR_TYPES));
			}
		}
		$requiredList = $schema['required'] ?? [];
		if (!is_array($requiredList) || !array_is_list($requiredList)) {
			throw new BadRequestError('The required settings of the schema must be a list of names');
		}
		foreach ($requiredList as $required) {
			if (!is_string($required) || !isset($properties[$required])) {
				throw new BadRequestError('Required setting ' . (is_string($required) ? $required : json_encode($required)) . ' is not declared');
			}
		}
	}

	/**
	 * Values are checked against the declared properties: unknown names, wrong types, values
	 * outside an enum or below the minimum or above the maximum of a number, and, when all
	 * are required, missing required settings are refused. A new schema is checked against
	 * the stored values without the last rule, so a required setting can be declared before
	 * it gets its value.
	 *
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $schema
	 * @throws BadRequestError
	 */
	private function assertValuesMatch(array $values, array $schema, bool $requireAll = true): void {
		$properties = $schema['properties'] ?? [];
		foreach ($values as $name => $value) {
			if (!isset($properties[$name])) {
				throw new BadRequestError('Setting ' . $name . ' is not declared in the schema of the application');
			}
			$this->assertValueMatches((string)$name, $value, $properties[$name]);
		}
		foreach ($requireAll ? (array)($schema['required'] ?? []) : [] as $required) {
			if (!array_key_exists($required, $values)) {
				throw new BadRequestError('Setting ' . $required . ' is required');
			}
		}
	}

	/**
	 * @param array<string, mixed> $property
	 * @throws BadRequestError
	 */
	private function assertValueMatches(string $name, mixed $value, array $property): void {
		$matches = match ($property['type']) {
			'string' => is_string($value),
			'integer' => is_int($value),
			'number' => is_int($value) || is_float($value),
			'boolean' => is_bool($value),
			'array' => is_array($value) && array_is_list($value),
			'object' => is_array($value) && ($value === [] || !array_is_list($value)),
			default => false,
		};
		if (!$matches) {
			throw new BadRequestError('Setting ' . $name . ' must be of type ' . $property['type']);
		}
		if (isset($property['enum']) && is_array($property['enum']) && !in_array($value, $property['enum'], true)) {
			throw new BadRequestError('Setting ' . $name . ' must be one of the allowed values');
		}
		if ((is_int($value) || is_float($value)) && isset($property['minimum']) && is_numeric($property['minimum']) && $value < $property['minimum']) {
			throw new BadRequestError('Setting ' . $name . ' must be at least ' . $property['minimum']);
		}
		if ((is_int($value) || is_float($value)) && isset($property['maximum']) && is_numeric($property['maximum']) && $value > $property['maximum']) {
			throw new BadRequestError('Setting ' . $name . ' must be at most ' . $property['maximum']);
		}
	}

	/**
	 * @throws InternalError
	 */
	private function find(int $contextId): ?ApplicationSetting {
		try {
			return $this->mapper->findByContextId($contextId);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}

	private function newSetting(int $contextId): ApplicationSetting {
		$setting = new ApplicationSetting();
		$setting->setContextId($contextId);
		return $setting;
	}

	/**
	 * @throws InternalError
	 */
	private function save(ApplicationSetting $setting): ApplicationSetting {
		try {
			return $setting->getId() === null ? $this->mapper->insert($setting) : $this->mapper->update($setting);
		} catch (Exception $e) {
			throw new InternalError($e->getMessage(), 0, $e);
		}
	}
}
