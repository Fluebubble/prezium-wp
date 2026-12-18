<?php
/**
 * Import einer Produktauswahl aus dem Schwesterkatalog (Admin: Produkte → Sergo-Import).
 * Läuft in Paketen, lädt Bilder serverseitig, legt Produkte mit Kennzeichnung SERGO an (Upsert nach Artikelnummer).
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PREZIUM_SERGO_BASE  = 'https://sergo.com.ua';
const PREZIUM_SERGO_BATCH = 6;

add_action( 'admin_menu', function () {
	add_submenu_page( 'edit.php?post_type=prezium_product', __( 'Sergo-Import', 'prezium' ), __( 'Sergo-Import', 'prezium' ), 'manage_options', 'prezium-sergo', 'prezium_render_sergo_page' );
} );

/** Liste für den Lauf: "all" = komplett gescannter Katalog, sonst die feste Auswahl. */
function prezium_sergo_run_list( $mode ) {
	if ( 'all' === $mode ) {
		$l = get_option( 'prezium_sergo_all', array() );
		return is_array( $l ) ? $l : array();
	}
	require_once get_template_directory() . '/inc/sergo-data.php';
	return prezium_sergo_list();
}

/** Bereich aus Kategorienamen/Slugs ableiten (Schlüsselwörter, ru/uk/en). */
function prezium_sergo_guess_bereich( $hay ) {
	$hay = function_exists( 'mb_strtolower' ) ? mb_strtolower( $hay, 'UTF-8' ) : strtolower( $hay );
	$map = array(
		'Türen'           => array( 'dver', 'двер', 'door', 'porta', 'drzwi' ),
		'Parkett'         => array( 'parket', 'паркет', 'parquet', 'laminat', 'ламинат', 'engineered', 'floor', 'напольн' ),
		'Fenster'         => array( 'okna', 'okno', 'окн', 'окна', 'window', 'fenster' ),
		'Terrassendielen' => array( 'terras', 'террас', 'decking', 'deck' ),
		'Licht'           => array( 'ljustr', 'люстр', 'svetil', 'светильн', 'torsher', 'торшер', 'lamp', 'ламп', 'light', 'свет', 'osveshch', 'освещ' ),
		'Möbel'           => array( 'mebel', 'мебел', 'kreslo', 'кресл', 'divan', 'диван', 'krovat', 'кроват', 'stul', 'стул', 'stol', 'стол', 'komod', 'комод', 'konsol', 'консол', 'shkaf', 'шкаф', 'furniture' ),
	);
	foreach ( $map as $bereich => $words ) {
		foreach ( $words as $w ) {
			if ( false !== strpos( $hay, $w ) ) {
				return $bereich;
			}
		}
	}
	return 'Sonstiges';
}

/** HTTP-Abruf mit Statusinfo fürs Scan-Protokoll. */
function prezium_sergo_fetch( $url, &$log ) {
	$r = wp_remote_get( $url, array( 'timeout' => 25 ) );
	if ( is_wp_error( $r ) ) {
		$log[] = $url . ' → ' . $r->get_error_message();
		return null;
	}
	$code = wp_remote_retrieve_response_code( $r );
	$body = wp_remote_retrieve_body( $r );
	$log[] = $url . ' → HTTP ' . $code . ' · ' . strlen( $body ) . ' B · ' . substr( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $body ) ), 0, 120 );
	return 200 === $code ? json_decode( $body, true ) : null;
}

/** Gesamten Sergo-Katalog über die REST-API einlesen: slug => Bereich. Protokoll in Option prezium_sergo_scanlog. */
function prezium_sergo_scan() {
	$log  = array();
	$cats = array();
	for ( $pg = 1; $pg <= 5; $pg++ ) {
		$j = prezium_sergo_fetch( PREZIUM_SERGO_BASE . '/wp-json/wp/v2/product_cat?per_page=100&page=' . $pg, $log );
		if ( empty( $j ) || ! is_array( $j ) || isset( $j['code'] ) ) {
			break;
		}
		foreach ( $j as $c ) {
			$cats[ (int) ( $c['id'] ?? 0 ) ] = ( $c['name'] ?? '' ) . ' ' . ( $c['slug'] ?? '' );
		}
	}
	$list = array();
	foreach ( array( 50, 20 ) as $per ) {
		for ( $pg = 1; $pg <= 80; $pg++ ) {
			$j = prezium_sergo_fetch( PREZIUM_SERGO_BASE . '/wp-json/wp/v2/product?per_page=' . $per . '&page=' . $pg, $log );
			if ( empty( $j ) || ! is_array( $j ) || isset( $j['code'] ) ) {
				break;
			}
			foreach ( $j as $it ) {
				$hay = ( $it['slug'] ?? '' ) . ' ' . wp_strip_all_tags( $it['title']['rendered'] ?? '' );
				foreach ( (array) ( $it['product_cat'] ?? array() ) as $cid ) {
					$hay .= ' ' . ( $cats[ (int) $cid ] ?? '' );
				}
				if ( ! empty( $it['slug'] ) ) {
					$list[ $it['slug'] ] = prezium_sergo_guess_bereich( $hay );
				}
			}
			if ( count( $j ) < $per ) {
				break;
			}
		}
		if ( $list ) {
			break;
		}
	}
	update_option( 'prezium_sergo_scanlog', array_slice( $log, 0, 12 ), false );
	update_option( 'prezium_sergo_all', $list, false );
	return $list;
}

