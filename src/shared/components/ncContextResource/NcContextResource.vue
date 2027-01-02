<!--
  - SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div>
		<div>
			<ResourceForm :resources="localResources" data-cy="contextResourceForm" @add="addResource" />
			<ResourceList :resources="localResources" data-cy="contextResourceList" @remove="removeResource"
				@update:resources="updateOrder" />
			<ResourceSharees :select-users="true" :select-groups="true" :receivers="localReceivers"
				data-cy="contextResourceShare" @update="updateReceivers" />
			<NcNoteCard v-if="sharesFileColumn" type="info" data-cy="contextResourceFileNote">
				{{ t('tables', 'Sharing the application does not share the files in its rows. People see a file only when it is also shared with them in Files; otherwise its cell says "No access".') }}
			</NcNoteCard>
			<ResourceSharePermissions :resources="localResources" data-cy="contextResourcePerms"
				@update="updateResourcePermissions" />
		</div>
	</div>
</template>

<script>
import { NcNoteCard } from '@nextcloud/vue'
import { mapState } from 'pinia'
import { translate as t } from '@nextcloud/l10n'
import { useDataStore } from '../../../store/data.js'
import { hasFileColumn } from '../../utils/columnUtils.js'
import { NODE_TYPE_VIEW } from '../../constants.ts'
import { useTablesStore } from '../../../store/store.js'
import ResourceForm from './ResourceForm.vue'
import ResourceList from './ResourceList.vue'
import ResourceSharePermissions from './ResourceSharePermissions.vue'
import ResourceSharees from './ResourceSharees.vue'

export default {
	components: {
		NcNoteCard,
		ResourceForm,
		ResourceList,
		ResourceSharePermissions,
		ResourceSharees,
	},

	props: {

		context: {
			type: Object,
			default: null,
		},
		// table or view
		resources: {
			type: Array,
			default: () => ([]),
		},
		receivers: {
			type: Array,
			default: () => ([]),
		},
	},

	emits: [
		'update:receivers',
		'update:resources',
	],
	data() {
		return {
			loading: false,
			contextResources: this.resources,
			contextReceivers: this.receivers,
			// Whether a table or view of the application has a file column
			sharesFileColumn: false,
		}
	},

	computed: {
		...mapState(useTablesStore, ['activeContext']),
		localResources: {
			get() {
				return this.contextResources
			},
			set(v) {
				this.$emit('update:resources', v)
			},
		},
		localReceivers: {
			get() {
				return this.contextReceivers
			},
			set(v) {
				this.$emit('update:receivers', v)
			},
		},
	},

	watch: {
		contextResources: {
			deep: true,
			immediate: true,
			handler() {
				this.checkFileColumns()
			},
		},
	},

	methods: {
		t,
		/**
		 * Looks whether a table or view of the application has a file column, whose files a
		 * share of the application does not reach.
		 */
		async checkFileColumns() {
			const request = (this.fileCheck ?? 0) + 1
			this.fileCheck = request
			const dataStore = useDataStore()
			const lists = await Promise.all((this.contextResources ?? []).map(resource => {
				const id = parseInt(resource.id)
				const isView = parseInt(resource.nodeType) === NODE_TYPE_VIEW
				return dataStore.getColumnsFromBE(isView ? { tableId: null, viewId: id } : { tableId: id, viewId: null }).catch(() => [])
			}))
			if (request === this.fileCheck) {
				this.sharesFileColumn = lists.some(hasFileColumn)
			}
		},
		removeResource(resource) {
			this.contextResources = this.contextResources.filter(r => r.key !== resource.key)
			this.localResources = this.contextResources
		},
		addResource(resource) {
			if (this.contextResources.some(listed => listed.key === resource.key)) {
				return
			}
			this.contextResources.push(resource)
			this.localResources = this.contextResources
		},
		updateOrder(resources) {
			this.contextResources = resources
			this.localResources = this.contextResources
		},
		updateReceivers(receivers) {
			this.localReceivers = receivers
		},
		updateResourcePermissions({ resourceId, permission, value }) {
			const resourceIndex = this.localResources.findIndex((resource) => resource.id === resourceId)
			if (resourceIndex !== -1) {
				this.localResources[resourceIndex][permission] = value
			}
		},

	},
}
</script>
