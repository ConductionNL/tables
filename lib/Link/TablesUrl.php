<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\AppInfo\Application;
use OCP\IURLGenerator;

/**
 * Reads which Tables object a URL of this instance opens, with or without
 * index.php. A row opens under its table, a view or an application page.
 */
class TablesUrl {
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	public function rowId(string $url): ?int {
		return $this->match($url, '(?:(?:table|view)\/\d+|application\/\d+(?:\/page\/\d+)?)\/row\/(\d+)');
	}

	public function tableId(string $url): ?int {
		return $this->match($url, 'table\/(\d+)');
	}

	public function applicationId(string $url): ?int {
		return $this->match($url, 'application\/(\d+)');
	}

	/**
	 * The number the pattern captures in the fragment of a Tables URL, or null.
	 */
	private function match(string $url, string $fragmentPattern): ?int {
		foreach (['/apps/' . Application::APP_ID, '/index.php/apps/' . Application::APP_ID] as $path) {
			$start = preg_quote($this->urlGenerator->getAbsoluteURL($path), '/');
			if (preg_match('/^' . $start . '\/#\/' . $fragmentPattern . '$/i', $url, $matches) === 1) {
				return (int)$matches[1];
			}
		}
		return null;
	}
}
