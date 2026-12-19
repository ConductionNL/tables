<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * The config of a page of a type that has one, as stored on the page.
 */
interface PageConfig {
	/**
	 * The page type this config belongs to.
	 */
	public function pageType(): string;

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array;
}
