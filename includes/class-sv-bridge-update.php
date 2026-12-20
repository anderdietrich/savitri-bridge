<?php
/**
 * Atualização pelo GitHub: descobre a versão publicada e entrega ao WordPress
 * no formato que ele já entende (transient update_plugins).
 *
 * Duas fontes, nesta ordem:
 *
 * 1. O feed de releases (`releases.atom`), que o GitHub serve como página
 *    comum e NÃO consome cota da API. É a fonte principal de propósito: o
 *    servidor sai por um IP compartilhado da hospedagem e a API anônima
 *    limita por IP (60 por hora), então essa cota acaba para todo mundo ao
 *    mesmo tempo — e o painel ficava "Sem verificação" sem motivo.
 * 2. A API do GitHub, como reserva (traz os assets, ou seja, o nome exato do
 *    .zip anexado à release).
 *
 * Os repositórios são públicos: nenhuma das duas fontes pede credencial.
 *
 * @package savitri-file-bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repositório público de onde saem as versões. Fixo: é de onde este plugin vem.
 *
 * @return string
 */
function sv_bridge_github_repo() {
	return 'anderdietrich/savitri-bridge';
}

/**
 * Arquivo do plugin, como o WordPress o identifica.
 *
 * @return string
 */
function sv_bridge_plugin_basename() {
	return 'savitri-file-bridge/savitri-file-bridge.php';
}

/**
 * Faz uma requisição, com cache curto por chave.
 *
 * @param string $url   Endereço.
 * @param string $chave Chave do cache.
 * @param bool   $fresh Ignorar o cache.
 * @return array|WP_Error Corpo em texto.
 */
