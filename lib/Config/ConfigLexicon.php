<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Config;

use OCP\Config\Lexicon\Entry;
use OCP\Config\Lexicon\ILexicon;
use OCP\Config\Lexicon\Strictness;
use OCP\Config\ValueType;

/**
 * Config Lexicon for tables.
 *
 * Please Add & Manage your Config Keys in that file and keep the Lexicon up to date!
 *
 * {@see ILexicon}
 */
class ConfigLexicon implements ILexicon {
	public const FEDERATION_ENABLED = 'federationEnabled';
	public const ROWS_PAGING_THRESHOLD = 'rowsPagingThreshold';
	public const ROWS_PAGING_THRESHOLD_DEFAULT = 2000;
	public const MAP_TILE_URL = 'mapTileUrl';

	#[\Override]
	public function getStrictness(): Strictness {
		return Strictness::IGNORE;
	}

	#[\Override]
	public function getAppConfigs(): array {
		return [
			new Entry(self::FEDERATION_ENABLED, ValueType::BOOL, true, 'Enable or disable federated table sharing'),
			new Entry(self::ROWS_PAGING_THRESHOLD, ValueType::INT, self::ROWS_PAGING_THRESHOLD_DEFAULT, 'Number of rows above which the table view reads one page at a time from the server; 0 always loads every row'),
			new Entry(self::MAP_TILE_URL, ValueType::STRING, '', 'Tile address of the map widget, https with {z}, {x} and {y}; empty loads no tiles'),
		];
	}

	#[\Override]
	public function getUserConfigs(): array {
		return [];
	}
}
