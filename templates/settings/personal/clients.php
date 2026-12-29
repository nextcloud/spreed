<?php
/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @var \OCP\Defaults $theme */
/** @var array $_ */
?>

<style>
	/* Match the look of NcSettingsSection, which is used by the other sections on this page */
	#clients-talk {
		max-width: 900px;
		margin: calc(7 * var(--default-grid-baseline));
		padding: 0 0 calc(5 * var(--default-grid-baseline));
	}

	#clients-talk h2 {
		font-size: calc(1.8 * var(--default-font-size));
		font-weight: 600;
		line-height: 1.5;
	}

	#clients-talk .clientslinks {
		display: flex;
		flex-wrap: wrap;
		gap: calc(3 * var(--default-grid-baseline));
		margin: 0;
	}

	#clients-talk .clientslinks a {
		display: flex;
	}

	#clients-talk .clientslinks img {
		height: calc(2 * var(--default-clickable-area));
	}
</style>

<div id="clients-talk" class="section clientsbox">
	<h2><?php p($l->t('%s Talk on your mobile and desktop devices', [$theme->getName()]));?></h2>

	<p class="settings-hint"><?php p($l->t('Join conversations at any time, anywhere, on any device.')); ?></p>

	<div class="clientslinks">
		<a href="<?php p($_['clients']['desktop']); ?>" rel="noreferrer" target="_blank">
			<img src="<?php print_unescaped(image_path('core', 'desktopapp.svg')); ?>"
				 alt="<?php p($l->t('Desktop app'));?>" />
		</a>
		<a href="<?php p($_['clients']['android']); ?>" rel="noreferrer" target="_blank">
			<img src="<?php print_unescaped(image_path('core', 'googleplay.png')); ?>"
				 alt="<?php p($l->t('Android app'));?>" />
		</a>
		<a href="<?php p($_['clients']['ios']); ?>" rel="noreferrer" target="_blank">
			<img src="<?php print_unescaped(image_path('core', 'appstore.svg')); ?>"
				 alt="<?php p($l->t('iOS app'));?>" />
		</a>
	</div>
</div>