function sv_bridge_remote( $url, $chave, $fresh = false ) {
	if ( $fresh ) {
		delete_transient( $chave );
	}

	$cached = get_transient( $chave );

	if ( is_string( $cached ) && '' !== $cached ) {
		return array( 'code' => 200, 'body' => $cached, 'cached' => true );
	}

	$response = wp_remote_get(
		$url,
		array(
			'timeout' => 15,
			'headers' => array(
				'Accept'     => 'application/atom+xml,application/json;q=0.9,*/*;q=0.8',
				'User-Agent' => 'savitri-file-bridge/' . SV_BRIDGE_VERSION,
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = (string) wp_remote_retrieve_body( $response );

	if ( 404 === $code ) {
		return new WP_Error(
			'sv_gh_not_found',
			__( 'Não encontrei o repositório de versões no GitHub.', 'savitri-file-bridge' )
		);
	}

	if ( 403 === $code || 429 === $code ) {
		return new WP_Error( 'sv_gh_auth', __( 'O GitHub recusou a consulta (limite de acessos). Tente mais tarde.', 'savitri-file-bridge' ) );
	}

	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error(
			'sv_gh_http',
			sprintf(
				/* translators: %d: código HTTP */
				__( 'O GitHub respondeu %d.', 'savitri-file-bridge' ),
				$code
			)
		);
	}

	set_transient( $chave, $body, 15 * MINUTE_IN_SECONDS );

	return array( 'code' => $code, 'body' => $body );
}

/**
 * Converte a etiqueta de versão ("v2.4.0" ou "2.4.0") em número comparável.
 *
 * @param string $tag Etiqueta.
 * @return string
 */
function sv_bridge_clean_version( $tag ) {
	$tag = trim( (string) $tag );

	if ( 0 === stripos( $tag, 'v' ) ) {
		$tag = substr( $tag, 1 );
	}

	$tag = preg_replace( '/[^0-9.].*$/', '', $tag );

	return '' !== $tag ? $tag : '0';
}

/**
 * Versão publicada, lida do feed de releases (sem cota).
 *
 * @param bool $fresh Ignorar o cache.
 * @return array|WP_Error
 */
function sv_bridge_github_feed( $fresh = false ) {
	$repo = sv_bridge_github_repo();
	$url  = 'https://github.com/' . $repo . '/releases.atom';
	$r    = sv_bridge_remote( $url, 'sv_bridge_feed_' . md5( $repo ), $fresh );

	if ( is_wp_error( $r ) ) {
		return $r;
	}

	$xml = (string) $r['body'];

	if ( false === strpos( $xml, '<entry' ) ) {
		return new WP_Error( 'sv_gh_empty', __( 'Nenhuma versão publicada encontrada no repositório.', 'savitri-file-bridge' ) );
	}

	preg_match_all( '#<entry>(.*?)</entry>#s', $xml, $entradas );

	$melhor = null;

	foreach ( (array) $entradas[1] as $entrada ) {
		if ( ! preg_match( '#/releases/tag/([^"<]+)#', $entrada, $tag ) ) {
			continue;
		}

		$rotulo = rawurldecode( $tag[1] );
		$versao = sv_bridge_clean_version( $rotulo );

		if ( null === $melhor || version_compare( $versao, $melhor['version'], '>' ) ) {
			$corpo  = '';
			$titulo = '';
			$data   = '';

			if ( preg_match( '#<content[^>]*>(.*?)</content>#s', $entrada, $c ) ) {
				$corpo = trim( (string) html_entity_decode( $c[1], ENT_QUOTES, 'UTF-8' ) );
				$corpo = trim( (string) preg_replace( '#</p>\s*<p>#', "\n\n", $corpo ) );
				$corpo = trim( (string) preg_replace( '#<[^>]+>#', '', $corpo ) );
			}

			if ( preg_match( '#<title>(.*?)</title>#s', $entrada, $t ) ) {
				$titulo = trim( (string) html_entity_decode( $t[1], ENT_QUOTES, 'UTF-8' ) );
			}

			if ( preg_match( '#<updated>(.*?)</updated>#s', $entrada, $d ) ) {
				$data = trim( $d[1] );
			}

			$melhor = array(
				'version'      => $versao,
				'tag'          => $rotulo,
				'zip'          => '',
				'html_url'     => 'https://github.com/' . $repo . '/releases/tag/' . rawurlencode( $rotulo ),
				'body'         => '' !== $titulo ? $titulo . ( '' !== $corpo ? "\n\n" . $corpo : '' ) : $corpo,
				'published_at' => $data,
				'source'       => 'feed',
			);
		}
	}

	return null === $melhor
		? new WP_Error( 'sv_gh_empty', __( 'Nenhuma versão publicada encontrada no repositório.', 'savitri-file-bridge' ) )
		: $melhor;
}

/**
 * Faz uma chamada à API do GitHub, com cache curto.
 *
 * Fonte de reserva: só para completar o endereço exato do .zip anexado.
 *
 * @param string $path Caminho depois de https://api.github.com/.
 * @param bool   $fresh Ignorar o cache.
 * @return array|WP_Error Resposta decodificada.
 */
function sv_bridge_github_api( $path, $fresh = false ) {
	$repo = sv_bridge_github_repo();

	if ( '' === $repo ) {
		return new WP_Error( 'sv_gh_no_repo', __( 'Repositório do GitHub não configurado.', 'savitri-file-bridge' ) );
	}

	$r = sv_bridge_remote( 'https://api.github.com/repos/' . $repo . $path, 'sv_bridge_gh_' . md5( $repo . '|' . $path ), $fresh );

	if ( is_wp_error( $r ) ) {
		return $r;
	}

	$body = json_decode( (string) $r['body'], true );

	if ( ! is_array( $body ) ) {
		return new WP_Error(
			'sv_gh_http',
			__( 'O GitHub respondeu algo que não entendi.', 'savitri-file-bridge' )
		);
	}

	return $body;
}

/**
 * Endereço do .zip de uma etiqueta, procurado na API.
 *
 * Devolve string vazia quando não dá para saber (cota estourada, rede fora):
 * o chamador cai no pacote que o próprio GitHub gera para a etiqueta.
 *
 * @param string $tag Etiqueta, como "v2.9.1".
 * @return string
 */
function sv_bridge_github_zip( $tag ) {
	$releases = sv_bridge_github_api( '/releases?per_page=10' );

	if ( is_wp_error( $releases ) ) {
		return '';
	}

	foreach ( (array) $releases as $release ) {
		if ( ! is_array( $release ) || ( $release['tag_name'] ?? '' ) !== $tag ) {
			continue;
		}

		foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
			if ( isset( $asset['name'] ) && '.zip' === substr( (string) $asset['name'], -4 ) ) {
				return (string) $asset['browser_download_url'];
			}
		}
	}

	return '';
}

/**
 * Versão publicada mais recente, com o endereço do .zip.
 *
 * O feed decide qual é a versão; a API, quando responde, diz qual é o arquivo
 * exato anexado àquela release. Sem API, o pacote da etiqueta serve.
 *
 * @param bool $fresh Ignorar o cache.
 * @return array|WP_Error
 */
function sv_bridge_github_latest( $fresh = false ) {
	$repo = sv_bridge_github_repo();

	$feed = sv_bridge_github_feed( $fresh );

	if ( ! is_wp_error( $feed ) ) {
		if ( '' === $feed['zip'] ) {
			$zip = sv_bridge_github_zip( $feed['tag'] );

			$feed['zip'] = '' !== $zip
				? $zip
				: 'https://github.com/' . $repo . '/releases/download/' . rawurlencode( $feed['tag'] ) . '/savitri-file-bridge.zip';
		}

		return $feed;
	}

	// Repositório inexistente: não adianta tentar a API.
	if ( 'sv_gh_not_found' === $feed->get_error_code() ) {
		return $feed;
	}

	$releases = sv_bridge_github_api( '/releases?per_page=10', $fresh );

	if ( is_wp_error( $releases ) ) {
		return $feed;
	}

	$melhor = null;

	foreach ( (array) $releases as $release ) {
		if ( ! is_array( $release ) || ! empty( $release['draft'] ) ) {
			continue;
		}

		$versao = sv_bridge_clean_version( $release['tag_name'] ?? '' );

		if ( null === $melhor || version_compare( $versao, $melhor['version'], '>' ) ) {
			$zip = '';

			foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
				if ( isset( $asset['name'] ) && '.zip' === substr( (string) $asset['name'], -4 ) ) {
					$zip = (string) $asset['browser_download_url'];
					break;
				}
			}

			$melhor = array(
				'version'      => $versao,
				'tag'          => (string) ( $release['tag_name'] ?? '' ),
				'zip'          => $zip,
				'html_url'     => (string) ( $release['html_url'] ?? '' ),
				'body'         => (string) ( $release['body'] ?? '' ),
				'published_at' => (string) ( $release['published_at'] ?? '' ),
				'source'       => 'release',
			);
		}
	}

	if ( null === $melhor ) {
		return $feed;
	}

	if ( '' === $melhor['zip'] ) {
		$melhor['zip'] = 'https://github.com/' . $repo . '/releases/download/' . rawurlencode( $melhor['tag'] ) . '/savitri-file-bridge.zip';
	}

	return $melhor;
}

