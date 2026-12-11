<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * CustomSitemap — sitemap generator.
 *
 * Updates sitemap.xml ONLY when page content actually changes:
 * - real edit (not null edit)
 * - delete / move / undelete / upload
 *
 * Incremental: touches only the affected <url> entry.
 * Full rebuild: only as fallback, rate-limited by min_age.
 */
class CustomSitemap {

	public static function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revisionRecord, $editResult ) {
		// Skip null edits (no content change) — they still fire this hook
		if ( $editResult && method_exists( $editResult, 'isNullEdit' ) && $editResult->isNullEdit() ) {
			return;
		}
		self::handleChange( $wikiPage->getTitle(), false );
	}

	public static function onPageDeleteComplete( $page, $deleter, $reason, $pageID, $deletedRev, $logEntry, $archivedRevisionCount ) {
        $title = Title::newFromPageIdentity( $page );
        if ( $title ) {
            self::handleChange( $title, true );
        }
    }

	public static function onPageMoveComplete( $old, $new, $user, $pageid, $redirid, $reason, $revision ) {
		self::handleChange( $old, true );
		self::handleChange( $new, false );
	}

	public static function onPageUndeleteComplete( $page, $restorer, $reason, $restoredRev, $logEntry, $restoredRevisionCount, $created, $restoredPageIds ) {
		$title = Title::newFromPageIdentity( $page );
		if ( $title ) {
			self::handleChange( $title, false );
		}
	}

	public static function onUploadComplete( $uploadBase ) {
		$file = $uploadBase->getLocalFile();
		if ( $file ) {
			self::handleChange( $file->getTitle(), false );
		}
	}

	public static function getFilePathPublic(): string {
		return self::getFilePath();
	}

	private static function handleChange( $title, bool $deleted ): void {
		global $wgCustomSitemapRebuildOnEdit;

		if ( isset( $wgCustomSitemapRebuildOnEdit ) && !$wgCustomSitemapRebuildOnEdit ) {
			return;
		}
		if ( !$title instanceof Title ) {
			return;
		}

		// Excluded namespace/page: only act on real delete (remove stale entry)
		if ( self::isExcluded( $title ) ) {
			if ( $deleted ) {
				self::removeEntry( $title );
			}
			return;
		}

		if ( $deleted ) {
			self::removeEntry( $title );
			return;
		}

		$ok = self::updateEntry( $title );
		if ( !$ok ) {
			self::writeSitemap();
		}
	}

	public static function writeSitemap(): void {
		global $wgCustomSitemapMinAge;

		$filename = self::getFilePath();
		$minAge = isset( $wgCustomSitemapMinAge ) ? (int)$wgCustomSitemapMinAge : 86400;

		if ( $minAge > 0 && is_file( $filename ) ) {
			$mtime = @filemtime( $filename );
			if ( $mtime !== false && ( time() - $mtime ) < $minAge ) {
				return;
			}
		}

		self::doFullRebuild( $filename );
	}

	private static function getFilePath(): string {
		global $wgCustomSitemapFile, $IP;

		if ( !empty( $wgCustomSitemapFile ) ) {
			return $wgCustomSitemapFile;
		}
		return $IP . '/sitemap.xml';
	}

	/**
	 * Update a single <url> entry. Writes the file ONLY if lastmod (or entry) changed.
	 */
	private static function updateEntry( Title $title ): bool {
		$path = self::getFilePath();
		if ( !is_file( $path ) || !is_readable( $path ) || !is_writable( $path ) ) {
			return false;
		}

		libxml_use_internal_errors( true );
		$dom = new DOMDocument( '1.0', 'UTF-8' );
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput = true;

		if ( !@$dom->load( $path ) ) {
			libxml_clear_errors();
			return false;
		}

		$xpath = new DOMXPath( $dom );
		$xpath->registerNamespace( 'sm', 'http://www.sitemaps.org/schemas/sitemap/0.9' );

		$loc = self::getLoc( $title );
		$encodedLoc = self::encodeUrl( $loc );

		$nodes = $xpath->query(
			"//sm:url[sm:loc[text()='" . self::xpathEscape( $encodedLoc ) . "' or text()='" . self::xpathEscape( $loc ) . "']]"
		);

		$urlset = $dom->documentElement;
		if ( !$urlset || $urlset->localName !== 'urlset' ) {
			return false;
		}

		$lastmod = self::formatLastmod( $title->getTouched() ?: null );
		$freq = (string)self::getConfig( 'CustomSitemapFreq', 'daily' );
		$priority = sprintf( '%.1f', (float)self::getConfig( 'CustomSitemapPriority', 0.5 ) );

		$changed = false;

		if ( $nodes && $nodes->length > 0 ) {
			/** @var \DOMElement $urlNode */
			$urlNode = $nodes->item( 0 );

			$oldLastmod = self::getChildText( $urlNode, 'lastmod' );
			$oldFreq = self::getChildText( $urlNode, 'changefreq' );
			$oldPriority = self::getChildText( $urlNode, 'priority' );

			if ( $oldLastmod !== $lastmod ) {
				self::setChild( $urlNode, 'lastmod', $lastmod, $dom );
				$changed = true;
			}
			if ( $oldFreq !== $freq ) {
				self::setChild( $urlNode, 'changefreq', $freq, $dom );
				$changed = true;
			}
			if ( $oldPriority !== $priority ) {
				self::setChild( $urlNode, 'priority', $priority, $dom );
				$changed = true;
			}
		} else {
			// New page — append
			$urlNode = $dom->createElementNS( 'http://www.sitemaps.org/schemas/sitemap/0.9', 'url' );
			$urlNode->appendChild( self::makeTextEl( $dom, 'loc', $encodedLoc ) );
			$urlNode->appendChild( self::makeTextEl( $dom, 'lastmod', $lastmod ) );
			$urlNode->appendChild( self::makeTextEl( $dom, 'changefreq', $freq ) );
			$urlNode->appendChild( self::makeTextEl( $dom, 'priority', $priority ) );
			$urlset->appendChild( $urlNode );
			$changed = true;
		}

		if ( !$changed ) {
			return true; // nothing to write — file stays untouched
		}

		return self::saveDom( $dom, $path );
	}

	private static function removeEntry( Title $title ): void {
		$path = self::getFilePath();
		if ( !is_file( $path ) || !is_readable( $path ) || !is_writable( $path ) ) {
			return;
		}

		libxml_use_internal_errors( true );
		$dom = new DOMDocument( '1.0', 'UTF-8' );
		$dom->preserveWhiteSpace = false;
		$dom->formatOutput = true;

		if ( !@$dom->load( $path ) ) {
			libxml_clear_errors();
			return;
		}

		$xpath = new DOMXPath( $dom );
		$xpath->registerNamespace( 'sm', 'http://www.sitemaps.org/schemas/sitemap/0.9' );

		$loc = self::getLoc( $title );
		$encodedLoc = self::encodeUrl( $loc );

		$nodes = $xpath->query(
			"//sm:url[sm:loc[text()='" . self::xpathEscape( $encodedLoc ) . "' or text()='" . self::xpathEscape( $loc ) . "']]"
		);

		if ( $nodes && $nodes->length > 0 ) {
			foreach ( $nodes as $node ) {
				$node->parentNode->removeChild( $node );
			}
			self::saveDom( $dom, $path );
		}
		// If entry not found — do not touch the file
	}

	private static function saveDom( DOMDocument $dom, string $path ): bool {
		$tmp = $path . '.tmp.' . bin2hex( random_bytes( 8 ) );
		if ( $dom->save( $tmp ) === false ) {
			@unlink( $tmp );
			return false;
		}
		if ( !@rename( $tmp, $path ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	private static function getChildText( \DOMElement $parent, string $name ): string {
		foreach ( $parent->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $child->localName === $name ) {
				return (string)$child->textContent;
			}
		}
		return '';
	}

	private static function setChild( \DOMElement $parent, string $name, string $text, DOMDocument $dom ): void {
		foreach ( $parent->childNodes as $child ) {
			if ( $child instanceof \DOMElement && $child->localName === $name ) {
				$child->nodeValue = $text;
				return;
			}
		}
		$parent->appendChild( self::makeTextEl( $dom, $name, $text ) );
	}

	private static function makeTextEl( DOMDocument $dom, string $name, string $text ): \DOMElement {
		$el = $dom->createElementNS( 'http://www.sitemaps.org/schemas/sitemap/0.9', $name );
		$el->appendChild( $dom->createTextNode( $text ) );
		return $el;
	}

	private static function xpathEscape( string $s ): string {
		return str_replace( [ "'", '"' ], [ "&apos;", "&quot;" ], $s );
	}

	private static function doFullRebuild( string $filename ): void {
		$dir = dirname( $filename );
		if ( !is_dir( $dir ) && !@mkdir( $dir, 0755, true ) ) {
			return;
		}
		if ( !is_writable( $dir ) ) {
			return;
		}

		$tmp = $filename . '.tmp.' . bin2hex( random_bytes( 8 ) );

		try {
			$fh = @fopen( $tmp, 'wb' );
			if ( $fh === false ) {
				throw new RuntimeException( "Cannot open $tmp" );
			}

			fwrite( $fh, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" );
			fwrite( $fh, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" );

			$dbr = MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->getReplicaDatabase();
			$res = self::queryPages( $dbr );

			$entries = 0;
			foreach ( $res as $row ) {
				$title = Title::makeTitle( (int)$row->page_namespace, $row->page_title );
				if ( !$title || self::isExcluded( $title ) ) {
					continue;
				}
				if ( self::getConfig( 'CustomSitemapSkipRedirects', true ) && (int)$row->page_is_redirect === 1 ) {
					continue;
				}
				fwrite( $fh, self::formatEntry( $title, $row->page_touched ) );
				$entries++;
				if ( $entries >= 50000 ) {
					break;
				}
			}

			fwrite( $fh, "</urlset>\n" );
			fclose( $fh );

			if ( !@rename( $tmp, $filename ) ) {
				@unlink( $tmp );
				throw new RuntimeException( "rename failed" );
			}
		} catch ( Exception $e ) {
			if ( is_file( $tmp ) ) {
				@unlink( $tmp );
			}
		}
	}

	private static function queryPages( $dbr ) {
		$qb = $dbr->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_is_redirect', 'page_touched' ] )
			->from( 'page' )
			->orderBy( 'page_id' );

		if ( self::getConfig( 'CustomSitemapSkipRedirects', true ) ) {
			$qb->where( [ 'page_is_redirect' => 0 ] );
		}

		$excludeNs = self::getConfig( 'CustomSitemapExcludeNamespaces', [] );
		if ( $excludeNs ) {
			$qb->andWhere( $dbr->expr( 'page_namespace', '!=', $excludeNs ) );
		}

		return $qb->caller( __METHOD__ )->fetchResultSet();
	}

	private static function isExcluded( Title $title ): bool {
		$excludeNs = self::getConfig( 'CustomSitemapExcludeNamespaces', [] );
		if ( in_array( $title->getNamespace(), $excludeNs, true ) ) {
			return true;
		}
		$excludePages = self::getConfig( 'CustomSitemapExcludePages', [] );
		if ( $excludePages ) {
			$prefixed = $title->getPrefixedText();
			if ( in_array( $prefixed, $excludePages, true ) || in_array( $title->getText(), $excludePages, true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function formatEntry( Title $title, ?string $touched ): string {
		$loc = self::encodeUrl( self::getLoc( $title ) );
		$lastmod = self::formatLastmod( $touched );
		$freq = htmlspecialchars( (string)self::getConfig( 'CustomSitemapFreq', 'daily' ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$priority = sprintf( '%.1f', (float)self::getConfig( 'CustomSitemapPriority', 0.5 ) );

		return "  <url>\n"
			. "    <loc>{$loc}</loc>\n"
			. "    <lastmod>{$lastmod}</lastmod>\n"
			. "    <changefreq>{$freq}</changefreq>\n"
			. "    <priority>{$priority}</priority>\n"
			. "  </url>\n";
	}

	private static function getLoc( Title $title ): string {
		$url = $title->getCanonicalURL();
		if ( $url && str_starts_with( $url, 'http' ) ) {
			return $url;
		}
		global $wgCanonicalServer, $wgServer;
		$server = rtrim( $wgCanonicalServer ?: $wgServer, '/' );
		return $server . $title->getLocalURL();
	}

	private static function formatLastmod( ?string $ts ): string {
		if ( !$ts ) {
			return gmdate( 'Y-m-d\TH:i:s\Z' );
		}
		try {
			$ct = new ConvertibleTimestamp( $ts );
			return $ct->getTimestamp( TS_ISO_8601 );
		} catch ( Exception $e ) {
			return gmdate( 'Y-m-d\TH:i:s\Z' );
		}
	}

	private static function encodeUrl( string $url ): string {
		return str_replace(
			[ '&', "'", '"', '>', '<', '(', ')' ],
			[ '&amp;', '&apos;', '&quot;', '&gt;', '&lt;', '%28', '%29' ],
			$url
		);
	}

	private static function getConfig( string $name, $default = null ) {
		$global = 'wg' . $name;
		if ( isset( $GLOBALS[$global] ) ) {
			return $GLOBALS[$global];
		}
		try {
			return MediaWikiServices::getInstance()->getMainConfig()->get( $name );
		} catch ( Exception $e ) {
			return $default;
		}
	}
}
