<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Marks the operations under api/2/contexts deprecated in the generated OpenAPI files and
 * points each at its twin under api/2/applications. Both routes share one controller method,
 * so the extractor cannot tell them apart; this runs after it.
 *
 * Usage: php build/openapi-deprecate-context-routes.php openapi.json [more OpenAPI files]
 */

const CONTEXTS = '/api/2/contexts';
const APPLICATIONS = '/api/2/applications';
const METHODS = ['get', 'put', 'post', 'patch', 'delete'];

$files = array_slice($argv, 1);
if ($files === []) {
	fwrite(STDERR, "Usage: php build/openapi-deprecate-context-routes.php openapi.json [...]\n");
	exit(1);
}

foreach ($files as $file) {
	// Decoded as objects, so empty objects stay {} when written back
	$spec = json_decode((string)file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
	$marked = 0;
	foreach ($spec->paths ?? [] as $path => $operations) {
		if (!str_contains($path, CONTEXTS)) {
			continue;
		}
		$twinPath = str_replace(CONTEXTS, APPLICATIONS, $path);
		foreach (METHODS as $method) {
			if (!isset($operations->$method)) {
				continue;
			}
			$twin = $spec->paths->$twinPath->$method ?? null;
			if ($twin === null) {
				fwrite(STDERR, sprintf("%s: %s %s has no twin under %s\n", $file, strtoupper($method), $path, APPLICATIONS));
				exit(1);
			}
			$note = sprintf('Deprecated: use %s %s (%s).', strtoupper($method), $twinPath, $twin->operationId);
			$operation = $operations->$method;
			$description = (string)($operation->description ?? '');
			$operation->deprecated = true;
			if (!str_contains($description, $note)) {
				$operation->description = trim($note . "\n" . $description);
			}
			$marked++;
		}
	}
	file_put_contents($file, json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
	echo sprintf("%s: %d operations under %s marked deprecated\n", $file, $marked, CONTEXTS);
}