/**
 * Entrega a versão publicada ao WordPress, na forma que ele usa para
 * mostrar "atualização disponível" e atualizar com um clique.
 *
 * @param mixed $transient Transient update_plugins.
 * @return mixed
 */
function sv_bridge_check_update( $transient ) {
	if ( ! is_object( $transient ) ) {
		return $transient;
	}

	$latest = sv_bridge_github_latest();

	if ( is_wp_error( $latest ) ) {
		return $transient;
	}

	$plugin = sv_bridge_plugin_basename();

	if ( ! version_compare( $latest['version'], SV_BRIDGE_VERSION, '>' ) ) {
		// Já está na mais nova: limpa um aviso antigo, se houver.
		if ( isset( $transient->response[ $plugin ] ) ) {
			unset( $transient->response[ $plugin ] );
		}

		return $transient;
	}

	$item = (object) array(
		'id'           => 'github.com/' . sv_bridge_github_repo(),
		'slug'         => 'savitri-file-bridge',
		'plugin'       => $plugin,
		'new_version'  => $latest['version'],
		'url'          => $latest['html_url'],
		'package'      => $latest['zip'],
		'tested'       => '',
		'requires_php' => '7.4',
		'icons'        => array(),
		'banners'      => array(),
	);

	$transient->response[ $plugin ] = $item;

	return $transient;
}
add_filter( 'pre_set_site_transient_update_plugins', 'sv_bridge_check_update' );

/**
 * Dados da janela "ver detalhes da versão" no WordPress.
 *
 * @param mixed  $result Valor atual.
 * @param string $action Ação pedida.
 * @param object $args   Argumentos.
 * @return mixed
 */
function sv_bridge_plugin_info( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) || 'savitri-file-bridge' !== $args->slug ) {
		return $result;
	}

	$latest = sv_bridge_github_latest();

	if ( is_wp_error( $latest ) ) {
		return $result;
	}

	return (object) array(
		'name'          => 'Savitri Bridge',
		'slug'          => 'savitri-file-bridge',
		'version'       => $latest['version'],
		'author'        => '<a href="https://savitribc.com.br">Anderson Dietrich</a>',
		'homepage'      => $latest['html_url'],
		'download_link' => $latest['zip'],
		'last_updated'  => $latest['published_at'],
		'sections'      => array(
			'changelog' => '<pre style="white-space:pre-wrap;">' . esc_html( $latest['body'] ) . '</pre>',
		),
	);
}
add_filter( 'plugins_api', 'sv_bridge_plugin_info', 10, 3 );

/**
 * Compara a versão instalada com a publicada, para a tela de configuração.
 *
 * @param bool $fresh Ignorar o cache.
 * @return array
 */
function sv_bridge_update_status( $fresh = false ) {
	$latest = sv_bridge_github_latest( $fresh );

	if ( is_wp_error( $latest ) ) {
		return array(
			'ok'      => false,
			'error'   => $latest->get_error_message(),
			'current' => SV_BRIDGE_VERSION,
		);
	}

	return array(
		'ok'      => true,
		'current' => SV_BRIDGE_VERSION,
		'latest'  => $latest['version'],
		'tag'     => $latest['tag'],
		'url'     => $latest['html_url'],
		'zip'     => $latest['zip'],
		'newer'   => version_compare( $latest['version'], SV_BRIDGE_VERSION, '>' ),
		'source'  => $latest['source'],
		'date'    => $latest['published_at'],
	);
}

