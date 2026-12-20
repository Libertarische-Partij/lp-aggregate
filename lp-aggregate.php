<?php
/**
 * Plugin Name:       LP Aggregate
 * Description:       Haalt automatisch nieuwe artikelen en evenementen op van bevriende sites (Libertair Perspectief, Koerbagh Instituut, Mises Nederland) en zet ze als doorverwijzing op stemlp.nl: titel, datum, samenvatting en afbeelding hier, de volledige tekst op de bronsite.
 * Version:           1.6.1
 * Update URI:        https://github.com/Libertarische-Partij/lp-aggregate
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Libertaire Partij
 * Text Domain:       lp-aggregate
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/github-updater.php'; // Updates via GitHub-releases.

const LP_AGG_VERSION = '1.6.1';
const LP_AGG_OPTION  = 'lp_aggregate_settings';
const LP_AGG_LOG     = 'lp_aggregate_log';
const LP_AGG_CRON    = 'lp_aggregate_run';

/* ------------------------------------------------------------------ */
/* Instellingen                                                        */
/* ------------------------------------------------------------------ */

function lp_agg_default_sources(): array {
	return array(
		'libertairperspectief' => array( 'naam' => 'Libertair Perspectief', 'url' => 'https://libertairperspectief.nl', 'soort' => 'Publicaties', 'artikelen' => 1, 'evenementen' => 0, 'kaart' => (int) attachment_url_to_postid( content_url( 'uploads/2026/12/libertair-perspectief-doorverwijzing-zonder-knop.png' ) ) ),
		'koerbagh'             => array( 'naam' => 'Koerbagh Instituut', 'url' => 'https://koerbagh-instituut.nl', 'soort' => 'Artikelen', 'artikelen' => 1, 'evenementen' => 1 ),
		'mises'                => array( 'naam' => 'Mises Nederland', 'url' => 'https://mises.nl', 'soort' => 'Artikelen', 'artikelen' => 1, 'evenementen' => 1 ),
	);
}

function lp_agg_settings(): array {
	$s = get_option( LP_AGG_OPTION, array() );
	return wp_parse_args(
		is_array( $s ) ? $s : array(),
		array(
			'bronnen' => lp_agg_default_sources(),
			'status'  => 'publish',  // publish of draft
			'vanaf'   => '',         // ISO-datum: alleen artikelen vanaf dit moment
		)
	);
}

