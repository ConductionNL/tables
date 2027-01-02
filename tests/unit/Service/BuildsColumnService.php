<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\ColumnService;
use ReflectionNamedType;

/**
 * Builds a ColumnService for a test with every dependency mocked.
 *
 * A test passes only the dependencies it cares about, keyed by the constructor
 * parameter name, so a new constructor parameter is a change in the constructor and
 * nowhere else.
 */
trait BuildsColumnService {
	/**
	 * @param array<string, mixed> $overrides Dependencies to use instead of a mock, by constructor parameter name
	 *                                        (`permissionsService`, `mapper`, `l`, `jobList` and so on).
	 *                                        The user id defaults to 'alice'.
	 */
	protected function buildColumnService(array $overrides = []): ColumnService {
		$arguments = [];
		foreach ((new \ReflectionClass(ColumnService::class))->getConstructor()->getParameters() as $parameter) {
			$name = $parameter->getName();
			if (array_key_exists($name, $overrides)) {
				$arguments[$name] = $overrides[$name];
				continue;
			}

			if ($name === 'userId') {
				$arguments[$name] = 'alice';
				continue;
			}

			if ($parameter->isDefaultValueAvailable()) {
				continue;
			}

			$type = $parameter->getType();
			if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
				throw new \LogicException('Cannot mock constructor parameter ' . $name);
			}

			$arguments[$name] = $this->createMock($type->getName());
		}

		return new ColumnService(...$arguments);
	}
}
