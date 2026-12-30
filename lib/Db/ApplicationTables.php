<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

/**
 * Database table names of applications and the parts they are built from.
 */
final class ApplicationTables {
	public const APPLICATION = 'tables_applications_application';
	public const PAGE = 'tables_applications_page';
	public const PAGE_CONTENT = 'tables_applications_page_content';
	public const NAVIGATION = 'tables_applications_navigation';
	public const NODE_RELATION = 'tables_applications_rel_application_node';
	public const WIDGET = 'tables_applications_widget';
	public const MENU_ITEM = 'tables_applications_menu_item';
	public const SETTINGS = 'tables_applications_settings';

	/**
	 * Names these tables had before 3.0, keyed by the old name.
	 */
	public const RENAMED_FROM = [
		'tables_contexts_context' => self::APPLICATION,
		'tables_contexts_page' => self::PAGE,
		'tables_contexts_page_content' => self::PAGE_CONTENT,
		'tables_contexts_navigation' => self::NAVIGATION,
		'tables_contexts_rel_context_node' => self::NODE_RELATION,
		'tables_contexts_widget' => self::WIDGET,
		'tables_contexts_menu_item' => self::MENU_ITEM,
	];

	/**
	 * The settings table, added after the rename above, by its old name.
	 */
	public const SETTINGS_RENAMED_FROM = [
		'tables_context_settings' => self::SETTINGS,
	];
}