register_activation_hook(
	__FILE__,
	static function (): void {
		$s = lp_agg_settings();
		if ( '' === $s['vanaf'] ) {
			$s['vanaf'] = gmdate( 'Y-m-d\TH:i:s', time() - 14 * DAY_IN_SECONDS ); // Bij de start: de laatste twee weken meenemen.
		}
		update_option( LP_AGG_OPTION, $s, false );
		if ( ! wp_next_scheduled( LP_AGG_CRON ) ) {
			wp_schedule_event( time() + 60, 'hourly', LP_AGG_CRON );
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( LP_AGG_CRON );
	}
);

add_action( LP_AGG_CRON, 'lp_agg_run' );

/* ------------------------------------------------------------------ */
/* Doorverwijzen: links in overzichten en het oude adres                */
/* ------------------------------------------------------------------ */

function lp_agg_external_url( int $post_id ): string {
	return (string) get_post_meta( $post_id, 'lp_extern_url', true );
}

add_filter(
	'post_type_link',
	static function ( string $link, $post ): string {
		if ( 'tribe_events' === $post->post_type ) {
			$url = lp_agg_external_url( $post->ID );
			return $url ? esc_url_raw( $url ) : $link;
		}
		return $link;
	},
	10,
	2
);

// Berichten: LP Core doet dit al; alleen als LP Core ontbreekt doet deze plugin het zelf.
add_action(
	'plugins_loaded',
	static function (): void {
		if ( function_exists( 'lp_core_archief_fetch' ) ) {
			return;
		}
		add_filter(
			'post_link',
			static function ( string $link, $post ): string {
				$url = lp_agg_external_url( $post->ID );
				return $url ? esc_url_raw( $url ) : $link;
			},
			10,
			2
		);
	}
);

add_action(
	'template_redirect',
	static function (): void {
		if ( is_singular( array( 'post', 'tribe_events' ) ) ) {
			$url = lp_agg_external_url( get_queried_object_id() );
			if ( $url ) {
				wp_redirect( esc_url_raw( $url ), 301 );
				exit;
			}
		}
	},
	9
);

/* ------------------------------------------------------------------ */
/* Ophalen                                                             */
/* ------------------------------------------------------------------ */

function lp_agg_get_json( string $url ) {
	$res = wp_remote_get( $url, array( 'timeout' => 30, 'headers' => array( 'Accept' => 'application/json' ), 'user-agent' => 'stemlp.nl LP Aggregate/' . LP_AGG_VERSION ) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	if ( 200 !== $code ) {
		return new WP_Error( 'lp_agg', 'Status ' . $code . ' voor ' . $url );
	}
	$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	return is_array( $json ) ? $json : new WP_Error( 'lp_agg', 'Geen geldige JSON van ' . $url );
}

/** Bestaand lokaal item voor dit bron-item (op bron-id of op doel-URL, zodat eerder handmatig gemaakte doorverwijzingen niet dubbel komen). */
function lp_agg_find( string $post_type, string $key, string $url ): int {
	global $wpdb;
	$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft','inherit') AND m.meta_key = 'lp_aggregate_key' AND m.meta_value = %s LIMIT 1", $post_type, $key ) );
	if ( $id ) {
		return $id;
	}
	$alt = untrailingslashit( $url );
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft','inherit') AND m.meta_key = 'lp_extern_url' AND m.meta_value IN (%s, %s) LIMIT 1", $post_type, $alt, trailingslashit( $alt ) ) );
}

function lp_agg_term( string $name, string $tax ): int {
	$t = term_exists( $name, $tax );
	if ( ! $t ) {
		$t = wp_insert_term( $name, $tax );
	}
	return is_wp_error( $t ) ? 0 : (int) ( is_array( $t ) ? $t['term_id'] : $t );
}

function lp_agg_sideload( string $img_url, int $post_id, string $alt ): int {
	if ( '' === $img_url ) {
		return 0;
	}
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$tmp = download_url( $img_url, 30 );
	if ( is_wp_error( $tmp ) ) {
		return 0;
	}
	$name = sanitize_file_name( basename( (string) wp_parse_url( $img_url, PHP_URL_PATH ) ) );
	$type = wp_check_filetype( $name );
	if ( empty( $type['type'] ) || ! str_starts_with( $type['type'], 'image/' ) || ! @getimagesize( $tmp ) ) {
		wp_delete_file( $tmp );
		return 0;
	}
	$id = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $post_id, $alt );
	if ( is_wp_error( $id ) ) {
		wp_delete_file( $tmp );
		return 0;
	}
	update_post_meta( $id, '_wp_attachment_image_alt', $alt );
	return (int) $id;
}

function lp_agg_excerpt( string $html, int $words = 40 ): string {
	$text = html_entity_decode( wp_strip_all_tags( strip_shortcodes( $html ) ), ENT_QUOTES, 'UTF-8' );
	$text = preg_replace( '/\s+/u', ' ', $text );
	$text = preg_replace( '/\s*(Lees verder|Read more|Continue reading).*$/iu', '', (string) $text );
	return wp_trim_words( trim( (string) $text ), $words, '…' );
}

/** Hoe de bron zijn artikelen noemt (meervoud), bijv. "Publicaties" bij Libertair Perspectief. */
function lp_agg_soort( array $src ): string {
	$soort = trim( (string) ( $src['soort'] ?? '' ) );
	if ( '' === $soort ) {
		$soort = str_contains( (string) ( $src['url'] ?? '' ), 'libertairperspectief.nl' ) ? 'Publicaties' : 'Artikelen';
	}
	return $soort;
}

/** Artikelen (of publicaties) van één bron. */
function lp_agg_articles( string $key, array $src, array $settings, array &$log ): void {
	$after = $settings['vanaf'] ? '&after=' . rawurlencode( $settings['vanaf'] ) : '';
	$data  = lp_agg_get_json( untrailingslashit( $src['url'] ) . '/wp-json/wp/v2/posts?per_page=20&orderby=date&order=desc&_embed=wp:featuredmedia' . $after );
	if ( is_wp_error( $data ) ) {
		$log[] = $src['naam'] . ' ' . strtolower( lp_agg_soort( $src ) ) . ': ' . $data->get_error_message();
		return;
	}
	$cat  = get_term_by( 'name', 'Nieuws van de Libertaire Partij', 'category' );
	$tags = array_filter( array( lp_agg_term( 'Doorverwijzing', 'post_tag' ), lp_agg_term( $src['naam'], 'post_tag' ) ) );
	$new  = 0;
	foreach ( $data as $item ) {
		$url = (string) ( $item['link'] ?? '' );
		if ( '' === $url || empty( $item['id'] ) ) {
			continue;
		}
		$akey = $key . ':post:' . (int) $item['id'];
		if ( lp_agg_find( 'post', $akey, $url ) ) {
			continue;
		}
		$title   = html_entity_decode( wp_strip_all_tags( (string) ( $item['title']['rendered'] ?? '' ) ), ENT_QUOTES, 'UTF-8' );
		$excerpt = lp_agg_excerpt( (string) ( $item['excerpt']['rendered'] ?? $item['content']['rendered'] ?? '' ) );
		$gmt     = ! empty( $item['date_gmt'] ) ? str_replace( 'T', ' ', (string) $item['date_gmt'] ) : gmdate( 'Y-m-d H:i:s' );
		$post_id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'draft' === $settings['status'] ? 'draft' : 'publish',
				'post_title'    => $title,
				'post_excerpt'  => $excerpt,
				'post_content'  => '',
				'post_date_gmt' => $gmt,
				'post_date'     => get_date_from_gmt( $gmt ),
				'post_category' => $cat ? array( $cat->term_id ) : array(),
				'comment_status' => 'closed',
				'ping_status'   => 'closed',
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			$log[] = $src['naam'] . ': ' . $post_id->get_error_message();
			continue;
		}
		wp_set_post_terms( $post_id, $tags, 'post_tag' );
		update_post_meta( $post_id, 'lp_extern_url', esc_url_raw( $url ) );
		update_post_meta( $post_id, 'lp_aggregate_key', $akey );
		update_post_meta( $post_id, 'lp_aggregate_bron', $src['naam'] );
		update_post_meta( $post_id, 'lp_aggregate_soort', lp_agg_soort( $src ) );
		$att = (int) ( $src['kaart'] ?? 0 );
		if ( ! $att || ! wp_attachment_is_image( $att ) ) {
			$img = (string) ( $item['_embedded']['wp:featuredmedia'][0]['media_details']['sizes']['large']['source_url'] ?? $item['_embedded']['wp:featuredmedia'][0]['source_url'] ?? '' );
			$att = lp_agg_sideload( $img, $post_id, $title );
		}
		if ( $att ) {
			set_post_thumbnail( $post_id, $att );
		}
		++$new;
	}
	$log[] = $src['naam'] . ': ' . $new . ' nieuwe ' . strtolower( lp_agg_soort( $src ) );
}

