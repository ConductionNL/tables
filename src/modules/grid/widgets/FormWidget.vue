<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="form-widget" data-cy="formWidget">
		<FormPage v-if="formPage"
			:key="'form-widget-' + formPage.id"
			:context="activeContext"
			:page="formPage" />
		<NcEmptyContent v-else
			:name="t('tables', 'No form chosen')"
			:description="editable ? t('tables', 'Choose a form page of this application in the settings of this widget.') : t('tables', 'This form is not available.')" />
	</div>
</template>

<script>
import { NcEmptyContent } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { mapState } from 'pinia'
import FormPage from '../../form/FormPage.vue'
import { useTablesStore } from '../../../store/store.js'
import { PAGE_TYPE_FORM } from '../gridLayout.js'

/**
 * A form page of the same application, filled in on another page: each submit creates a row in
 * the table of that form, through the same route and permission check as the form page itself.
 */
export default {
	name: 'FormWidget',
	components: {
		FormPage,
		NcEmptyContent,
	},
	props: {
		settings: {
			type: Object,
			required: true,
		},
		editable: {
			type: Boolean,
			default: false,
		},
	},
	computed: {
		...mapState(useTablesStore, ['activeContext']),
		// The chosen page, only while it is a form page of this application
		formPage() {
			const page = this.activeContext?.pages?.[this.settings.formPage]
			return page && page.page_type === PAGE_TYPE_FORM ? page : null
		},
	},
	methods: {
		t,
	},
}
</script>

<style scoped lang="scss">
.form-widget {
	height: 100%;
	overflow: auto;
}
</style>
