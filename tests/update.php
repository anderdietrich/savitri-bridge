<?php
/**
 * Testes da atualização pelo GitHub: leitura de versão, escolha da publicação
 * mais recente (feed e API), e o objeto que o WordPress usa para atualizar.
 *
 * Rode com: php tests/update.php
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 'Somente CLI.' );
}

define( 'ABSPATH', '/' );
define( 'SV_BRIDGE_VERSION', '2.9.0' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['transients'] = array();
$GLOBALS['__http']     = array(); // url sem query => array( code, body )

function __( $s, $d = null ) { return $s; }
function add_filter() {}
function esc_html( $s ) { return htmlspecialchars( (string) $s ); }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function admin_url( $p = '' ) { return 'https://exemplo.test/wp-admin/' . $p; }
function wp_nonce_url( $u, $a = '' ) { return $u . '&_wpnonce=x'; }

class WP_Error {
	private $c; private $m;
	public function __construct( $c = '', $m = '' ) { $this->c = $c; $this->m = $m; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

function wp_remote_get( $url, $args = array() ) {
	$key = preg_replace( '/\?.*$/', '', $url );

	// Resposta em texto cru (o feed): guardada em __http_raw.
	if ( isset( $GLOBALS['__http_raw'][ $key ] ) ) {
		return array( 'code' => 200, 'body' => $GLOBALS['__http_raw'][ $key ] );
	}

	if ( ! isset( $GLOBALS['__http'][ $key ] ) ) {
		return array( 'code' => 404, 'body' => '{}' );
	}

	$corpo = $GLOBALS['__http'][ $key ][1];
	return array( 'code' => $GLOBALS['__http'][ $key ][0], 'body' => is_string( $corpo ) ? $corpo : json_encode( $corpo ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

require_once __DIR__ . '/../includes/class-sv-bridge-update.php';

$pass = 0; $fail = 0;
function check( $label, $cond, $extra = '' ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "  ok   $label\n"; } else { $fail++; echo "  FAIL $label" . ( '' !== $extra ? "  [$extra]" : '' ) . "\n"; }
}

/**
 * Monta um feed de releases como o GitHub serve em releases.atom.
 *
 * @param array $entradas Cada uma: array( tag, titulo, data, corpo ).
 * @return string XML.
 */
function feed( $entradas ) {
	$out = '<?xml version="1.0" encoding="UTF-8"?><feed xmlns="http://www.w3.org/2005/Atom">';

	foreach ( $entradas as $e ) {
		$out .= '<entry>'
			. '<id>tag:github.com,2008:Repository/1/' . $e[0] . '</id>'
			. '<updated>' . ( $e[2] ?? '2026-12-01T00:00:00Z' ) . '</updated>'
			. '<link rel="alternate" type="text/html" href="https://github.com/anderdietrich/savitri-bridge/releases/tag/' . $e[0] . '"/>'
			. '<title>' . htmlspecialchars( $e[1] ?? $e[0] ) . '</title>'
			. '<content type="html">' . htmlspecialchars( '<p>' . ( $e[3] ?? 'notas' ) . '</p>' ) . '</content>'
			. '</entry>';
	}

	return $out . '</feed>';
}

$FEED_URL = 'https://github.com/anderdietrich/savitri-bridge/releases.atom';
$API_REL  = 'https://api.github.com/repos/anderdietrich/savitri-bridge/releases';

echo "== Etiqueta de versão ==\n";
check( 'v2.4.0 → 2.4.0', '2.4.0' === sv_bridge_clean_version( 'v2.4.0' ) );
check( '2.4.0 → 2.4.0', '2.4.0' === sv_bridge_clean_version( '2.4.0' ) );
check( 'v2.4.0-beta → 2.4.0', '2.4.0' === sv_bridge_clean_version( 'v2.4.0-beta' ) );
check( 'vazio → 0', '0' === sv_bridge_clean_version( '' ) );

echo "\n== Repositório fixo ==\n";
check( 'repositório do plugin', 'anderdietrich/savitri-bridge' === sv_bridge_github_repo() );

echo "\n== Feed: escolhe a versão mais alta, não a primeira da lista ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 200, array() ), // corpo vem trocado abaixo
);
// O feed é texto, não JSON: simula com o corpo certo.
$GLOBALS['__http_raw'] = array( $FEED_URL => feed( array(
	array( 'v2.1.0' ),
	array( 'v2.3.4' ),
	array( 'v2.3.0' ),
) ) );
$f = sv_bridge_github_feed( true );
check( 'lê o feed', ! is_wp_error( $f ), is_wp_error( $f ) ? $f->get_error_message() : '' );
if ( ! is_wp_error( $f ) ) {
	check( 'versão mais alta: 2.3.4', '2.3.4' === $f['version'], $f['version'] );
	check( 'fonte é feed', 'feed' === $f['source'] );
	check( 'url aponta para a etiqueta', false !== strpos( $f['html_url'], 'v2.3.4' ) );
	check( 'changelog traz o texto', false !== strpos( $f['body'], 'notas' ) );
	check( 'data preservada', '' !== $f['published_at'] );
}

