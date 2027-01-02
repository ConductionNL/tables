<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="settings-page" data-cy="settingsPage">
		<div v-if="loading" class="icon-loading" />
		<NcEmptyContent v-else-if="fields.length === 0"
			:name="t('tables', 'No settings yet')"
			:description="t('tables', 'This application declares no settings.')" />
		<NcSettingsSection v-else
			:name="page.title || t('tables', 'Settings')"
			:description="canEdit ? t('tables', 'Changes are saved when you leave a field.') : t('tables', 'Only managers of this application can change these settings.')">
			<div v-for="field in fields"
				:key="field.name"
				class="settings-page__field"
				:data-cy="'settingsField-' + field.name">
				<NcCheckboxRadioSwitch v-if="field.type === 'boolean'"
					v-model="values[field.name]"
					type="switch"
					:disabled="!canEdit || saving === field.name"
					@update:model-value="save(field.name)">
					{{ field.label }}
				</NcCheckboxRadioSwitch>
				<div v-else-if="field.type === 'array'">
					<NcSelect v-model="values[field.name]"
						:input-label="field.label"
						:options="field.options ?? []"
						:multiple="true"
						:taggable="field.options === null"
						:push-tags="field.options === null"
						:disabled="!canEdit || saving === field.name"
						@update:model-value="saveList(field)" />
					<p v-if="errors[field.name]" class="settings-page__error" :data-cy="'settingsError-' + field.name">
						{{ errors[field.name] }}
					</p>
				</div>
				<NcSelect v-else-if="field.options"
					v-model="values[field.name]"
					:input-label="field.label"
					:options="field.options"
					:disabled="!canEdit || saving === field.name"
					:clearable="!field.required"
					@update:model-value="save(field.name)" />
				<NcTextField v-else
					v-model="text[field.name]"
					:label="field.label"
					:type="field.type === 'integer' || field.type === 'number' ? 'number' : 'text'"
					:min="field.minimum"
					:max="field.maximum"
					:readonly="!canEdit"
					:required="field.required"
					:error="errors[field.name] !== undefined"
					:helper-text="errors[field.name] ?? field.description ?? ''"
					@blur="saveText(field)"
					@keydown.enter="saveText(field)" />
				<span class="settings-page__state" aria-live="polite">
					<Check v-if="saved === field.name" :size="20" :title="t('tables', 'Saved')" />
				</span>
			</div>
		</NcSettingsSection>
	</div>
</template>

<script>
import axios from '@nextcloud/axios'
import { generateOcsUrl } from '@nextcloud/router'
import { NcCheckboxRadioSwitch, NcEmptyContent, NcSelect, NcSettingsSection, NcTextField } from '@nextcloud/vue'
import Check from 'vue-material-design-icons/Check.vue'
import displayError from '../../shared/utils/displayError.js'
import { fieldOfMessage, textAfterSave, typedListValues } from './settingsForm.js'

const EDITABLE_TYPES = ['string', 'integer', 'number', 'boolean', 'array']

/**
 * Whether a list setting holds plain values the form can edit as a list of options.
 *
 * @param {object} property the property of the schema
 * @return {boolean}
 */
function isPlainList(property) {
	return property.type !== 'array' || ['string', 'integer', 'number', undefined].includes(property.items?.type)
}