/** Evenementen van één bron (The Events Calendar). Komende evenementen worden bijgewerkt; vervallen ze bij de bron, dan gaan ze hier naar de prullenbak. */
function lp_agg_events( string $key, array $src, array $settings, array &$log ): void {
	if ( ! function_exists( 'tribe_create_event' ) ) {
		$log[] = $src['naam'] . ' evenementen: The Events Calendar is niet actief.';
		return;
	}
	$data = lp_agg_get_json( untrailingslashit( $src['url'] ) . '/wp-json/tribe/events/v1/events?per_page=50&start_date=' . rawurlencode( gmdate( 'Y-m-d' ) ) );
	if ( is_wp_error( $data ) ) {
		$log[] = $src['naam'] . ' evenementen: ' . $data->get_error_message();
		return;
	}
	if ( ! is_object_in_taxonomy( 'tribe_events', 'post_tag' ) ) {
		register_taxonomy_for_object_type( 'post_tag', 'tribe_events' );
	}
	$tags = array_filter( array( lp_agg_term( 'Doorverwijzing', 'post_tag' ), lp_agg_term( $src['naam'], 'post_tag' ) ) );
	$seen = array();
	$new  = 0;
	$upd  = 0;
	foreach ( (array) ( $data['events'] ?? array() ) as $ev ) {
		$url = (string) ( $ev['url'] ?? '' );
		if ( '' === $url || empty( $ev['id'] ) ) {
			continue;
		}
		$akey   = $key . ':event:' . (int) $ev['id'];
		$seen[] = $akey;
		$start  = strtotime( (string) $ev['start_date'] );
		$end    = strtotime( (string) ( $ev['end_date'] ?? $ev['start_date'] ) );
		$title  = html_entity_decode( wp_strip_all_tags( (string) $ev['title'] ), ENT_QUOTES, 'UTF-8' );
		$place  = trim( implode( ', ', array_filter( array( $ev['venue']['venue'] ?? '', $ev['venue']['city'] ?? '' ) ) ) );
		$desc   = lp_agg_excerpt( (string) ( ( $ev['excerpt'] ?? '' ) ?: ( $ev['description'] ?? '' ) ), 60 );
		$body   = '<p>' . esc_html( $desc ) . '</p><p>Een evenement van ' . esc_html( $src['naam'] ) . ( $place ? ' in ' . esc_html( $place ) : '' ) . '. Meer informatie en aanmelden: <a href="' . esc_url( $url ) . '">' . esc_html( wp_parse_url( $src['url'], PHP_URL_HOST ) ) . '</a>.</p>';
		$args   = array(
			'post_title'       => $title,
			'post_content'     => $body,
			'post_excerpt'     => $desc,
			'post_status'      => 'draft' === $settings['status'] ? 'draft' : 'publish',
			'EventAllDay'      => ! empty( $ev['all_day'] ) ? 'yes' : '',
			'EventStartDate'   => gmdate( 'Y-m-d', $start ),
			'EventStartHour'   => gmdate( 'H', $start ),
			'EventStartMinute' => gmdate( 'i', $start ),
			'EventEndDate'     => gmdate( 'Y-m-d', $end ),
			'EventEndHour'     => gmdate( 'H', $end ),
			'EventEndMinute'   => gmdate( 'i', $end ),
			'EventTimezone'    => (string) ( $ev['timezone'] ?? wp_timezone_string() ),
			'EventURL'         => esc_url_raw( $url ),
			'EventCost'        => (string) ( $ev['cost'] ?? '' ),
		);
		// Geen locatie overnemen: het evenement linkt door naar de bron, en zo ontstaan geen dubbele locaties.
		$id = lp_agg_find( 'tribe_events', $akey, $url );
		if ( $id ) {
			if ( $tags ) {
				wp_set_post_terms( $id, $tags, 'post_tag', true );
			}
			unset( $args['post_status'] ); // Status niet overschrijven als iemand hem handmatig heeft aangepast.
			tribe_update_event( $id, $args );
			++$upd;
		} else {
			$id = (int) tribe_create_event( $args );
			if ( ! $id ) {
				$log[] = $src['naam'] . ': evenement "' . $title . '" kon niet worden aangemaakt.';
				continue;
			}
			update_post_meta( $id, 'lp_aggregate_key', $akey );
			update_post_meta( $id, 'lp_aggregate_bron', $src['naam'] );
			if ( $tags ) {
				wp_set_post_terms( $id, $tags, 'post_tag', true );
			}
			$att = (int) ( $src['kaart'] ?? 0 );
			if ( ! $att || ! wp_attachment_is_image( $att ) ) {
				$att = lp_agg_sideload( (string) ( $ev['image']['url'] ?? '' ), $id, $title );
			}
			if ( $att ) {
				set_post_thumbnail( $id, $att );
			}
			++$new;
		}
		update_post_meta( $id, 'lp_extern_url', esc_url_raw( $url ) );
	}
	// Komende evenementen die bij de bron niet meer bestaan: naar de prullenbak.
	$mine = get_posts(
		array(
			'post_type'   => 'tribe_events',
			'post_status' => array( 'publish', 'draft' ),
			'numberposts' => 200,
			'fields'      => 'ids',
			'meta_query'  => array( array( 'key' => 'lp_aggregate_key', 'value' => $key . ':event:', 'compare' => 'LIKE' ) ),
		)
	);
	$gone = 0;
	foreach ( $mine as $id ) {
		$start = strtotime( (string) get_post_meta( $id, '_EventStartDate', true ) );
		if ( $start > time() && ! in_array( get_post_meta( $id, 'lp_aggregate_key', true ), $seen, true ) ) {
			wp_trash_post( $id );
			++$gone;
		}
	}
	$log[] = $src['naam'] . ': ' . $new . ' nieuwe en ' . $upd . ' bijgewerkte evenementen' . ( $gone ? ', ' . $gone . ' vervallen' : '' );
}

