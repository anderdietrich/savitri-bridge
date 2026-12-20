<?php

/**
 * Testes do núcleo do plugin-ponte (sem WordPress).
 *
 * Roda com: php tests/run.php
 */
/**
 * --- atualização: a pasta do zip ---
 * Stubs mínimos para exercitar os filtros de instalação sem WordPress.
 */
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
}
if ( ! class_exists( 'SV_Fake_FS' ) ) {
	class SV_Fake_FS {
		public $log = array();
		public $existe = array();
		public function exists( $p ) { return isset( $this->existe[ $p ] ) || file_exists( $p ); }
		public function mkdir( $p ) { $this->log[] = array( 'mkdir', $p ); return true; }
		public function delete( $p, $r = false ) { $this->log[] = array( 'delete', $p ); return true; }
		public function move( $de, $para ) { $this->log[] = array( 'move', $de, $para ); return true; }
	}
}


// Só roda pela linha de comando.
if ( PHP_SAPI !== 'cli' ) {
	exit( 'Este arquivo roda apenas em CLI.' );
}

// --- Stubs mínimos do WordPress -------------------------------------------
define( 'ABSPATH', '/' );

$GLOBALS['__errors'] = array();

class WP_Error {
	private $code;
	private $msg;
	private $data;
	public function __construct( $code = '', $msg = '', $data = null ) {
		$this->code = $code;
		$this->msg  = $msg;
		$this->data = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->msg; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $t ) { return $t instanceof WP_Error; }
function wp_normalize_path( $p ) {
	$p = str_replace( '\\', '/', $p );
	$p = preg_replace( '#/+#', '/', $p );
	return $p;
}
function __( $s, $d = null ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }

class WP_Bridge_Test_Helper {
	public static function is_str( $v ) { return is_string( $v ) && '' !== $v; }
}

// Simula o wp-content do site.
define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/svtest/wp-content' );

require_once __DIR__ . '/../includes/class-sv-bridge-paths.php';
// O updater define os filtros de instalação; aqui só as funções interessam.
if ( ! function_exists( 'add_filter' ) ) { function add_filter() { return true; } }
if ( ! function_exists( 'plugin_basename' ) ) { function plugin_basename( $p ) { return basename( dirname( $p ) ) . '/' . basename( $p ); } }
require_once __DIR__ . '/../includes/class-sv-bridge-update.php';

// --- Mini runner ----------------------------------------------------------
$pass = 0;
$fail = 0;

function check( $label, $cond ) {
	global $pass, $fail;
	if ( $cond ) {
		$pass++;
		echo "  ok   $label\n";
	} else {
		$fail++;
		echo "  FAIL $label\n";
	}
}

function expect_error( $label, $result, $code ) {
	$ok = is_wp_error( $result ) && $result->get_error_code() === $code;
	check( $label . " → $code", $ok );
	if ( ! $ok ) {
		echo '       recebido: ' . ( is_wp_error( $result ) ? $result->get_error_code() : var_export( $result, true ) ) . "\n";
	}
}

// --- Preparo --------------------------------------------------------------
$base = WP_CONTENT_DIR;
@mkdir( $base . '/themes/meu-tema', 0777, true );
@mkdir( $base . '/plugins/meu-plugin', 0777, true );
file_put_contents( $base . '/themes/meu-tema/style.css', "/* x */\n" );
file_put_contents( $base . '/wp-config.php', "<?php // segredo\n" );

// Symlink apontando para fora da área permitida.
@unlink( $base . '/themes/evil' );
@symlink( $base, $base . '/themes/evil' );

echo "\n== Caminhos permitidos ==\n";
check( 'themes/meu-tema/style.css resolve', WP_Bridge_Test_Helper::is_str( SV_Bridge_Paths::resolve( 'themes/meu-tema/style.css' ) ) );
check( 'plugins/meu-plugin resolve', WP_Bridge_Test_Helper::is_str( SV_Bridge_Paths::resolve( 'plugins/meu-plugin' ) ) );
check( 'barra inicial é tolerada', WP_Bridge_Test_Helper::is_str( SV_Bridge_Paths::resolve( '/themes/meu-tema/style.css' ) ) );
check( 'leitura de arquivo existente', WP_Bridge_Test_Helper::is_str( SV_Bridge_Paths::resolve_existing_file( 'themes/meu-tema/style.css' ) ) );

echo "\n== Fora do escopo / bloqueios ==\n";
expect_error( 'wp-config.php bloqueado', SV_Bridge_Paths::resolve( 'wp-config.php' ), 'sv_bridge_outside_scope' );
expect_error( 'uploads bloqueado', SV_Bridge_Paths::resolve( 'uploads/x.php' ), 'sv_bridge_outside_scope' );
expect_error( 'travessia para wp-config', SV_Bridge_Paths::resolve( 'themes/../../wp-config.php' ), 'sv_bridge_bad_path' );
expect_error( 'travessia no meio', SV_Bridge_Paths::resolve( 'themes/meu-tema/../../../wp-config.php' ), 'sv_bridge_bad_path' );
expect_error( 'ponto solto', SV_Bridge_Paths::resolve( 'themes/./x' ), 'sv_bridge_bad_path' );
expect_error( 'byte nulo', SV_Bridge_Paths::resolve( "themes/x\0.php" ), 'sv_bridge_bad_path' );
expect_error( 'caminho vazio', SV_Bridge_Paths::resolve( '' ), 'sv_bridge_missing_path' );
expect_error( 'symlink para fora', SV_Bridge_Paths::resolve( 'themes/evil/plugins' ), 'sv_bridge_symlink_escape' );
expect_error( 'arquivo inexistente', SV_Bridge_Paths::resolve_existing_file( 'themes/nao-existe.php' ), 'sv_bridge_not_found' );
expect_error( 'diretório não é arquivo', SV_Bridge_Paths::resolve_existing_file( 'themes/meu-tema' ), 'sv_bridge_not_a_file' );

echo "\n== Caminho relativo de volta ==\n";
$abs = SV_Bridge_Paths::resolve( 'themes/meu-tema/style.css' );
check( 'to_relative devolve themes/...', SV_Bridge_Paths::to_relative( $abs ) === 'themes/meu-tema/style.css' );

echo "\n== Entradas de .zip ==\n";
check( 'entrada normal', true === SV_Bridge_Paths::check_zip_entry( 'pasta/arquivo.php' ) );
expect_error( 'zip slip ..', SV_Bridge_Paths::check_zip_entry( '../../wp-config.php' ), 'sv_bridge_zip_slip' );
expect_error( 'zip slip no meio', SV_Bridge_Paths::check_zip_entry( 'a/../../b.php' ), 'sv_bridge_zip_slip' );
expect_error( 'caminho absoluto', SV_Bridge_Paths::check_zip_entry( '/etc/passwd' ), 'sv_bridge_zip_absolute' );
expect_error( 'letra de unidade', SV_Bridge_Paths::check_zip_entry( 'C:/windows/x' ), 'sv_bridge_zip_absolute' );
expect_error( 'extensão phar', SV_Bridge_Paths::check_zip_entry( 'x/y.phar' ), 'sv_bridge_zip_blocked' );
expect_error( 'byte nulo no zip', SV_Bridge_Paths::check_zip_entry( "a\0b.php" ), 'sv_bridge_zip_slip' );

// --- Resultado ------------------------------------------------------------

echo "\n== Atualização: pasta do zip ==\n";

// O caso real: o zip publicado veio como "a.zip", com a pasta "savitri-savitri-file-bridge/"
// (ou outra). Sem o filtro, o WordPress instalaria em plugins/<aquela pasta> e
// deixaria a antiga no lugar — foi o que obrigou a desativar e excluir à mão.
$GLOBALS['wp_filesystem'] = new SV_Fake_FS();

$r = sv_bridge_source_selection( '/tmp/upgrade/outra-pasta', '/tmp/upgrade/', null, array( 'plugin' => 'savitri-file-bridge/savitri-file-bridge.php' ) );
check( 'pasta com nome diferente é renomeada para a do plugin', '/tmp/upgrade/savitri-file-bridge' === $r );
check( 'a pasta é movida para o nome certo', in_array( array( 'move', '/tmp/upgrade/outra-pasta/', '/tmp/upgrade/savitri-file-bridge' ), $GLOBALS['wp_filesystem']->log, true ) );

// Já com o nome certo, nada é tocado.
$GLOBALS['wp_filesystem']->log = array();
$r = sv_bridge_source_selection( '/tmp/outro/savitri-file-bridge', '/tmp/outro/', null, array( 'plugin' => 'savitri-file-bridge/savitri-file-bridge.php' ) );
check( 'pasta com o nome certo passa intacta', '/tmp/outro/savitri-file-bridge' === $r );
check( 'e nenhum arquivo é mexido', 0 === count( $GLOBALS['wp_filesystem']->log ) );

// Instalação de tema ou de pacote sem plugin: não interfere.
check( 'sem plugin no contexto, devolve o que veio', '/x/y' === sv_bridge_source_selection( '/x/y', '/x/', null, array() ) );
check( 'arquivo solto na raiz: não mexe', '/x/y' === sv_bridge_source_selection( '/x/y', '/x/', null, array( 'plugin' => 'savitri-file-bridge.php' ) ) );

// Depois da instalação, o destino é a pasta do plugin.
$up = new stdClass();
$up->result = array( 'destination' => '/wp-content/plugins/pasta-errada' );
sv_bridge_post_install( true, array( 'plugin' => 'savitri-file-bridge/savitri-file-bridge.php', 'destination' => '/wp-content/plugins/pasta-errada' ), $up );
check( 'depois de instalar, o destino é a pasta do plugin', '/wp-content/plugins/savitri-file-bridge' === $up->result['destination'] );
echo "\n----------------------------------------\n";
echo "passou: $pass   falhou: $fail\n";
exit( $fail > 0 ? 1 : 0 );
