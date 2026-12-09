<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * What deleting a table does with the relations of other tables that point at its rows.
 */
enum TableDeleteRelationMode {
	/**
	 * Follow each relation's delete behaviour, as when the user deletes all rows of the
	 * table: a restricting relation refuses the delete, a cascade deletes the rows pointing
	 * at the table when the user may delete them, and the other links are removed.
	 */
	case Follow;

	/**
	 * Follow each relation's delete behaviour for an administrator: a restricting relation
	 * refuses the delete, a cascade deletes the rows pointing at the table without checking
	 * permissions.
	 */
	case FollowAsAdmin;

	/**
	 * Only remove the links to the table's rows, whatever the delete behaviour; no row of
	 * another table is deleted and nothing refuses the delete. For removing the data of a
	 * deleted user.
	 */
	case UnlinkOnly;
}
