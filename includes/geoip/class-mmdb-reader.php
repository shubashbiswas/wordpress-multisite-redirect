<?php
namespace GRR\GeoIP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class MMDB_Reader
 * Hardened pure-PHP MaxMind MMDB binary reader for Country ISO Code lookups.
 */
class MMDB_Reader {

	/**
	 * Look up ISO-3166-1 alpha-2 country code for an IPv4 or IPv6 address.
	 *
	 * @param string $ip      IP address.
	 * @param string $db_path Absolute path to .mmdb file.
	 * @return string|null 2-letter uppercase country code or null.
	 */
	public function lookup_country( string $ip, string $db_path ): ?string {
		if ( '' === $db_path || ! file_exists( $db_path ) || ! is_readable( $db_path ) ) {
			return null;
		}

		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return null;
		}

		if ( 4 === strlen( $packed ) ) {
			$packed = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" . $packed;
		}

		$file_size = @filesize( $db_path );
		if ( false === $file_size || $file_size < 32 ) {
			return null;
		}

		$handle = @fopen( $db_path, 'rb' );
		if ( ! $handle ) {
			return null;
		}

		$read_len = min( 20480, $file_size );
		fseek( $handle, $file_size - $read_len );
		$buf = fread( $handle, $read_len );
		if ( false === $buf ) {
			fclose( $handle );
			return null;
		}

		$marker = "\xab\xcd\xefMaxMind.com";
		$pos    = strrpos( $buf, $marker );
		if ( false === $pos ) {
			fclose( $handle );
			return null;
		}

		$meta_offset         = $file_size - $read_len + $pos + strlen( $marker );
		$data_section_offset = 0;
		$meta_res            = $this->decode_data( $handle, $meta_offset, $data_section_offset, $file_size );
		$meta                = is_array( $meta_res['value'] ?? null ) ? $meta_res['value'] : array();

		$node_count  = (int) ( $meta['node_count'] ?? 0 );
		$record_size = (int) ( $meta['record_size'] ?? 24 );

		if ( $node_count <= 0 || ! in_array( $record_size, array( 24, 28, 32 ), true ) ) {
			fclose( $handle );
			return null;
		}

		$search_tree_size    = (int) ( ( $node_count * $record_size * 2 ) / 8 );
		$data_section_offset = $search_tree_size + 16;

		if ( $data_section_offset >= $file_size ) {
			fclose( $handle );
			return null;
		}

		$node_num   = 0;
		$total_bits = strlen( $packed ) * 8;
		$result     = null;

		for ( $i = 0; $i < $total_bits; $i++ ) {
			$byte_idx = (int) ( $i / 8 );
			$bit_idx  = 7 - ( $i % 8 );
			$bit      = ( ord( $packed[ $byte_idx ] ) >> $bit_idx ) & 1;

			$node = $this->read_node( $handle, $node_num, $record_size );
			if ( null === $node ) {
				break;
			}
			$next = $bit ? $node[1] : $node[0];

			if ( $next >= $node_count ) {
				if ( $next > $node_count ) {
					$data_offset = $data_section_offset + ( $next - $node_count - 16 );
					if ( $data_offset >= $data_section_offset && $data_offset < $file_size ) {
						$res  = $this->decode_data( $handle, $data_offset, $data_section_offset, $file_size );
						$data = $res['value'] ?? null;
						if ( is_array( $data ) ) {
							if ( isset( $data['country']['iso_code'] ) ) {
								$result = strtoupper( (string) $data['country']['iso_code'] );
							} elseif ( isset( $data['registered_country']['iso_code'] ) ) {
								$result = strtoupper( (string) $data['registered_country']['iso_code'] );
							} elseif ( isset( $data['represented_country']['iso_code'] ) ) {
								$result = strtoupper( (string) $data['represented_country']['iso_code'] );
							}
						}
					}
				}
				break;
			}

			$node_num = $next;
		}

		fclose( $handle );

		if ( null !== $result && preg_match( '/^[A-Z]{2}$/', $result ) ) {
			return $result;
		}

