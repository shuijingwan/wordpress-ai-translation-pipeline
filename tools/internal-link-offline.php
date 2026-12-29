<?php
/** Load only core tokenizers, as in swq-blog-link-sanitizer-compatibility-test.php. */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$root = realpath( $argv[1] ?? '' );
if ( ! $root || str_starts_with( $root . '/', '/data/wwwroot/' ) || ! is_file( $root . '/wp-includes/class-wp-block-processor.php' ) ) {
	throw new RuntimeException( 'Provide a local WordPress 6.9+ source directory.' );
}
define( 'ABSPATH', $root . '/' );
define( 'WPINC', 'wp-includes' );
foreach ( [
	'compat', 'compat-utf8', 'utf8', 'class-wp-token-map', 'html-api/html5-named-character-references',
	'html-api/class-wp-html-attribute-token', 'html-api/class-wp-html-span', 'html-api/class-wp-html-doctype-info',
	'html-api/class-wp-html-text-replacement', 'html-api/class-wp-html-decoder', 'html-api/class-wp-html-tag-processor',
	'class-wp-block-processor', 'class-wp-block-parser-block', 'class-wp-block-parser-frame', 'class-wp-block-parser',
] as $file ) {
	require ABSPATH . WPINC . '/' . $file . '.php';
}
require dirname( __DIR__ ) . '/swq-internal-links/resolution.php';
