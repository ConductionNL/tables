/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { reactive } from 'vue'
import { defaultSettings } from '../../modules/grid/gridLayout.js'

// One rule for the defaults of a widget type, shared with the widget dialog: each default is a copy
export { defaultSettings }

/**
 * The state of the add and edit widget dialog.
 *
 * @param {Array<object>|function(): Array<object>} widgetTypes The widget types listing, or a getter
 *   for a listing that loads later, such as the one in the store
 * @return {object} The reactive form with setType, prefill and toWidget
 */
export function useWidgetForm(widgetTypes) {
	const listing = () => (typeof widgetTypes === 'function' ? widgetTypes() : widgetTypes) ?? []
	const typeOf = type => listing().find(entry => entry.type === type)

	const form = reactive({
		type: null,
		title: '',
		source: null,
		settings: {},

		/**
		 * Switches the widget type; the settings of the previous type are dropped for fresh defaults.
		 *
		 * @param {string} type The new widget type
		 */
		setType(type) {
			form.type = type
			form.settings = defaultSettings(typeOf(type))
			if (!typeOf(type)?.hasSource) {
				form.source = null
			}
		},

		/**
		 * Fills the form from a stored widget, keeping only the settings its type knows; each is a copy,
		 * so editing the form never changes the stored widget before it is saved.
		 *
		 * @param {{type: string, title?: string, source?: object|null, settings?: object}} widget The widget being edited
		 */
		prefill(widget) {
			form.setType(widget.type)
			form.title = widget.title ?? ''
			form.source = widget.source ?? null
			for (const key of Object.keys(form.settings)) {
				if (widget.settings && Object.hasOwn(widget.settings, key)) {
					form.settings[key] = JSON.parse(JSON.stringify(widget.settings[key] ?? null))
				}
			}
		},

		/**
		 * The widget as the page routes take it, as a copy the form no longer touches.
		 *
		 * @return {{type: string, title: string, source: object|null, settings: object}} The widget
		 */
		toWidget() {
			return { type: form.type, title: form.title, source: form.source, settings: JSON.parse(JSON.stringify(form.settings)) }
		},
	})
	return form
}
