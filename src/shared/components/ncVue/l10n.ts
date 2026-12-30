/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { translate } from '@nextcloud/l10n'

/**
 * Translate a string of the copied nextcloud-vue components in the tables catalogue.
 *
 * @param text the English text
 * @param vars the placeholders
 */
export function t(text: string, vars?: Record<string, string | number>): string {
	return translate('tables', text, vars)
}
