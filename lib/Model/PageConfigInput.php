<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;

/**
 * Reads the `config` argument of the page routes into the config of its page type.
 */
final class PageConfigInput {
	/**
	 * Config for a page that is created with `$pageType`. A page type without config
	 * gets the config read as links config, which the service then refuses for it.
	 *
	 * @throws BadRequestError
	 */
	public static function forType(string $pageType, mixed $config): PageConfig {
		if ($pageType === Page::TYPE_FILES) {
			return FilesPageConfig::fromInputArray($config);
		}
		if ($pageType === Page::TYPE_MAP) {
			return MapPageConfig::fromInputArray($config);
		}
		return LinksPageConfig::fromInputArray($config);
	}

	/**
	 * Config for an existing page whose type the caller does not know yet: `{fileId}`
	 * is files config, anything else is read as links config.
	 *
	 * @throws BadRequestError
	 */
	public static function byShape(mixed $config): PageConfig {
		if (is_array($config) && array_key_exists('fileId', $config)) {
			return FilesPageConfig::fromInputArray($config);
		}
		if (is_array($config) && array_key_exists('nodeRelId', $config)) {
			return MapPageConfig::fromInputArray($config);
		}
		return LinksPageConfig::fromInputArray($config);
	}
}