function prezium_render_sergo_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$mode    = ( isset( $_GET['mode'] ) && 'all' === $_GET['mode'] ) ? 'all' : 'sel'; // phpcs:ignore WordPress.Security.NonceVerification
	$list    = prezium_sergo_run_list( $mode );
	$total   = count( $list );
	$offset  = isset( $_GET['offset'] ) ? absint( $_GET['offset'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
	$running = isset( $_GET['run'] ); // phpcs:ignore WordPress.Security.NonceVerification
	echo '<div class="wrap"><h1>' . esc_html__( 'Sergo-Import', 'prezium' ) . '</h1>';
	if ( ! $running ) {
		echo '<p>' . esc_html( sprintf( __( 'Feste Auswahl: %d Produkte (Türen, Parkett, Terrassendielen, Möbel, Licht).', 'prezium' ), count( prezium_sergo_run_list( 'sel' ) ) ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:12px">';
		echo '<input type="hidden" name="action" value="prezium_sergo_import"><input type="hidden" name="offset" value="0"><input type="hidden" name="mode" value="sel">';
		wp_nonce_field( 'prezium_sergo_import' );
		submit_button( __( 'Auswahl importieren', 'prezium' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block">';
		echo '<input type="hidden" name="action" value="prezium_sergo_scan">';
		wp_nonce_field( 'prezium_sergo_scan' );
		submit_button( __( 'Gesamten Katalog scannen', 'prezium' ), 'primary', 'submit', false );
		echo '</form>';
		$slog = get_option( 'prezium_sergo_scanlog', array() );
		if ( $slog ) {
			echo '<h3>' . esc_html__( 'Scan-Protokoll', 'prezium' ) . '</h3><pre style="white-space:pre-wrap;max-width:900px">' . esc_html( implode( "\n", $slog ) ) . '</pre>';
		}
		$known = get_option( 'prezium_sergo_all', array() );
		if ( $known ) {
			$by = array_count_values( $known );
			arsort( $by );
			echo '<h2>' . esc_html( sprintf( __( 'Gescannt: %d Produkte', 'prezium' ), count( $known ) ) ) . '</h2><ul>';
			foreach ( $by as $b => $n ) {
				echo '<li>' . esc_html( $b . ': ' . $n ) . '</li>';
			}
			echo '</ul>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="prezium_sergo_import"><input type="hidden" name="offset" value="0"><input type="hidden" name="mode" value="all">';
			wp_nonce_field( 'prezium_sergo_import' );
			submit_button( __( 'Alle importieren', 'prezium' ) );
			echo '</form>';
			echo '<p>' . esc_html__( 'Mehrfaches Ausführen erzeugt keine Dubletten (Abgleich nach Artikelnummer). Seite während des Imports geöffnet lassen.', 'prezium' ) . '</p>';
		}
	} elseif ( $offset < $total ) {
		echo '<p><strong>' . esc_html( sprintf( __( 'Fortschritt: %1$d von %2$d …', 'prezium' ), min( $offset, $total ), $total ) ) . '</strong></p>';
		$st = get_option( 'prezium_sergo_stats', array( 'ok' => 0, 'fail' => 0 ) );
		echo '<p>' . esc_html( sprintf( 'OK: %d · Fehler: %d', (int) $st['ok'], (int) $st['fail'] ) ) . '</p>';
		echo '<form id="prez-sergo" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="prezium_sergo_import"><input type="hidden" name="offset" value="' . esc_attr( $offset ) . '"><input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">';
		wp_nonce_field( 'prezium_sergo_import' );
		submit_button( __( 'Weiter', 'prezium' ) );
		echo '</form><script>HTMLFormElement.prototype.submit.call(document.getElementById("prez-sergo"));</script>';
	} else {
		$st = get_option( 'prezium_sergo_stats', array( 'ok' => 0, 'fail' => 0 ) );
		echo '<div class="notice notice-success"><p>' . esc_html( sprintf( 'Import abgeschlossen. OK: %d · Fehler: %d', (int) $st['ok'], (int) $st['fail'] ) ) . '</p></div>';
	}
	echo '</div>';
}

add_action( 'admin_post_prezium_sergo_scan', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'prezium' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'prezium_sergo_scan' );
	@set_time_limit( 280 ); // phpcs:ignore
	prezium_sergo_scan();
	wp_safe_redirect( admin_url( 'edit.php?post_type=prezium_product&page=prezium-sergo' ) );
	exit;
} );

add_action( 'admin_post_prezium_sergo_import', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'prezium' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'prezium_sergo_import' );
	@set_time_limit( 280 ); // phpcs:ignore
	$mode   = ( isset( $_POST['mode'] ) && 'all' === $_POST['mode'] ) ? 'all' : 'sel';
	$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
	$slice  = array_slice( prezium_sergo_run_list( $mode ), $offset, PREZIUM_SERGO_BATCH, true );
	$stats = ( 0 === $offset ) ? array( 'ok' => 0, 'fail' => 0 ) : get_option( 'prezium_sergo_stats', array( 'ok' => 0, 'fail' => 0 ) );
	foreach ( $slice as $slug => $bereich ) {
		if ( prezium_sergo_import_one( $slug, $bereich ) ) {
			$stats['ok']++;
		} else {
			$stats['fail']++;
		}
	}
	update_option( 'prezium_sergo_stats', $stats, false );
	wp_safe_redirect( admin_url( 'edit.php?post_type=prezium_product&page=prezium-sergo&run=1&mode=' . $mode . '&offset=' . ( $offset + PREZIUM_SERGO_BATCH ) ) );
	exit;
} );

function prezium_sergo_get( $url ) {
	$r = wp_remote_get( $url, array( 'timeout' => 25 ) );
	return ( ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r ) ) ? wp_remote_retrieve_body( $r ) : '';
}