function lp_agg_run(): array {
	$settings = lp_agg_settings();
	$log      = array();
	foreach ( $settings['bronnen'] as $key => $src ) {
		if ( ! empty( $src['artikelen'] ) ) {
			lp_agg_articles( (string) $key, $src, $settings, $log );
		}
		if ( ! empty( $src['evenementen'] ) ) {
			lp_agg_events( (string) $key, $src, $settings, $log );
		}
	}
	update_option( LP_AGG_LOG, array( 'tijd' => current_time( 'mysql' ), 'regels' => $log ), false );
	return $log;
}

/* ------------------------------------------------------------------ */
/* Beheerpagina: Instellingen → LP Aggregate                            */
/* ------------------------------------------------------------------ */

add_action(
	'admin_menu',
	static function (): void {
		add_options_page( 'LP Aggregate', 'LP Aggregate', 'manage_options', 'lp-aggregate', 'lp_agg_admin_page' );
	}
);

add_action(
	'admin_post_lp_agg_save',
	static function (): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Geen toegang.' );
		}
		check_admin_referer( 'lp_agg_save' );
		$s      = lp_agg_settings();
		$in     = (array) ( $_POST['bron'] ?? array() );
		$bronnen = array();
		foreach ( $in as $key => $b ) {
			$key = sanitize_key( (string) $key );
			$url = esc_url_raw( trim( (string) ( $b['url'] ?? '' ) ) );
			if ( '' === $key || '' === $url ) {
				continue;
			}
			$bronnen[ $key ] = array(
				'naam'        => sanitize_text_field( (string) ( $b['naam'] ?? $key ) ),
				'url'         => untrailingslashit( $url ),
				'artikelen'   => empty( $b['artikelen'] ) ? 0 : 1,
				'evenementen' => empty( $b['evenementen'] ) ? 0 : 1,
				'kaart'       => absint( $b['kaart'] ?? 0 ),
				'soort'       => sanitize_text_field( (string) ( $b['soort'] ?? '' ) ) ?: 'Artikelen',
			);
		}
		$s['bronnen'] = $bronnen;
		$s['status']  = 'draft' === ( $_POST['status'] ?? '' ) ? 'draft' : 'publish';
		$vanaf        = sanitize_text_field( (string) ( $_POST['vanaf'] ?? '' ) );
		$s['vanaf']   = $vanaf && strtotime( $vanaf ) ? gmdate( 'Y-m-d\TH:i:s', strtotime( $vanaf ) ) : $s['vanaf'];
		update_option( LP_AGG_OPTION, $s, false );
		if ( ! empty( $_POST['nu'] ) ) {
			lp_agg_run();
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=lp-aggregate&opgeslagen=1' ) );
		exit;
	}
);

