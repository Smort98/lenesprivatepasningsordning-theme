<?php
/**
 * Engangsværktøj: Værktøjer → "Rens billeder".
 *
 * Fjerner skjulte oplysninger (EXIF inkl. GPS-placering, XMP, IPTC,
 * kommentarer) fra ALLE billeder, der allerede ligger i mediebiblioteket —
 * både selve filen, den uskalerede original ("original_image"), alle de
 * mindre udgaver WordPress har lavet, og gamle backup-filer fra
 * billedredigering. Bagefter tømmes image_meta i databasen.
 * (Nye billeder fra appen renses allerede ved upload, se
 * lene_app_rens_upload() i inc/app-rest-indhold.php.)
 *
 * Sådan virker det:
 * - JPEG, PNG og WebP renses tabsfrit: metadata-blokkene klippes ud af
 *   filen, mens selve billeddata (og farveprofilen) bevares byte for byte.
 * - Har en JPEG en EXIF-retning (fx et telefonbillede taget på højkant),
 *   drejes pixelerne først med WordPress' billed-editor (GD eller Imagick,
 *   kvalitet 92), så billedet ikke ender på siden, når retningen fjernes.
 *   Filnavnet bevares, så links i indlæg virker som før; bredde/højde i
 *   vedhæftningens metadata opdateres.
 * - Hver fil skrives til en midlertidig fil i samme mappe, tjekkes (gyldigt
 *   billede, samme størrelse og format) og omdøbes så over den gamle i ét
 *   hug. Filrettigheder bevares. Intet slettes; fejl springes over og vises.
 * - Andre formater (GIF, HEIC, AVIF …) røres ikke, men vises i oversigten.
 * - Kan køres flere gange: allerede rene filer springes over.
 *
 * Kører i små portioner via admin-ajax, så det ikke rammer tidsgrænsen på
 * billigt webhotel. Der er også en WP-CLI-kommando:
 *   wp lene rens-billeder --tjek   (kun optælling)
 *   wp lene rens-billeder          (rens)
 *
 * Fjern værktøjet igen: slet if/require-linjerne til denne fil i
 * functions.php og evt. filen selv samt assets/js/rens-billeder.js. Det er
 * også nok bare at slette denne fil — functions.php tjekker, om den findes.
 * Filen indlæses kun i wp-admin og WP-CLI, aldrig på den offentlige side.
 */

defined( 'ABSPATH' ) || exit;

/** Maks. antal vedhæftninger pr. portion. */
const LENE_RENS_PORTION = 15;

/** Maks. sekunder en portion må bruge, før den stopper og svarer. */
const LENE_RENS_SEKUNDER = 8;

/** Filer over denne størrelse røres ikke (bytes). */
const LENE_RENS_MAX_FIL = 64 * 1024 * 1024;

/* -------------------------------------------------------------------------
 * Læsning af EXIF/TIFF (kun for at finde GPS og retning — intet gemmes).
 * ---------------------------------------------------------------------- */

/**
 * Finder ud af, om en TIFF/EXIF-blok indeholder GPS-placering, og hvilken
 * retning (Orientation) billedet har. Koordinaterne læses aldrig.
 *
 * @return array{gps: bool, retning: int}
 */
function lene_rens_tiff_info( string $tiff ): array {
	$info = array(
		'gps'     => false,
		'retning' => 1,
	);
	if ( strncmp( $tiff, "Exif\0\0", 6 ) === 0 ) {
		$tiff = substr( $tiff, 6 );
	}
	$laengde = strlen( $tiff );
	if ( $laengde < 8 ) {
		return $info;
	}
	$orden = substr( $tiff, 0, 2 );
	if ( 'II' === $orden ) {
		$s = 'v';
		$l = 'V';
	} elseif ( 'MM' === $orden ) {
		$s = 'n';
		$l = 'N';
	} else {
		return $info;
	}
	$u16 = function ( int $pos ) use ( $tiff, $laengde, $s ) {
		return ( $pos + 2 <= $laengde ) ? unpack( $s, substr( $tiff, $pos, 2 ) )[1] : null;
	};
	$u32 = function ( int $pos ) use ( $tiff, $laengde, $l ) {
		return ( $pos + 4 <= $laengde ) ? unpack( $l, substr( $tiff, $pos, 4 ) )[1] : null;
	};

	$ifd0 = $u32( 4 );
	$antal = null !== $ifd0 ? $u16( $ifd0 ) : null;
	if ( null === $antal || $antal > 500 ) {
		return $info;
	}
	$gps_ifd = null;
	for ( $i = 0; $i < $antal; $i++ ) {
		$post = $ifd0 + 2 + $i * 12;
		$tag  = $u16( $post );
		if ( null === $tag ) {
			break;
		}
		if ( 0x0112 === $tag ) {
			$vaerdi          = (int) $u16( $post + 8 );
			$info['retning'] = ( $vaerdi >= 1 && $vaerdi <= 8 ) ? $vaerdi : 1;
		} elseif ( 0x8825 === $tag ) {
			$gps_ifd = $u32( $post + 8 );
		}
	}
	if ( $gps_ifd ) {
		$gps_antal = $u16( $gps_ifd );
		if ( null !== $gps_antal && $gps_antal <= 500 ) {
			for ( $i = 0; $i < $gps_antal; $i++ ) {
				$tag = $u16( $gps_ifd + 2 + $i * 12 );
				// 2 = GPSLatitude, 4 = GPSLongitude.
				if ( 2 === $tag || 4 === $tag ) {
					$info['gps'] = true;
					break;
				}
			}
		}
	}
	return $info;
}

/**
 * Indeholder en XMP-blok GPS-placering?
 */
function lene_rens_xmp_har_gps( string $xmp ): bool {
	return false !== stripos( $xmp, 'GPSLatitude' ) || false !== stripos( $xmp, 'GPSLongitude' );
}

