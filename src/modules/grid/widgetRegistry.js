/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import HeaderWidget from './widgets/HeaderWidget.vue'
import TextWidget from './widgets/TextWidget.vue'
import DataWidget from './widgets/DataWidget.vue'
import TablesWidget from './widgets/TablesWidget.vue'
import TabsWidget from './widgets/TabsWidget.vue'
import ObjectTableWidget from './widgets/ObjectTableWidget.vue'
import CardGridWidget from './widgets/CardGridWidget.vue'
import ContainerWidget from './widgets/ContainerWidget.vue'
import ImageWidget from './widgets/ImageWidget.vue'
import VideoWidget from './widgets/VideoWidget.vue'
import StagesWidget from './widgets/StagesWidget.vue'
import DividerWidget from './widgets/DividerWidget.vue'
import LabelWidget from './widgets/LabelWidget.vue'
import BannerWidget from './widgets/BannerWidget.vue'
import StatWidget from './widgets/StatWidget.vue'
import LinkWidget from './widgets/LinkWidget.vue'
import LinksWidget from './widgets/LinksWidget.vue'
import QuickLinksWidget from './widgets/QuickLinksWidget.vue'
import TileWidget from './widgets/TileWidget.vue'
import MenuWidget from './widgets/MenuWidget.vue'
import RowWidget from './widgets/RowWidget.vue'
import MapWidget from './widgets/MapWidget.vue'
import RelatedRowsWidget from './widgets/RelatedRowsWidget.vue'
import ChartWidget from './widgets/ChartWidget.vue'
import PageFilterWidget from './widgets/PageFilterWidget.vue'
import DashboardWidget from './widgets/DashboardWidget.vue'

export const WIDGET_TYPE_HEADER = 'header'
export const WIDGET_TYPE_TEXT = 'text'
export const WIDGET_TYPE_DATA = 'data'
export const WIDGET_TYPE_TABLES = 'tables'
export const WIDGET_TYPE_TABS = 'tabs'
export const WIDGET_TYPE_OBJECT_TABLE = 'objecttable'
export const WIDGET_TYPE_CARD_GRID = 'cardgrid'
export const WIDGET_TYPE_CONTAINER = 'container'
export const WIDGET_TYPE_IMAGE = 'image'
export const WIDGET_TYPE_VIDEO = 'video'
export const WIDGET_TYPE_STAGES = 'stages'
export const WIDGET_TYPE_DIVIDER = 'divider'
export const WIDGET_TYPE_LABEL = 'label'
export const WIDGET_TYPE_BANNER = 'banner'
// Widgets that show one or more numbers over the rows of their table or view
export const STAT_WIDGET_TYPES = ['stat', 'delta', 'gauge', 'statsblock']
export const CHART_WIDGET_TYPES = ['chart', 'stackedbar']
export const AGGREGATE_WIDGET_TYPES = [...STAT_WIDGET_TYPES, ...CHART_WIDGET_TYPES]
export const WIDGET_TYPE_LINK = 'link'
export const WIDGET_TYPE_LINKS = 'links'
export const WIDGET_TYPE_QUICKLINKS = 'quicklinks'
export const WIDGET_TYPE_TILE = 'tile'
export const WIDGET_TYPE_MENU = 'menu'
export const WIDGET_TYPE_ROW = 'row'
export const WIDGET_TYPE_MAP = 'map'
export const WIDGET_TYPE_RELATED_ROWS = 'relatedrows'
export const WIDGET_TYPE_DASHBOARD = 'dashboard'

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
	[WIDGET_TYPE_OBJECT_TABLE]: ObjectTableWidget,
	[WIDGET_TYPE_CARD_GRID]: CardGridWidget,
	[WIDGET_TYPE_CONTAINER]: ContainerWidget,
	[WIDGET_TYPE_IMAGE]: ImageWidget,
	[WIDGET_TYPE_VIDEO]: VideoWidget,
	[WIDGET_TYPE_STAGES]: StagesWidget,
	[WIDGET_TYPE_DIVIDER]: DividerWidget,
	[WIDGET_TYPE_LABEL]: LabelWidget,
	[WIDGET_TYPE_BANNER]: BannerWidget,
	...Object.fromEntries(STAT_WIDGET_TYPES.map(type => [type, StatWidget])),
	...Object.fromEntries(CHART_WIDGET_TYPES.map(type => [type, ChartWidget])),
	pagefilter: PageFilterWidget,
	[WIDGET_TYPE_LINK]: LinkWidget,
	[WIDGET_TYPE_LINKS]: LinksWidget,
	[WIDGET_TYPE_QUICKLINKS]: QuickLinksWidget,
	[WIDGET_TYPE_TILE]: TileWidget,
	[WIDGET_TYPE_MENU]: MenuWidget,
	[WIDGET_TYPE_ROW]: RowWidget,
	[WIDGET_TYPE_MAP]: MapWidget,
	[WIDGET_TYPE_RELATED_ROWS]: RelatedRowsWidget,
	[WIDGET_TYPE_DASHBOARD]: DashboardWidget,
}

/**
 * @param {string} type widget type
 * @return {object|null} the component that renders it
 */
export function getWidgetComponent(type) {
	return widgetComponents[type] ?? null
}
