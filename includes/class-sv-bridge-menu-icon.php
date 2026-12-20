<?php
/**
 * Ícone do menu pai "Savitri": a logo, do tamanho dos outros ícones.
 *
 * O WordPress desenha o ícone do menu como `<img>`. Imagem não herda a cor do
 * item: num painel escuro a logo preta vira um bloco escuro, e sem controle de
 * tamanho ela aparece do tamanho do arquivo — grande demais ao lado dos
 * dashicons de 20px. Quem registra o menu pode ser qualquer um dos plugins
 * (o primeiro que carrega vence), então esta folha é impressa por TODOS eles:
 * o resultado é o mesmo, não importa quem registrou.
 *
 * Aqui a logo entra como MÁSCARA pintada com `currentColor`: acompanha a cor
 * do item (normal, hover e aberto) nos dois temas do painel e fica com 20px,
 * o mesmo tamanho dos ícones vizinhos.
 *
 * @package savitri-file-bridge
 */

defined( 'ABSPATH' ) || exit;

/**
 * Imprime a folha do ícone.
 *
 * @return void
 */
function sv_bridge_menu_icon_css() {
	// O Bridge não define constante de URL: monta com plugins_url().
	$url = plugins_url( 'assets/img/savitri.svg', SV_BRIDGE_FILE );
	$sel = '#adminmenu .wp-menu-image img[src$="savitri.svg"],'
		. '#adminmenu .wp-menu-image img[src$="savitri.png"]';

	printf(
		'<style id="sv-bridge-menu-icon">'
		// A imagem em si some; quem aparece é a máscara na caixa do ícone.
		. '%1$s{display:none!important;}'
		. '#adminmenu #toplevel_page_savitri .wp-menu-image,'
		. '#adminmenu #toplevel_page_savitri .wp-menu-image.svg{'
		. 'background-image:none!important;background-color:currentColor;'
		. '-webkit-mask:url("%2$s") no-repeat center/20px 20px;'
		. 'mask:url("%2$s") no-repeat center/20px 20px;}'
		. '#adminmenu #toplevel_page_savitri.current .wp-menu-image,'
		. '#adminmenu #toplevel_page_savitri.wp-has-current-submenu .wp-menu-image,'
		. '#adminmenu #toplevel_page_savitri:hover .wp-menu-image{background-color:#72aee6;}'
		. '@media screen and (max-width:782px){'
		. '#adminmenu #toplevel_page_savitri .wp-menu-image{-webkit-mask-size:32px 32px;mask-size:32px 32px;}}'
		. '</style>' . "\n",
		$sel,
		esc_url( $url )
	);
}
add_action( 'admin_head', 'sv_bridge_menu_icon_css', 999 );