function prezium_sergo_import_one( $slug, $bereich ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$json = prezium_sergo_get( PREZIUM_SERGO_BASE . '/wp-json/wp/v2/product?slug=' . rawurlencode( $slug ) . '&_fields=title,link,featured_media' );
	$item = $json ? json_decode( $json, true ) : null;
	if ( empty( $item[0] ) ) {
		return 0;
	}
	$item  = $item[0];
	$title = html_entity_decode( wp_strip_all_tags( $item['title']['rendered'] ), ENT_QUOTES, 'UTF-8' );

	$types = prezium_sergo_types();
	$tkey  = '';
	foreach ( array_keys( $types ) as $k ) {
		if ( 0 === strpos( $title, $k ) ) {
			$tkey = $k;
			break;
		}
	}
	$name = trim( $tkey ? substr( $title, strlen( $tkey ) ) : $title );
	$name = preg_replace( '/^(?:[\p{Cyrillic}]+\s+)+/u', '', $name );

	// Seite: Marke und Eigenschaften.
	$brand = '';
	$attrs = array();
	$html  = prezium_sergo_get( $item['link'] );
	if ( $html ) {
		if ( preg_match( '/Brands:\s*(.+?)\s+Brand\b/us', wp_strip_all_tags( $html ), $m ) ) {
			$brand = trim( preg_replace( '/\s*Опис.*/u', '', $m[1] ) );
		}
		if ( preg_match_all( '/attributes-item__label">\s*([^<]+?)\s*<\/th>.*?attributes-item__value">\s*(?:<p>)?\s*(.*?)\s*(?:<\/p>)?\s*<\/td>/us', $html, $mm, PREG_SET_ORDER ) ) {
			foreach ( $mm as $x ) {
				$attrs[ trim( $x[1] ) ] = trim( wp_strip_all_tags( $x[2] ) );
			}
		}
	}
	if ( '' === $brand ) {
		$parts = explode( ' ', $name );
		$brand = $parts[0];
	}
	$countries = prezium_sergo_countries();
	$country   = $countries[ $attrs['Страна изготовления'] ?? '' ] ?? '';
	$coll      = $attrs['Коллекция'] ?? '';
	$material  = $attrs['Материал'] ?? '';
	$finish    = $attrs['Цвет'] ?? '';

	$tde   = $tkey ? $types[ $tkey ][0] : 'Produkt';
	$lead  = $tkey ? $types[ $tkey ][1] : 'Ein ausgewähltes Designobjekt.';
	$text  = $lead;
	if ( $country ) {
		$text .= ' ' . sprintf( 'Hergestellt in %s von %s.', $country, $brand );
	}
	$text .= "\n\nTechnische Daten, Varianten und Preise senden wir Ihnen gern auf Anfrage.\n\nDies ist ein Demo-Text.";
	$excerpt = trim( $tde . ' von ' . $brand . ( $country ? ' · ' . $country : '' ) );

	$sku      = 'SG-' . strtoupper( substr( md5( $slug ), 0, 6 ) );
	$existing = get_posts( array( 'post_type' => 'prezium_product', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => '_prez_sku', 'meta_value' => $sku ) ); // phpcs:ignore
	$args     = array( 'post_type' => 'prezium_product', 'post_status' => 'publish', 'post_title' => $name, 'post_content' => $text, 'post_excerpt' => $excerpt );
	if ( $existing ) {
		$args['ID'] = $existing[0];
		$id         = wp_update_post( $args );
	} else {
		$id = wp_insert_post( $args );
	}
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	if ( ! term_exists( $bereich, 'prezium_bereich' ) ) {
		wp_insert_term( $bereich, 'prezium_bereich' );
	}
	wp_set_object_terms( $id, $bereich, 'prezium_bereich' );
	wp_set_object_terms( $id, $brand, 'prezium_marke' );
	update_post_meta( $id, '_prez_sku', $sku );
	update_post_meta( $id, '_prez_material', $material );
	update_post_meta( $id, '_prez_finish', $finish ? $finish : $coll );
	update_post_meta( $id, '_prez_label', 'SERGO' );
	delete_post_meta( $id, '_prez_is_test' );

	if ( ! has_post_thumbnail( $id ) && ! empty( $item['featured_media'] ) ) {
		$media = json_decode( prezium_sergo_get( PREZIUM_SERGO_BASE . '/wp-json/wp/v2/media/' . (int) $item['featured_media'] . '?_fields=source_url' ), true );
		if ( ! empty( $media['source_url'] ) ) {
			$att = media_sideload_image( esc_url_raw( $media['source_url'] ), $id, $name, 'id' );
			if ( ! is_wp_error( $att ) ) {
				set_post_thumbnail( $id, $att );
			}
		}
	}
	return $id;
}