add_action(
	'admin_enqueue_scripts',
	static function ( string $hook ): void {
		if ( 'settings_page_lp-aggregate' === $hook ) {
			wp_enqueue_media();
		}
	}
);

function lp_agg_admin_page(): void {
	$s    = lp_agg_settings();
	$log  = get_option( LP_AGG_LOG, array() );
	$next = wp_next_scheduled( LP_AGG_CRON );
	echo '<div class="wrap"><h1>LP Aggregate</h1>';
	if ( isset( $_GET['opgeslagen'] ) ) {
		echo '<div class="notice notice-success"><p>Opgeslagen.</p></div>';
	}
	echo '<p>Nieuwe artikelen en evenementen van deze sites verschijnen automatisch op stemlp.nl als doorverwijzing: titel, datum, samenvatting en afbeelding staan hier, wie erop klikt leest verder op de bronsite. Artikelen en evenementen krijgen de tags <strong>Doorverwijzing</strong> en de naam van de bron. Elk uur wordt gekeken of er iets nieuws is.</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'lp_agg_save' );
	echo '<input type="hidden" name="action" value="lp_agg_save">';
	echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>Naam</th><th>Website</th><th>Heet bij de bron</th><th>Ophalen</th><th>Evenementen</th><th>Eigen kaart</th></tr></thead><tbody>';
	$rows = $s['bronnen'] + array( 'nieuw' => array( 'naam' => '', 'url' => '', 'soort' => '', 'artikelen' => 0, 'evenementen' => 0, 'kaart' => 0 ) );
	foreach ( $rows as $key => $b ) {
		$k = esc_attr( 'nieuw' === $key ? 'nieuw' . wp_rand( 100, 999 ) : $key );
		echo '<tr><td><input type="text" name="bron[' . $k . '][naam]" value="' . esc_attr( $b['naam'] ) . '" placeholder="Nieuwe bron"></td>';
		echo '<td><input type="url" class="regular-text" name="bron[' . $k . '][url]" value="' . esc_attr( $b['url'] ) . '" placeholder="https://…"></td>';
		echo '<td><input type="text" style="width:120px" name="bron[' . $k . '][soort]" value="' . esc_attr( $b['url'] ? lp_agg_soort( $b ) : '' ) . '" placeholder="Artikelen"></td>';
		echo '<td><input type="checkbox" name="bron[' . $k . '][artikelen]" value="1" ' . checked( ! empty( $b['artikelen'] ), true, false ) . '></td>';
		echo '<td><input type="checkbox" name="bron[' . $k . '][evenementen]" value="1" ' . checked( ! empty( $b['evenementen'] ), true, false ) . '></td>';
		$kaart = (int) ( $b['kaart'] ?? 0 );
		echo '<td class="lp-agg-kaart"><input type="hidden" name="bron[' . $k . '][kaart]" value="' . esc_attr( (string) $kaart ) . '">'
			. '<span class="lp-agg-kaart__img">' . ( $kaart ? wp_get_attachment_image( $kaart, array( 60, 60 ) ) : '' ) . '</span> '
			. '<button type="button" class="button lp-agg-kies">Kies</button> <button type="button" class="button-link lp-agg-wis"' . ( $kaart ? '' : ' hidden' ) . '>Wis</button></td></tr>';
	}
	echo '</tbody></table><p class="description">Leeg een website-veld om een bron te verwijderen. Evenementen werken alleen bij sites met The Events Calendar. <strong>Eigen kaart:</strong> deze afbeelding krijgen alle nieuwe items van die bron, zodat je in één oogopslag ziet waar ze vandaan komen. Zonder eigen kaart wordt de afbeelding van de bronsite gebruikt.</p>';
	echo "<style>.lp-agg-kaart img{width:60px;height:60px;object-fit:cover;vertical-align:middle}</style><script>jQuery(function($){\$(document).on('click','.lp-agg-kies',function(e){e.preventDefault();var td=\$(this).closest('td');var f=wp.media({title:'Kaart voor deze bron',library:{type:'image'},multiple:false});f.on('select',function(){var a=f.state().get('selection').first().toJSON();td.find('input').val(a.id);var u=(a.sizes&&a.sizes.thumbnail?a.sizes.thumbnail.url:a.url);td.find('.lp-agg-kaart__img').html('<img src=\"'+u+'\" alt=\"\">');td.find('.lp-agg-wis').prop('hidden',false);});f.open();});\$(document).on('click','.lp-agg-wis',function(e){e.preventDefault();var td=\$(this).closest('td');td.find('input').val('0');td.find('.lp-agg-kaart__img').empty();\$(this).prop('hidden',true);});});</script>";
	echo '<table class="form-table"><tr><th>Nieuwe items</th><td><label><input type="radio" name="status" value="publish" ' . checked( $s['status'], 'publish', false ) . '> direct publiceren</label><br><label><input type="radio" name="status" value="draft" ' . checked( $s['status'], 'draft', false ) . '> als concept (eerst zelf nakijken)</label></td></tr>';
	echo '<tr><th>Artikelen vanaf</th><td><input type="date" name="vanaf" value="' . esc_attr( substr( (string) $s['vanaf'], 0, 10 ) ) . '"><p class="description">Oudere artikelen worden niet opgehaald.</p></td></tr></table>';
	submit_button( 'Opslaan', 'primary', 'opslaan', false );
	echo ' ';
	submit_button( 'Opslaan en nu ophalen', 'secondary', 'nu', false );
	echo '</form>';
	echo '<h2>Laatste ronde</h2>';
	if ( ! empty( $log['tijd'] ) ) {
		echo '<p>' . esc_html( $log['tijd'] ) . '</p><ul style="list-style:disc;padding-left:20px">';
		foreach ( (array) $log['regels'] as $r ) {
			echo '<li>' . esc_html( $r ) . '</li>';
		}
		echo '</ul>';
	} else {
		echo '<p>Nog niet gedraaid.</p>';
	}
	echo '<p class="description">Volgende automatische ronde: ' . ( $next ? esc_html( wp_date( 'j F Y H:i', $next ) ) : 'niet ingepland' ) . '.</p></div>';
}

