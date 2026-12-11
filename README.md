# CustomSitemap

A modern, lightweight MediaWiki extension that automatically maintains a `sitemap.xml` file for SEO purposes.

It updates the sitemap incrementally on page create / edit / delete / move / upload and falls back to a rate-limited full rebuild when needed. No cron is required.

**Requirements:** MediaWiki 1.39+ (tested on 1.45–1.46), PHP 8.1+

## Features

- Incremental updates — only the affected `<url>` entry is modified
- Skips null edits (no unnecessary writes)
- Atomic file writes (temp file + rename)
- Configurable file path, namespaces, priority, changefreq
- Maintenance script for the initial generation
- Proper canonical URLs

## Installation

1. Clone or download into `extensions/CustomSitemap`
2. Add to `LocalSettings.php`:

```php
wfLoadExtension( 'CustomSitemap' );

// Absolute path to the sitemap file (must be publicly accessible)
$wgCustomSitemapFile = $IP . '/sitemap.xml';

$wgCustomSitemapFreq = 'daily';
$wgCustomSitemapMinAge = 86400;          // full rebuild not more often than once a day
$wgCustomSitemapSkipRedirects = true;
$wgCustomSitemapRebuildOnEdit = true;

$wgCustomSitemapExcludeNamespaces = [
    NS_USER,
    NS_USER_TALK,
    NS_PROJECT_TALK,
    NS_FILE_TALK,
    NS_MEDIAWIKI,
    NS_MEDIAWIKI_TALK,
    NS_TEMPLATE,
    NS_TEMPLATE_TALK,
    NS_HELP,
    NS_HELP_TALK,
    NS_CATEGORY,
    NS_CATEGORY_TALK,
];

// Optional
# $wgCustomSitemapPriority = 0.5;
# $wgCustomSitemapExcludePages = [ 'Main_Page' ];

3. Generate the initial sitemap:

php maintenance/run.php extensions/CustomSitemap/maintenance/generateCustomSitemap.php --force

4. Add to robots.txt:

Sitemap: https://example.com/sitemap.xml

5. Configuration:

| Variable | Default | Description |
| --- | --- | --- |
| $wgCustomSitemapFile | $IP/sitemap.xml | Absolute filesystem path |
| $wgCustomSitemapMinAge | 86400 | Minimum seconds between full rebuilds |
| $wgCustomSitemapFreq | daily | <changefreq> value |
| $wgCustomSitemapSkipRedirects | true | Exclude redirects |
| $wgCustomSitemapExcludeNamespaces | (see above) | Namespace IDs to exclude |
| $wgCustomSitemapRebuildOnEdit | true | Enable automatic updates |

6. How it works
On real page edit/delete/move/upload → incremental update of the single <url> entry.
If the file is missing or corrupted → full rebuild (rate-limited by min_age).
Null edits are ignored.
