<?php
/**
 * Minimal QR Code encoder (byte mode, error-correction level M,
 * versions 1-10) so printable QR stands need no external service.
 * Returns an SVG string. Based on the QR Code specification
 * (ISO/IEC 18004) structure: Reed-Solomon over GF(256), block
 * interleaving, mask application and format/version information.
 *
 * @package ReviewCue
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * EC level M block table: version => [ec_per_block, [[blocks, data_cw_each], ...]]
 *
 * @return array<int, array{0:int,1:array<int,array{0:int,1:int}>}>
 */
function reviewcue_qr_block_table(): array {
	return [
		1  => [ 10, [ [ 1, 16 ] ] ],
		2  => [ 16, [ [ 1, 28 ] ] ],
		3  => [ 26, [ [ 1, 44 ] ] ],
		4  => [ 18, [ [ 2, 32 ] ] ],
		5  => [ 24, [ [ 2, 43 ] ] ],
		6  => [ 16, [ [ 4, 27 ] ] ],
		7  => [ 18, [ [ 4, 31 ] ] ],
		8  => [ 22, [ [ 2, 38 ], [ 2, 39 ] ] ],
		9  => [ 22, [ [ 3, 36 ], [ 2, 37 ] ] ],
		10 => [ 26, [ [ 4, 43 ], [ 1, 44 ] ] ],
	];
}

/** @return array<int,int[]> Alignment pattern centre coordinates per version. */
function reviewcue_qr_alignment_table(): array {
	return [
		1  => [],
		2  => [ 6, 18 ],
		3  => [ 6, 22 ],
		4  => [ 6, 26 ],
		5  => [ 6, 30 ],
		6  => [ 6, 34 ],
		7  => [ 6, 22, 38 ],
		8  => [ 6, 24, 42 ],
		9  => [ 6, 26, 46 ],
		10 => [ 6, 28, 50 ],
	];
}

/** GF(256) tables for primitive polynomial x^8+x^4+x^3+x^2+1 (0x11D). */
function reviewcue_qr_gf_tables(): array {
	static $tables = null;
	if ( null !== $tables ) {
		return $tables;
	}
	$exp = array_fill( 0, 512, 0 );
	$log = array_fill( 0, 256, 0 );
	$x   = 1;
	for ( $i = 0; $i < 255; $i++ ) {
		$exp[ $i ] = $x;
		$log[ $x ] = $i;
		$x <<= 1;
		if ( $x & 0x100 ) {
			$x ^= 0x11D;
		}
	}
	for ( $i = 255; $i < 512; $i++ ) {
		$exp[ $i ] = $exp[ $i - 255 ];
	}
	$tables = [ $exp, $log ];
	return $tables;
}

function reviewcue_qr_gf_mul( int $a, int $b ): int {
	if ( 0 === $a || 0 === $b ) {
		return 0;
	}
	[ $exp, $log ] = reviewcue_qr_gf_tables();
	return $exp[ $log[ $a ] + $log[ $b ] ];
}

/**
 * Reed-Solomon error-correction codewords for one data block.
 *
 * @param int[] $data Data codewords.
 * @return int[]
 */
function reviewcue_qr_rs_ec( array $data, int $ec_len ): array {
	[ $exp ] = reviewcue_qr_gf_tables();
	// Generator polynomial coefficients.
	$gen = [ 1 ];
	for ( $i = 0; $i < $ec_len; $i++ ) {
		$next = array_fill( 0, count( $gen ) + 1, 0 );
		foreach ( $gen as $j => $coef ) {
			$next[ $j ] ^= reviewcue_qr_gf_mul( $coef, $exp[ $i ] );
			$next[ $j + 1 ] ^= $coef;
		}
		$gen = $next;
	}
	// Polynomial division.
	$rem = array_fill( 0, $ec_len, 0 );
	foreach ( $data as $byte ) {
		$factor = $byte ^ $rem[ $ec_len - 1 ];
		// Shift remainder.
		for ( $i = $ec_len - 1; $i > 0; $i-- ) {
			$rem[ $i ] = $rem[ $i - 1 ];
		}
		$rem[0] = 0;
		if ( 0 !== $factor ) {
			for ( $i = 0; $i < $ec_len; $i++ ) {
				$rem[ $i ] ^= reviewcue_qr_gf_mul( $gen[ $i ], $factor );
			}
		}
	}
	// Remainder is stored highest-degree first internally; reverse for output.
	return array_reverse( $rem );
}

