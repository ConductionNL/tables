// SPDX-FileCopyrightText: Ferdinand Thiessen <opensource@fthiessen.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createAppConfig } from '@nextcloud/vite-config'
import path from 'path'

const config = createAppConfig({
	reference: path.join(__dirname, 'src', 'reference.js'),
	files: path.join(__dirname, 'src', 'file-actions.js'),
	main: path.join(__dirname, 'src', 'main.js'),
	admin: path.join(__dirname, 'src', 'admin.js'),
	'settings-admin': path.join(__dirname, 'src', 'settings-admin.js'),
}, {
    inlineCSS: {
        jsAssetsFilterFunction: (chunk) => {
            return chunk.name === 'main' || 
                   chunk.fileName.includes('main') || 
                   chunk.fileName.includes('tables-main') ||
                   chunk.name === 'reference' ||
                   chunk.fileName.includes('reference') ||
                   chunk.fileName.includes('SmartPicker') ||
                   // the admin settings entries mount components of their own, so they carry their styles too
                   chunk.name === 'admin' ||
                   chunk.name === 'settings-admin';
        }
    },
	config: {
		build: {
			cssCodeSplit: false,
			rollupOptions: {
				output: {
					manualChunks: (id) => {
						if (id.includes('img/material/')) {
							return 'material-icons'
						}
					},
				},
			},
		},
	},
})

export default config