/* ------------------------------------------------------------------ */
/* Nieuwskaarten van doorverwijzingen: alleen de titel, als externe link */
/* ------------------------------------------------------------------ */

function lp_agg_block_post_id( $instance ): int {
	return isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : 0;
}

/* Geen samenvatting op de kaart van een doorverwijzing (ook niet bij de oude, handmatig gemaakte). */
add_filter(
	'render_block_core/post-excerpt',
	static function ( string $html, array $block, $instance ): string {
		$id = lp_agg_block_post_id( $instance );
		return $id && lp_agg_external_url( $id ) ? '' : $html;
	},
	10,
	3
);

/* Titel van een doorverwijzing: opent in een nieuw venster, met pijltje en tekst voor schermlezers. */
add_filter(
	'render_block_core/post-title',
	static function ( string $html, array $block, $instance ): string {
		$id = lp_agg_block_post_id( $instance );
		if ( ! $id || ! lp_agg_external_url( $id ) || str_contains( $html, 'lp-ext-icon' ) ) {
			return $html;
		}
		$host  = (string) wp_parse_url( lp_agg_external_url( $id ), PHP_URL_HOST );
		$soort = (string) get_post_meta( $id, 'lp_aggregate_soort', true );
		if ( '' === $soort && str_contains( $host, 'libertairperspectief.nl' ) ) {
			$soort = 'Publicaties';
		}
		$wat = 'Publicaties' === $soort ? 'publicatie' : ( 'tribe_events' === get_post_type( $id ) ? 'evenement' : 'artikel' );
		// Balkje met de bron onder de titel, zoals bij evenementen (die krijgen het via het script onderaan).
		$bron = 'tribe_events' === get_post_type( $id ) ? '' : '<span class="lp-agg-bron" aria-hidden="true">' . esc_html( preg_replace( '/^www\./', '', $host ) ) . '</span>';
		return (string) preg_replace_callback(
			'#<a\b([^>]*)>(.*?)</a>#s',
			static function ( array $m ) use ( $host, $wat ): string {
				$attrs = $m[1];
				$attrs = preg_replace( '/\s(target|rel)="[^"]*"/', '', $attrs ) . ' target="_blank" rel="noopener"';
				$text  = $m[2];
				$inner = preg_replace( '/([^\s<>]+)(\s*)$/u', '<span class="lp-nowrap">$1<span class="lp-ext-icon" aria-hidden="true"></span></span>$2', $text, 1 );
				$attrs = str_contains( $attrs, 'class="' ) ? preg_replace( '/class="/', 'class="lp-external ', $attrs, 1 ) : $attrs . ' class="lp-external"';
				return '<a' . $attrs . '>' . $inner . '<span class="screen-reader-text"> (' . esc_html( $wat ) . ' op ' . esc_html( preg_replace( '/^www\./', '', $host ) ) . ', opent in een nieuw venster)</span></a>';
			},
			$html,
			1
		) . $bron;
	},
	20,
	3
);