/**
 * Encode data codewords (byte mode) for the chosen version.
 *
 * @return int[]|null Data codewords, or null if too long.
 */
function reviewcue_qr_data_codewords( string $text, int $version, int $data_capacity ): ?array {
	$bits = '';
	$append = static function ( int $value, int $length ) use ( &$bits ): void {
		for ( $i = $length - 1; $i >= 0; $i-- ) {
			$bits .= (string) ( ( $value >> $i ) & 1 );
		}
	};
	$append( 0b0100, 4 ); // Byte mode.
	$append( strlen( $text ), $version >= 10 ? 16 : 8 );
	for ( $i = 0, $n = strlen( $text ); $i < $n; $i++ ) {
		$append( ord( $text[ $i ] ), 8 );
	}
	$capacity_bits = $data_capacity * 8;
	if ( strlen( $bits ) > $capacity_bits ) {
		return null;
	}
	$bits .= str_repeat( '0', min( 4, $capacity_bits - strlen( $bits ) ) );
	while ( 0 !== strlen( $bits ) % 8 ) {
		$bits .= '0';
	}
	$pad = [ 0xEC, 0x11 ];
	$p   = 0;
	while ( strlen( $bits ) < $capacity_bits ) {
		$append( $pad[ $p % 2 ], 8 );
		$p++;
	}
	$out = [];
	for ( $i = 0; $i < $capacity_bits; $i += 8 ) {
		$out[] = (int) bindec( substr( $bits, $i, 8 ) );
	}
	return $out;
}

/**
 * Build the QR module matrix.
 *
 * @return array<int,array<int,int>>|null Rows of 0/1, or null if text too long (>213 bytes).
 */
