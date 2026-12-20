/**
 * Værktøjer → Rens billeder: kører "tjek" eller "rens" i små portioner
 * via admin-ajax (se inc/rens-billeder.php) og viser fremdrift og en
 * samlet opsummering. Ingen build-trin — almindelig JavaScript.
 */
( function () {
	'use strict';

	var cfg = window.leneRensBilleder;
	if ( ! cfg ) {
		return;
	}

	var knapTjek = document.getElementById( 'lene-rens-tjek' );
	var knapRens = document.getElementById( 'lene-rens-start' );
	var boks = document.getElementById( 'lene-rens-status' );
	var overskrift = document.getElementById( 'lene-rens-overskrift' );
	var fremdrift = document.getElementById( 'lene-rens-fremdrift' );
	var tekst = document.getElementById( 'lene-rens-tekst' );
	var resultat = document.getElementById( 'lene-rens-resultat' );
	var korer = false;
	var antal = parseInt( cfg.antal, 10 ) || 0;

	function el( tag, indhold ) {
		var e = document.createElement( tag );
		if ( indhold !== undefined ) {
			e.textContent = indhold;
		}
		return e;
	}

	// "1 fil" / "2 filer".
	function n( tal, ental, flertal ) {
		return tal + ' ' + ( tal === 1 ? ental : flertal );
	}

	function liste( titel, navne, max ) {
		var div = el( 'div' );
		div.appendChild( el( 'p', titel ) );
		var ul = el( 'ul' );
		ul.style.listStyle = 'disc';
		ul.style.marginLeft = '20px';
		navne.slice( 0, max ).forEach( function ( n ) {
			ul.appendChild( el( 'li', n ) );
		} );
		if ( navne.length > max ) {
			ul.appendChild( el( 'li', '… og ' + ( navne.length - max ) + ' flere' ) );
		}
		div.appendChild( ul );
		return div;
	}

	function opsummer( tjek, t, l ) {
		resultat.textContent = '';
		var linjer = [];
		if ( tjek ) {
			linjer.push( n( t.billeder, 'billede', 'billeder' ) + ' er tjekket (' + n( t.filer, 'fil', 'filer' ) + ' i alt, inkl. de mindre udgaver).' );
			linjer.push( n( t.billeder_gps, 'billede', 'billeder' ) + ' indeholder GPS-placering (hvor billedet er taget).' );
			linjer.push( n( t.billeder_meta, 'billede', 'billeder' ) + ' indeholder skjulte oplysninger i alt (kamera, tidspunkt o.l.).' );
			if ( t.billeder_meta === 0 ) {
				linjer.push( 'Alle billeder er allerede rene — der er intet at gøre.' );
			} else {
				linjer.push( 'Tryk på "Rens alle billeder" for at fjerne oplysningerne.' );
			}
		} else {
			linjer.push( n( t.billeder, 'billede', 'billeder' ) + ' er gennemgået (' + n( t.filer, 'fil', 'filer' ) + ' i alt, inkl. de mindre udgaver).' );
			linjer.push( n( t.renset, 'fil', 'filer' ) + ' er renset' + ( t.drejet ? ', heraf ' + t.drejet + ' drejet, så de vender rigtigt' : '' ) + '.' );
			linjer.push( n( t.allerede_rene, 'fil', 'filer' ) + ( t.allerede_rene === 1 ? ' var allerede ren' : ' var allerede rene' ) + ' og blev ikke rørt.' );
			if ( t.fejl === 0 ) {
				linjer.push( 'Alt gik godt. Værktøjet kan nu fjernes — se nederst på siden.' );
			}
		}
		if ( t.andet ) {
			linjer.push( n( t.andet, 'fil', 'filer' ) + ' er i et andet format end JPG, PNG og WebP og er ikke blevet rørt. GIF-billeder har normalt ingen GPS; er der HEIC-, AVIF- eller TIFF-billeder på listen, så nævn det for den, der vedligeholder hjemmesiden.' );
		}
		if ( t.fejl ) {
			linjer.push( n( t.fejl, 'fil', 'filer' ) + ' kunne ikke ' + ( tjek ? 'læses' : 'renses' ) + ' og er ikke blevet ændret. Du kan prøve igen — ellers send listen herunder til den, der vedligeholder hjemmesiden.' );
		}
		linjer.forEach( function ( x ) {
			resultat.appendChild( el( 'p', x ) );
		} );
		if ( tjek && l.gps.length ) {
			resultat.appendChild( liste( 'Billeder med GPS-placering:', l.gps, 30 ) );
		}
		if ( l.andet.length ) {
			resultat.appendChild( liste( 'Andre formater (ikke rørt):', l.andet, 30 ) );
		}
		if ( l.fejl.length ) {
			resultat.appendChild( liste( 'Filer med fejl:', l.fejl, 50 ) );
		}
	}

	function kor( tilstand ) {
		if ( korer ) {
			return;
		}
		if ( tilstand === 'rens' && ! window.confirm( 'Rens alle billeder nu? Billederne ser ud som før, men de skjulte oplysninger fjernes for altid.' ) ) {
			return;
		}
		korer = true;
		knapTjek.disabled = true;
		knapRens.disabled = true;
		boks.hidden = false;
		overskrift.textContent = tilstand === 'tjek' ? 'Tjekker billeder …' : 'Renser billeder … lad siden stå åben';
		resultat.textContent = '';
		fremdrift.max = Math.max( 1, antal );
		fremdrift.value = 0;

		var tjek = tilstand === 'tjek';
		var taelling = null;
		var lister = { gps: [], fejl: [], andet: [] };
		var forsoeg = 0;

		function slut( titel ) {
			overskrift.textContent = titel;
			korer = false;
			knapTjek.disabled = false;
			knapRens.disabled = false;
		}

		function portion( efter ) {
			var data = new FormData();
			data.append( 'action', 'lene_rens_billeder' );
			data.append( 'nonce', cfg.nonce );
			data.append( 'tilstand', tilstand );
			data.append( 'efter', String( efter ) );
			// Efter en fejl: ét billede ad gangen, og til sidst spring det over.
			data.append( 'antal', forsoeg > 0 ? '1' : '15' );
			if ( forsoeg >= 3 ) {
				data.append( 'spring_over', '1' );
			}

			fetch( cfg.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( svar ) {
					if ( ! svar || ! svar.success ) {
						throw new Error( ( svar && svar.data && svar.data.besked ) || 'Ukendt fejl' );
					}
					forsoeg = 0;
					var d = svar.data;
					if ( ! taelling ) {
						taelling = d.taelling;
					} else {
						Object.keys( d.taelling ).forEach( function ( k ) {
							taelling[ k ] += d.taelling[ k ];
						} );
					}
					Object.keys( lister ).forEach( function ( k ) {
						lister[ k ] = lister[ k ].concat( d.lister[ k ] || [] );
					} );
					fremdrift.value = taelling.billeder;
					tekst.textContent = taelling.billeder + ' af ' + antal + ' billeder ' + ( tjek ? 'tjekket' : 'gennemgået' ) + ' …';
					if ( d.faerdig ) {
						fremdrift.value = fremdrift.max;
						tekst.textContent = '';
						opsummer( tjek, taelling, lister );
						slut( tjek ? 'Tjek færdigt' : ( taelling.fejl ? 'Færdig — med fejl' : 'Færdig' ) );
					} else {
						portion( d.sidste_id );
					}
				} )
				.catch( function ( fejl ) {
					// Net- eller serverhik: prøv igen med ét billede ad gangen; går
					// det stadig galt, springes det ene billede over (3. forsøg).
					if ( ++forsoeg <= 3 ) {
						window.setTimeout( function () {
							portion( efter );
						}, 2000 * forsoeg );
						return;
					}
					tekst.textContent = 'Der skete en fejl (' + fejl.message + '). Det, der allerede er renset, er gemt — tryk på knappen igen for at fortsætte.';
					if ( taelling ) {
						opsummer( tjek, taelling, lister );
					}
					slut( 'Stoppet' );
				} );
		}

		portion( 0 );
	}

	knapTjek.addEventListener( 'click', function () {
		kor( 'tjek' );
	} );
	knapRens.addEventListener( 'click', function () {
		kor( 'rens' );
	} );
} )();
