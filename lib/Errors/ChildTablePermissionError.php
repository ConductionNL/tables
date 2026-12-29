<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Errors;

/**
 * An import refused because it would change a child table the user cannot manage. The message
 * is translated and meant for the user.
 */
class ChildTablePermissionError extends PermissionError {
}
