<?php
/**
 * Reads the first sheet of an .xlsx file into rows of text.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Sheet {
	private const MAX_PART = 60 * MB_IN_BYTES;

	/** An uploaded xlsx or CSV file → rows. @return array<int,string[]>|\WP_Error */
	public static function upload( $f ) {
		$ext = strtolower( pathinfo( (string) ( $f['name'] ?? '' ), PATHINFO_EXTENSION ) );
		if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? 4 ) || ! is_uploaded_file( $f['tmp_name'] ) || ! in_array( $ext, array( 'xlsx', 'csv', 'txt' ), true ) || $f['size'] > 5 * MB_IN_BYTES ) {
			return new \WP_Error( 'file', 'فایل باید xlsx یا CSV و حداکثر ۵ مگابایت باشد. فایل قدیمی ‎.xls را در اکسل با فرمت ‎.xlsx ذخیره کنید.' );
		}
		wp_raise_memory_limit( 'admin' );
		return 'xlsx' === $ext ? self::read( $f['tmp_name'] ) : self::csv( (string) file_get_contents( $f['tmp_name'] ) ); // phpcs:ignore
	}

	/** @return array<int,string[]>|\WP_Error */
	public static function read( string $file ) {
		$bad = new \WP_Error( 'xlsx', 'فایل اکسل خوانده نشد. آن را با فرمت ‎.xlsx ذخیره کنید و دوباره بفرستید.' );
		if ( ! class_exists( '\\ZipArchive' ) ) {
			return new \WP_Error( 'xlsx', 'افزونهٔ ZIP در PHP هاست فعال نیست؛ فایل را به‌صورت CSV بفرستید.' );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			return $bad;
		}
		$path = self::first_sheet( $zip );
		$xml  = self::part( $zip, $path );
		if ( ! $xml ) {
			$zip->close();
			return $bad;
		}
		$strings = array();
		$shared  = self::part( $zip, 'xl/sharedStrings.xml' );
		foreach ( $shared ? $shared->si : array() as $si ) {
			$strings[] = self::rich( $si );
		}
		$zip->close();
		$rows = array();
		foreach ( $xml->sheetData->row as $row ) {
			$cells = array();
			$next  = 0;
			foreach ( $row->c as $c ) {
				$ref  = (string) $c['r'];
				$col  = '' !== $ref ? self::column( $ref ) : $next;
				$next = $col + 1;
				if ( $col > 60 ) {
					break;
				}
				$type = (string) $c['t'];
				if ( 's' === $type ) {
					$v = $strings[ (int) $c->v ] ?? '';
				} elseif ( 'inlineStr' === $type ) {
					$v = self::rich( $c->is );
				} else {
					$v = (string) $c->v;
					// Excel may keep long numbers as 9.121234567E9.
					if ( 'str' !== $type && is_numeric( $v ) && false !== stripos( $v, 'e' ) ) {
						$v = number_format( (float) $v, 0, '', '' );
					}
				}
				$cells[ $col ] = trim( $v );
			}
			if ( $cells ) {
				$line = array();
				for ( $i = 0; $i <= max( array_keys( $cells ) ); $i++ ) {
					$line[] = $cells[ $i ] ?? '';
				}
				$rows[] = $line;
			}
		}
		return $rows ?: new \WP_Error( 'xlsx', 'شیت اول این فایل خالی است.' );
	}

	/** CSV or text; the separator is whichever is most common in the first line. @return array<int,string[]>|\WP_Error */
	public static function csv( string $raw ) {
		$raw = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return new \WP_Error( 'csv', 'حروف فارسی این CSV خوانده نمی‌شود. فایل را در اکسل با فرمت ‎.xlsx ذخیره کنید.' );
		}
		$first = (string) strtok( $raw, "\r\n" );
		$count = array();
		foreach ( array( ',', ';', "\t" ) as $d ) {
			$count[ $d ] = substr_count( $first, $d );
		}
		arsort( $count );
		$h = fopen( 'php://temp', 'r+' ); // phpcs:ignore
		fwrite( $h, $raw ); // phpcs:ignore
		rewind( $h );
		$rows = array();
		while ( false !== ( $r = fgetcsv( $h, 0, (string) key( $count ), '"', '\\' ) ) ) { // phpcs:ignore
			$rows[] = array_map( static fn( $c ) => trim( (string) $c ), array_slice( $r, 0, 60 ) );
		}
		fclose( $h ); // phpcs:ignore
		return $rows ?: new \WP_Error( 'csv', 'این فایل خالی است.' );
	}

	private static function part( \ZipArchive $zip, string $name ): ?\SimpleXMLElement {
		$stat = $zip->statName( $name );
		if ( ! $stat || $stat['size'] > self::MAX_PART ) {
			return null;
		}
		$raw = (string) $zip->getFromName( $name );
		if ( false !== stripos( $raw, '<!DOCTYPE' ) ) {
			return null; // No entity tricks; real workbooks never have one.
		}
		$old = libxml_use_internal_errors( true );
		$xml = simplexml_load_string( $raw, '\\SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		libxml_clear_errors();
		libxml_use_internal_errors( $old );
		return $xml ?: null;
	}

	private static function first_sheet( \ZipArchive $zip ): string {
		$book = self::part( $zip, 'xl/workbook.xml' );
		$rels = self::part( $zip, 'xl/_rels/workbook.xml.rels' );
		if ( $book && $rels && isset( $book->sheets->sheet[0] ) ) {
			$id = (string) $book->sheets->sheet[0]->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
			foreach ( $rels->Relationship as $r ) {
				if ( (string) $r['Id'] === $id ) {
					$t = (string) $r['Target'];
					return '/' === substr( $t, 0, 1 ) ? ltrim( $t, '/' ) : 'xl/' . $t;
				}
			}
		}
		return 'xl/worksheets/sheet1.xml';
	}

	private static function rich( $node ): string {
		$t = (string) $node->t;
		foreach ( $node->r as $run ) {
			$t .= (string) $run->t;
		}
		return $t;
	}

	private static function column( string $ref ): int {
		$n = 0;
		foreach ( str_split( (string) preg_replace( '/[^A-Z]/', '', strtoupper( $ref ) ) ) as $ch ) {
			$n = $n * 26 + ord( $ch ) - 64;
		}
		return max( 0, $n - 1 );
	}
}
