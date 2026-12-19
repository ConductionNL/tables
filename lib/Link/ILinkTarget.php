<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

/**
 * One kind of object a link can point at: whether a user may open it and where.
 */
interface ILinkTarget {
	/**
	 * The object type this target answers for, as stored in a link end.
	 */
	public function getType(): string;

	/**
	 * Whether the user may open the object.
	 */
	public function canOpen(string $id, string $userId): bool;

	/**
	 * The absolute URL that opens the object.
	 */
	public function getUrl(string $id): string;

	/**
	 * The id of the object a URL of this instance opens, or null when the
	 * URL does not name an object of this kind.
	 */
	public function idFromUrl(string $url): ?string;

	/**
	 * The title fields of the object a link keeps when it is made, so every
	 * reader of the row sees them, also one who may not open the object.
	 *
	 * @return array<string, string>
	 */
	public function summary(string $id, string $userId): array;
}
