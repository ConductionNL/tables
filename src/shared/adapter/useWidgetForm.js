/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { reactive } from 'vue'

/**
 * The default settings of a widget type, as `GET /api/2/widget-types` describes them.
 *
 * @param {object|undefined} widgetType One entry of the widget types listing
 * @return {object} Each setting key with its default, null when it has none
 */
export function defaultSettings(widgetType) {
	const settings = {}
	for (const [key, setting] of Object.entries(widgetType?.settings ?? {})) {
		settings[key] = setting.default ?? null
	}
	return settings
}

/**
 * The state of the add and edit widget dialog.
 *
 * @param {Array<object>} widgetTypes The widget types listing
 * @return {object} The reactive form with setType, prefill and toWidget
 */
export function useWidgetForm(widgetTypes) {
	const typeOf = type => widgetTypes.find(entry => entry.type === type)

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
		 * Fills the form from a stored widget, keeping only the settings its type knows.
		 *
		 * @param {{type: string, title?: string, source?: object|null, settings?: object}} widget The widget being edited
		 */
		prefill(widget) {
			form.setType(widget.type)
			form.title = widget.title ?? ''
			form.source = widget.source ?? null
			for (const key of Object.keys(form.settings)) {
				if (widget.settings && Object.hasOwn(widget.settings, key)) {
					form.settings[key] = widget.settings[key]
				}
			}
		},

		/**
		 * The widget as the page routes take it.
		 *
		 * @return {{type: string, title: string, source: object|null, settings: object}} The widget
		 */
		toWidget() {
			return { type: form.type, title: form.title, source: form.source, settings: { ...form.settings } }
		},
	})
	return form
}
