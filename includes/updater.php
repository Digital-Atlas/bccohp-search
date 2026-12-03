<?php
/**
 * Updates from GitHub Releases (Plugin Update Checker v5), the same way as da-clinic-suite.
 *
 * WordPress checks about every 12 hours, or right away via "Check for updates" on the Plugins screen.
 * A new version is offered when the repo has a published Release whose tag (e.g. v1.2.1) is higher than
 * the installed Version, and the update installs that release's attached bccohp-search.zip.
 *
 * Optional, in wp-config.php:
 *   define( 'BCCOHP_UPDATE_REPO', 'https://github.com/owner/repo/' );  // a different repo
 *   define( 'BCCOHP_GITHUB_TOKEN', 'github_pat_…' );                   // needed while the repo is private
 *   define( 'BCCOHP_DISABLE_UPDATES', true );                          // opt a site out
 */
defined( 'ABSPATH' ) || exit;

if ( defined( 'BCCOHP_DISABLE_UPDATES' ) && BCCOHP_DISABLE_UPDATES ) {
	return;
}

$bccohp_puc = BCCOHP_SEARCH_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
if ( ! is_readable( $bccohp_puc ) ) {
	return;
}
require_once $bccohp_puc;

$bccohp_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	defined( 'BCCOHP_UPDATE_REPO' ) ? BCCOHP_UPDATE_REPO : 'https://github.com/Digital-Atlas/bccohp-search/',
	BCCOHP_SEARCH_FILE,
	'bccohp-search'
);

// Install the release's built zip (folder named bccohp-search/), not GitHub's source archive.
$bccohp_update_checker->getVcsApi()->enableReleaseAssets( '/bccohp-search\.zip($|[?&#])/i' );

if ( defined( 'BCCOHP_GITHUB_TOKEN' ) && BCCOHP_GITHUB_TOKEN ) {
	$bccohp_update_checker->setAuthentication( BCCOHP_GITHUB_TOKEN );
}

unset( $bccohp_puc );