/**
 * Einmaliger Auto-Lauf nach dem Deployment: scannt den Katalog und importiert ihn
 * in Paketen über WP-Cron (kein Admin-Login nötig). Steuerung über Option 'prezium_sergo_auto_v1'.
 * Zurücksetzen: Option löschen. Stoppen: Option auf 'done' setzen.
 */
const PREZIUM_SERGO_AUTO = 'prezium_sergo_auto_v1';

add_action( 'init', function () {
	if ( get_option( PREZIUM_SERGO_AUTO ) || defined( 'PREZIUM_NO_SERGO_AUTO' ) ) {
		return;
	}
	update_option( PREZIUM_SERGO_AUTO, array( 'step' => 'scan', 'offset' => 0, 'started' => time() ), false );
	wp_schedule_single_event( time() + 5, 'prezium_sergo_auto_tick' );
}, 20 );

add_action( 'prezium_sergo_auto_tick', function () {
	$st = get_option( PREZIUM_SERGO_AUTO );
	if ( ! is_array( $st ) ) {
		return;
	}
	if ( get_transient( 'prezium_sergo_auto_lock' ) ) {
		wp_schedule_single_event( time() + 30, 'prezium_sergo_auto_tick' );
		return;
	}
	set_transient( 'prezium_sergo_auto_lock', 1, 240 );
	@set_time_limit( 200 ); // phpcs:ignore
	if ( 'scan' === $st['step'] ) {
		$list = prezium_sergo_scan();
		$st['step']  = $list ? 'import' : 'done';
		$st['total'] = count( $list );
	} else {
		$list  = prezium_sergo_run_list( 'all' );
		$slice = array_slice( $list, (int) $st['offset'], PREZIUM_SERGO_BATCH, true );
		foreach ( $slice as $slug => $bereich ) {
			prezium_sergo_import_one( $slug, $bereich );
		}
		$st['offset'] += PREZIUM_SERGO_BATCH;
		if ( $st['offset'] >= count( $list ) ) {
			$st['step'] = 'done';
		}
	}
	update_option( PREZIUM_SERGO_AUTO, 'done' === $st['step'] ? array_merge( $st, array( 'finished' => time() ) ) : $st, false );
	delete_transient( 'prezium_sergo_auto_lock' );
	if ( 'done' !== $st['step'] ) {
		wp_schedule_single_event( time() + 3, 'prezium_sergo_auto_tick' );
	}
} );