/* ------------------------------------------------------------------ */
/* Evenementen in de agenda en op evenementkaarten: duidelijk als externe link */
/* ------------------------------------------------------------------ */

add_action(
	'wp_footer',
	static function (): void {
		if ( is_admin() ) {
			return;
		}
		$own = wp_parse_url( home_url(), PHP_URL_HOST );
		?>
<script id="lp-aggregate-extern">
(function(){
	var own = <?php echo wp_json_encode( (string) $own ); ?>;
	var sel = '.tribe-events-calendar-list__event-title-link,.tribe-events-calendar-month__calendar-event-title-link,.tribe-events-calendar-month-mobile-events__mobile-event-title-link,.tribe-events-calendar-day__event-title-link,.tribe-events-widget-events-list__event-title-link,.tribe-events-calendar-list__event-featured-image-link,.tribe-events-calendar-day__event-featured-image-link,.lp-card--event a';
	function host(a){ try { return new URL(a.href, location.href).hostname.replace(/^www\./,''); } catch(e){ return own; } }
	function mark(root){
		(root || document).querySelectorAll(sel).forEach(function(a){
			if (a.dataset.lpExt) { return; }
			var h = host(a);
			if (!h || h === own || h.slice(-own.length-1) === '.' + own) { return; }
			a.dataset.lpExt = '1';
			a.target = '_blank';
			a.rel = 'noopener';
			if (a.textContent.trim() && !a.querySelector('img') && !a.classList.contains('lp-card__image') && !a.matches('[class*="featured-image"]') && !a.querySelector('.lp-ext-icon')) {
				a.classList.add('lp-external');
				var i = document.createElement('span'); i.className = 'lp-ext-icon'; i.setAttribute('aria-hidden','true'); a.appendChild(i);
				var t = document.createElement('span'); t.className = 'screen-reader-text'; t.textContent = ' (evenement op ' + h + ', opent in een nieuw venster)'; a.appendChild(t);
				var badge = document.createElement('span'); badge.className = 'lp-agg-bron'; badge.textContent = h; badge.setAttribute('aria-hidden','true');
				var box = a.closest('.tribe-events-calendar-list__event-details,.tribe-events-calendar-day__event-details,.lp-card--event');
				var ttl = a.closest('h2,h3,h4,.lp-card__title') || a;
				var desc = box && box.querySelector('[class*="event-description"]');
				if (box && !box.querySelector('.lp-agg-bron')) { if (desc) { desc.parentNode.insertBefore(badge, desc); } else { ttl.insertAdjacentElement('afterend', badge); } }
			}
		});
	}
	mark();
	new MutationObserver(function(m){ m.forEach(function(r){ r.addedNodes.forEach(function(n){ if (n.nodeType === 1) { mark(n); } }); }); }).observe(document.body, { childList: true, subtree: true });
})();
</script>
<style>.lp-agg-bron{display:inline-flex;align-items:center;gap:.45em;align-self:flex-start;width:auto;margin:.35em 0 .25em;padding:.2em .6em;font-size:.72rem;font-weight:700;line-height:1.3;letter-spacing:.04em;text-transform:uppercase;background:#f6921a;color:#fff}.lp-agg-bron::before{content:"";flex:0 0 auto;width:1.05em;height:1.05em;background:currentColor;-webkit-mask:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M2 8h11M9 3.5 13.5 8 9 12.5' fill='none' stroke='%23000' stroke-width='2.6' stroke-linecap='square'/%3E%3C/svg%3E") center/contain no-repeat;mask:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M2 8h11M9 3.5 13.5 8 9 12.5' fill='none' stroke='%23000' stroke-width='2.6' stroke-linecap='square'/%3E%3C/svg%3E") center/contain no-repeat}</style>
		<?php
	},
	50
);

/* ------------------------------------------------------------------ */
/* Handmatige doorverwijzing: veld "Doorverwijzen naar" bij berichten   */
/* en evenementen, voor items die niet via een bron binnenkomen         */
/* ------------------------------------------------------------------ */

add_action(
	'init',
	static function (): void {
		foreach ( array( 'post', 'tribe_events' ) as $type ) {
			register_post_meta(
				$type,
				'lp_extern_url',
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'esc_url_raw',
					'auth_callback'     => static fn( $allowed, $key, $post_id ) => current_user_can( 'edit_post', $post_id ),
				)
			);
		}
	}
);

