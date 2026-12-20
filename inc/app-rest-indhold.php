<?php
/**
 * Udvidelse af PWA-REST-API'et (inc/app-rest.php) med redigering af
 * sideindhold, der ikke er strukturerede CPT'er: hero-teksten og
 * dagsrytmen på forsiden, tidslinjen ("Hvem er jeg") og fotoalbummet.
 * Samme princip som lene_app_gem_priser(): byg blokkens markup som
 * tekststreng og lad parse_blocks() stå for opdelingen i innerBlocks.
 */

defined( 'ABSPATH' ) || exit;

/* ---------------------------------------------------------------------
 * Hero (forsidens overskrift/tekst)
 * ------------------------------------------------------------------- */

function lene_app_hero_side(): ?WP_Post {
	$forside_id = (int) get_option( 'page_on_front' );
	if ( ! $forside_id ) {
		return null;
	}
	$side = get_post( $forside_id );
	return $side ?: null;
}

function lene_app_hent_hero(): ?array {
	$side = lene_app_hero_side();
	if ( ! $side ) {
		return null;
	}
	$standard = lene_app_blok_standardattrs( 'lene/hero' );
	foreach ( parse_blocks( $side->post_content ) as $blok ) {
		if ( 'lene/hero' === ( $blok['blockName'] ?? '' ) ) {
			$attrs = array_merge( $standard, $blok['attrs'] ?? array() );
			return array(
				'overrubrik' => $attrs['overrubrik'],
				'titel'      => $attrs['titel'],
				'tekst'      => $attrs['tekst'],
			);
		}
	}
	return null;
}