/* -------------------------------------------------------------------------
 * Tabsfri rensning pr. format. Hver funktion returnerer den rensede fil
 * som streng + hvad der blev fundet, eller WP_Error hvis filen ikke kan
 * læses sikkert (så røres den ikke).
 * ---------------------------------------------------------------------- */

/**
 * JPEG: fjerner APP1 (EXIF/XMP), APP3–APP13 (bl.a. IPTC/Photoshop), APP15,
 * APP2 der ikke er farveprofil (fx MPF-ekstrabilleder), COM-kommentarer og
 * alt efter billedets slutmarkør. APP0 (JFIF), APP2 ICC-farveprofil, APP14
 * (Adobe-farveinfo) og selve billeddata bevares byte for byte.
 *
 * @return array{data: string, fundet: string[], gps: bool, retning: int}|WP_Error
 */
function lene_rens_jpeg( string $data ) {
	$laengde = strlen( $data );
	if ( $laengde < 4 || "\xFF\xD8" !== substr( $data, 0, 2 ) ) {
		return new WP_Error( 'jpeg', 'Ikke en gyldig JPEG-fil.' );
	}
	$ud      = "\xFF\xD8";
	$pos     = 2;
	$fundet  = array();
	$gps     = false;
	$retning = 1;
	$slut    = false;
	$scan    = false;
	$icc     = '';
	// Fejl bærer med sig, om der allerede er set GPS (metadata ligger før
	// billeddata), så en beskadiget fil med GPS ikke tælles som "uden GPS".
	$fejl = function ( string $besked ) use ( &$gps ) {
		return new WP_Error( 'jpeg', $besked, array( 'gps' => $gps ) );
	};

	while ( $pos < $laengde ) {
		if ( "\xFF" !== $data[ $pos ] ) {
			return $fejl( 'Filen er beskadiget (uventede data i billedet).' );
		}
		while ( $pos < $laengde && "\xFF" === $data[ $pos ] ) {
			++$pos; // Fyld-bytes før markøren.
		}
		if ( $pos >= $laengde ) {
			break;
		}
		$markoer = ord( $data[ $pos ] );
		++$pos;

		if ( 0xD9 === $markoer ) { // EOI.
			$ud  .= "\xFF\xD9";
			$slut = true;
			break;
		}
		if ( 0x01 === $markoer || ( $markoer >= 0xD0 && $markoer <= 0xD7 ) ) {
			$ud .= "\xFF" . chr( $markoer );
			continue;
		}
		if ( $pos + 2 > $laengde ) {
			return $fejl( 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
		}
		$seg_laengde = unpack( 'n', substr( $data, $pos, 2 ) )[1];
		if ( $seg_laengde < 2 || $pos + $seg_laengde > $laengde ) {
			return $fejl( 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
		}
		$indhold = substr( $data, $pos + 2, $seg_laengde - 2 );
		$segment = "\xFF" . chr( $markoer ) . substr( $data, $pos, $seg_laengde );
		$pos    += $seg_laengde;

		if ( 0xDA === $markoer ) { // SOS: herefter kommer de komprimerede billeddata.
			$ud  .= $segment;
			$scan = true;
			$start = $pos;
			while ( true ) {
				$ff = strpos( $data, "\xFF", $pos );
				if ( false === $ff || $ff + 1 >= $laengde ) {
					return $fejl( 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
				}
				$naeste = ord( $data[ $ff + 1 ] );
				if ( 0x00 === $naeste || ( $naeste >= 0xD0 && $naeste <= 0xD7 ) ) {
					$pos = $ff + 2;
					continue;
				}
				break;
			}
			$ud .= substr( $data, $start, $ff - $start );
			$pos = $ff;
			continue;
		}

		$fjern = false;
		if ( 0xE1 === $markoer ) { // APP1.
			$fjern = true;
			if ( strncmp( $indhold, "Exif\0", 5 ) === 0 ) {
				$fundet[] = 'EXIF';
				$tiff     = lene_rens_tiff_info( $indhold );
				$gps      = $gps || $tiff['gps'];
				$retning  = $tiff['retning'];
			} else {
				$fundet[] = 'XMP';
				$gps      = $gps || lene_rens_xmp_har_gps( $indhold );
			}
		} elseif ( 0xE2 === $markoer ) { // APP2: behold kun farveprofilen.
			if ( strncmp( $indhold, "ICC_PROFILE\0", 12 ) !== 0 ) {
				$fjern    = true;
				$fundet[] = 'APP2';
			} else {
				$icc .= $segment;
			}
		} elseif ( 0xED === $markoer ) {
			$fjern    = true;
			$fundet[] = 'IPTC';
		} elseif ( ( $markoer >= 0xE3 && $markoer <= 0xEC ) || 0xEF === $markoer ) {
			$fjern    = true;
			$fundet[] = 'APP' . ( $markoer - 0xE0 );
		} elseif ( 0xFE === $markoer ) {
			$fjern    = true;
			$fundet[] = 'kommentar';
		}

		if ( ! $fjern ) {
			$ud .= $segment;
		}
	}

	if ( ! $slut || ! $scan ) {
		return $fejl( 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
	}
	if ( $pos < $laengde ) {
		// Data efter slutmarkøren, fx et ekstra billede fra telefonen med egen EXIF.
		$rest     = substr( $data, $pos );
		$fundet[] = 'ekstra data';
		if ( preg_match( '/GPSLatitude|GPSLongitude/i', $rest ) ) {
			$gps = true;
		} elseif ( false !== ( $p = strpos( $rest, "\xFF\xD8\xFF" ) ) ) {
			$indre = lene_rens_jpeg( substr( $rest, $p ) );
			if ( is_array( $indre ) && $indre['gps'] ) {
				$gps = true;
			}
		}
	}

	return array(
		'data'    => $ud,
		'fundet'  => array_values( array_unique( $fundet ) ),
		'gps'     => $gps,
		'retning' => $retning,
		'icc'     => $icc,
	);
}

/**
 * PNG: fjerner tekst-, EXIF- og tidsstempel-chunks (tEXt, iTXt, zTXt,
 * eXIf, tIME) og alt efter IEND. Resten bevares byte for byte.
 *
 * @return array{data: string, fundet: string[], gps: bool, retning: int}|WP_Error
 */
function lene_rens_png( string $data ) {
	$signatur = "\x89PNG\r\n\x1a\n";
	if ( strncmp( $data, $signatur, 8 ) !== 0 ) {
		return new WP_Error( 'png', 'Ikke en gyldig PNG-fil.' );
	}
	$laengde = strlen( $data );
	$ud      = $signatur;
	$pos     = 8;
	$fundet  = array();
	$gps     = false;
	$slut    = false;
	$fjernes = array( 'tEXt', 'iTXt', 'zTXt', 'eXIf', 'tIME' );

	while ( $pos + 12 <= $laengde ) {
		$chunk_laengde = unpack( 'N', substr( $data, $pos, 4 ) )[1];
		$type          = substr( $data, $pos + 4, 4 );
		if ( $chunk_laengde > $laengde - $pos - 12 ) {
			return new WP_Error( 'png', 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
		}
		$hel = substr( $data, $pos, 12 + $chunk_laengde );
		if ( in_array( $type, $fjernes, true ) ) {
			$indhold  = substr( $data, $pos + 8, $chunk_laengde );
			$fundet[] = $type;
			if ( 'eXIf' === $type ) {
				$gps = $gps || lene_rens_tiff_info( $indhold )['gps'];
			} elseif ( 'iTXt' === $type ) {
				$gps = $gps || lene_rens_xmp_har_gps( $indhold );
			}
		} else {
			$ud .= $hel;
		}
		$pos += 12 + $chunk_laengde;
		if ( 'IEND' === $type ) {
			$slut = true;
			break;
		}
	}
	if ( ! $slut ) {
		return new WP_Error( 'png', 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
	}
	if ( $pos < $laengde ) {
		$fundet[] = 'ekstra data';
	}

	return array(
		'data'    => $ud,
		'fundet'  => array_values( array_unique( $fundet ) ),
		'gps'     => $gps,
		// PNG/WebP drejes ikke (WordPress gør det heller ikke ved upload).
		'retning' => 1,
	);
}

/**
 * WebP: fjerner EXIF- og XMP-chunks i RIFF-containeren, nulstiller de
 * tilhørende flag i VP8X og retter RIFF-størrelsen. Billeddata bevares.
 *
 * @return array{data: string, fundet: string[], gps: bool, retning: int}|WP_Error
 */
function lene_rens_webp( string $data ) {
	if ( strlen( $data ) < 20 || 'RIFF' !== substr( $data, 0, 4 ) || 'WEBP' !== substr( $data, 8, 4 ) ) {
		return new WP_Error( 'webp', 'Ikke en gyldig WebP-fil.' );
	}
	$riff_slut = 8 + unpack( 'V', substr( $data, 4, 4 ) )[1];
	$laengde   = strlen( $data );
	if ( $riff_slut > $laengde ) {
		return new WP_Error( 'webp', 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
	}
	$chunks = '';
	$pos    = 12;
	$fundet = array();
	$gps    = false;
	$vp8x   = null; // Position af VP8X-flagbyten i $chunks.
	$billede = false;

	while ( $pos + 8 <= $riff_slut ) {
		$type          = substr( $data, $pos, 4 );
		$chunk_laengde = unpack( 'V', substr( $data, $pos + 4, 4 ) )[1];
		$fyld          = $chunk_laengde % 2;
		if ( $pos + 8 + $chunk_laengde > $riff_slut ) {
			return new WP_Error( 'webp', 'Filen er ikke hel (den er blevet afbrudt undervejs).' );
		}
		$indhold = substr( $data, $pos + 8, $chunk_laengde );
		if ( 'EXIF' === $type ) {
			$fundet[] = 'EXIF';
			$gps      = $gps || lene_rens_tiff_info( $indhold )['gps'];
		} elseif ( 'XMP ' === $type ) {
			$fundet[] = 'XMP';
			$gps      = $gps || lene_rens_xmp_har_gps( $indhold );
		} else {
			if ( 'VP8X' === $type ) {
				$vp8x = strlen( $chunks ) + 8;
			}
			if ( in_array( $type, array( 'VP8 ', 'VP8L', 'ANMF' ), true ) ) {
				$billede = true;
			}
			$chunks .= substr( $data, $pos, 8 + $chunk_laengde + $fyld );
		}
		$pos += 8 + $chunk_laengde + $fyld;
	}
	if ( ! $billede ) {
		return new WP_Error( 'webp', 'WebP-filen indeholder ingen billeddata.' );
	}
	if ( null !== $vp8x && strlen( $chunks ) > $vp8x ) {
		$flag = ord( $chunks[ $vp8x ] );
		if ( $flag & 0x0C ) {
			if ( ! $fundet ) {
				$fundet[] = 'VP8X-flag';
			}
			$chunks[ $vp8x ] = chr( $flag & ~0x0C ); // 0x08 = EXIF, 0x04 = XMP.
		}
	}
	if ( $riff_slut < $laengde ) {
		$fundet[] = 'ekstra data';
	}
	$ud = 'RIFF' . pack( 'V', 4 + strlen( $chunks ) ) . 'WEBP' . $chunks;

	return array(
		'data'    => $ud,
		'fundet'  => array_values( array_unique( $fundet ) ),
		'gps'     => $gps,
		'retning' => 1,
	);
}

/**
 * Kører den rigtige rensning ud fra filens indhold (ikke filnavnet).
 *
 * @return array|WP_Error|null Null = formatet understøttes ikke.
 */
function lene_rens_data( string $data ) {
	if ( strncmp( $data, "\xFF\xD8", 2 ) === 0 ) {
		$res  = lene_rens_jpeg( $data );
		$mime = 'image/jpeg';
	} elseif ( strncmp( $data, "\x89PNG", 4 ) === 0 ) {
		$res  = lene_rens_png( $data );
		$mime = 'image/png';
	} elseif ( strncmp( $data, 'RIFF', 4 ) === 0 && substr( $data, 8, 4 ) === 'WEBP' ) {
		$res  = lene_rens_webp( $data );
		$mime = 'image/webp';
	} else {
		return null;
	}
	if ( is_array( $res ) ) {
		$res['mime'] = $mime;
	}
	return $res;
}

/* -------------------------------------------------------------------------
 * Filhåndtering.
 * ---------------------------------------------------------------------- */

/**
 * Sletter midlertidige filer, som en tidligere kørsel efterlod, hvis
 * serveren blev afbrudt midt i et billede (fx tidsgrænse). De kan være en
 * kopi af billedet med GPS i behold. Kun vores egne navne, og kun filer
 * ældre end 10 minutter, så en kørsel i gang ikke forstyrres.
 */
function lene_rens_ryd_gamle_tmp( string $mappe ): void {
	static $ryddet = array();
	if ( isset( $ryddet[ $mappe ] ) ) {
		return;
	}
	$ryddet[ $mappe ] = true;
	foreach ( (array) glob( $mappe . '/.lene-rens-*' ) as $fil ) {
		if ( preg_match( '/^\.lene-rens-[A-Za-z0-9]{10}(-[0-9]+)?\.(tmp|jpg)$/', wp_basename( $fil ) )
			&& is_file( $fil ) && ( time() - (int) @filemtime( $fil ) ) > 600 ) {
			@unlink( $fil );
		}
	}
}

/**
 * Skriver $data til en midlertidig fil i samme mappe, tjekker den og
 * omdøber den over $sti. Filrettighederne bevares.
 *
 * @param array $forventet array( bredde, højde, mime ).
 * @return true|WP_Error
 */
function lene_rens_erstat_fil( string $sti, string $data, array $forventet ) {
	lene_rens_ryd_gamle_tmp( dirname( $sti ) );
	$rettigheder = @fileperms( $sti );
	$tmp         = dirname( $sti ) . '/.lene-rens-' . wp_generate_password( 10, false ) . '.tmp';

	$skrevet = @file_put_contents( $tmp, $data, LOCK_EX );
	if ( strlen( $data ) !== $skrevet ) {
		@unlink( $tmp );
		return new WP_Error( 'skriv', 'Kunne ikke skrive i mappen (mangler skriveadgang?).' );
	}

	$tjek = @getimagesize( $tmp );
	if ( ! $tjek || (int) $tjek[0] !== (int) $forventet[0] || (int) $tjek[1] !== (int) $forventet[1] || $tjek['mime'] !== $forventet[2] ) {
		@unlink( $tmp );
		return new WP_Error( 'tjek', 'Det rensede billede bestod ikke kontrollen — originalen er ikke rørt.' );
	}
	$igen = lene_rens_data( $data );
	if ( ! is_array( $igen ) || $igen['fundet'] ) {
		@unlink( $tmp );
		return new WP_Error( 'tjek', 'Det rensede billede bestod ikke kontrollen — originalen er ikke rørt.' );
	}

	if ( false !== $rettigheder ) {
		@chmod( $tmp, $rettigheder & 0777 );
	}
	if ( ! @rename( $tmp, $sti ) ) {
		@unlink( $tmp );
		return new WP_Error( 'skriv', 'Kunne ikke erstatte filen.' );
	}
	clearstatcache( true, $sti );
	return true;
}

/**
 * Drejer en JPEG efter dens EXIF-retning med WordPress' billed-editor og
 * returnerer de nye bytes (stadig med evt. metadata, som renses bagefter).
 *
 * @return string|WP_Error
 */
function lene_rens_drej_jpeg( string $sti, int $retning ) {
	$editor = wp_get_image_editor( $sti );
	if ( is_wp_error( $editor ) ) {
		return new WP_Error( 'drej', 'Serveren kunne ikke åbne billedet for at dreje det.' );
	}
	$retning_filter = function () use ( $retning ) {
		return $retning;
	};
	add_filter( 'wp_image_maybe_exif_rotate', $retning_filter, 999 );
	$drejet = $editor->maybe_exif_rotate();
	remove_filter( 'wp_image_maybe_exif_rotate', $retning_filter, 999 );
	if ( true !== $drejet ) {
		return new WP_Error( 'drej', 'Billedet kunne ikke drejes.' );
	}
	$editor->set_quality( 92 );

	lene_rens_ryd_gamle_tmp( dirname( $sti ) );
	$tmp  = dirname( $sti ) . '/.lene-rens-' . wp_generate_password( 10, false ) . '.jpg';
	$gemt = $editor->save( $tmp, 'image/jpeg' );
	if ( is_wp_error( $gemt ) || empty( $gemt['path'] ) || ! is_readable( $gemt['path'] ) ) {
		if ( ! is_wp_error( $gemt ) && ! empty( $gemt['path'] ) ) {
			@unlink( $gemt['path'] );
		}
		@unlink( $tmp );
		return new WP_Error( 'drej', 'Det drejede billede kunne ikke gemmes.' );
	}
	$data = file_get_contents( $gemt['path'] );
	@unlink( $gemt['path'] );
	if ( false === $data || '' === $data ) {
		return new WP_Error( 'drej', 'Det drejede billede kunne ikke læses.' );
	}
	return $data;
}

/**
 * Renser (eller med $tjek=true: undersøger) én fil.
 *
 * @return array{status: string, gps: bool, besked: string}
 *   status: ren | renset | drejet | beskidt (kun tjek) | andet | fejl | mangler
 */
function lene_rens_fil( string $sti, bool $tjek ): array {
	$svar = array(
		'status' => 'ren',
		'gps'    => false,
		'besked' => '',
	);
	if ( ! is_file( $sti ) ) {
		$svar['status'] = 'mangler';
		return $svar;
	}
	$stoerrelse = filesize( $sti );
	if ( false === $stoerrelse || $stoerrelse > LENE_RENS_MAX_FIL ) {
		$svar['status'] = 'fejl';
		$svar['besked'] = 'Filen er for stor til at blive renset her.';
		return $svar;
	}
	$data = file_get_contents( $sti );
	if ( false === $data ) {
		$svar['status'] = 'fejl';
		$svar['besked'] = 'Filen kunne ikke læses.';
		return $svar;
	}

	$analyse = lene_rens_data( $data );
	if ( null === $analyse ) {
		$svar['status'] = 'andet';
		return $svar;
	}
	if ( is_wp_error( $analyse ) ) {
		$fejl_data      = $analyse->get_error_data();
		$svar['status'] = 'fejl';
		$svar['gps']    = ! empty( $fejl_data['gps'] ) || (bool) preg_match( '/GPSLatitude|GPSLongitude/i', $data );
		$svar['besked'] = $analyse->get_error_message() . ( $svar['gps'] ? ' Den indeholder stadig GPS-placering.' : '' );
		return $svar;
	}
	$svar['gps'] = $analyse['gps'];
	$drej        = 'image/jpeg' === $analyse['mime'] && $analyse['retning'] > 1;
	if ( ! $analyse['fundet'] && ! $drej ) {
		return $svar; // Allerede ren.
	}
	if ( $tjek ) {
		$svar['status'] = 'beskidt';
		return $svar;
	}

	$foer = @getimagesize( $sti );
	if ( ! $foer ) {
		$svar['status'] = 'fejl';
		$svar['besked'] = 'Filen kunne ikke læses som billede.';
		return $svar;
	}
	$forventet = array( $foer[0], $foer[1], $foer['mime'] );

	if ( $drej ) {
		$retning      = $analyse['retning'];
		$original_icc = $analyse['icc'];
		$drejet_data = lene_rens_drej_jpeg( $sti, $retning );
		if ( is_wp_error( $drejet_data ) ) {
			$svar['status'] = 'fejl';
			$svar['besked'] = $drejet_data->get_error_message();
			return $svar;
		}
		$analyse = lene_rens_data( $drejet_data );
		if ( ! is_array( $analyse ) || 'image/jpeg' !== $analyse['mime'] ) {
			$svar['status'] = 'fejl';
			$svar['besked'] = 'Det drejede billede kunne ikke renses.';
			return $svar;
		}
		// GD smider farveprofilen væk — sæt originalens ind igen (vigtigt for
		// fx iPhone-billeder i Display P3), lige efter SOI/JFIF.
		if ( '' !== $original_icc && '' === $analyse['icc'] ) {
			$indsaet = 2;
			if ( "\xFF\xE0" === substr( $analyse['data'], 2, 2 ) ) {
				$indsaet = 4 + unpack( 'n', substr( $analyse['data'], 4, 2 ) )[1];
			}
			$analyse['data'] = substr( $analyse['data'], 0, $indsaet ) . $original_icc . substr( $analyse['data'], $indsaet );
		}
		// Retning 5–8 er en kvart omgang: bredde og højde bytter plads.
		if ( $retning >= 5 ) {
			$forventet = array( $foer[1], $foer[0], 'image/jpeg' );
		}
	}

	$resultat = lene_rens_erstat_fil( $sti, $analyse['data'], $forventet );
	if ( is_wp_error( $resultat ) ) {
		$svar['status'] = 'fejl';
		$svar['besked'] = $resultat->get_error_message();
		return $svar;
	}
	$svar['status'] = $drej ? 'drejet' : 'renset';
	return $svar;
}

/* -------------------------------------------------------------------------
 * Vedhæftninger.
 * ---------------------------------------------------------------------- */

/**
 * Alle filer på disken, der hører til en billed-vedhæftning, som
 * array( sti => rolle ). Kun filer inde i uploads-mappen tages med.
 */
function lene_rens_filer_for( int $id ): array {
	$hoved = get_attached_file( $id, true );
	if ( ! $hoved ) {
		return array();
	}
	$mappe = dirname( $hoved );
	$filer = array( $hoved => 'hoved' );
	$meta  = wp_get_attachment_metadata( $id, true );

	if ( function_exists( 'wp_get_original_image_path' ) ) {
		$original = wp_get_original_image_path( $id, true );
		if ( $original && $original !== $hoved ) {
			$filer[ $original ] = 'original';
		}
	}
	if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
		foreach ( $meta['sizes'] as $navn => $udgave ) {
			if ( ! empty( $udgave['file'] ) ) {
				$filer[ $mappe . '/' . wp_basename( $udgave['file'] ) ] = 'udgave:' . $navn;
			}
			if ( ! empty( $udgave['sources'] ) && is_array( $udgave['sources'] ) ) {
				foreach ( $udgave['sources'] as $kilde ) {
					if ( ! empty( $kilde['file'] ) ) {
						$filer[ $mappe . '/' . wp_basename( $kilde['file'] ) ] = 'kilde';
					}
				}
			}
		}
	}
	// Gamle udgaver gemt af WordPress' billedredigering (beskær/drej i wp-admin).
	$backup = get_post_meta( $id, '_wp_attachment_backup_sizes', true );
	if ( is_array( $backup ) ) {
		foreach ( $backup as $udgave ) {
			if ( is_array( $udgave ) && ! empty( $udgave['file'] ) ) {
				$sti = $mappe . '/' . wp_basename( $udgave['file'] );
				if ( ! isset( $filer[ $sti ] ) ) {
					$filer[ $sti ] = 'backup';
				}
			}
		}
	}

	$uploads = wp_get_upload_dir();
	$basis   = realpath( $uploads['basedir'] );
	$godkendt = array();
	foreach ( $filer as $sti => $rolle ) {
		$rigtig = realpath( $sti );
		if ( ! $rigtig ) {
			$godkendt[ $sti ] = $rolle; // Mangler — rapporteres som "mangler".
			continue;
		}
		if ( $basis && strpos( $rigtig, $basis . DIRECTORY_SEPARATOR ) === 0 ) {
			$godkendt[ $rigtig ] = $rolle;
		}
	}
	return $godkendt;
}

/**
 * Har image_meta i databasen noget indhold (kamera, tidspunkt, titel …)?
 */
function lene_rens_har_image_meta( $meta ): bool {
	if ( ! is_array( $meta ) || empty( $meta['image_meta'] ) || ! is_array( $meta['image_meta'] ) ) {
		return false;
	}
	foreach ( $meta['image_meta'] as $vaerdi ) {
		if ( ! empty( $vaerdi ) && '0' !== $vaerdi ) {
			return true;
		}
	}
	return false;
}

/**
 * Renser (eller undersøger) én billed-vedhæftning med alle dens filer.
 */
function lene_rens_vedhaeftning( int $id, bool $tjek ): array {
	$ud = array(
		'navn'       => '',
		'filer'      => array(),
		'image_meta' => false,
	);
	$filer = lene_rens_filer_for( $id );
	$hoved = array_search( 'hoved', $filer, true );
	$ud['navn'] = $hoved ? wp_basename( $hoved ) : ( '#' . $id );

	$aendret = false;
	foreach ( $filer as $sti => $rolle ) {
		$resultat         = lene_rens_fil( $sti, $tjek );
		$resultat['navn'] = wp_basename( $sti );
		$resultat['rolle'] = $rolle;
		$ud['filer'][]    = $resultat;
		if ( 'drejet' === $resultat['status'] ) {
			$aendret = true;
		}
	}

	$meta             = wp_get_attachment_metadata( $id, true );
	$ud['image_meta'] = lene_rens_har_image_meta( $meta );
	if ( ! $tjek && is_array( $meta ) && ( $ud['image_meta'] || $aendret ) ) {
		if ( $ud['image_meta'] && function_exists( 'lene_app_tom_billede_meta' ) ) {
			$meta['image_meta'] = lene_app_tom_billede_meta( $meta['image_meta'] );
		}
		if ( $aendret ) {
			// Drejede filer har byttet om på bredde og højde.
			$mappe = $hoved ? dirname( $hoved ) : '';
			if ( $hoved && ( $dim = @getimagesize( $hoved ) ) ) {
				$meta['width']  = (int) $dim[0];
				$meta['height'] = (int) $dim[1];
			}
			if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				foreach ( $meta['sizes'] as $navn => $udgave ) {
					if ( empty( $udgave['file'] ) ) {
						continue;
					}
					$dim = @getimagesize( $mappe . '/' . wp_basename( $udgave['file'] ) );
					if ( $dim ) {
						$meta['sizes'][ $navn ]['width']  = (int) $dim[0];
						$meta['sizes'][ $navn ]['height'] = (int) $dim[1];
					}
				}
			}
		}
		wp_update_attachment_metadata( $id, $meta );
	}
	return $ud;
}

/**
 * ID'er på alle billed-vedhæftninger efter $efter, i stigende rækkefølge.
 */
function lene_rens_hent_ider( int $efter, int $antal ): array {
	global $wpdb;
	return array_map(
		'intval',
		$wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d",
				'image/%',
				$efter,
				$antal
			)
		)
	);
}

function lene_rens_antal_billeder(): int {
	global $wpdb;
	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s",
			'image/%'
		)
	);
}

/**
 * Tom optælling — samme nøgler bruges af admin-siden og WP-CLI.
 */
function lene_rens_tom_taelling(): array {
	return array(
		'billeder'       => 0, // Vedhæftninger gennemgået.
		'billeder_gps'   => 0, // Vedhæftninger hvor mindst én fil har GPS.
		'billeder_meta'  => 0, // Vedhæftninger med metadata (filer eller database).
		'filer'          => 0,
		'filer_gps'      => 0,
		'filer_meta'     => 0, // Filer med metadata (inkl. dem med GPS).
		'renset'         => 0,
		'drejet'         => 0,
		'allerede_rene'  => 0,
		'fejl'           => 0,
		'andet'          => 0,
		'mangler'        => 0,
		'image_meta'     => 0,
	);
}

/**
 * Lægger resultatet for én vedhæftning ind i optællingen og listerne.
 */
function lene_rens_saml( array &$taelling, array &$lister, array $res ): void {
	++$taelling['billeder'];
	$gps  = false;
	$meta = $res['image_meta'];
	foreach ( $res['filer'] as $fil ) {
		if ( 'mangler' === $fil['status'] ) {
			++$taelling['mangler'];
			continue;
		}
		++$taelling['filer'];
		if ( $fil['gps'] ) {
			++$taelling['filer_gps'];
			$gps  = true;
			$meta = true;
		}
		switch ( $fil['status'] ) {
			case 'ren':
				++$taelling['allerede_rene'];
				break;
			case 'beskidt':
				++$taelling['filer_meta'];
				$meta = true;
				break;
			case 'renset':
				++$taelling['filer_meta'];
				++$taelling['renset'];
				$meta = true;
				break;
			case 'drejet':
				++$taelling['filer_meta'];
				++$taelling['renset'];
				++$taelling['drejet'];
				$meta = true;
				break;
			case 'andet':
				++$taelling['andet'];
				// Kun hovedfilen på listen, ikke hver mindre udgave.
				if ( 'hoved' === $fil['rolle'] ) {
					$lister['andet'][] = $fil['navn'];
				}
				break;
			case 'fejl':
				++$taelling['fejl'];
				$lister['fejl'][] = $fil['navn'] . ': ' . $fil['besked'];
				break;
		}
	}
	if ( $res['image_meta'] ) {
		++$taelling['image_meta'];
	}
	if ( $gps ) {
		++$taelling['billeder_gps'];
		$lister['gps'][] = $res['navn'];
	}
	if ( $meta ) {
		++$taelling['billeder_meta'];
	}
}

/**
 * Behandler én portion. Stopper efter LENE_RENS_PORTION vedhæftninger
 * eller LENE_RENS_SEKUNDER sekunder, hvad der kommer først.
 */
function lene_rens_portion( int $efter, bool $tjek, int $antal = LENE_RENS_PORTION ): array {
	if ( function_exists( 'wp_raise_memory_limit' ) ) {
		wp_raise_memory_limit( 'image' );
	}
	$start    = microtime( true );
	$taelling = lene_rens_tom_taelling();
	$lister   = array(
		'gps'   => array(),
		'fejl'  => array(),
		'andet' => array(),
	);
	$ider  = lene_rens_hent_ider( $efter, max( 1, min( LENE_RENS_PORTION, $antal ) ) );
	$sidst = $efter;
	foreach ( $ider as $id ) {
		lene_rens_saml( $taelling, $lister, lene_rens_vedhaeftning( $id, $tjek ) );
		$sidst = $id;
		if ( microtime( true ) - $start > LENE_RENS_SEKUNDER ) {
			break;
		}
	}
	$faerdig = ! lene_rens_hent_ider( $sidst, 1 );
	if ( $faerdig && ! $tjek ) {
		update_option( 'lene_rens_billeder_sidst', time(), false );
	}
	return array(
		'sidste_id' => $sidst,
		'faerdig'   => $faerdig,
		'taelling'  => $taelling,
		'lister'    => $lister,
	);
}

/* -------------------------------------------------------------------------
 * Admin-siden (Værktøjer → Rens billeder).
 * ---------------------------------------------------------------------- */

function lene_rens_menu() {
	add_management_page(
		'Rens billeder',
		'Rens billeder',
		'manage_options',
		'lene-rens-billeder',
		'lene_rens_render_side'
	);
}
add_action( 'admin_menu', 'lene_rens_menu' );

function lene_rens_admin_assets( string $hook ) {
	if ( 'tools_page_lene-rens-billeder' !== $hook ) {
		return;
	}
	$version = wp_get_theme()->get( 'Version' ) ?: '1.0';
	wp_enqueue_style( 'lene-sadmin', get_theme_file_uri( 'assets/css/sadmin.css' ), array(), $version );
	if ( function_exists( 'lene_admin_sadmin_farver' ) ) {
		$css = ':root{';
		foreach ( lene_admin_sadmin_farver() as $noegle => $vaerdi ) {
			$css .= esc_html( $noegle ) . ':' . esc_html( $vaerdi ) . ';';
		}
		$css .= '}';
		wp_add_inline_style( 'lene-sadmin', $css );
	}

	$js = get_theme_file_path( 'assets/js/rens-billeder.js' );
	wp_enqueue_script( 'lene-rens-billeder', get_theme_file_uri( 'assets/js/rens-billeder.js' ), array(), file_exists( $js ) ? filemtime( $js ) : $version, true );
	wp_localize_script(
		'lene-rens-billeder',
		'leneRensBilleder',
		array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'lene_rens_billeder' ),
			'antal'   => lene_rens_antal_billeder(),
		)
	);
}
add_action( 'admin_enqueue_scripts', 'lene_rens_admin_assets' );

