/*!
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { unified } from 'unified'
import remarkParse from 'remark-parse'
import { visit } from 'unist-util-visit'
import { imagesAsLinks } from '../../src/modules/grid/widgets/markdownText.js'

const images = (text) => {
	const found = []
	visit(unified().use(remarkParse).parse(text), (node) => {
		if (node.type === 'image' || node.type === 'imageReference') {
			found.push(node)
		}
	})
	return found
}

const texts = [
	'![x](https://example.org/x.png)',
	'\\![x](https://example.org/x.png)',
	'\\\\![x](https://example.org/x.png)',
	'\\\\\\![x](https://example.org/x.png)',
	'![x][ref]\n\n[ref]: https://example.org/x.png',
	'![ref]\n\n[ref]: https://example.org/x.png',
	'[![x](https://example.org/x.png)](https://example.org)',
	'Text ![a](https://example.org/a.png) and ![b](https://example.org/b.png)',
]

describe('imagesAsLinks', () => {
	it('leaves no image in the text', () => {
		for (const text of texts) {
			assert.ok(images(text).length > 0 || text.startsWith('\\!') || text.startsWith('\\\\\\!'), `fixture has an image: ${text}`)
			assert.deepEqual(images(imagesAsLinks(text)), [], text)
		}
	})

	it('keeps the image as a link to its address', () => {
		assert.equal(imagesAsLinks('![x](https://example.org/x.png)'), '\\![x](https://example.org/x.png)')
	})

	it('does not escape an escaped exclamation mark again', () => {
		assert.equal(imagesAsLinks('\\![x](https://example.org/x.png)'), '\\![x](https://example.org/x.png)')
		assert.equal(imagesAsLinks('\\\\![x](u)'), '\\\\\\![x](u)')
	})

	it('leaves text without images alone', () => {
		assert.equal(imagesAsLinks('**bold** [link](https://example.org) !important'), '**bold** [link](https://example.org) !important')
	})
})
