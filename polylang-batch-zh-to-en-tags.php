<?php
/** Deprecated entry point retained to prevent accidental execution of the old copy-first workflow. */
if ( PHP_SAPI !== 'cli' ) {
    http_response_code( 404 );
    exit;
}
fwrite( STDERR, "This copy-first entry point is retired. Use the shared multilingual command via WP-CLI.\n"
    . "Preview: wp swq multilingual translate-terms --taxonomy=post_tag --source=zh --target=<language> --user=<id>\n"
    . "Add --execute only for an authorized translation run.\n" );
exit( 2 );
