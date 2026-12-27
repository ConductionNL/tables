/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @param {object} action a page action as the actions route takes it
 * @return {boolean} whether it names everything its kind needs: a page to open, or a table or view with the column it sets
 */
export function isCompleteAction(action) {
	const settings = action.settings ?? {}
	switch (action.kind) {
	case 'open_page':
		return !!settings.page
	case 'set_value':
		return !!settings.nodeRelId && !!settings.columnId
	case 'create_row':
		return !!settings.nodeRelId
	default:
		return false
	}
}

/**
 * @param {object[]} actions the actions of a page or widget, as the editor holds them
 * @return {boolean} whether every action has a label and names what its kind needs
 */
export function areCompleteActions(actions) {
	return actions.every(action => action.label.trim() !== '' && isCompleteAction(action))
}

/**
 * @param {object[]} actions the actions as the editor holds them
 * @return {object[]} the actions as the actions routes take them
 */
export function actionsToSave(actions) {
	return actions.map(action => ({ ...action, label: action.label.trim() }))
}
