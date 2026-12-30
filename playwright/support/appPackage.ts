/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { execFileSync } from 'node:child_process'

/**
 * Unpacks a generated app ZIP into the server's apps directory and enables it.
 *
 * With NEXTCLOUD_SERVER_DIR set, the server is a local checkout and occ runs on this
 * machine. Otherwise the server is the e2e-test-server container started by
 * playwright/start-nextcloud-server.mjs.
 *
 * @param zip the ZIP as served by the app-package route
 * @param appId the generated app's id, which is also its top-level folder in the ZIP
 */
export async function installAppPackage(zip: Buffer, appId: string): Promise<void> {
	const serverDir = process.env.NEXTCLOUD_SERVER_DIR
	const appsDir = serverDir ? `${serverDir}/apps` : '/var/www/html/apps'
	// the ZIP travels inside the command, so no file has to be copied into the container first
	const unpack = [
		'$file = tempnam(sys_get_temp_dir(), "app");',
		`file_put_contents($file, base64_decode('${zip.toString('base64')}'));`,
		'$zip = new ZipArchive();',
		'if ($zip->open($file) !== true || !$zip->extractTo($argv[1])) { fwrite(STDERR, "cannot unpack\\n"); exit(1); }',
		'unlink($file);',
	].join(' ')

	if (serverDir) {
		execFileSync('php', ['-r', unpack, appsDir], { stdio: 'pipe' })
		execFileSync('php', [`${serverDir}/occ`, 'app:enable', appId], { stdio: 'pipe' })
		return
	}

	const { runExec, runOcc } = await import('@nextcloud/e2e-test-server/docker')
	await runExec(['php', '-r', unpack, appsDir], { user: 'www-data' })
	await runOcc(['app:enable', appId])
}
