<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use OCA\Tables\Errors\BadRequestError;

/**
 * The groups that may see a menu item, page or widget of an application, stored as a JSON
 * list in a text column. NULL means everyone; a list means members of at least one of
 * those groups. The list never grants access to data.
 */
final class GroupVisibility {
	public const MAX_GROUPS = 50;

	/**
	 * @return list<string>|null
	 */
	public static function decode(?string $stored): ?array {
		if ($stored === null || $stored === '') {
			return null;
		}
		$groups = json_decode($stored, true);
		if (!is_array($groups)) {
			return null;
		}
		$groups = array_values(array_filter($groups, static fn (mixed $group): bool => is_string($group) && $group !== ''));
		return $groups === [] ? null : $groups;
	}

	/**
	 * @param list<string>|null $groups
	 */
	public static function encode(?array $groups): ?string {
		return $groups === null || $groups === [] ? null : json_encode(array_values($groups), JSON_THROW_ON_ERROR);
	}

	/**
	 * Checks the shape of a list from a request: strings, no duplicates, at most
	 * {@see self::MAX_GROUPS}. An empty list means everyone, the same as null.
	 *
	 * @return list<string>|null sorted, or null for everyone
	 * @throws BadRequestError
	 */
	public static function normalize(mixed $groups): ?array {
		if ($groups === null || $groups === []) {
			return null;
		}
		if (!is_array($groups) || !array_is_list($groups)) {
			throw new BadRequestError('The groups must be a list of group ids');
		}
		foreach ($groups as $group) {
			if (!is_string($group) || $group === '') {
				throw new BadRequestError('The groups must be a list of group ids');
			}
		}
		$groups = array_values(array_unique($groups));
		if (count($groups) > self::MAX_GROUPS) {
			throw new BadRequestError('At most ' . self::MAX_GROUPS . ' groups can be given');
		}
		sort($groups);
		return $groups;
	}

	/**
	 * @param list<string>|null $groups the groups of the item
	 * @param array<array-key, string> $userGroupIds the groups the user is a member of
	 */
	public static function allows(?array $groups, array $userGroupIds): bool {
		return $groups === null || array_intersect($groups, $userGroupIds) !== [];
	}

	/**
	 * The list without one group, null when no group is left.
	 *
	 * @param list<string>|null $groups
	 * @return list<string>|null
	 */
	public static function without(?array $groups, string $groupId): ?array {
		if ($groups === null) {
			return null;
		}
		$left = array_values(array_filter($groups, static fn (string $group): bool => $group !== $groupId));
		return $left === [] ? null : $left;
	}
}