add_action(
	'add_meta_boxes',
	static function (): void {
		foreach ( array( 'post', 'tribe_events' ) as $type ) {
			add_meta_box( 'lp-doorverwijzing', 'Doorverwijzing', 'lp_agg_doorverwijzing_box', $type, 'side', 'default' );
		}
	}
);

function lp_agg_doorverwijzing_box( WP_Post $post ): void {
	wp_nonce_field( 'lp_agg_doorverwijzing', 'lp_agg_doorverwijzing_nonce' );
	echo '<p><label for="lp-extern-url">Doorverwijzen naar (volledige link):</label></p>';
	echo '<input type="url" id="lp-extern-url" name="lp_extern_url" class="widefat" placeholder="https://" value="' . esc_attr( lp_agg_external_url( $post->ID ) ) . '">';
	echo '<p class="description">Ingevuld: in overzichten linkt dit item direct naar die pagina (in een nieuw venster), met het bronbalkje eronder. Geef het ook de tag Doorverwijzing. Leeg: een gewoon item.</p>';
}

add_action(
	'save_post',
	static function ( int $post_id ): void {
		if ( ! isset( $_POST['lp_agg_doorverwijzing_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lp_agg_doorverwijzing_nonce'] ) ), 'lp_agg_doorverwijzing' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$url = esc_url_raw( trim( (string) wp_unslash( $_POST['lp_extern_url'] ?? '' ) ) );
		if ( '' === $url ) {
			delete_post_meta( $post_id, 'lp_extern_url' );
		} else {
			update_post_meta( $post_id, 'lp_extern_url', $url );
		}
	}
);
