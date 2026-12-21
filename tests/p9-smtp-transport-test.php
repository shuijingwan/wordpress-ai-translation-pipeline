<?php
/** Use the actual bundled PHPMailer with a TLS loopback SMTP fixture. */
if ( PHP_SAPI !== 'cli' || $argc !== 6 ) { throw new RuntimeException( 'Use the P9 TLS fixture runner.' ); }
$root = realpath( $argv[1] );
$workspace_tmp = realpath( __DIR__ . '/../tmp' );
if ( ! $root || ! str_starts_with( $root, $workspace_tmp . '/' ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) { throw new RuntimeException( 'Use disposable WordPress sources.' ); }
define( 'ABSPATH', $root . '/' ); define( 'WPINC', 'wp-includes' );
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
require __DIR__ . '/../swq-multilingual-relations.php';
function check( bool $ok, string $label ): void { if ( ! $ok ) { throw new RuntimeException( $label ); } echo "PASS $label\n"; }
$call = static fn( string $name, ...$args ) => ( new ReflectionMethod( SWQ_Multilingual_Relations::class, $name ) )->invoke( null, ...$args );
$case = $argv[2]; $port = (int) $argv[3]; $ca = $argv[4]; $file = $argv[5];
if ( ! in_array( $case, [ 'accepted', 'untrusted', 'wrong-host', 'rejected' ], true ) || $port < 1024 || $port > 65535 || ! str_starts_with( $file, $workspace_tmp . '/' ) ) { throw new RuntimeException( 'Invalid local fixture parameters.' ); }
$dummy = $call( 'history_notice_smtp_password', $file );
check( is_string( $dummy ) && strlen( $dummy ) > 0, 'owner-only fixture credential readable' );
if ( 'accepted' === $case ) {
	chmod( $file, 0644 ); check( null === $call( 'history_notice_smtp_password', $file ), 'reject publicly readable credential' ); chmod( $file, 0600 );
	chmod( dirname( $file ), 0755 ); clearstatcache(); check( null === $call( 'history_notice_smtp_password', $file ), 'reject insecure credential directory' ); chmod( dirname( $file ), 0700 ); clearstatcache();
	$alias = dirname( $file ) . '/symlink'; symlink( $file, $alias ); check( null === $call( 'history_notice_smtp_password', $alias ), 'reject symlink credential' ); unlink( $alias );
	check( null === $call( 'history_notice_smtp_password', dirname( $file ) . '/missing' ), 'reject missing credential' );
	$invalid = dirname( $file ) . '/invalid'; file_put_contents( $invalid, "invalid\n" ); chmod( $invalid, 0600 ); check( null === $call( 'history_notice_smtp_password', $invalid ), 'reject malformed credential' ); unlink( $invalid );
}
$previous_mailer = new stdClass(); $GLOBALS['phpmailer'] = $previous_mailer;
$password_parameter = ( new ReflectionMethod( SWQ_Multilingual_Relations::class, 'history_notice_smtp_mailer' ) )->getParameters()[0];
check( (bool) $password_parameter->getAttributes( SensitiveParameter::class ), 'password argument redacted in PHP exception traces' );
$mailer = $call( 'history_notice_smtp_mailer', $dummy, 'admin@shuijingwanwq.com', 'P9 local fixture', 'Local TLS fixture only' );
check( 'smtp' === $mailer->Mailer && 'smtp.exmail.qq.com' === $mailer->Host && 465 === $mailer->Port && 'ssl' === $mailer->SMTPSecure && true === $mailer->SMTPAuth && false === $mailer->SMTPAutoTLS, 'production implicit TLS and authenticated SMTP settings' );
check( 'admin@shuijingwanwq.com' === $mailer->Username && 'admin@shuijingwanwq.com' === $mailer->From && [ [ 'admin@shuijingwanwq.com', '' ] ] === $mailer->getToAddresses(), 'approved sender and recipient' );
check( true === $mailer->SMTPOptions['ssl']['verify_peer'] && true === $mailer->SMTPOptions['ssl']['verify_peer_name'] && false === $mailer->SMTPOptions['ssl']['allow_self_signed'] && 'smtp.exmail.qq.com' === $mailer->SMTPOptions['ssl']['peer_name'], 'production certificate chain and hostname verification enabled' );
check( 10 === $mailer->Timeout && 10 === $mailer->getSMTPInstance()->getTimeout() && 10 === $mailer->getSMTPInstance()->Timelimit && 0 === $mailer->SMTPDebug && false === $mailer->SMTPKeepAlive, 'bounded SMTP connect and command timeout, debug disabled' );
// Only the local address and test CA change. Keep the real TLS options and
// actual protocol/configuration exercised by PHPMailer. Never contact QQ here.
$mailer->Host = '127.0.0.1'; $mailer->Port = $port;
if ( 'untrusted' !== $case ) { $mailer->SMTPOptions['ssl']['cafile'] = $ca; }
if ( 'wrong-host' === $case ) { $mailer->SMTPOptions['ssl']['peer_name'] = 'invalid.fixture.test'; }
$result = $mailer->send();
$mailer->Password = ''; unset( $dummy ); $mailer->smtpClose();
check( $result === ( 'accepted' === $case ), 'actual TLS SMTP transport result ' . $case );
check( $GLOBALS['phpmailer'] === $previous_mailer, 'WordPress global mailer identity preserved' );
