/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const TYPED_PATHS = {
	detail: '/apps/tables/api/2/applications/{contextId}/detail-pages',
	form: '/apps/tables/api/2/applications/{contextId}/form-pages',
	list: '/apps/tables/api/2/applications/{contextId}/list-pages',
	roadmap: '/apps/tables/api/2/applications/{contextId}/roadmap-pages',
}

/**
 * The route and body that create a page of the given type. A type with a route of its own
 * goes there; any other page goes to the pages route, which is told its type.
 *
 * @param {string|undefined} pageType the type of the page; none makes a grid page
 * @param {object} fields title, slug, icon, description and the fields of the type
 * @return {{path: string, body: object}} the OCS path, with a contextId placeholder, and the body
 */
export function pageCreateRequest(pageType, fields) {
	if (TYPED_PATHS[pageType]) {
		return { path: TYPED_PATHS[pageType], body: fields }
	}
	return {
		path: '/apps/tables/api/2/applications/{contextId}/pages',
		body: pageType ? { ...fields, pageType } : fields,
	}
}
