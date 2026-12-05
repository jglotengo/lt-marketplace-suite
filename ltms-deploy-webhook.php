<?php
/**
 * LTMS Deploy Webhook v7 — authenticated git fetch/reset.
 *
 * No genera scripts QA ni persiste credenciales en la configuración de Git.
 */
$token = getenv( 'LTMS_DEPLOY_TOKEN' ) ?: ( defined( 'LTMS_DEPLOY_TOKEN' ) ? constant( 'LTMS_DEPLOY_TOKEN' ) : '' );
if ( $token === '' && file_exists( __DIR__ . '/wp-config.php' ) ) {
    @include_once __DIR__ . '/wp-config.php';
    $token = defined( 'LTMS_DEPLOY_TOKEN' ) ? constant( 'LTMS_DEPLOY_TOKEN' ) : '';
}
$provided = (string) ( $_GET['token'] ?? ( $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '' ) );
if ( $token === '' || $provided === '' || ! hash_equals( $token, $provided ) ) {
    http_response_code( 403 );
    echo 'Forbidden';
    exit;
}

header( 'Content-Type: text/plain; charset=utf-8' );
set_time_limit( 60 );

$doc_root   = rtrim( $_SERVER['DOCUMENT_ROOT'] ?: __DIR__, '/' );
$plugin_dir = $doc_root . '/wp-content/plugins/lt-marketplace-suite';
if ( ! is_dir( $plugin_dir . '/.git' ) ) {
    echo "Plugin dir not found: {$plugin_dir}\n";
    exit( 1 );
}

$gh_token = getenv( 'LTMS_GH_TOKEN' ) ?: ( defined( 'LTMS_GH_TOKEN' ) ? constant( 'LTMS_GH_TOKEN' ) : '' );
if ( $gh_token === '' && file_exists( $doc_root . '/wp-config.php' ) ) {
    @include_once $doc_root . '/wp-config.php';
    $gh_token = defined( 'LTMS_GH_TOKEN' ) ? constant( 'LTMS_GH_TOKEN' ) : '';
}
if ( $gh_token === '' ) {
    http_response_code( 500 );
    echo "ERROR: LTMS_GH_TOKEN no definido; configurarlo via entorno o wp-config.php.\n";
    exit( 1 );
}
$gh_token = preg_replace( '/[^A-Za-z0-9_]/', '', $gh_token );
if ( ! preg_match( '/^(ghp_|github_pat_)/', $gh_token ) ) {
    http_response_code( 500 );
    echo "ERROR: LTMS_GH_TOKEN debe ser un PAT classic o fine-grained válido.\n";
    exit( 1 );
}

// DR2-P0-01: no persistir el PAT en origin; FETCH_HEAD apunta
// al commit recién descargado sin modificar origin ni escribir el secreto en .git/config.
$remote = "https://{$gh_token}@github.com/jglotengo/lt-marketplace-suite.git";
putenv( 'GIT_TERMINAL_PROMPT=0' );
putenv( 'HOME=/tmp' );
chdir( $plugin_dir );

exec( 'git fetch ' . escapeshellarg( $remote ) . ' main --depth=1 2>&1', $fetch_output, $fetch_status );
exec( 'git reset --hard FETCH_HEAD 2>&1', $reset_output, $reset_status );

$redact = static fn( array $lines ): string => str_replace( $gh_token, '***', implode( "\n", $lines ) );
echo 'Fetch: ' . ( $fetch_status === 0 ? 'OK' : "ERR({$fetch_status})" ) . "\n";
echo $redact( $fetch_output ) . "\n";
echo 'Reset: ' . ( $reset_status === 0 ? 'OK' : "ERR({$reset_status})" ) . "\n";
echo $redact( $reset_output ) . "\n";

if ( $fetch_status !== 0 || $reset_status !== 0 ) {
    http_response_code( 500 );
    exit( 1 );
}
echo "Deploy complete.\n";
