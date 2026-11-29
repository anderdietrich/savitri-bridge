<?php
/**
 * Mídia: listar, renomear, preencher campos, converter para WebP e apagar.
 *
 * O canal nasceu para arquivos de tema/plugin. Mídia ficou de fora porque o
 * uploads/ não é `wp-content/themes` nem `wp-content/plugins`. Aqui a porta é
 * a API de anexos do WordPress, não o disco solto: tudo passa por
 * wp_insert_attachment/wp_update_attachment_metadata, então as miniaturas e
 * os metadados ficam coerentes.
 *
 * @package savitri-file-bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Operações de mídia.
 */
class SV_Bridge_Media {

	/**
	 * Lista anexos de imagem com os campos de mídia e onde estão usados.
	 *
	 * @param array $args mime, limit, offset, search.
	 * @return array
	 */
	public static function listar( $args = array() ) {
		$mime  = isset( $args['mime'] ) ? (string) $args['mime'] : '';
		$limit = isset( $args['limit'] ) ? max( 1, min( 500, (int) $args['limit'] ) ) : 100;
		$skip  = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$busca = isset( $args['search'] ) ? (string) $args['search'] : '';

		$query = array(
			'post_type'      => 'attachment',
			'post_mime_type' => '' !== $mime ? $mime : 'image',
			'post_status'    => 'inherit',
			'numberposts'    => $limit,
			'offset'         => $skip,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);

		if ( '' !== $busca ) {
			$query['search'] = $busca;
		}

		$itens = array();

		foreach ( get_posts( $query ) as $a ) {
			$itens[] = self::dados( $a->ID );
		}

		$total = (int) wp_count_posts( 'attachment' )->inherit;

		return array( 'total' => $total, 'retornados' => count( $itens ), 'itens' => $itens );
	}

	/**
	 * Dados de um anexo.
	 *
	 * @param int $id ID.
	 * @return array|WP_Error
	 */
	public static function dados( $id ) {
		$post = get_post( (int) $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'sv_media_404', 'Anexo não encontrado.', array( 'status' => 404 ) );
		}

		$arquivo = (string) get_attached_file( $post->ID );
		$meta    = wp_get_attachment_metadata( $post->ID );