export default {
	name: 'SettingsPage',

	components: { Check, NcCheckboxRadioSwitch, NcEmptyContent, NcSelect, NcSettingsSection, NcTextField },

	props: {
		/** The application the page belongs to */
		context: { type: Object, required: true },
		/** The settings page, as the page routes return it */
		page: { type: Object, required: true },
		/** Whether the user manages the application; others see the values read-only */
		canEdit: { type: Boolean, default: false },
	},

	data() {
		return {
			loading: true,
			schema: {},
			values: {},
			// the values as the server stored them, to tell an edit from what is saved
			stored: {},
			text: {},
			errors: {},
			saving: null,
			saved: null,
		}
	},

	computed: {
		/**
		 * The settings the form shows, in the order the schema declares them. A list of
		 * plain values is a multiple choice; objects have no field yet and stay as they are.
		 *
		 * @return {Array<object>}
		 */
		fields() {
			const required = Array.isArray(this.schema.required) ? this.schema.required : []
			return Object.entries(this.schema.properties ?? {})
				.filter(([, property]) => EDITABLE_TYPES.includes(property?.type) && isPlainList(property))
				.map(([name, property]) => {
					const choices = property.type === 'array' ? property.items?.enum : property.enum
					return {
						name,
						type: property.type,
						label: property.title || name,
						description: this.describe(property),
						options: Array.isArray(choices) ? choices : null,
						itemType: property.type === 'array' ? property.items?.type : undefined,
						required: required.includes(name),
						minimum: typeof property.minimum === 'number' ? property.minimum : undefined,
						maximum: typeof property.maximum === 'number' ? property.maximum : undefined,
					}
				})
		},
	},

	async mounted() {
		await this.load()
	},

	methods: {
		/**
		 * The help text of a field: its description, and the range a number must be in.
		 *
		 * @param {object} property the property of the schema
		 * @return {string|undefined}
		 */
		describe(property) {
			const min = typeof property.minimum === 'number' ? property.minimum : null
			const max = typeof property.maximum === 'number' ? property.maximum : null
			let range = null
			if (min !== null && max !== null) {
				range = t('tables', 'From {min} to {max}.', { min, max })
			} else if (min !== null) {
				range = t('tables', 'At least {min}.', { min })
			} else if (max !== null) {
				range = t('tables', 'At most {max}.', { max })
			}
			return [property.description, range].filter(Boolean).join(' ') || undefined
		},

		url(suffix = '') {
			return generateOcsUrl('/apps/tables/api/2/applications/{contextId}/settings' + suffix, { contextId: this.context.id })
		},

		async load() {
			this.loading = true
			try {
				const res = await axios.get(this.url())
				this.apply(res.data.ocs.data)
			} catch (e) {
				displayError(e, t('tables', 'Could not load the settings.'))
			} finally {
				this.loading = false
			}
		},

		/**
		 * Takes the stored settings from the server. A text field the user is still editing
		 * keeps what they typed; every other field shows the stored value.
		 *
		 * @param {object} settings the schema and values as the server answers them
		 * @param {string|null} saved the field that was saved
		 */
		apply(settings, saved = null) {
			const before = this.stored
			this.schema = Array.isArray(settings.schema) ? {} : settings.schema
			this.stored = Array.isArray(settings.values) ? {} : { ...settings.values }
			this.text = textAfterSave(this.text, before, this.stored, saved)
			this.values = { ...this.stored }
		},

		/**
		 * Saves a list field, with the values typed as its schema asks.
		 *
		 * @param {object} field the list field
		 */
		async saveList(field) {
			const typed = typedListValues(this.values[field.name], field.itemType)
			if (typed.invalid !== undefined) {
				this.errors = { ...this.errors, [field.name]: field.itemType === 'integer' ? t('tables', '{value} is not a whole number.', { value: typed.invalid }) : t('tables', '{value} is not a number.', { value: typed.invalid }) }
				return
			}
			this.values[field.name] = typed.values
			await this.save(field.name)
		},

		/**
		 * Reads a text field into its typed value; a number field that does not hold a
		 * number keeps the field and shows why.
		 *
		 * @param {object} field the field left
		 */
		async saveText(field) {
			const raw = (this.text[field.name] ?? '').trim()
			const stored = this.stored[field.name]
			let value = raw
			if (raw === '') {
				value = undefined
			} else if (field.type === 'integer' || field.type === 'number') {
				value = Number(raw)
				if (!Number.isFinite(value) || (field.type === 'integer' && !Number.isInteger(value))) {
					this.errors = { ...this.errors, [field.name]: field.type === 'integer' ? t('tables', 'Enter a whole number.') : t('tables', 'Enter a number.') }
					return
				}
			}
			if (value === stored || (value === undefined && stored === undefined)) {
				return
			}
			if (value === undefined) {
				delete this.values[field.name]
			} else {
				this.values[field.name] = value
			}
			await this.save(field.name)
		},

		/**
		 * Saves the value of one setting; the others keep the values stored, also when
		 * another manager saved them meanwhile. An emptied setting is sent as null, which
		 * removes it. A refusal shows on the field and keeps what the user typed.
		 *
		 * @param {string} name the setting that changed
		 */
		async save(name) {
			if (!this.canEdit) {
				return
			}
			this.saving = name
			this.errors = Object.fromEntries(Object.entries(this.errors).filter(([field]) => field !== name))
			try {
				const res = await axios.put(this.url('/values'), { values: { [name]: this.values[name] ?? null } })
				this.apply(res.data.ocs.data, name)
				this.saved = name
				setTimeout(() => {
					if (this.saved === name) {
						this.saved = null
					}
				}, 2000)
			} catch (e) {
				const message = e?.response?.data?.ocs?.data?.message
				if (e?.response?.status === 400 && message) {
					this.errors = { ...this.errors, [fieldOfMessage(message, this.fields.map(field => field.name), name)]: message }
				} else {
					// the field keeps what the user typed and differs from the stored value, so leaving it again retries
					this.errors = { ...this.errors, [name]: t('tables', 'Not saved. Leave the field again to try once more.') }
					displayError(e, t('tables', 'Could not save the settings.'))
				}
			} finally {
				this.saving = null
			}
		},
	},
}
</script>

<style scoped lang="scss">
.settings-page {
	max-width: 700px;
	padding-inline: calc(3 * var(--default-grid-baseline, 4px));

	&__field {
		display: flex;
		align-items: flex-start;
		gap: var(--default-grid-baseline, 4px);
		margin-block-end: calc(3 * var(--default-grid-baseline, 4px));

		> :first-child {
			flex: 1 1 auto;
			min-width: 0;
		}
	}

	&__error {
		color: var(--color-text-error, var(--color-error-text));
		margin-block: var(--default-grid-baseline, 4px) 0;
	}

	&__state {
		flex: 0 0 24px;
		display: flex;
		align-items: center;
		min-height: var(--default-clickable-area, 34px);
		color: var(--color-success-text, var(--color-success));
	}
}
</style>
