<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @var array{missingApps: list<array{id: string, name: string, installed: bool}>, appsUrl: string} $_ */
/** @var \OCP\IL10N $l */
?>
<div id="tables-integration-apps" class="section">
	<h2><?php p($l->t('Tables applications')); ?></h2>
	<?php if ($_['missingApps'] === []) { ?>
		<p><?php p($l->t('Every app that applications built in Tables can use is enabled.')); ?></p>
	<?php } else { ?>
		<p class="settings-hint"><?php p($l->t('Applications built in Tables can use these apps, which are not enabled:')); ?></p>
		<ul>
			<?php foreach ($_['missingApps'] as $app) { ?>
				<li data-app="<?php p($app['id']); ?>">
					<?php p($app['name']); ?>
					<a class="button" href="<?php p($_['appsUrl'] . '?search=' . rawurlencode($app['id'])); ?>">
						<?php p($app['installed'] ? $l->t('Enable') : $l->t('Install and enable')); ?>
					</a>
				</li>
			<?php } ?>
		</ul>
	<?php } ?>
</div>
