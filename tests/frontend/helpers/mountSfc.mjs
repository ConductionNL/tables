/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { dirname, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'
import { compileTemplate, parse } from 'vue/compiler-sfc'
import { camelize, createSSRApp, defineComponent, h } from 'vue'
import { renderToString } from 'vue/server-renderer'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../../')
const cacheDir = resolve(root, 'node_modules/.cache/sfc-tests')

/**
 * A component that renders its slots inside a div and records the props it was given, so a
 * test can read what its parent passed and call the handlers it bound.
 *
 * @param {string} name the component name
 * @param {Array} rendered where each rendered instance is recorded as {name, props}
 * @return {object} the component
 */
export function stubComponent(name, rendered) {
	return defineComponent({
		name,
		inheritAttrs: false,
		setup(_, { attrs, slots }) {
			const props = Object.fromEntries(Object.entries(attrs).map(([key, value]) => [camelize(key), value]))
			rendered.push({ name, props })
			return () => h('div', { 'data-stub': name }, Object.values(slots).map(slot => slot?.({})))
		},
	})
}

const importClause = (clause, source) => {
	const lines = []
	const named = clause.match(/\{([\s\S]*)\}/)
	if (named) {
		const bindings = named[1].split(',').map(part => part.trim()).filter(Boolean)
			.map(part => part.replace(/\s+as\s+/, ': '))
		lines.push(`const { ${bindings.join(', ')} } = ${source}`)
	}
	const rest = clause.replace(/\{[\s\S]*\}/, '').replace(/,/g, ' ').trim()
	if (rest.startsWith('* as ')) {
		lines.push(`const ${rest.slice(5).trim()} = ${source}`)
	} else if (rest) {
		lines.push(`const ${rest} = ${source}.default ?? ${source}`)
	}
	return lines.join('\n')
}

/**
 * Loads a single file component with its imports replaced: a module named in stubs gets that
 * object, or what that function returns for a function given a stub component factory; a
 * relative .js module is imported as it is; any other .vue import, also a lazy one, becomes a
 * stub component that records what it renders.
 *
 * @param {string} path the component, relative to the app root
 * @param {object} stubs module exports, or a function of a stub component factory answering them, by import specifier
 * @return {Promise<{component: object, rendered: Array}>} the component and its rendered children
 */
export async function loadSfc(path, stubs = {}) {
	const file = resolve(root, path)
	const { descriptor } = parse(readFileSync(file, 'utf8'), { filename: file })
	const rendered = []
	const stub = name => stubComponent(name, rendered)
	const modules = Object.fromEntries(Object.entries(stubs).map(([specifier, exports]) => [specifier, typeof exports === 'function' ? exports(stub) : exports]))
	globalThis.__sfcStubs = globalThis.__sfcStubs ?? {}
	const key = createHash('sha1').update(file + Math.random()).digest('hex').slice(0, 12)
	globalThis.__sfcStubs[key] = { modules, rendered, stubComponent }

	let script = descriptor.script.content.replace(/import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"]/g, (_, clause, specifier) => {
		if (specifier in stubs) {
			return importClause(clause, `globalThis.__sfcStubs['${key}'].modules['${specifier}']`)
		}
		if (specifier.endsWith('.vue')) {
			const name = clause.trim()
			return `const ${name} = globalThis.__sfcStubs['${key}'].stubComponent('${name}', globalThis.__sfcStubs['${key}'].rendered)`
		}
		if (specifier.startsWith('.')) {
			return `import ${clause} from '${pathToFileURL(resolve(dirname(file), specifier)).href}'`
		}
		return `import ${clause} from '${specifier}'`
	})
	script = script.replace(/import\(\s*['"]([^'"]+\/)?([^'"/]+)\.vue['"]\s*\)/g, (_, dir, name) => `Promise.resolve(globalThis.__sfcStubs['${key}'].stubComponent('${name}', globalThis.__sfcStubs['${key}'].rendered))`)
	script = script.replace('export default', 'const __component__ =')

	const template = compileTemplate({ source: descriptor.template.content, filename: file, id: key })
	const module = `${script}\n${template.code.replace('export function render', 'function render')}\n__component__.render = render\nexport default __component__\n`
	mkdirSync(cacheDir, { recursive: true })
	const out = resolve(cacheDir, `${key}.mjs`)
	writeFileSync(out, module)
	const component = (await import(pathToFileURL(out).href)).default
	return { component, rendered }
}

/**
 * Renders a component on the server with the given props, with t as a global as the app
 * entry points register it.
 *
 * @param {object} component the component
 * @param {object} props its props, with on… handlers for its events
 * @return {Promise<string>} the rendered html
 */
export function render(component, props) {
	const app = createSSRApp(component, props)
	app.config.globalProperties.t = (appName, text) => text
	return renderToString(app)
}
