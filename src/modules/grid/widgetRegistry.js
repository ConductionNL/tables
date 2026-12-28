/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import HeaderWidget from './widgets/HeaderWidget.vue'
import TextWidget from './widgets/TextWidget.vue'
import DataWidget from './widgets/DataWidget.vue'
import TablesWidget from './widgets/TablesWidget.vue'
import TabsWidget from './widgets/TabsWidget.vue'
import RowWidget from './widgets/RowWidget.vue'
import FormWidget from './widgets/FormWidget.vue'
import LocationWidget from './widgets/LocationWidget.vue'

export const WIDGET_TYPE_HEADER = 'header'
export const WIDGET_TYPE_TEXT = 'text'
export const WIDGET_TYPE_DATA = 'data'
export const WIDGET_TYPE_TABLES = 'tables'
export const WIDGET_TYPE_TABS = 'tabs'
export const WIDGET_TYPE_ROW = 'row'
export const WIDGET_TYPE_FORM = 'form'
export const WIDGET_TYPE_LOCATION = 'location'

/**
 * The component that renders each widget type. Everything else about a type,
 * its title, default size and the schema of its content, comes from the server
 * (see GridWidgetTypes.php) so the form and the validation share one definition.
 */
const widgetComponents = {
	[WIDGET_TYPE_HEADER]: HeaderWidget,
	[WIDGET_TYPE_TEXT]: TextWidget,
	[WIDGET_TYPE_DATA]: DataWidget,
	[WIDGET_TYPE_TABLES]: TablesWidget,
	[WIDGET_TYPE_TABS]: TabsWidget,
	[WIDGET_TYPE_ROW]: RowWidget,
	[WIDGET_TYPE_FORM]: FormWidget,
	[WIDGET_TYPE_LOCATION]: LocationWidget,
}

/**
 * @param {string} type widget type
 * @return {object|null} the component that renders it
 */
export function getWidgetComponent(type) {
	return widgetComponents[type] ?? null
}