function lene_rens_render_side() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$sidst = (int) get_option( 'lene_rens_billeder_sidst', 0 );
	?>
	<div class="wrap sadmin">
		<div class="sadmin-header">
			<div>
				<p class="sadmin-header__eyebrow">Engangsværktøj</p>
				<h1>Rens billeder</h1>
				<p>Billeder fra telefoner og kameraer gemmer ofte skjulte oplysninger i selve filen — fx <strong>hvor</strong> billedet er taget (GPS), hvornår, og hvilken telefon. Her kan du fjerne de oplysninger fra alle billeder, der allerede ligger på hjemmesiden. Selve billederne ser ud præcis som før, og links til dem virker stadig.</p>
			</div>
		</div>

		<div class="sadmin-card">
			<h2>1. Tjek billederne</h2>
			<p class="sadmin-card__intro">Tjekket ændrer ingenting — det tæller bare, hvor mange billeder der har skjulte oplysninger. Der er <strong id="lene-rens-antal"><?php echo esc_html( number_format_i18n( lene_rens_antal_billeder() ) ); ?></strong> billeder i mediebiblioteket.</p>
			<p><button type="button" class="button button-secondary" id="lene-rens-tjek">Tjek billederne</button></p>
		</div>

		<div class="sadmin-card">
			<h2>2. Rens billederne</h2>
			<p class="sadmin-card__intro">Fjerner de skjulte oplysninger fra alle billeder. Det kan tage et par minutter, hvis der er mange billeder — lad siden stå åben, til der står "Færdig". Går noget galt undervejs, kan du bare trykke igen; billeder, der allerede er renset, springes over.</p>
			<p><button type="button" class="button button-primary" id="lene-rens-start">Rens alle billeder</button></p>
			<?php if ( $sidst ) : ?>
				<p class="sadmin-card__intro">Sidst renset: <?php echo esc_html( wp_date( 'j. F Y \k\l. H:i', $sidst ) ); ?>.</p>
			<?php endif; ?>
		</div>

		<div class="sadmin-card" id="lene-rens-status" hidden>
			<h2 id="lene-rens-overskrift">Arbejder …</h2>
			<p><progress id="lene-rens-fremdrift" max="100" value="0" style="width:100%;height:18px;"></progress></p>
			<p id="lene-rens-tekst" aria-live="polite"></p>
			<div id="lene-rens-resultat"></div>
		</div>

		<div class="sadmin-card">
			<h2>Når du er færdig</h2>
			<p class="sadmin-card__intro">Billeder, der lægges op fra telefon-appen, bliver allerede renset automatisk. Billeder, du selv lægger op her i wp-admin under Medier, bliver <strong>ikke</strong> renset automatisk — tag dem fra appen, eller sig til, hvis det skal laves. Når alle de gamle billeder er renset, er der ikke brug for dette værktøj mere — sig det til den, der vedligeholder hjemmesiden, så fjerner de det (det er én linje i temaets functions.php).</p>
		</div>
	</div>
	<?php
}