function reviewcue_qr_matrix( string $text ): ?array {
	$table   = reviewcue_qr_block_table();
	$version = 0;
	$data_cw = null;
	$ec_len  = 0;
	$groups  = [];
	foreach ( $table as $v => [ $ec, $g ] ) {
		$capacity = 0;
		foreach ( $g as [ $count, $each ] ) {
			$capacity += $count * $each;
		}
		$cw = reviewcue_qr_data_codewords( $text, $v, $capacity );
		if ( null !== $cw ) {
			$version = $v;
			$data_cw = $cw;
			$ec_len  = $ec;
			$groups  = $g;
			break;
		}
	}
	if ( 0 === $version || null === $data_cw ) {
		return null;
	}

	// Split into blocks, compute EC, interleave.
	$blocks = [];
	$offset = 0;
	foreach ( $groups as [ $count, $each ] ) {
		for ( $b = 0; $b < $count; $b++ ) {
			$block    = array_slice( $data_cw, $offset, $each );
			$offset  += $each;
			$blocks[] = [ $block, reviewcue_qr_rs_ec( $block, $ec_len ) ];
		}
	}
	$final = [];
	$max_data = max( array_map( static fn( $b ) => count( $b[0] ), $blocks ) );
	for ( $i = 0; $i < $max_data; $i++ ) {
		foreach ( $blocks as $b ) {
			if ( isset( $b[0][ $i ] ) ) {
				$final[] = $b[0][ $i ];
			}
		}
	}
	for ( $i = 0; $i < $ec_len; $i++ ) {
		foreach ( $blocks as $b ) {
			$final[] = $b[1][ $i ];
		}
	}
	$remainder_bits = [ 1 => 0, 2 => 7, 3 => 7, 4 => 7, 5 => 7, 6 => 7, 7 => 0, 8 => 0, 9 => 0, 10 => 0 ][ $version ];
	$bitstream = '';
	foreach ( $final as $byte ) {
		$bitstream .= str_pad( decbin( $byte ), 8, '0', STR_PAD_LEFT );
	}
	$bitstream .= str_repeat( '0', $remainder_bits );

	$size = 17 + 4 * $version;
	// -1 = unset, 0 = light, 1 = dark. $function marks reserved modules.
	$matrix   = array_fill( 0, $size, array_fill( 0, $size, -1 ) );
	$function = array_fill( 0, $size, array_fill( 0, $size, false ) );
	$set = static function ( int $x, int $y, int $val ) use ( &$matrix, &$function, $size ): void {
		if ( $x >= 0 && $x < $size && $y >= 0 && $y < $size ) {
			$matrix[ $y ][ $x ]   = $val;
			$function[ $y ][ $x ] = true;
		}
	};

	// Finder patterns with separators.
	foreach ( [ [ 0, 0 ], [ $size - 7, 0 ], [ 0, $size - 7 ] ] as [ $fx, $fy ] ) {
		for ( $dy = -1; $dy <= 7; $dy++ ) {
			for ( $dx = -1; $dx <= 7; $dx++ ) {
				$dark = ( $dx >= 0 && $dx <= 6 && ( 0 === $dy || 6 === $dy ) )
					|| ( $dy >= 0 && $dy <= 6 && ( 0 === $dx || 6 === $dx ) )
					|| ( $dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4 );
				$set( $fx + $dx, $fy + $dy, $dark ? 1 : 0 );
			}
		}
	}
	// Timing patterns.
	for ( $i = 8; $i < $size - 8; $i++ ) {
		$set( $i, 6, 0 === $i % 2 ? 1 : 0 );
		$set( 6, $i, 0 === $i % 2 ? 1 : 0 );
	}
	// Alignment patterns.
	$centers = reviewcue_qr_alignment_table()[ $version ];
	foreach ( $centers as $cy ) {
		foreach ( $centers as $cx ) {
			// Skip overlaps with finder patterns.
			if ( ( $cx <= 8 && $cy <= 8 ) || ( $cx >= $size - 9 && $cy <= 8 ) || ( $cx <= 8 && $cy >= $size - 9 ) ) {
				continue;
			}
			for ( $dy = -2; $dy <= 2; $dy++ ) {
				for ( $dx = -2; $dx <= 2; $dx++ ) {
					$dark = 2 === max( abs( $dx ), abs( $dy ) ) || ( 0 === $dx && 0 === $dy );
					$set( $cx + $dx, $cy + $dy, $dark ? 1 : 0 );
				}
			}
		}
	}
	// Reserve format information areas.
	for ( $i = 0; $i < 9; $i++ ) {
		if ( 6 !== $i ) {
			$set( 8, $i, 0 );
			$set( $i, 8, 0 );
		}
	}
	for ( $i = 0; $i < 8; $i++ ) {
		$set( $size - 1 - $i, 8, 0 );
		$set( 8, $size - 1 - $i, 0 );
	}
	$set( 8, $size - 8, 1 ); // Dark module.
	// Reserve version information areas.
	if ( $version >= 7 ) {
		for ( $i = 0; $i < 6; $i++ ) {
			for ( $j = 0; $j < 3; $j++ ) {
				$set( $size - 11 + $j, $i, 0 );
				$set( $i, $size - 11 + $j, 0 );
			}
		}
	}

	// Place data bits in zigzag, applying mask 2: dark where column % 3 == 0.
	$mask = 2;
	$bit_index = 0;
	$bit_total = strlen( $bitstream );
	for ( $right = $size - 1; $right >= 1; $right -= 2 ) {
		if ( 6 === $right ) {
			$right = 5;
		}
		for ( $vert = 0; $vert < $size; $vert++ ) {
			for ( $j = 0; $j < 2; $j++ ) {
				$x = $right - $j;
				$upward = ( ( $right + 1 ) & 2 ) === 0;
				$y = $upward ? $size - 1 - $vert : $vert;
				if ( $function[ $y ][ $x ] ) {
					continue;
				}
				$bit = $bit_index < $bit_total ? (int) $bitstream[ $bit_index ] : 0;
				$bit_index++;
				if ( 0 === $x % 3 ) {
					$bit ^= 1;
				}
				$matrix[ $y ][ $x ] = $bit;
			}
		}
	}

	// Format information: EC level M = 00, mask pattern, BCH(15,5), XOR mask.
	$data5 = ( 0b00 << 3 ) | $mask;
	$rem   = $data5;
	for ( $i = 0; $i < 10; $i++ ) {
		$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
	}
	$format = ( ( $data5 << 10 ) | ( $rem & 0x3FF ) ) ^ 0x5412;
	$get_bit = static fn( int $bits, int $i ): int => ( $bits >> $i ) & 1;
	// First copy around top-left finder.
	for ( $i = 0; $i <= 5; $i++ ) {
		$matrix[ 8 ][ $i ] = $get_bit( $format, $i );
	}
	$matrix[ 8 ][ 7 ] = $get_bit( $format, 6 );
	$matrix[ 8 ][ 8 ] = $get_bit( $format, 7 );
	$matrix[ 7 ][ 8 ] = $get_bit( $format, 8 );
	for ( $i = 9; $i < 15; $i++ ) {
		$matrix[ 14 - $i ][ 8 ] = $get_bit( $format, $i );
	}
	// Second copy split along other finders.
	for ( $i = 0; $i < 8; $i++ ) {
		$matrix[ 8 ][ $size - 1 - $i ] = $get_bit( $format, $i );
	}
	for ( $i = 8; $i < 15; $i++ ) {
		$matrix[ $size - 15 + $i ][ 8 ] = $get_bit( $format, $i );
	}
	$matrix[ $size - 8 ][ 8 ] = 1; // Dark module.

	// Version information for version >= 7: BCH(18,6).
	if ( $version >= 7 ) {
		$rem = $version;
		for ( $i = 0; $i < 12; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
		}
		$version_bits = ( $version << 12 ) | ( $rem & 0xFFF );
		for ( $i = 0; $i < 18; $i++ ) {
			$bit = $get_bit( $version_bits, $i );
			$matrix[ intdiv( $i, 3 ) ][ $size - 11 + ( $i % 3 ) ] = $bit;
			$matrix[ $size - 11 + ( $i % 3 ) ][ intdiv( $i, 3 ) ] = $bit;
		}
	}

	// Any unset module becomes light.
	foreach ( $matrix as $y => $row ) {
		foreach ( $row as $x => $val ) {
			if ( -1 === $val ) {
				$matrix[ $y ][ $x ] = 0;
			}
		}
	}
	return $matrix;
}

/**
 * Render a QR code as inline SVG (with quiet zone).
 */
function reviewcue_qr_svg( string $text, int $px = 240 ): string {
	$matrix = reviewcue_qr_matrix( $text );
	if ( null === $matrix ) {
		return '';
	}
	$size  = count( $matrix );
	$quiet = 4;
	$total = $size + $quiet * 2;
	$rects = '';
	foreach ( $matrix as $y => $row ) {
		$x = 0;
		while ( $x < $size ) {
			if ( 1 === $row[ $x ] ) {
				$start = $x;
				while ( $x < $size && 1 === $row[ $x ] ) {
					$x++;
				}
				$rects .= '<rect x="' . ( $start + $quiet ) . '" y="' . ( $y + $quiet ) . '" width="' . ( $x - $start ) . '" height="1"/>';
			} else {
				$x++;
			}
		}
	}
	return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $px . '" height="' . $px . '" viewBox="0 0 ' . $total . ' ' . $total . '" shape-rendering="crispEdges" role="img" aria-label="QR Code"><rect width="' . $total . '" height="' . $total . '" fill="#ffffff"/><g fill="#000000">' . $rects . '</g></svg>';
}
