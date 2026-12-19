/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import HeaderWidget from './widgets/HeaderWidget.vue'
import TextWidget from './widgets/TextWidget.vue'
import DataWidget from './widgets/DataWidget.vue'
import TablesWidget from './widgets/TablesWidget.vue'
import TabsWidget from './widgets/TabsWidget.vue'
import StatWidget from './widgets/StatWidget.vue'
import ChartWidget from './widgets/ChartWidget.vue'
import PageFilterWidget from './widgets/PageFilterWidget.vue'

export const WIDGET_TYPE_HEADER = 'header'
export const WIDGET_TYPE_TEXT = 'text'
export const WIDGET_TYPE_DATA = 'data'
export const WIDGET_TYPE_TABLES = 'tables'
export const WIDGET_TYPE_TABS = 'tabs'
// Widgets that show one or more numbers over the rows of their table or view
export const STAT_WIDGET_TYPES = ['stat', 'delta', 'gauge', 'statsblock']
export const CHART_WIDGET_TYPES = ['chart', 'stackedbar']
export const AGGREGATE_WIDGET_TYPES = [...STAT_WIDGET_TYPES, ...CHART_WIDGET_TYPES]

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
	...Object.fromEntries(STAT_WIDGET_TYPES.map(type => [type, StatWidget])),
	...Object.fromEntries(CHART_WIDGET_TYPES.map(type => [type, ChartWidget])),
	pagefilter: PageFilterWidget,
}

/**
 * @param {string} type widget type
 * @return {object|null} the component that renders it
 */
export function getWidgetComponent(type) {
	return widgetComponents[type] ?? null
}
