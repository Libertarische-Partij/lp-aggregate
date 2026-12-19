<?php
/**
 * Updates van GitHub voor de eigen LP-plugins en het LP-thema.
 *
 * Werkt via de standaardkop "Update URI: https://github.com/{eigenaar}/{repo}" in de plugin
 * (of style.css van het thema). WordPress vraagt dan bij die host om updates in plaats van
 * bij wordpress.org. Deze module kijkt naar de nieuwste release op GitHub en biedt het zip-bestand
 * dat aan die release hangt aan als update. Geen extra plugin en geen token nodig (openbare repo's).
 *
 * Dit bestand staat in elk LP-pakket; de class wordt maar één keer geladen.
 *
 * De nieuwste versie wordt gelezen van github.com/{repo}/releases/latest (die stuurt door naar de
 * tag), niet via de GitHub-API: die staat per server maar 60 vragen per uur toe, en op gedeelde
 * hosting is die grens snel bereikt. De API is alleen nog een terugvaloptie.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'LP_GitHub_Updater_2' ) ) {

	final class LP_GitHub_Updater_2 {

		private const CACHE = 6 * HOUR_IN_SECONDS;

		public static function init(): void {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;
			add_filter( 'update_plugins_github.com', array( __CLASS__, 'plugin_update' ), 10, 3 );
			add_filter( 'update_themes_github.com', array( __CLASS__, 'theme_update' ), 10, 3 );
			add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
			add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		}

		/** {eigenaar}/{repo} uit een Update URI, of '' als het geen GitHub-adres is. */
		private static function repo( string $uri ): string {
			return preg_match( '~^https?://github\.com/([\w.-]+/[\w.-]+?)(?:\.git)?/?$~i', trim( $uri ), $m ) ? $m[1] : '';
		}

		/**
		 * Nieuwste release: versie, link, zip en notities. Zes uur bewaard; "Opnieuw controleren"
		 * op de pagina Updates haalt meteen opnieuw op.
		 */
		private static function release( string $repo ): ?array {
			$key    = 'lp_ghu2_' . md5( $repo );
			$forced = is_admin() && isset( $_GET['force-check'] ); // phpcs:ignore WordPress.Security.NonceVerification
			$cached = $forced ? false : get_site_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached['version'] ? $cached : null;
			}
			$out = self::release_from_redirect( $repo );
			if ( $out ) {
				set_site_transient( $key, $out, self::CACHE );
				return $out;
			}
			$res  = wp_remote_get(
				'https://api.github.com/repos/' . $repo . '/releases/latest',
				array(
					'timeout' => 10,
					'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'stemlp.nl-wordpress' ),
				)
			);
			$body = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
			$out  = array( 'version' => '' );
			if ( 200 === (int) wp_remote_retrieve_response_code( $res ) && is_array( $body ) && empty( $body['draft'] ) && empty( $body['prerelease'] ) ) {
				$zip = '';
				foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
					if ( str_ends_with( (string) ( $asset['name'] ?? '' ), '.zip' ) ) {
						$zip = (string) $asset['browser_download_url'];
						break;
					}
				}
				$out = array(
					'version' => ltrim( (string) ( $body['tag_name'] ?? '' ), 'vV' ),
					'url'     => (string) ( $body['html_url'] ?? 'https://github.com/' . $repo ),
					'package' => $zip ?: (string) ( $body['zipball_url'] ?? '' ),
					'notes'   => (string) ( $body['body'] ?? '' ),
					'date'    => (string) ( $body['published_at'] ?? '' ),
				);
			}
			// Bij een fout kort bewaren, zodat de site GitHub niet bij elke pagina opnieuw vraagt.
			set_site_transient( $key, $out, $out['version'] ? self::CACHE : HOUR_IN_SECONDS );
			return $out['version'] ? $out : null;
		}

		/**
		 * Versie en zip via de gewone GitHub-pagina: /releases/latest stuurt door naar /releases/tag/vX.Y.Z.
		 * Het zip-bestand heet zoals de repository (bijv. lp-core.zip) en hangt aan die release.
		 */
		private static function release_from_redirect( string $repo ): ?array {
			$res = wp_remote_head(
				'https://github.com/' . $repo . '/releases/latest',
				array( 'redirection' => 0, 'timeout' => 10, 'user-agent' => 'stemlp.nl-wordpress' )
			);
			if ( is_wp_error( $res ) ) {
				return null;
			}
			$loc = (string) wp_remote_retrieve_header( $res, 'location' );
			if ( ! preg_match( '~/releases/tag/([^/?#]+)$~', $loc, $m ) ) {
				return null;
			}
			$tag  = rawurldecode( $m[1] );
			$slug = basename( $repo );
			return array(
				'version' => ltrim( $tag, 'vV' ),
				'url'     => 'https://github.com/' . $repo . '/releases/tag/' . rawurlencode( $tag ),
				'package' => 'https://github.com/' . $repo . '/releases/download/' . rawurlencode( $tag ) . '/' . $slug . '.zip',
				'notes'   => '',
				'date'    => '',
			);
		}

		public static function plugin_update( $update, array $data, string $file ) {
			$repo = self::repo( (string) ( $data['UpdateURI'] ?? '' ) );
			$rel  = $repo ? self::release( $repo ) : null;
			if ( ! $rel || ! $rel['package'] ) {
				return $update;
			}
			return array(
				'id'           => $data['UpdateURI'],
				'slug'         => dirname( $file ),
				'plugin'       => $file,
				'version'      => $rel['version'],
				'new_version'  => $rel['version'],
				'url'          => $rel['url'],
				'package'      => $rel['package'],
				'requires_php' => $data['RequiresPHP'] ?? '',
			);
		}

		public static function theme_update( $update, array $data, string $stylesheet ) {
			$repo = self::repo( (string) ( $data['UpdateURI'] ?? '' ) );
			$rel  = $repo ? self::release( $repo ) : null;
			if ( ! $rel || ! $rel['package'] ) {
				return $update;
			}
			return array(
				'theme'       => $stylesheet,
				'version'     => $rel['version'],
				'new_version' => $rel['version'],
				'url'         => $rel['url'],
				'package'     => $rel['package'],
			);
		}

		/** Het venster "Details bekijken" bij een plugin-update: de releasenotities van GitHub. */
		public static function plugin_info( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) ) {
				return $result;
			}
			foreach ( get_plugins() as $file => $data ) {
				if ( dirname( $file ) !== $args->slug || ! ( $repo = self::repo( (string) ( $data['UpdateURI'] ?? '' ) ) ) ) {
					continue;
				}
				$rel = self::release( $repo );
				if ( ! $rel ) {
					return $result;
				}
				return (object) array(
					'name'          => $data['Name'],
					'slug'          => $args->slug,
					'version'       => $rel['version'],
					'author'        => $data['Author'],
					'homepage'      => 'https://github.com/' . $repo,
					'requires_php'  => $data['RequiresPHP'] ?? '',
					'last_updated'  => $rel['date'],
					'download_link' => $rel['package'],
					'sections'      => array(
						'changelog' => wpautop( esc_html( $rel['notes'] ?: 'Zie ' . $rel['url'] ) ),
					),
				);
			}
			return $result;
		}

		/**
		 * Zorgt dat de uitgepakte map de juiste naam houdt (bijv. lp-core en niet eigenaar-lp-core-abc123),
		 * zodat een update de bestaande plugin of het thema vervangt in plaats van een kopie te maken.
		 */
		public static function fix_folder( $source, $remote_source, $upgrader, $extra = array() ) {
			global $wp_filesystem;
			$want = '';
			if ( ! empty( $extra['plugin'] ) ) {
				$want = dirname( (string) $extra['plugin'] );
			} elseif ( ! empty( $extra['theme'] ) ) {
				$want = (string) $extra['theme'];
			}
			if ( '' === $want || '.' === $want || basename( untrailingslashit( $source ) ) === $want ) {
				return $source;
			}
			$repo = '';
			if ( ! empty( $extra['plugin'] ) ) {
				$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $extra['plugin'], false, false );
				$repo = self::repo( (string) ( $data['UpdateURI'] ?? '' ) );
			} else {
				$repo = self::repo( (string) wp_get_theme( $want )->get( 'UpdateURI' ) );
			}
			if ( '' === $repo || ! $wp_filesystem ) {
				return $source;
			}
			$target = trailingslashit( $remote_source ) . $want . '/';
			return $wp_filesystem->move( $source, $target, true ) ? $target : $source;
		}
	}
}

LP_GitHub_Updater_2::init();