/**
 * Admin-ajax: én portion af "tjek" eller "rens".
 */
function lene_rens_ajax() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'besked' => 'Du har ikke adgang til at gøre dette.' ), 403 );
	}
	check_ajax_referer( 'lene_rens_billeder', 'nonce' );
	$tjek  = isset( $_POST['tilstand'] ) && 'tjek' === sanitize_key( wp_unslash( $_POST['tilstand'] ) );
	$efter = isset( $_POST['efter'] ) ? absint( wp_unslash( $_POST['efter'] ) ) : 0;
	$antal = isset( $_POST['antal'] ) ? absint( wp_unslash( $_POST['antal'] ) ) : LENE_RENS_PORTION;

	// Gik serveren ned på samme billede flere gange (fx for lidt hukommelse
	// til et meget stort billede), springer browseren det over og går videre.
	if ( ! empty( $_POST['spring_over'] ) ) {
		$ider     = lene_rens_hent_ider( $efter, 1 );
		$id       = $ider ? $ider[0] : $efter;
		$fil      = get_attached_file( $id, true );
		$taelling = lene_rens_tom_taelling();
		++$taelling['billeder'];
		++$taelling['fejl'];
		wp_send_json_success(
			array(
				'sidste_id' => $id,
				'faerdig'   => ! lene_rens_hent_ider( $id, 1 ),
				'taelling'  => $taelling,
				'lister'    => array(
					'gps'   => array(),
					'andet' => array(),
					'fejl'  => array( ( $fil ? wp_basename( $fil ) : '#' . $id ) . ': serveren gik i stå under dette billede (måske for stort) — sprunget over.' ),
				),
			)
		);
	}

	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 60 );
	}
	wp_send_json_success( lene_rens_portion( $efter, $tjek, $antal ) );
}
add_action( 'wp_ajax_lene_rens_billeder', 'lene_rens_ajax' );