echo "\n== Feed fora do ar: cai para a API ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 500, array() ),
	$API_REL  => array( 200, array(
		array( 'tag_name' => 'v2.1.0', 'draft' => false, 'html_url' => 'u1', 'assets' => array() ),
		array( 'tag_name' => 'v2.6.0', 'draft' => false, 'html_url' => 'u6', 'assets' => array(
			array( 'name' => 'savitri-file-bridge.zip', 'browser_download_url' => 'https://github.com/x/y/releases/download/v2.6.0/savitri-file-bridge.zip' ),
		) ),
		array( 'tag_name' => 'v9.0.0', 'draft' => true, 'html_url' => 'rascunho', 'assets' => array() ),
	) ),
);
$latest = sv_bridge_github_latest( true );
check( 'sem erro', ! is_wp_error( $latest ), is_wp_error( $latest ) ? $latest->get_error_message() : '' );
check( 'versão 2.6.0', '2.6.0' === ( $latest['version'] ?? '' ), $latest['version'] ?? '' );
check( 'rascunho ignorado', '9.0.0' !== ( $latest['version'] ?? '' ) );
check( 'zip da release', false !== strpos( (string) ( $latest['zip'] ?? '' ), 'v2.6.0' ) );
check( 'fonte release', 'release' === ( $latest['source'] ?? '' ) );

echo "\n== Feed responde mas daria zip: a API completa o nome do arquivo ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$API_REL => array( 200, array(
		array( 'tag_name' => 'v2.9.0', 'draft' => false, 'html_url' => 'u', 'assets' => array(
			array( 'name' => 'savitri-file-bridge.zip', 'browser_download_url' => 'https://github.com/a/b/releases/download/v2.9.0/savitri-file-bridge.zip' ),
		) ),
	) ),
);
$zip = sv_bridge_github_zip( 'v2.9.0' );
check( 'acha o zip anexado', false !== strpos( $zip, 'v2.9.0/savitri-file-bridge.zip' ), $zip );

echo "\n== API com cota estourada não derruba nada ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 200, array() ),
	$API_REL  => array( 403, array( 'message' => 'API rate limit exceeded' ) ),
);
$GLOBALS['__http_raw'] = array( $FEED_URL => feed( array( array( 'v2.5.0' ) ) ) );
$latest = sv_bridge_github_latest( true );
check( 'versão vem do feed mesmo sem API', ! is_wp_error( $latest ) && '2.5.0' === $latest['version'], is_wp_error( $latest ) ? $latest->get_error_message() : ( $latest['version'] ?? '' ) );
// O .zip da release tem a pasta com o nome do plugin; o zipball do GitHub
// traz 'usuario-repo-hash' e o WordPress instalaria no lugar errado.
check( 'zip aponta para o anexo da release', false !== strpos( (string) $latest['zip'], '/releases/download/v2.5.0/savitri-file-bridge.zip' ), $latest['zip'] );

echo "\n== Erros do GitHub são explicados ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 404, array() ),
	$API_REL  => array( 404, array() ),
);
$err = sv_bridge_github_latest( true );
check( '404 vira erro explicado', is_wp_error( $err ) && false !== strpos( $err->get_error_message(), 'repositório' ), is_wp_error( $err ) ? $err->get_error_message() : '' );

$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 500, array() ),
	$API_REL  => array( 403, array() ),
);
$err = sv_bridge_github_latest( true );
check( '403 e 500 viram erro, não exceção', is_wp_error( $err ) );

echo "\n== Aviso de atualização no WordPress ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array();
$GLOBALS['__http'] = array(
	$FEED_URL => array( 200, array() ),
	$API_REL  => array( 200, array(
		array( 'tag_name' => 'v3.1.0', 'draft' => false, 'html_url' => 'u', 'assets' => array(
			array( 'name' => 'savitri-file-bridge.zip', 'browser_download_url' => 'https://github.com/x/y.zip' ),
		) ),
	) ),
);
$GLOBALS['__http_raw'] = array( $FEED_URL => feed( array( array( 'v3.1.0', 'Notas da versão' ) ) ) );
$transient = (object) array( 'response' => array(), 'checked' => array() );
$out = sv_bridge_check_update( $transient );
$plugin = 'savitri-file-bridge/savitri-file-bridge.php';
check( 'entra em response', isset( $out->response[ $plugin ] ) );
check( 'versão nova certa', '3.1.0' === ( $out->response[ $plugin ]->new_version ?? '' ) );
check( 'package é o zip', false !== strpos( (string) ( $out->response[ $plugin ]->package ?? '' ), 'y.zip' ) );

echo "\n== Versão instalada igual: nada a atualizar ==\n";
$GLOBALS['transients'] = array();
$GLOBALS['__http_raw'] = array( $FEED_URL => feed( array( array( 'v' . SV_BRIDGE_VERSION ) ) ) );
$transient = (object) array( 'response' => array(), 'checked' => array() );
$out = sv_bridge_check_update( $transient );
check( 'nada em response', ! isset( $out->response[ $plugin ] ) );

echo "\n== Sem credencial: nada de token ==\n";
check( 'não existe função de token', ! function_exists( 'sv_bridge_github_token' ) );
check( 'repositório fixo', 'anderdietrich/savitri-bridge' === sv_bridge_github_repo() );

echo "\n----------------------------------------\n";
echo "passou: $pass   falhou: $fail\n";
exit( $fail > 0 ? 1 : 0 );