		return null;
	}

	/**
	 * Decode an MMDB data entry safely with depth and bounds guards.
	 *
	 * @param resource $handle
	 * @param int      $offset
	 * @param int      $data_section_offset
	 * @param int      $file_size
	 * @param int      $depth
	 * @return array{value: mixed, offset: int}
	 */
	private function decode_data( $handle, int $offset, int $data_section_offset, int $file_size, int $depth = 0 ): array {
		if ( $depth > 16 || $offset < 0 || $offset >= $file_size ) {
			return array( 'value' => null, 'offset' => $offset );
		}

		fseek( $handle, $offset );
		$char = fgetc( $handle );
		if ( false === $char ) {
			return array( 'value' => null, 'offset' => $offset );
		}

		$ctrl = ord( $char );
		$offset++;

		$type = $ctrl >> 5;
		$size = $ctrl & 0x1f;

		if ( 1 === $type ) {
			$p_size = ( $ctrl >> 3 ) & 0x03;
			if ( 0 === $p_size ) {
				$b1 = fgetc( $handle );
				if ( false === $b1 ) {
					return array( 'value' => null, 'offset' => $offset );
				}
				$offset++;
				$pointer_val = ( ( $ctrl & 0x07 ) << 8 ) + ord( $b1 );
			} elseif ( 1 === $p_size ) {
				$bytes = fread( $handle, 2 );
				if ( false === $bytes || strlen( $bytes ) < 2 ) {
					return array( 'value' => null, 'offset' => $offset );
				}
				$offset     += 2;
				$pointer_val = ( ( $ctrl & 0x07 ) << 16 ) + ( ord( $bytes[0] ) << 8 ) + ord( $bytes[1] ) + 2048;
			} elseif ( 2 === $p_size ) {
				$bytes = fread( $handle, 3 );
				if ( false === $bytes || strlen( $bytes ) < 3 ) {
					return array( 'value' => null, 'offset' => $offset );
				}
				$offset     += 3;
				$pointer_val = ( ( $ctrl & 0x07 ) << 24 ) + ( ord( $bytes[0] ) << 16 ) + ( ord( $bytes[1] ) << 8 ) + ord( $bytes[2] ) + 526336;
			} else {
				$bytes = fread( $handle, 4 );
				if ( false === $bytes || strlen( $bytes ) < 4 ) {
					return array( 'value' => null, 'offset' => $offset );
				}
				$offset     += 4;
				$unpacked    = unpack( 'N', $bytes );
				$pointer_val = $unpacked[1] ?? 0;
			}

			$target = $data_section_offset + $pointer_val;
			$res    = $this->decode_data( $handle, $target, $data_section_offset, $file_size, $depth + 1 );
			return array( 'value' => $res['value'], 'offset' => $offset );
		}

		if ( 0 === $type ) {
			$ext = fgetc( $handle );
			if ( false === $ext ) {
				return array( 'value' => null, 'offset' => $offset );
			}
			$offset++;
			$type = ord( $ext ) + 7;
		}

		if ( $size >= 29 ) {
			$extra_bytes = $size - 28;
			$bytes       = fread( $handle, $extra_bytes );
			if ( false === $bytes || strlen( $bytes ) < $extra_bytes ) {
				return array( 'value' => null, 'offset' => $offset );
			}
			$offset += $extra_bytes;
			if ( 1 === $extra_bytes ) {
				$size = ord( $bytes ) + 29;
			} elseif ( 2 === $extra_bytes ) {
				$unpacked = unpack( 'n', $bytes );
				$size     = ( $unpacked[1] ?? 0 ) + 285;
			} elseif ( 3 === $extra_bytes ) {
				$unpacked = unpack( 'N', "\x00" . $bytes );
				$size     = ( $unpacked[1] ?? 0 ) + 65821;
			}
		}

		switch ( $type ) {
			case 2:
			case 4:
				$val = '';
				if ( $size > 0 ) {
					$read = fread( $handle, $size );
					if ( false === $read ) {
						return array( 'value' => null, 'offset' => $offset );
					}
					$val     = $read;
					$offset += strlen( $read );
				}
				return array( 'value' => $val, 'offset' => $offset );

			case 5:
			case 6:
			case 8:
			case 9:
			case 10:
				$val = 0;
				if ( $size > 0 ) {
					$bytes = fread( $handle, $size );
					if ( false === $bytes || strlen( $bytes ) < $size ) {
						return array( 'value' => null, 'offset' => $offset );
					}
					$offset += $size;
					for ( $i = 0; $i < $size; $i++ ) {
						$val = ( $val << 8 ) + ord( $bytes[ $i ] );
					}
				}
				return array( 'value' => $val, 'offset' => $offset );

			case 7:
				$map = array();
				for ( $i = 0; $i < $size; $i++ ) {
					$k_res  = $this->decode_data( $handle, $offset, $data_section_offset, $file_size, $depth + 1 );
					$offset = $k_res['offset'];
					$v_res  = $this->decode_data( $handle, $offset, $data_section_offset, $file_size, $depth + 1 );
					$offset = $v_res['offset'];
					if ( null !== $k_res['value'] ) {
						$map[ $k_res['value'] ] = $v_res['value'];
					}
				}
				return array( 'value' => $map, 'offset' => $offset );

			case 11:
				$arr = array();
				for ( $i = 0; $i < $size; $i++ ) {
					$item_res = $this->decode_data( $handle, $offset, $data_section_offset, $file_size, $depth + 1 );
					$offset   = $item_res['offset'];
					$arr[]    = $item_res['value'];
				}
				return array( 'value' => $arr, 'offset' => $offset );

			case 14:
				return array( 'value' => ( 0 !== $size ), 'offset' => $offset );

			default:
				if ( $size > 0 ) {
					fseek( $handle, $size, SEEK_CUR );
					$offset += $size;
				}
				return array( 'value' => null, 'offset' => $offset );
		}
	}

	/**
	 * Read single node from MMDB search tree.
	 *
	 * @param resource $handle
	 * @param int      $node_num
	 * @param int      $record_size
	 * @return array{0: int, 1: int}|null
	 */
	private function read_node( $handle, int $node_num, int $record_size ): ?array {
		if ( 24 === $record_size ) {
			fseek( $handle, $node_num * 6 );
			$bytes = fread( $handle, 6 );
			if ( false === $bytes || strlen( $bytes ) < 6 ) {
				return null;
			}
			$left  = ( ord( $bytes[0] ) << 16 ) | ( ord( $bytes[1] ) << 8 ) | ord( $bytes[2] );
			$right = ( ord( $bytes[3] ) << 16 ) | ( ord( $bytes[4] ) << 8 ) | ord( $bytes[5] );
			return array( $left, $right );
		}

		if ( 28 === $record_size ) {
			fseek( $handle, $node_num * 7 );
			$bytes = fread( $handle, 7 );
			if ( false === $bytes || strlen( $bytes ) < 7 ) {
				return null;
			}
			$middle = ord( $bytes[3] );
			$left   = ( ( ( $middle >> 4 ) & 0x0f ) << 24 ) | ( ord( $bytes[0] ) << 16 ) | ( ord( $bytes[1] ) << 8 ) | ord( $bytes[2] );
			$right  = ( ( $middle & 0x0f ) << 24 ) | ( ord( $bytes[4] ) << 16 ) | ( ord( $bytes[5] ) << 8 ) | ord( $bytes[6] );
			return array( $left, $right );
		}

		if ( 32 === $record_size ) {
			fseek( $handle, $node_num * 8 );
			$bytes = fread( $handle, 8 );
			if ( false === $bytes || strlen( $bytes ) < 8 ) {
				return null;
			}
			$left  = unpack( 'N', substr( $bytes, 0, 4 ) )[1];
			$right = unpack( 'N', substr( $bytes, 4, 4 ) )[1];
			return array( $left, $right );
		}

		return null;
	}
}