/* -------------------------------------------------------------------------
 * WP-CLI: wp lene rens-billeder [--tjek]
 * ---------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Fjerner EXIF/GPS/XMP/IPTC fra alle billeder i mediebiblioteket.
	 *
	 * ## OPTIONS
	 *
	 * [--tjek]
	 * : Tæl kun op — ændr ingenting.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lene rens-billeder --tjek
	 *     wp lene rens-billeder
	 */
	$lene_rens_cli = function ( $args, $assoc ) {
		$tjek     = ! empty( $assoc['tjek'] );
		$taelling = lene_rens_tom_taelling();
		$lister   = array(
			'gps'   => array(),
			'fejl'  => array(),
			'andet' => array(),
		);
		$efter    = 0;
		$i        = 0;
		$total    = lene_rens_antal_billeder();
		$fremdrift = \WP_CLI\Utils\make_progress_bar( $tjek ? 'Tjekker billeder' : 'Renser billeder', $total );
		do {
			$svar = lene_rens_portion( $efter, $tjek );
			foreach ( $svar['taelling'] as $k => $v ) {
				$taelling[ $k ] += $v;
			}
			foreach ( $svar['lister'] as $k => $v ) {
				$lister[ $k ] = array_merge( $lister[ $k ], $v );
			}
			for ( $j = 0; $j < $svar['taelling']['billeder']; $j++ ) {
				$fremdrift->tick();
			}
			$efter = $svar['sidste_id'];
			if ( ++$i > 100000 ) {
				break;
			}
		} while ( ! $svar['faerdig'] );
		$fremdrift->finish();

		foreach ( $taelling as $k => $v ) {
			WP_CLI::log( sprintf( '%-15s %d', $k, $v ) );
		}
		if ( $lister['gps'] ) {
			WP_CLI::log( 'Billeder med GPS: ' . implode( ', ', $lister['gps'] ) );
		}
		if ( $lister['andet'] ) {
			WP_CLI::log( 'Andre formater (ikke rørt): ' . implode( ', ', $lister['andet'] ) );
		}
		foreach ( $lister['fejl'] as $fejl ) {
			WP_CLI::warning( $fejl );
		}
		if ( $taelling['fejl'] ) {
			WP_CLI::error( $tjek ? 'Tjek færdigt, men nogle filer kunne ikke læses.' : 'Færdig, men nogle filer kunne ikke renses.', false );
		} else {
			WP_CLI::success( $tjek ? 'Tjek færdigt.' : 'Alle billeder er renset.' );
		}
	};
	WP_CLI::add_command( 'lene rens-billeder', $lene_rens_cli );
}
