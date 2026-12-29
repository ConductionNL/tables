<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div style="width: 100%">
		<div class="row space-T">
			<p class="span">
				{{ t('tables', 'Each cell points at an event or a task in a calendar. Everyone sees the item only if they can see it in Calendar; others see it as unavailable.') }}
			</p>
		</div>
		<fieldset class="row space-T">
			<legend class="fix-col-4">
				{{ t('tables', 'Accepted items') }}
			</legend>
			<div class="col-4 space-B">
				<NcCheckboxRadioSwitch v-model="kinds"
					value="event"
					name="calendarKinds"
					type="checkbox"
					data-cy="calendarKindEvent">
					{{ t('tables', 'Events') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="kinds"
					value="task"
					name="calendarKinds"
					type="checkbox"
					data-cy="calendarKindTask">
					{{ t('tables', 'Tasks') }}
				</NcCheckboxRadioSwitch>
			</div>
			<div v-if="kinds.length === 0" class="fix-col-4">
				<NcNoteCard type="warning">
					{{ t('tables', 'Select at least one kind of item.') }}
				</NcNoteCard>
			</div>
		</fieldset>
	</div>
</template>

<script>
import { NcCheckboxRadioSwitch, NcNoteCard } from '@nextcloud/vue'
import { translate as t } from '@nextcloud/l10n'
import { acceptedCalendarKinds, CALENDAR_KINDS } from '../../../../../utils/calendarItems.js'

export default {
	name: 'TextCalendarForm',

	components: {
		NcCheckboxRadioSwitch,
		NcNoteCard,
	},

	props: {
		column: {
			type: Object,
			default: null,
		},
		canSave: {
			type: Boolean,
			default: true,
		},
	},

	emits: [
		'update:can-save',
		'update:custom-settings',
	],

	data() {
		return {
			kinds: acceptedCalendarKinds(this.column),
		}
	},

	watch: {
		kinds: {
			immediate: true,
			handler(kinds) {
				const ordered = CALENDAR_KINDS.filter(kind => kinds.includes(kind))
				this.$emit('update:can-save', ordered.length > 0)
				this.$emit('update:custom-settings', { calendarKinds: ordered })
			},
		},
	},

	methods: {
		t,
	},
}
</script>

<style scoped>
fieldset {
	border: none;
	padding: 0;
	margin: 0;
}
</style>
