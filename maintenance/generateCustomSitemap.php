<?php

use MediaWiki\Maintenance\Maintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class GenerateCustomSitemap extends Maintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Force a full rebuild of the CustomSitemap XML file' );
		$this->addOption( 'force', 'Ignore min_age rate limit', false, false );
		$this->requireExtension( 'CustomSitemap' );
	}

	public function execute() {
		global $wgCustomSitemapMinAge;

		$old = $wgCustomSitemapMinAge ?? 86400;
		if ( $this->hasOption( 'force' ) ) {
			$wgCustomSitemapMinAge = 0;
		}

		$path = CustomSitemap::getFilePathPublic();
		$this->output( "=== CustomSitemap rebuild ===\n" );
		$this->output( "Target file: $path\n" );
		$this->output( "Dir writable: " . ( is_writable( dirname( $path ) ) ? 'yes' : 'NO' ) . "\n" );

		CustomSitemap::writeSitemap();

		if ( is_file( $path ) ) {
			$this->output( "SUCCESS. Size: " . filesize( $path ) . " bytes\n" );
		} else {
			$this->error( "File was not created\n" );
		}

		$wgCustomSitemapMinAge = $old;
	}
}

$maintClass = GenerateCustomSitemap::class;
require_once RUN_MAINTENANCE_IF_MAIN;
