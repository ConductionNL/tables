<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Config\ConfigLexicon;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\IAppConfig;

/**
 * The tile server of the map widget, set by the admin. Without one no tiles are loaded, so a
 * map never sends a viewer's position to a third party unless the admin chose to.
 */
class MapTileService {
	public function __construct(
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * The tile address template, or an empty string when none is set or the stored one is not a
	 * https address with {z}, {x} and {y} placeholders.
	 */
	public function tileUrl(): string {
		$url = trim($this->appConfig->getValueString(Application::APP_ID, ConfigLexicon::MAP_TILE_URL, ''));
		return self::isValidTileUrl($url) ? $url : '';
	}

	public static function isValidTileUrl(string $url): bool {
		if (!str_starts_with($url, 'https://')) {
			return false;
		}
		foreach (['{z}', '{x}', '{y}'] as $placeholder) {
			if (!str_contains($url, $placeholder)) {
				return false;
			}
		}
		$host = parse_url(str_replace(['{s}', '{z}', '{x}', '{y}', '{r}'], ['a', '0', '0', '0', ''], $url), PHP_URL_HOST);
		return is_string($host) && $host !== '';
	}

	/**
	 * Allows the images of the tile server on the page, and nothing else from it.
	 */
	public function addToPolicy(ContentSecurityPolicy $policy): void {
		$url = $this->tileUrl();
		if ($url === '') {
			return;
		}
		$host = (string)parse_url(str_replace(['{z}', '{x}', '{y}', '{r}'], ['0', '0', '0', ''], $url), PHP_URL_HOST);
		// a {s} subdomain placeholder stands for any subdomain of the server
		$policy->addAllowedImageDomain('https://' . str_replace('{s}', '*', $host));
	}
}
