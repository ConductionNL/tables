/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'
import { defineStore } from 'pinia'
import { generateOcsUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'
import displayError from '../shared/utils/displayError.js'

/**
 * The Nextcloud system tags the current user may assign to tag cells, loaded once.
 */
export const useTagsStore = defineStore('tags', {
	state: () => ({
		tags: [],
		canCreate: false,
		loading: null,
	}),

	actions: {
		/**
		 * @return {Promise<void>}
		 */
		load() {
			this.loading ??= axios.get(generateOcsUrl('/apps/tables/api/2/tags'))
				.then(res => {
					this.tags = res.data.ocs.data.tags
					this.canCreate = res.data.ocs.data.canCreate
				})
				.catch(e => {
					this.loading = null
					displayError(e, t('tables', 'Could not load tags.'))
				})
			return this.loading
		},

		/**
		 * Creates a tag, or gets the existing one of that name
		 *
		 * @param {string} name the name of the tag
		 * @return {Promise<{id: number, name: string}|null>}
		 */
		async create(name) {
			try {
				const res = await axios.post(generateOcsUrl('/apps/tables/api/2/tags'), { name })
				const tag = res.data.ocs.data
				if (!this.tags.some(existing => existing.id === tag.id)) {
					this.tags = [...this.tags, tag].sort((a, b) => a.name.localeCompare(b.name))
				}
				return tag
			} catch (e) {
				displayError(e, t('tables', 'Could not create the tag {name}.', { name }))
				return null
			}
		},
	},
})