		return array(
			'id'        => (int) $post->ID,
			'arquivo'   => basename( $arquivo ),
			'url'       => (string) wp_get_attachment_url( $post->ID ),
			'mime'      => (string) $post->post_mime_type,
			'bytes'     => $arquivo && file_exists( $arquivo ) ? (int) filesize( $arquivo ) : 0,
			'largura'   => isset( $meta['width'] ) ? (int) $meta['width'] : 0,
			'altura'    => isset( $meta['height'] ) ? (int) $meta['height'] : 0,
			'titulo'    => (string) $post->post_title,
			'alt'       => (string) get_post_meta( $post->ID, '_wp_attachment_image_alt', true ),
			'legenda'   => (string) $post->post_excerpt,
			'descricao' => (string) $post->post_content,
			'usos'      => self::usos( $post->ID, basename( $arquivo ) ),
		);
	}

	/**
	 * Onde o anexo é usado: conteúdo, Elementor e imagem destacada.
	 *
	 * @param int    $id     ID.
	 * @param string $arquivo Nome do arquivo.
	 * @return array
	 */
	public static function usos( $id, $arquivo ) {
		global $wpdb;

		$usos = array();
		$like = '%' . $wpdb->esc_like( $arquivo ) . '%';

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_type FROM {$wpdb->posts}
				 WHERE post_status NOT IN ('trash','auto-draft')
				 AND post_type NOT IN ('attachment','revision','nav_menu_item')
				 AND ( post_content LIKE %s
				   OR ID IN ( SELECT post_id FROM {$wpdb->postmeta}
							  WHERE meta_key IN ('_elementor_data','_thumbnail_id')
							  AND meta_value LIKE %s ) )",
				$like,
				$like
			)
		);

		foreach ( $posts as $p ) {
			$usos[] = array( 'id' => (int) $p->ID, 'tipo' => $p->post_type );
		}

		// _thumbnail_id guarda o ID puro, então a busca por arquivo não acha.
		$dest = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta}
				 WHERE meta_key='_thumbnail_id' AND meta_value=%d",
				(int) $id
			)
		);

		foreach ( $dest as $d ) {
			$usos[] = array( 'id' => (int) $d, 'tipo' => 'destaque' );
		}

		// Deduplica por id+tipo.
		$final = array();

		foreach ( $usos as $u ) {
			$final[ $u['tipo'] . ':' . $u['id'] ] = $u;
		}

		return array_values( $final );
	}

	/**
	 * Atualiza título, alt, legenda e descrição.
	 *
	 * @param int   $id    ID.
	 * @param array $dados Campos.
	 * @return array|WP_Error
	 */
	public static function atualizar( $id, $dados ) {
		$post = get_post( (int) $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'sv_media_404', 'Anexo não encontrado.', array( 'status' => 404 ) );
		}

		$mudar = array( 'ID' => (int) $id );

		if ( isset( $dados['titulo'] ) ) {
			$mudar['post_title'] = sanitize_text_field( (string) $dados['titulo'] );
		}

		if ( isset( $dados['legenda'] ) ) {
			$mudar['post_excerpt'] = wp_kses_post( (string) $dados['legenda'] );
		}

		if ( isset( $dados['descricao'] ) ) {
			$mudar['post_content'] = wp_kses_post( (string) $dados['descricao'] );
		}

		if ( count( $mudar ) > 1 ) {
			$r = wp_update_post( $mudar, true );

			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}

		if ( isset( $dados['alt'] ) ) {
			update_post_meta( (int) $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $dados['alt'] ) );
		}

		return self::dados( $id );
	}

	/**
	 * Renomeia o arquivo do anexo (mantém a extensão).
	 *
	 * Renomear o arquivo E o slug muda a URL; quem chama deve substituir as
	 * referências depois (`substituir`).
	 *
	 * @param int    $id    ID.
	 * @param string $nome  Novo nome, sem extensão.
	 * @param bool   $titulo Também usar como título.
	 * @return array|WP_Error
	 */
	public static function renomear( $id, $nome, $titulo = true ) {
		$id   = (int) $id;
		$post = get_post( $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'sv_media_404', 'Anexo não encontrado.', array( 'status' => 404 ) );
		}

		$antigo = (string) get_attached_file( $id );

		if ( ! $antigo || ! file_exists( $antigo ) ) {
			return new WP_Error( 'sv_media_file', 'O arquivo do anexo não está no disco.' );
		}

		$slug = sanitize_title( remove_accents( (string) $nome ) );

		if ( '' === $slug ) {
			return new WP_Error( 'sv_media_nome', 'Nome inválido.' );
		}

		$ext    = strtolower( pathinfo( $antigo, PATHINFO_EXTENSION ) );
		$pasta  = dirname( $antigo );
		$novo   = trailingslashit( $pasta ) . $slug . '.' . $ext;

		// Já é esse o nome: só ajusta o título.
		if ( $novo !== $antigo ) {
			if ( file_exists( $novo ) ) {
				return new WP_Error( 'sv_media_existe', 'Já existe um arquivo com esse nome nesta pasta.' );
			}

			if ( ! @rename( $antigo, $novo ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new WP_Error( 'sv_media_rename', 'Falha ao renomear o arquivo.' );
			}

			// _wp_attached_file é relativo à pasta de uploads.
			$uploads = wp_get_upload_dir();
			$rel     = ltrim( str_replace( trailingslashit( $uploads['basedir'] ), '', $novo ), '/' );

			update_post_meta( $id, '_wp_attached_file', $rel );

			// As miniaturas continuam com o nome antigo na mesma pasta: o
			// WordPress as encontra pelo diretório + sufixo, então só
			// atualizamos o "file" do metadado.
			$meta = wp_get_attachment_metadata( $id );

			if ( is_array( $meta ) ) {
				$meta['file'] = $rel;
				wp_update_attachment_metadata( $id, $meta );
			}

			// O guid também aponta para a URL antiga.
			wp_update_post(
				array(
					'ID'   => $id,
					'guid' => str_replace( basename( $antigo ), basename( $novo ), (string) $post->guid ),
				)
			);
		}

		$atualizar = array( 'ID' => $id, 'post_name' => $slug );

		if ( $titulo ) {
			$atualizar['post_title'] = sanitize_text_field( (string) $nome );
		}

		wp_update_post( $atualizar );

		return self::dados( $id );
	}

	/**
	 * Envia uma imagem para a biblioteca de mídia.
	 *
	 * Recebe os bytes em base64 (com ou sem prefixo `data:`), grava pelo
	 * caminho oficial do WordPress (`wp_upload_bits`) e registra o anexo, com
	 * miniaturas e metadados coerentes.
	 *
	 * Quando o original é PNG ou JPEG e `webp` está ligado (padrão), o anexo
	 * que fica é o **WebP**: o intermediário é apagado logo depois. Numa
	 * imagem nova não existe referência antiga para trocar, então converter
	 * na entrada evita o roteiro longo de converter → trocar URL → apagar que
	 * existe para anexos já em uso.
	 *
	 * Qualidade: PNG é desenho, captura de tela e texto — perda nele borra
	 * letra fina, então o padrão do PNG é **sem perda** e, se vier uma
	 * qualidade, ela nunca desce de 90. JPEG é foto: padrão 82. Se a conversão
	 * falhar, o original é mantido e a resposta diz `converted: false` com o
	 * motivo — nunca fica sem imagem.
	 *
	 * SVG é recusado de propósito: é XML com script.
	 *
	 * @param array $args nome, dados, titulo, alt, legenda, descricao, parent, qualidade, sem_perda, webp.
	 * @return array|WP_Error
	 */
	public static function enviar( $args = array() ) {
		// Qualquer coisa inesperada vira erro devolvido, nunca erro fatal: a
		// Bridge é o único canal remoto do site — um fatal aqui me deixa sem
		// caminho para corrigir.
		try {
			return self::enviar_miolo( $args );
		} catch ( \Throwable $e ) {
			return new WP_Error(
				'sv_media_excecao',
				'Falha inesperada ao enviar a imagem: ' . $e->getMessage(),
				array( 'status' => 500 )
			);
		}
	}

	/**
	 * Corpo do envio. Chamado por enviar(), que protege contra exceção.
	 *
	 * @param array $args Argumentos.
	 * @return array|WP_Error
	 */
	private static function enviar_miolo( $args = array() ) {
		$nome  = isset( $args['nome'] ) ? (string) $args['nome'] : '';
		$dados = isset( $args['dados'] ) ? (string) $args['dados'] : '';

		if ( '' === $dados ) {
			return new WP_Error( 'sv_media_sem_dados', 'Informe o arquivo em base64 no campo "dados".', array( 'status' => 400 ) );
		}

		// Aceita data URI inteira ("data:image/png;base64,AAAA").
		$declarado = '';

		if ( preg_match( '#^data:([a-z0-9.+/-]+);base64,#i', $dados, $m ) ) {
			$declarado = strtolower( $m[1] );
			$dados     = substr( $dados, strlen( $m[0] ) );
		}

		$dados = preg_replace( '/\s+/', '', $dados );
		$bytes = base64_decode( (string) $dados, true );

		if ( false === $bytes || '' === $bytes ) {
			return new WP_Error( 'sv_media_base64', 'O conteúdo não é base64 válido.', array( 'status' => 400 ) );
		}

		$limite = 15 * 1024 * 1024;

		if ( strlen( $bytes ) > $limite ) {
			return new WP_Error( 'sv_media_grande', 'O arquivo passa de 15 MB. Reduza antes de enviar.', array( 'status' => 413 ) );
		}

		// Tipo real pelos primeiros bytes, não pela extensão que vier no nome.
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $info || empty( $info['mime'] ) ) {
			return new WP_Error(
				'sv_media_formato',
				'O conteúdo não é uma imagem que o WordPress entenda (PNG, JPEG, WebP ou GIF). SVG é recusado.',
				array( 'status' => 415 )
			);
		}

		$mime = strtolower( (string) $info['mime'] );

		if ( ! in_array( $mime, array( 'image/png', 'image/jpeg', 'image/webp', 'image/gif' ), true ) ) {
			return new WP_Error( 'sv_media_formato', 'Tipo de imagem não aceito: ' . $mime . '. Use PNG, JPEG, WebP ou GIF.', array( 'status' => 415 ) );
		}

		$extensoes = array(
			'image/png'  => 'png',
			'image/jpeg' => 'jpg',
			'image/webp' => 'webp',
			'image/gif'  => 'gif',
		);

		$ext = $extensoes[ $mime ];

		$base = sanitize_file_name( wp_basename( $nome ) );
		$base = preg_replace( '/\.[a-z0-9]{2,5}$/i', '', (string) $base );

		if ( '' === (string) $base ) {
			$base = 'imagem-' . gmdate( 'Ymd-His' );
		}

		if ( ! function_exists( 'wp_upload_bits' ) ) {
			if ( file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
		}

		if ( ! function_exists( 'wp_upload_bits' ) ) {
			return new WP_Error( 'sv_media_sem_upload', 'O WordPress não expôs wp_upload_bits() nesta requisição.', array( 'status' => 500 ) );
		}

		$enviado = wp_upload_bits( $base . '.' . $ext, null, $bytes );

		if ( ! empty( $enviado['error'] ) ) {
			return new WP_Error( 'sv_media_upload', 'Não foi possível gravar o arquivo: ' . $enviado['error'] );
		}

		$caminho = (string) $enviado['file'];

		// WebP na entrada: só PNG/JPEG, e só se pedido (padrão: sim).
		$quer_webp = ! isset( $args['webp'] ) || ! empty( $args['webp'] );
		$sem_perda = ! empty( $args['sem_perda'] );
		$qualidade = isset( $args['qualidade'] ) ? (int) $args['qualidade'] : 0;

		if ( $qualidade <= 0 ) {
			// Automático: foto 82; PNG sem perda (texto).
			if ( 'image/png' === $mime ) {
				$sem_perda = true;
			}

			$qualidade = 82;
		} elseif ( 'image/png' === $mime ) {
			// PNG com perda abaixo de 90 borra letra fina: o piso é 90.
			$qualidade = max( 90, min( 100, $qualidade ) );
		}

		$qualidade  = max( 1, min( 100, $qualidade ) );
		$convertido = false;
		$motivo     = '';
		$final      = $caminho;
		$final_mime = $mime;

		if ( $quer_webp && in_array( $mime, array( 'image/png', 'image/jpeg' ), true ) ) {
			// O nome real pode ter ganho sufixo (-1, -2) dentro de wp_upload_bits:
			// o WebP precisa seguir o arquivo que existe, não o nome pedido.
			$destino = trailingslashit( dirname( $caminho ) ) . pathinfo( $caminho, PATHINFO_FILENAME ) . '.webp';

			if ( file_exists( $destino ) ) {
				$motivo = 'Já existia um WebP com esse nome.';
			} else {
				$ok = self::gravar_webp( $caminho, $destino, $qualidade, $sem_perda );

				if ( is_wp_error( $ok ) ) {
					$motivo = $ok->get_error_message();
				} elseif ( ! file_exists( $destino ) || filesize( $destino ) <= 0 ) {
					$motivo = 'O WebP saiu vazio.';
				} else {
					$convertido = true;
					$final      = $destino;
					$final_mime = 'image/webp';
				}
			}
		}

		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $final_mime,
				'post_title'     => isset( $args['titulo'] ) && '' !== (string) $args['titulo']
					? sanitize_text_field( (string) $args['titulo'] )
					: sanitize_text_field( (string) $base ),
				'post_content'   => isset( $args['descricao'] ) ? wp_kses_post( (string) $args['descricao'] ) : '',
				'post_excerpt'   => isset( $args['legenda'] ) ? sanitize_text_field( (string) $args['legenda'] ) : '',
				'post_status'    => 'inherit',
				'post_name'      => sanitize_title( (string) $base ),
			),
			$final,
			isset( $args['parent'] ) ? (int) $args['parent'] : 0,
			true
		);

		if ( is_wp_error( $id ) || ! $id ) {
			@unlink( $final ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			return new WP_Error( 'sv_media_insert', 'Falha ao registrar o anexo.' );
		}

		// Miniaturas/dimensões são enfeite: se o WordPress não tiver a função
		// (ou ela falhar), o anexo continua válido e a imagem abre pela URL.
		$imagem_php = ABSPATH . 'wp-admin/includes/image.php';

		if ( is_file( $imagem_php ) ) {
			require_once $imagem_php;
		}

		if ( function_exists( 'wp_generate_attachment_metadata' ) ) {
			try {
				$meta = wp_generate_attachment_metadata( $id, $final );

				if ( is_array( $meta ) && $meta ) {
					wp_update_attachment_metadata( $id, $meta );
				}
			} catch ( \Throwable $e ) {
				// Sem metadados, mas com o anexo: seguir.
			}
		}

		if ( ! empty( $args['alt'] ) ) {
			update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $args['alt'] ) );
		}

		// Convertido: o PNG/JPEG intermediário não serve para mais nada e
		// ficaria ocupando a biblioteca sem ninguém apontar para ele.
		if ( $convertido && $caminho !== $final && file_exists( $caminho ) ) {
			@unlink( $caminho ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$tam = @getimagesize( $final ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return array(
			'id'           => (int) $id,
			'url'          => (string) wp_get_attachment_url( $id ),
			'arquivo'      => (string) $final,
			'mime'         => $final_mime,
			'bytes'        => file_exists( $final ) ? (int) filesize( $final ) : 0,
			'bytes_origem' => strlen( $bytes ),
			'largura'      => $tam ? (int) $tam[0] : 0,
			'altura'       => $tam ? (int) $tam[1] : 0,
			'converted'    => $convertido,
			'qualidade'    => $convertido ? $qualidade : null,
			'sem_perda'    => $convertido ? (bool) $sem_perda : null,
			'motivo'       => $motivo,
			'tipo_declarado' => $declarado,
		);
	}

	/**
	 * Converte um anexo PNG para WebP.
	 *
	 * Gera um anexo NOVO em WebP (o WordPress não troca o arquivo de um anexo)
	 * e devolve o mapa de URL, para quem chama substituir as referências e
	 * apagar o PNG antigo.
	 *
	 * @param int   $id      ID do anexo original.
	 * @param int   $qualidade 0-100 (WebP com perda).
	 * @param bool  $sem_perda Usa WebP sem perda (maior, mas idêntico).
	 * @return array|WP_Error
	 */
	public static function converter_webp( $id, $qualidade = 82, $sem_perda = false ) {
		$id   = (int) $id;
		$post = get_post( $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'sv_media_404', 'Anexo não encontrado.', array( 'status' => 404 ) );
		}

		$origem = (string) get_attached_file( $id );

		if ( ! $origem || ! file_exists( $origem ) ) {
			return new WP_Error( 'sv_media_file', 'O arquivo do anexo não está no disco.' );
		}

		$mime = (string) $post->post_mime_type;

		if ( 'image/webp' === $mime ) {
			return new WP_Error( 'sv_media_webp', 'Este anexo já é WebP.' );
		}

		if ( ! in_array( $mime, array( 'image/png', 'image/jpeg' ), true ) ) {
			return new WP_Error( 'sv_media_tipo', 'Só converto PNG e JPEG.' );
		}

		$uploads = wp_get_upload_dir();
		$base    = pathinfo( $origem, PATHINFO_FILENAME );
		$destino = trailingslashit( dirname( $origem ) ) . $base . '.webp';

		if ( file_exists( $destino ) ) {
			return new WP_Error( 'sv_media_existe', 'Já existe um WebP com esse nome.' );
		}

		$ok = self::gravar_webp( $origem, $destino, (int) $qualidade, (bool) $sem_perda );

		if ( is_wp_error( $ok ) ) {
			return $ok;
		}

		// Cria o anexo WebP reaproveitando título e campos do original.
		$novo_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/webp',
				'post_title'     => $post->post_title,
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_status'    => 'inherit',
				'post_name'      => sanitize_title( $base ),
			),
			$destino,
			(int) $post->post_parent,
			true
		);

		if ( is_wp_error( $novo_id ) || ! $novo_id ) {
			@unlink( $destino ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			return new WP_Error( 'sv_media_insert', 'Falha ao registrar o anexo WebP.' );
		}

		$imagem_php = ABSPATH . 'wp-admin/includes/image.php';

		if ( is_file( $imagem_php ) ) {
			require_once $imagem_php;
		}

		if ( function_exists( 'wp_generate_attachment_metadata' ) ) {
			$meta = wp_generate_attachment_metadata( $novo_id, $destino );

			if ( is_array( $meta ) && $meta ) {
				wp_update_attachment_metadata( $novo_id, $meta );
			}
		}

		$alt = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );

		if ( '' !== $alt ) {
			update_post_meta( $novo_id, '_wp_attachment_image_alt', $alt );
		}

		$antes = $origem && file_exists( $origem ) ? (int) filesize( $origem ) : 0;
		$depois = file_exists( $destino ) ? (int) filesize( $destino ) : 0;

		return array(
			'original'     => $id,
			'novo'         => (int) $novo_id,
			'url_antes'    => (string) wp_get_attachment_url( $id ),
			'url_depois'   => (string) wp_get_attachment_url( $novo_id ),
			'bytes_antes'  => $antes,
			'bytes_depois' => $depois,
			'economia'     => $antes > 0 ? round( 100 * ( $antes - $depois ) / $antes, 1 ) : 0,
		);
	}

	/**
	 * Grava o WebP no disco.
	 *
	 * @param string $origem    Arquivo de entrada.
	 * @param string $destino   Arquivo de saída.
	 * @param int    $qualidade Qualidade.
	 * @param bool   $sem_perda Sem perda.
	 * @return true|WP_Error
	 */
	private static function gravar_webp( $origem, $destino, $qualidade, $sem_perda ) {
		if ( class_exists( 'Imagick' ) ) {
			try {
				$img = new Imagick( $origem );

				// PNG com transparência precisa manter o alfa.
				$img->setImageFormat( 'webp' );
				$img->setImageCompressionQuality( $sem_perda ? 100 : max( 0, min( 100, $qualidade ) ) );

				if ( $sem_perda && method_exists( $img, 'setOption' ) ) {
					$img->setOption( 'webp:lossless', 'true' );
				}

				$img->writeImage( $destino );
				$img->clear();

				if ( file_exists( $destino ) && filesize( $destino ) > 0 ) {
					return true;
				}
			} catch ( Exception $e ) {
				// Cai para o GD.
			}
		}

		if ( function_exists( 'imagewebp' ) ) {
			$info = @getimagesize( $origem ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( ! $info ) {
				return new WP_Error( 'sv_media_ler', 'Não foi possível ler a imagem.' );
			}

			$img = 'image/png' === $info['mime']
				? @imagecreatefrompng( $origem ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				: @imagecreatefromjpeg( $origem ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( ! $img ) {
				return new WP_Error( 'sv_media_ler', 'Não foi possível abrir a imagem.' );
			}

			// Preserva a transparência do PNG.
			imagepalettetotruecolor( $img );
			imagealphablending( $img, false );
			imagesavealpha( $img, true );

			$ok = imagewebp( $img, $destino, $sem_perda ? 100 : max( 0, min( 100, $qualidade ) ) );
			imagedestroy( $img );

			if ( $ok && file_exists( $destino ) && filesize( $destino ) > 0 ) {
				return true;
			}
		}

		return new WP_Error( 'sv_media_webp', 'O servidor não conseguiu gerar WebP.' );
	}

	/**
	 * Troca as referências de uma URL por outra em posts, páginas e Elementor.
	 *
	 * @param string $de    URL antiga.
	 * @param string $para  URL nova.
	 * @param bool   $seco  Só contaria o que mudaria.
	 * @return array
	 */
	public static function substituir( $de, $para, $seco = false, $de_id = 0, $para_id = 0 ) {
		global $wpdb;

		$de   = (string) $de;
		$para = (string) $para;
		$de_id   = (int) $de_id;
		$para_id = (int) $para_id;

		if ( '' === $de || '' === $para || $de === $para ) {
			return array( 'erro' => 'URLs vazias ou iguais.' );
		}

		// O Elementor grava JSON: a barra aparece escapada como \/.
		$variantes = array(
			$de => $para,
			str_replace( '/', '\\/', $de ) => str_replace( '/', '\\/', $para ),
		);

		$mudados = array();

		foreach ( $variantes as $a => $b ) {
			// --- conteúdo de posts e páginas ---
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT ID FROM {$wpdb->posts}
					 WHERE post_status NOT IN ('trash','auto-draft')
					 AND post_type NOT IN ('attachment','revision','nav_menu_item')
					 AND post_content LIKE %s",
					'%' . $wpdb->esc_like( $a ) . '%'
				)
			);

			foreach ( $ids as $pid ) {
				$mudados[ (int) $pid ] = true;

				if ( $seco ) {
					continue;
				}

				$c = get_post_field( 'post_content', $pid, 'raw' );
				$n = str_replace( $a, $b, (string) $c );

				if ( $n !== $c ) {
					wp_update_post(
						array(
							'ID'           => (int) $pid,
							'post_content' => $n,
						)
					);
				}

				if ( $de_id && $para_id ) {
					self::trocar_id_no_post( (int) $pid, $de_id, $para_id, '/wp-content\/uploads/' );
				}
			}

			// --- dados do Elementor ---
			$meta_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
					 WHERE meta_key IN ('_elementor_data','_elementor_page_settings')
					 AND meta_value LIKE %s",
					'%' . $wpdb->esc_like( $a ) . '%'
				)
			);

			foreach ( $meta_ids as $pid ) {
				$mudados[ (int) $pid ] = true;

				if ( $seco ) {
					continue;
				}

				foreach ( array( '_elementor_data', '_elementor_page_settings' ) as $chave ) {
					$raw = get_post_meta( (int) $pid, $chave, true );

					if ( ! is_string( $raw ) || '' === $raw ) {
						continue;
					}

					$novo_raw = str_replace( $a, $b, $raw );

					// A imagem no Elementor é {"id":123,"url":"..."}: trocar só
					// a URL deixaria o ID antigo, e o editor continuaria
					// gerando os tamanhos a partir do arquivo antigo.
					if ( $de_id && $para_id ) {
						$novo_raw = str_replace(
							array( '"id":' . $de_id . ',', '"id":"' . $de_id . '",' ),
							array( '"id":' . $para_id . ',', '"id":"' . $para_id . '",' ),
							$novo_raw
						);
					}

					if ( $novo_raw !== $raw ) {
						update_post_meta( (int) $pid, $chave, wp_slash( $novo_raw ) );
					}
				}

				delete_post_meta( (int) $pid, '_elementor_css' );
			}
		}

		// --- imagem destacada: guarda o ID, não a URL ---
		if ( $de_id && $para_id ) {
			$dest = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta}
					 WHERE meta_key='_thumbnail_id' AND meta_value=%d",
					$de_id
				)
			);

			foreach ( $dest as $pid ) {
				$mudados[ (int) $pid ] = true;

				if ( ! $seco ) {
					update_post_meta( (int) $pid, '_thumbnail_id', $para_id );
				}
			}

			// O elemento <img> em bloco do WordPress também usa a classe
			// wp-image-<id>: sem isso o CSS de tamanho da imagem se perde.
			if ( ! $seco ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->posts} SET post_content = REPLACE( post_content, %s, %s )
						 WHERE post_content LIKE %s",
						'wp-image-' . $de_id,
						'wp-image-' . $para_id,
						'%wp-image-' . $de_id . '%'
					)
				);
			}
		}

		return array(
			'de'       => $de,
			'para'     => $para,
			'id_de'    => $de_id,
			'id_para'  => $para_id,
			'seco'     => (bool) $seco,
			'afetados' => array_map( 'intval', array_keys( $mudados ) ),
		);
	}

	/**
	 * Troca a classe wp-image-<id> no conteúdo de um post.
	 *
	 * @param int    $pid   ID do post.
	 * @param int    $de    ID antigo.
	 * @param int    $para  ID novo.
	 * @param string $ignorado Não usado (mantido por compatibilidade).
	 * @return void
	 */
	private static function trocar_id_no_post( $pid, $de, $para, $ignorado = '' ) {
		$c = get_post_field( 'post_content', $pid, 'raw' );
		$n = str_replace( 'wp-image-' . $de, 'wp-image-' . $para, (string) $c );

		if ( $n !== $c ) {
			wp_update_post(
				array(
					'ID'           => (int) $pid,
					'post_content' => $n,
				)
			);
		}
	}

	/**
	 * Apaga um anexo (só imagem) e os arquivos dele.
	 *
	 * Recusa apagar o que ainda está em uso, a menos que force.
	 *
	 * @param int  $id    ID.
	 * @param bool $force Apaga mesmo em uso.
	 * @return array|WP_Error
	 */
	public static function apagar( $id, $force = false ) {
		$id   = (int) $id;
		$post = get_post( $id );

		if ( ! $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'sv_media_404', 'Anexo não encontrado.', array( 'status' => 404 ) );
		}

		if ( 0 !== strpos( (string) $post->post_mime_type, 'image/' ) ) {
			return new WP_Error( 'sv_media_tipo', 'Só apago imagem.' );
		}

		$usos = self::usos( $id, basename( (string) get_attached_file( $id ) ) );

		if ( $usos && ! $force ) {
			return new WP_Error(
				'sv_media_em_uso',
				'O anexo ainda é usado em ' . count( $usos ) . ' lugar(es). Troque as referências antes, ou use force.',
				array( 'status' => 409, 'usos' => $usos )
			);
		}

		$arquivo = (string) get_attached_file( $id );
		$r       = wp_delete_attachment( $id, true );

		if ( ! $r ) {
			return new WP_Error( 'sv_media_delete', 'Falha ao apagar o anexo.' );
		}

		return array( 'apagado' => $id, 'arquivo' => basename( $arquivo ) );
	}
}