function lene_app_gem_hero( array $data ): ?array {
	$side = lene_app_hero_side();
	if ( ! $side ) {
		return null;
	}
	$standard = lene_app_blok_standardattrs( 'lene/hero' );
	$blokke   = parse_blocks( $side->post_content );
	$fundet   = false;

	foreach ( $blokke as $i => $blok ) {
		if ( 'lene/hero' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$nuvaerende = array_merge( $standard, $blok['attrs'] ?? array() );
		foreach ( array( 'overrubrik', 'titel', 'tekst' ) as $felt ) {
			if ( array_key_exists( $felt, $data ) ) {
				$nuvaerende[ $felt ] = sanitize_text_field( (string) $data[ $felt ] );
			}
		}
		$blokke[ $i ]['attrs'] = $nuvaerende;
		$fundet                = true;
		break;
	}

	if ( ! $fundet ) {
		return null;
	}

	lene_app_opdater_side_uden_kses(
		array(
			'ID'           => $side->ID,
			'post_content' => serialize_blocks( $blokke ),
		)
	);

	return lene_app_hent_hero();
}

/* ---------------------------------------------------------------------
 * Tidslinje ("Hvem er jeg" — efteruddannelse/kurser)
 * ------------------------------------------------------------------- */

function lene_app_hvem_er_jeg_side(): ?WP_Post {
	$side = get_page_by_path( 'hvem-er-jeg' );
	return $side ?: null;
}

function lene_app_les_tidslinje_punkt( array $blok ): array {
	$html  = $blok['innerHTML'] ?? '';
	$aar   = '';
	$titel = '';
	$tekst = '';
	if ( preg_match( '/<span class="timeline__aar">(.*?)<\/span>/s', $html, $m ) ) {
		$aar = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<h3[^>]*>(.*?)<\/h3>/s', $html, $m ) ) {
		$titel = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<p[^>]*>(.*?)<\/p>/s', $html, $m ) ) {
		$tekst = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	return array(
		'aar'   => $aar,
		'titel' => $titel,
		'tekst' => $tekst,
	);
}

function lene_app_hent_tidslinje(): ?array {
	$side = lene_app_hvem_er_jeg_side();
	if ( ! $side ) {
		return null;
	}
	$standard = lene_app_blok_standardattrs( 'lene/tidslinje' );
	foreach ( parse_blocks( $side->post_content ) as $blok ) {
		if ( 'lene/tidslinje' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$attrs   = array_merge( $standard, $blok['attrs'] ?? array() );
		$punkter = array();
		foreach ( $blok['innerBlocks'] ?? array() as $child ) {
			if ( 'lene/tidslinje-punkt' === ( $child['blockName'] ?? '' ) ) {
				$punkter[] = lene_app_les_tidslinje_punkt( $child );
			}
		}
		return array(
			'eyebrow' => $attrs['eyebrow'],
			'titel'   => $attrs['titel'],
			'punkter' => $punkter,
		);
	}
	return null;
}

function lene_app_byg_tidslinje_markup( array $attrs, array $punkter ): string {
	$punkter_markup = '';
	foreach ( $punkter as $p ) {
		$aar    = esc_html( (string) ( $p['aar'] ?? '' ) );
		$titel  = esc_html( (string) ( $p['titel'] ?? '' ) );
		$tekst  = esc_html( (string) ( $p['tekst'] ?? '' ) );
		$html   = '<li class="wp-block-lene-tidslinje-punkt timeline__item"><span class="timeline__aar">' . $aar . '</span><div><h3>' . $titel . '</h3><p>' . $tekst . '</p></div></li>';
		$punkter_markup .= '<!-- wp:lene/tidslinje-punkt -->' . "\n" . $html . "\n" . '<!-- /wp:lene/tidslinje-punkt -->' . "\n\n";
	}

	$aabning = '<section class="wp-block-lene-tidslinje section section--' . esc_attr( (string) $attrs['baggrund'] ) . '"><div class="wrap"><div class="section__head"><div><p class="eyebrow">' . esc_html( (string) $attrs['eyebrow'] ) . '</p><h2>' . esc_html( (string) $attrs['titel'] ) . '</h2></div></div><ul class="timeline">';
	$lukning = '</ul></div></section>';

	return '<!-- wp:lene/tidslinje ' . serialize_block_attributes( $attrs ) . ' -->' . "\n" . $aabning . "\n\n" . $punkter_markup . $lukning . "\n" . '<!-- /wp:lene/tidslinje -->';
}

function lene_app_gem_tidslinje( array $data ): ?array {
	$side = lene_app_hvem_er_jeg_side();
	if ( ! $side ) {
		return null;
	}
	$standard = lene_app_blok_standardattrs( 'lene/tidslinje' );
	$blokke   = parse_blocks( $side->post_content );
	$fundet   = false;

	foreach ( $blokke as $i => $blok ) {
		if ( 'lene/tidslinje' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$nuvaerende = array_merge( $standard, $blok['attrs'] ?? array() );
		if ( array_key_exists( 'eyebrow', $data ) ) {
			$nuvaerende['eyebrow'] = sanitize_text_field( (string) $data['eyebrow'] );
		}
		if ( array_key_exists( 'titel', $data ) ) {
			$nuvaerende['titel'] = sanitize_text_field( (string) $data['titel'] );
		}

		$punkter = array();
		foreach ( (array) ( $data['punkter'] ?? array() ) as $p ) {
			$punkter[] = array(
				'aar'   => sanitize_text_field( (string) ( $p['aar'] ?? '' ) ),
				'titel' => sanitize_text_field( (string) ( $p['titel'] ?? '' ) ),
				'tekst' => sanitize_text_field( (string) ( $p['tekst'] ?? '' ) ),
			);
		}
		if ( ! array_key_exists( 'punkter', $data ) ) {
			foreach ( $blok['innerBlocks'] ?? array() as $child ) {
				if ( 'lene/tidslinje-punkt' === ( $child['blockName'] ?? '' ) ) {
					$punkter[] = lene_app_les_tidslinje_punkt( $child );
				}
			}
		}

		$markup       = lene_app_byg_tidslinje_markup( $nuvaerende, $punkter );
		$blokke[ $i ] = parse_blocks( $markup )[0];
		$fundet       = true;
		break;
	}

	if ( ! $fundet ) {
		return null;
	}

	lene_app_opdater_side_uden_kses(
		array(
			'ID'           => $side->ID,
			'post_content' => serialize_blocks( $blokke ),
		)
	);

	return lene_app_hent_tidslinje();
}

/* ---------------------------------------------------------------------
 * Dagsrytme (forsidens døgnrytme)
 * ------------------------------------------------------------------- */

function lene_app_les_dagsrytme_punkt( array $blok ): array {
	$html      = $blok['innerHTML'] ?? '';
	$tidspunkt = '';
	$titel     = '';
	$tekst     = '';
	if ( preg_match( '/<span class="time">(.*?)<\/span>/s', $html, $m ) ) {
		$tidspunkt = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<h3[^>]*>(.*?)<\/h3>/s', $html, $m ) ) {
		$titel = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<p[^>]*>(.*?)<\/p>/s', $html, $m ) ) {
		$tekst = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	return array(
		'tidspunkt' => $tidspunkt,
		'titel'     => $titel,
		'tekst'     => $tekst,
	);
}

/**
 * dagsrytme-blokkens eyebrow/titel/lede er (i modsætning til fx
 * tidslinjens) "rich-text"-kildet fra selve den gemte HTML, ikke
 * plain-string-attrs i JSON-kommentaren — parse_blocks() henter dem
 * derfor IKKE med i $blok['attrs'], vi skal selv læse dem ud af
 * $blok['innerHTML'] (blokkens egen markup, før dens innerBlocks).
 */
function lene_app_les_dagsrytme_tekster( array $blok ): array {
	$html    = $blok['innerHTML'] ?? '';
	$eyebrow = '';
	$titel   = '';
	$lede    = '';
	if ( preg_match( '/<p class="eyebrow">(.*?)<\/p>/s', $html, $m ) ) {
		$eyebrow = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<h2[^>]*>(.*?)<\/h2>/s', $html, $m ) ) {
		$titel = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	if ( preg_match( '/<p class="lede"[^>]*>(.*?)<\/p>/s', $html, $m ) ) {
		$lede = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES ) );
	}
	return array(
		'eyebrow' => $eyebrow,
		'titel'   => $titel,
		'lede'    => $lede,
	);
}

function lene_app_hent_dagsrytme(): ?array {
	$side = lene_app_hero_side();
	if ( ! $side ) {
		return null;
	}
	foreach ( parse_blocks( $side->post_content ) as $blok ) {
		if ( 'lene/dagsrytme' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$punkter = array();
		foreach ( $blok['innerBlocks'] ?? array() as $child ) {
			if ( 'lene/dagsrytme-punkt' === ( $child['blockName'] ?? '' ) ) {
				$punkter[] = lene_app_les_dagsrytme_punkt( $child );
			}
		}
		return array_merge( lene_app_les_dagsrytme_tekster( $blok ), array( 'punkter' => $punkter ) );
	}
	return null;
}

/**
 * $tekster indeholder eyebrow/titel/lede (rent tekstligt, ender som HTML
 * her) — $json_attrs er de "rigtige" plain-attrs (baggrund, anchor), som
 * rent faktisk hører hjemme i blok-kommentarens JSON.
 */
function lene_app_byg_dagsrytme_markup( array $tekster, array $json_attrs, array $punkter ): string {
	$punkter_markup = '';
	foreach ( $punkter as $p ) {
		$tid   = esc_html( (string) ( $p['tidspunkt'] ?? '' ) );
		$titel = esc_html( (string) ( $p['titel'] ?? '' ) );
		$tekst = esc_html( (string) ( $p['tekst'] ?? '' ) );
		$html  = '<li class="wp-block-lene-dagsrytme-punkt"><span class="time">' . $tid . '</span><div><h3>' . $titel . '</h3><p>' . $tekst . '</p></div></li>';
		$punkter_markup .= '<!-- wp:lene/dagsrytme-punkt -->' . "\n" . $html . "\n" . '<!-- /wp:lene/dagsrytme-punkt -->' . "\n\n";
	}

	$eyebrow = esc_html( (string) ( $tekster['eyebrow'] ?? '' ) );
	$titel   = esc_html( (string) ( $tekster['titel'] ?? '' ) );
	$lede    = esc_html( (string) ( $tekster['lede'] ?? '' ) );
	$anchor  = ! empty( $json_attrs['anchor'] ) ? ' id="' . esc_attr( (string) $json_attrs['anchor'] ) . '"' : '';
	$bg      = 'sky' === ( $json_attrs['baggrund'] ?? 'sky' ) ? 'sky' : 'paper';

	$aabning = '<section class="wp-block-lene-dagsrytme section section--' . $bg . '"' . $anchor . '><div class="wrap"><div class="section__head"><div><p class="eyebrow">' . $eyebrow . '</p><h2>' . $titel . '</h2></div><p class="lede" style="max-width:38ch">' . $lede . '</p></div><ul class="rhythm">';
	$lukning = '</ul></div></section>';

	return '<!-- wp:lene/dagsrytme ' . serialize_block_attributes( $json_attrs ) . ' -->' . "\n" . $aabning . "\n\n" . $punkter_markup . $lukning . "\n" . '<!-- /wp:lene/dagsrytme -->';
}

function lene_app_gem_dagsrytme( array $data ): ?array {
	$side = lene_app_hero_side();
	if ( ! $side ) {
		return null;
	}
	$blokke = parse_blocks( $side->post_content );
	$fundet = false;

	foreach ( $blokke as $i => $blok ) {
		if ( 'lene/dagsrytme' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$tekster = lene_app_les_dagsrytme_tekster( $blok );
		foreach ( array( 'eyebrow', 'titel', 'lede' ) as $felt ) {
			if ( array_key_exists( $felt, $data ) ) {
				$tekster[ $felt ] = sanitize_text_field( (string) $data[ $felt ] );
			}
		}
		// "anchor" og "baggrund" er de eneste rigtige JSON-attrs på denne blok.
		$json_attrs = array(
			'anchor'   => $blok['attrs']['anchor'] ?? '',
			'baggrund' => $blok['attrs']['baggrund'] ?? 'paper',
		);

		$punkter = array();
		foreach ( (array) ( $data['punkter'] ?? array() ) as $p ) {
			$punkter[] = array(
				'tidspunkt' => sanitize_text_field( (string) ( $p['tidspunkt'] ?? '' ) ),
				'titel'     => sanitize_text_field( (string) ( $p['titel'] ?? '' ) ),
				'tekst'     => sanitize_text_field( (string) ( $p['tekst'] ?? '' ) ),
			);
		}
		if ( ! array_key_exists( 'punkter', $data ) ) {
			foreach ( $blok['innerBlocks'] ?? array() as $child ) {
				if ( 'lene/dagsrytme-punkt' === ( $child['blockName'] ?? '' ) ) {
					$punkter[] = lene_app_les_dagsrytme_punkt( $child );
				}
			}
		}

		$markup       = lene_app_byg_dagsrytme_markup( $tekster, $json_attrs, $punkter );
		$blokke[ $i ] = parse_blocks( $markup )[0];
		$fundet       = true;
		break;
	}

	if ( ! $fundet ) {
		return null;
	}

	lene_app_opdater_side_uden_kses(
		array(
			'ID'           => $side->ID,
			'post_content' => serialize_blocks( $blokke ),
		)
	);

	return lene_app_hent_dagsrytme();
}

/* ---------------------------------------------------------------------
 * Fotoalbum (lene/galleri — wrapper om core/image)
 * ------------------------------------------------------------------- */

function lene_app_fotoalbum_side(): ?WP_Post {
	$side = get_page_by_path( 'fotoalbum' );
	return $side ?: null;
}

function lene_app_hent_galleri(): ?array {
	$side = lene_app_fotoalbum_side();
	if ( ! $side ) {
		return null;
	}
	foreach ( parse_blocks( $side->post_content ) as $blok ) {
		if ( 'lene/galleri' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}
		$billeder = array();
		foreach ( $blok['innerBlocks'] ?? array() as $child ) {
			if ( 'core/image' !== ( $child['blockName'] ?? '' ) ) {
				continue;
			}
			$id = (int) ( $child['attrs']['id'] ?? 0 );
			if ( ! $id ) {
				continue;
			}
			$billeder[] = array(
				'id'       => $id,
				'url'      => wp_get_attachment_image_url( $id, 'medium' ) ?: '',
				'alt'      => get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'samtykke' => (bool) get_post_meta( $id, 'samtykke_noteret', true ),
			);
		}
		return array( 'billeder' => $billeder );
	}
	return null;
}

function lene_app_byg_galleri_billede_markup( int $attachment_id ): string {
	$size  = 'large';
	$src   = wp_get_attachment_image_url( $attachment_id, $size ) ?: wp_get_attachment_url( $attachment_id );
	$alt   = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	$attrs = array(
		'id'              => $attachment_id,
		'sizeSlug'        => $size,
		'linkDestination' => 'none',
	);
	$html = '<figure class="wp-block-image size-' . esc_attr( $size ) . '"><img src="' . esc_url( (string) $src ) . '" alt="' . esc_attr( $alt ) . '" class="wp-image-' . $attachment_id . '"/></figure>';
	return '<!-- wp:core/image ' . serialize_block_attributes( $attrs ) . ' -->' . "\n" . $html . "\n" . '<!-- /wp:core/image -->';
}

function lene_app_byg_galleri_markup( array $attrs, array $billede_ider ): string {
	$billeder_markup = '';
	foreach ( $billede_ider as $id ) {
		$id = (int) $id;
		if ( $id && wp_attachment_is_image( $id ) ) {
			$billeder_markup .= lene_app_byg_galleri_billede_markup( $id ) . "\n\n";
		}
	}

	$overskrift = '';
	if ( ! empty( $attrs['eyebrow'] ) || ! empty( $attrs['titel'] ) ) {
		$overskrift = '<div class="section__head"><div>';
		if ( ! empty( $attrs['eyebrow'] ) ) {
			$overskrift .= '<p class="eyebrow">' . esc_html( (string) $attrs['eyebrow'] ) . '</p>';
		}
		if ( ! empty( $attrs['titel'] ) ) {
			$overskrift .= '<h2>' . esc_html( (string) $attrs['titel'] ) . '</h2>';
		}
		$overskrift .= '</div></div>';
	}

	$kolonner = (int) ( $attrs['kolonner'] ?? 3 );
	$lightbox = ! empty( $attrs['lightbox'] ) ? 'true' : 'false';

	$aabning = '<section class="wp-block-lene-galleri section"><div class="wrap">' . $overskrift . '<div class="galleri" style="--kolonner:' . $kolonner . '" data-lightbox="' . $lightbox . '">';
	$lukning = '</div></div></section>';

	return '<!-- wp:lene/galleri ' . serialize_block_attributes( $attrs ) . ' -->' . "\n" . $aabning . "\n\n" . $billeder_markup . $lukning . "\n" . '<!-- /wp:lene/galleri -->';
}

/**
 * Gemmer fotoalbummet ud fra en komplet, ordnet liste af attachment-ID'er
 * — tilføjelse, sletning og ombytning af rækkefølge er alle bare "gem den
 * nye ønskede liste", i stedet for tre forskellige operationer.
 */
function lene_app_gem_galleri( array $billede_ider ) {
	$side = lene_app_fotoalbum_side();
	if ( ! $side ) {
		return null;
	}
	$standard = lene_app_blok_standardattrs( 'lene/galleri' );
	$blokke   = parse_blocks( $side->post_content );
	$fundet   = false;

	foreach ( $blokke as $i => $blok ) {
		if ( 'lene/galleri' !== ( $blok['blockName'] ?? '' ) ) {
			continue;
		}

		// Billeder, der allerede ligger i albummet, må blive (også gamle
		// billeder uden samtykke-markering, så en ombytning ikke smider dem
		// ud). Nye billeder skal være billeder med forældresamtykke noteret.
		$eksisterende = array();
		foreach ( $blok['innerBlocks'] ?? array() as $child ) {
			$eksisterende[] = (int) ( $child['attrs']['id'] ?? 0 );
		}
		foreach ( $billede_ider as $id ) {
			$id = (int) $id;
			if ( in_array( $id, $eksisterende, true ) ) {
				continue;
			}
			if ( ! wp_attachment_is_image( $id ) || ! get_post_meta( $id, 'samtykke_noteret', true ) ) {
				return new WP_Error( 'mangler_samtykke', 'Et af billederne mangler forældresamtykke og kan ikke lægges i fotoalbummet.', array( 'status' => 400 ) );
			}
		}

		$nuvaerende   = array_merge( $standard, $blok['attrs'] ?? array() );
		$markup       = lene_app_byg_galleri_markup( $nuvaerende, $billede_ider );
		$blokke[ $i ] = parse_blocks( $markup )[0];
		$fundet       = true;
		break;
	}

	if ( ! $fundet ) {
		return null;
	}

	lene_app_opdater_side_uden_kses(
		array(
			'ID'           => $side->ID,
			'post_content' => serialize_blocks( $blokke ),
		)
	);

	return lene_app_hent_galleri();
}

/**
 * Max filstørrelse for upload fra appen (bytes).
 */
const LENE_APP_MAX_UPLOAD = 15 * 1024 * 1024;

/**
 * Tømmer billedets metadata (kamera, tidspunkt, titel osv.), mens et
 * app-upload behandles, så intet af det ender i databasen eller i
 * wp/v2/media's image_meta.
 */
function lene_app_tom_billede_meta( $meta ) {
	if ( ! is_array( $meta ) ) {
		return $meta;
	}
	foreach ( $meta as $noegle => $vaerdi ) {
		$meta[ $noegle ] = is_array( $vaerdi ) ? array() : ( is_numeric( $vaerdi ) ? 0 : '' );
	}
	return $meta;
}

/**
 * Gemmer det uploadede billede igen (drejet efter EXIF-retning og højst
 * 2560 px), så den offentlige fil ikke indeholder EXIF/GPS fra telefonen.
 * Den midlertidige fil overskrives på stedet, så media_handle_upload()
 * bagefter håndterer den som normalt. Billeder, serveren ikke kan læse,
 * afvises hellere end at blive lagt ud med metadata i behold.
 */
function lene_app_rens_upload( array &$fil ) {
	$tmp    = $fil['tmp_name'];
	$editor = wp_get_image_editor( $tmp );
	if ( is_wp_error( $editor ) ) {
		return new WP_Error( 'ugyldigt_billede', 'Filen kunne ikke læses som et billede. Prøv et JPG- eller PNG-billede.', array( 'status' => 400 ) );
	}

	$editor->maybe_exif_rotate();
	$stoerrelse = $editor->get_size();
	if ( $stoerrelse['width'] > 2560 || $stoerrelse['height'] > 2560 ) {
		$editor->resize( 2560, 2560, false );
	}

	$kilde_mime = wp_get_image_mime( $tmp );
	$mimes      = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);
	$mime = isset( $mimes[ $kilde_mime ] ) ? $kilde_mime : 'image/jpeg';

	$basis = wp_tempnam( 'lene-app-foto' );
	$gemt  = $editor->save( $basis . '.' . $mimes[ $mime ], $mime );
	wp_delete_file( $basis );
	if ( is_wp_error( $gemt ) || empty( $gemt['path'] ) || ! is_readable( $gemt['path'] ) ) {
		return new WP_Error( 'ugyldigt_billede', 'Billedet kunne ikke behandles.', array( 'status' => 400 ) );
	}
	// Editoren kan falde tilbage til et andet format end det ønskede.
	$mime = $gemt['mime-type'] ?? '';
	if ( ! isset( $mimes[ $mime ] ) ) {
		wp_delete_file( $gemt['path'] );
		return new WP_Error( 'ugyldigt_billede', 'Billedet kunne ikke behandles.', array( 'status' => 400 ) );
	}
	$ext = $mimes[ $mime ];

	// GD gemmer aldrig EXIF, men Imagick beholder det ved en ren gemning.
	if ( class_exists( 'Imagick' ) ) {
		try {
			$im = new Imagick( $gemt['path'] );
			$im->stripImage();
			$im->writeImage( $gemt['path'] );
			$im->clear();
		} catch ( Exception $e ) {
			wp_delete_file( $gemt['path'] );
			return new WP_Error( 'ugyldigt_billede', 'Billedet kunne ikke behandles.', array( 'status' => 400 ) );
		}
	}

	$kopieret = copy( $gemt['path'], $tmp );
	wp_delete_file( $gemt['path'] );
	if ( ! $kopieret ) {
		return new WP_Error( 'ugyldigt_billede', 'Billedet kunne ikke behandles.', array( 'status' => 400 ) );
	}
	clearstatcache( true, $tmp );

	$fil['size'] = filesize( $tmp );
	$fil['type'] = $mime;
	// Tilfældigt filnavn: telefonens navn kan indeholde dato/tid og gør
	// URL'en let at gætte.
	$fil['name'] = 'foto-' . strtolower( wp_generate_password( 12, false ) ) . '.' . $ext;
	return true;
}

/**
 * Uploader et nyt billede til mediebiblioteket fra en multipart-formular
 * (samme fremgangsmåde som kernens egen wp/v2/media-endpoint). Tilføjer
 * IKKE billedet til galleriet i sig selv — det gør klienten ved bagefter
 * at kalde PUT /galleri med den nye, ønskede rækkefølge af ID'er.
 *
 * Kun billeder (jpg/png/webp) tages imod, og Lene skal bekræfte, at der
 * er forældresamtykke; det noteres på billedet (samtykke_noteret).
 */
function lene_app_upload_galleri_billede( WP_REST_Request $req ) {
	if ( empty( $_FILES['fil'] ) || ! is_array( $_FILES['fil'] ) || ! is_string( $_FILES['fil']['tmp_name'] ?? null ) ) {
		return new WP_Error( 'mangler_fil', 'Ingen fil modtaget.', array( 'status' => 400 ) );
	}
	if ( UPLOAD_ERR_OK !== (int) ( $_FILES['fil']['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
		return new WP_Error( 'upload_fejl', 'Upload fejlede. Billedet er måske for stort.', array( 'status' => 400 ) );
	}
	if ( (int) ( $_FILES['fil']['size'] ?? 0 ) > LENE_APP_MAX_UPLOAD || filesize( $_FILES['fil']['tmp_name'] ) > LENE_APP_MAX_UPLOAD ) {
		return new WP_Error( 'for_stor', 'Billedet er for stort (max 15 MB).', array( 'status' => 413 ) );
	}
	if ( '1' !== (string) $req->get_param( 'samtykke' ) ) {
		return new WP_Error( 'mangler_samtykke', 'Bekræft, at der er forældresamtykke til billedet.', array( 'status' => 400 ) );
	}
	if ( ! is_uploaded_file( $_FILES['fil']['tmp_name'] ) ) {
		return new WP_Error( 'mangler_fil', 'Ingen fil modtaget.', array( 'status' => 400 ) );
	}

	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	$renset = lene_app_rens_upload( $_FILES['fil'] );
	if ( is_wp_error( $renset ) ) {
		return $renset;
	}

	$side_id = lene_app_fotoalbum_side()?->ID ?? 0;
	add_filter( 'wp_read_image_metadata', 'lene_app_tom_billede_meta', 999 );
	try {
		$attachment_id = media_handle_upload(
			'fil',
			$side_id,
			array(),
			array(
				'test_form' => false,
				'mimes'     => array(
					'jpg|jpeg|jpe' => 'image/jpeg',
					'png'          => 'image/png',
					'webp'         => 'image/webp',
				),
			)
		);
	} finally {
		remove_filter( 'wp_read_image_metadata', 'lene_app_tom_billede_meta', 999 );
	}
	if ( is_wp_error( $attachment_id ) ) {
		return $attachment_id;
	}

	update_post_meta( $attachment_id, 'samtykke_noteret', true );

	return array(
		'id'  => $attachment_id,
		'url' => wp_get_attachment_image_url( $attachment_id, 'medium' ),
	);
}

/**
 * Sletter et billede helt (fil, mellemstørrelser og mediebiblioteks-post)
 * og fjerner det fra albummet. Kun billeder, der er uploadet til
 * fotoalbum-siden (post_parent), kan slettes — så appen ikke kan slette
 * andre medier på hjemmesiden.
 */
function lene_app_slet_galleri_billede( int $id ) {
	$side = lene_app_fotoalbum_side();
	if ( ! $side ) {
		return null;
	}
	$billede = get_post( $id );
	if ( ! $billede || 'attachment' !== $billede->post_type || (int) $billede->post_parent !== (int) $side->ID ) {
		return new WP_Error( 'ikke_slettbar', 'Billedet er fjernet fra fotoalbummet, men kan ikke slettes fra appen, fordi det ikke er uploadet her. Bed om at få det slettet i WordPress.', array( 'status' => 409 ) );
	}

	$nuvaerende = lene_app_hent_galleri();
	if ( null !== $nuvaerende ) {
		$ider = array();
		foreach ( $nuvaerende['billeder'] as $b ) {
			if ( (int) $b['id'] !== $id ) {
				$ider[] = (int) $b['id'];
			}
		}
		$resultat = lene_app_gem_galleri( $ider );
		if ( is_wp_error( $resultat ) ) {
			return $resultat;
		}
	}

	if ( ! wp_delete_attachment( $id, true ) ) {
		return new WP_Error( 'slet_fejl', 'Billedet kunne ikke slettes.', array( 'status' => 500 ) );
	}
	return lene_app_hent_galleri();
}

/* ---------------------------------------------------------------------
 * Dashboard — samlet overblik til appens forside-fane
 * ------------------------------------------------------------------- */

/**
 * Samler det, man vil vide med det samme, i ét kald i stedet for at
 * skulle ind i tre-fire forskellige faner: er der åbent lige nu, hvornår
 * er næste lukkedag, og hvor mange pladser er der reelt ledige.
 */
function lene_app_hent_dashboard(): array {
	$status = '';
	$aabningstider = lene_app_hent_aabningstider();
	if ( $aabningstider && function_exists( 'lene_aabningstider_beregn_status' ) ) {
		$status = lene_aabningstider_beregn_status( $aabningstider['dage'] );
	}

	$naeste_lukkedag = null;
	if ( function_exists( 'lene_hent_lukkedage' ) ) {
		$lukkedage        = lene_hent_lukkedage();
		$naeste_lukkedag  = $lukkedage[0] ?? null;
	}

	$total_ledige    = 0;
	$kommende_ledige = array();
	if ( function_exists( 'lene_hent_pladser' ) ) {
		foreach ( lene_hent_pladser( true ) as $p ) {
			if ( $p['antal_ledige'] <= 0 ) {
				continue;
			}
			$total_ledige += $p['antal_ledige'];
			if ( count( $kommende_ledige ) < 3 ) {
				$kommende_ledige[] = array(
					'id'    => $p['id'],
					'dato'  => $p['timestamp'] ? lene_dansk_dato( $p['timestamp'] ) : '',
					'tekst' => $p['tekst'],
				);
			}
		}
	}

	return array(
		'status'          => $status,
		'er_aabent'       => str_starts_with( $status, 'Åbent' ),
		'naeste_lukkedag' => $naeste_lukkedag,
		'total_ledige'    => $total_ledige,
		'kommende_ledige' => $kommende_ledige,
	);
}

/* ---------------------------------------------------------------------
 * Ruter
 * ------------------------------------------------------------------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'lene-app/v1',
			'/hero',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$data = lene_app_hent_hero();
						return null === $data ? new WP_Error( 'ikke_fundet', 'Forsiden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => function ( WP_REST_Request $req ) {
						$data = lene_app_gem_hero( (array) $req->get_json_params() );
						return null === $data ? new WP_Error( 'ikke_fundet', 'Forsiden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/tidslinje',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$data = lene_app_hent_tidslinje();
						return null === $data ? new WP_Error( 'ikke_fundet', '"Hvem er jeg"-siden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => function ( WP_REST_Request $req ) {
						$data = lene_app_gem_tidslinje( (array) $req->get_json_params() );
						return null === $data ? new WP_Error( 'ikke_fundet', '"Hvem er jeg"-siden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/dagsrytme',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$data = lene_app_hent_dagsrytme();
						return null === $data ? new WP_Error( 'ikke_fundet', 'Forsiden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => function ( WP_REST_Request $req ) {
						$data = lene_app_gem_dagsrytme( (array) $req->get_json_params() );
						return null === $data ? new WP_Error( 'ikke_fundet', 'Forsiden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/galleri',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => function () {
						$data = lene_app_hent_galleri();
						return null === $data ? new WP_Error( 'ikke_fundet', 'Fotoalbum-siden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
				array(
					'methods'             => 'PUT',
					'callback'            => function ( WP_REST_Request $req ) {
						$body = (array) $req->get_json_params();
						$data = lene_app_gem_galleri( is_array( $body['billede_ider'] ?? null ) ? $body['billede_ider'] : array() );
						return null === $data ? new WP_Error( 'ikke_fundet', 'Fotoalbum-siden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
					},
					'permission_callback' => 'lene_app_rest_tjek_adgang',
				),
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/galleri/upload',
			array(
				'methods'             => 'POST',
				'callback'            => 'lene_app_upload_galleri_billede',
				'permission_callback' => 'lene_app_rest_tjek_adgang',
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/galleri/billede/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => function ( WP_REST_Request $req ) {
					$data = lene_app_slet_galleri_billede( (int) $req['id'] );
					return null === $data ? new WP_Error( 'ikke_fundet', 'Fotoalbum-siden blev ikke fundet.', array( 'status' => 404 ) ) : $data;
				},
				'permission_callback' => 'lene_app_rest_tjek_adgang',
			)
		);

		register_rest_route(
			'lene-app/v1',
			'/dashboard',
			array(
				'methods'             => 'GET',
				'callback'            => fn() => lene_app_hent_dashboard(),
				'permission_callback' => 'lene_app_rest_tjek_adgang',
			)
		);
	}
);