/**
 * Link que manda o WordPress atualizar o plugin (aparece quando há versão nova).
 *
 * @return string
 */
function sv_bridge_upgrade_url() {
	return wp_nonce_url(
		admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( sv_bridge_plugin_basename() ) ),
		'upgrade-plugin_' . sv_bridge_plugin_basename()
	);
}

/**
 * A pasta que o .zip entrega (a primeira do arquivo) é a que o plugin usa?
 *
 * O atualizador do WordPress copia o zip para wp-content/upgrade e move a
 * PRIMEIRA pasta de dentro dele para wp-content/plugins/<aquela pasta>. Se o
 * zip vier com outro nome (um "savitri-seo-1.2.3/", ou um arquivo solto na
 * raiz), o WordPress instala numa pasta nova e deixa a antiga no lugar: as
 * duas aparecem na lista, só uma está ativa, e o plugin nunca substitui o
 * antigo. Foi o que aconteceu com o zip publicado como "a.zip".
 *
 * Aqui o nome da pasta é conferido antes da instalação: se não bater com a
 * pasta do plugin, ela é renomeada no diretório temporário. E, depois, a pasta
 * de destino é a do plugin instalado — não a que veio no zip.
 *
 * @param string       $source        Caminho da pasta extraída.
 * @param array        $remote_source Diretório temporário da instalação.
 * @param WP_Upgrader  $upgrader      Instalador.
 * @param array        $hook_extra    Contexto (plugin, tema, tipo).
 * @return string|WP_Error
 */
function sv_bridge_source_selection( $source, $remote_source, $upgrader, $hook_extra = array() ) {
	global $wp_filesystem;

	if ( empty( $hook_extra['plugin'] ) || ! is_string( $hook_extra['plugin'] ) ) {
		return $source;
	}

	$pasta = dirname( $hook_extra['plugin'] );

	if ( '.' === $pasta || '' === $pasta ) {
		return $source;
	}

	$origem = trailingslashit( $source );
	$destino = trailingslashit( $remote_source ) . $pasta;

	// O zip pode trazer um único arquivo .php na raiz, sem pasta.
	if ( is_file( rtrim( $origem, '/' ) ) ) {
		if ( ! $wp_filesystem->mkdir( $destino ) ) {
			return new WP_Error( 'sv_update_pasta', __( 'Não foi possível criar a pasta do plugin.', 'savitri-file-bridge' ) );
		}

		$movido = $wp_filesystem->move( rtrim( $origem, '/' ), $destino . basename( rtrim( $origem, '/' ) ) );

		return $movido ? $destino : new WP_Error( 'sv_update_pasta', __( 'Não foi possível mover o arquivo do plugin.', 'savitri-file-bridge' ) );
	}

	$atual = basename( rtrim( $origem, '/' ) );

	if ( $atual === $pasta ) {
		return $source;
	}

	if ( $wp_filesystem->exists( $destino ) ) {
		$wp_filesystem->delete( $destino, true );
	}

	if ( $wp_filesystem->move( $origem, $destino ) ) {
		return $destino;
	}

	return new WP_Error( 'sv_update_pasta', __( 'Não foi possível preparar a pasta do plugin para a atualização.', 'savitri-file-bridge' ) );
}
add_filter( 'upgrader_source_selection', 'sv_bridge_source_selection', 10, 4 );

/**
 * Depois da instalação, a pasta instalada é a do plugin, não a do zip.
 *
 * @param bool         $resposta Resultado.
 * @param array        $dados    Dados da instalação.
 * @param WP_Upgrader  $upgrader Instalador.
 * @return bool
 */
function sv_bridge_post_install( $resposta, $dados, $upgrader = null ) {
	if ( empty( $dados['plugin'] ) || ! is_string( $dados['plugin'] ) ) {
		return $resposta;
	}

	$pasta = dirname( $dados['plugin'] );

	if ( '.' === $pasta || '' === $pasta ) {
		return $resposta;
	}

	if ( ! empty( $dados['destination'] ) && basename( $dados['destination'] ) !== $pasta ) {
		if ( $upgrader && ! empty( $upgrader->result['destination'] ) && basename( $upgrader->result['destination'] ) !== $pasta ) {
			$upgrader->result['destination'] = trailingslashit( dirname( $upgrader->result['destination'] ) ) . $pasta;
		}
	}

	return $resposta;
}
add_filter( 'upgrader_post_install', 'sv_bridge_post_install', 10, 3 );
