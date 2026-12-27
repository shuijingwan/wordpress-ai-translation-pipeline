<?php
// Refuse stale WP-CLI invocations before reading any history or automatic task records.
if ( defined( 'STDERR' ) ) {
	fwrite( STDERR, "RETIRED_BY_POLICY: no CDN publication manifest (NO_BACKFILL)\n" );
}
exit( 1 );
