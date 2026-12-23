<?php
/**
 * CSV and real .xlsx downloads.
 *
 * @package SmartDeal
 */

namespace SmartDeal;

defined( 'ABSPATH' ) || exit;

final class Export {
	/** @param array<int,array<int,string|int|float>> $rows First row = headings. */
	public static function send( string $name, array $rows, string $format, array $options = array() ): void {
		nocache_headers();
		$name = sanitize_file_name( 'smartdeal-' . $name . '-' . Util::raw_date( 'Ymd-Hi', time() ) );
		if ( 'xlsx' === $format && class_exists( '\\ZipArchive' ) ) {
			$file = self::xlsx( $rows, $options );
			header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
			header( 'Content-Disposition: attachment; filename="' . $name . '.xlsx"' );
			header( 'Content-Length: ' . filesize( $file ) );
			readfile( $file ); // phpcs:ignore
			wp_delete_file( $file );
			exit;
		}
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore -- Excel needs the BOM for Persian.
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( array( self::class, 'safe' ), $row ), ',', '"', '\\' );
		}
		exit;
	}

	/** Customer-supplied text must not run as a spreadsheet formula. */
	private static function safe( $v ) {
		return is_string( $v ) && preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
	}

	/**
	 * @param array{text?:int[],guide?:array} $options text = columns Excel must keep as text (leading zeros);
	 *                                                 guide = rows of a second sheet «راهنما».
	 */
	public static function xlsx( array $rows, array $options = array() ): string {
		$text  = $options['text'] ?? array();
		$guide = $options['guide'] ?? array();
		$cols  = '';
		foreach ( $text ? array_keys( $rows[0] ) : array() as $i ) {
			$cols .= '<col min="' . ( $i + 1 ) . '" max="' . ( $i + 1 ) . '" width="20" customWidth="1"' . ( in_array( $i, $text, true ) ? ' style="2"' : '' ) . '/>';
		}
		$sheet = static fn( string $data, string $cols ): string => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData></worksheet>';
		$xml   = self::rows( $rows, $text );
		$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		$rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // Not loaded on the organization panel.
		}
		$file = wp_tempnam( 'smartdeal' );
		$zip  = new \ZipArchive();
		$zip->open( $file, \ZipArchive::OVERWRITE );
		$zip->addFromString( '[Content_Types].xml', $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' . ( $guide ? '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' : '' ) . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>' );
		$zip->addFromString( '_rels/.rels', $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="' . ( $guide ? 'اطلاعات' : 'SmartDeal' ) . '" sheetId="1" r:id="rId1"/>' . ( $guide ? '<sheet name="راهنما" sheetId="2" r:id="rId3"/>' : '' ) . '</sheets></workbook>' );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="' . $rel . '/styles" Target="styles.xml"/>' . ( $guide ? '<Relationship Id="rId3" Type="' . $rel . '/worksheet" Target="worksheets/sheet2.xml"/>' : '' ) . '</Relationships>' );
		$zip->addFromString( 'xl/styles.xml', $head . '<styleSheet xmlns="' . $main . '"><fonts count="2"><font><sz val="11"/><name val="Tahoma"/></font><font><b/><sz val="11"/><name val="Tahoma"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf fontId="0"/><xf fontId="1" applyFont="1"/><xf fontId="0" numFmtId="49" applyNumberFormat="1"/></cellXfs></styleSheet>' );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', $sheet( $xml, $cols ?: '<col min="1" max="20" width="20" customWidth="1"/>' ) );
		if ( $guide ) {
			$zip->addFromString( 'xl/worksheets/sheet2.xml', $sheet( self::rows( $guide ), '<col min="1" max="1" width="30" customWidth="1"/><col min="2" max="2" width="90" customWidth="1"/><col min="3" max="3" width="14" customWidth="1"/>' ) );
		}
		$zip->close();
		return $file;
	}

	/** @param int[] $text columns kept as text */
	private static function rows( array $rows, array $text = array() ): string {
		$xml = '';
		foreach ( $rows as $i => $row ) {
			$xml .= '<row r="' . ( $i + 1 ) . '">';
			foreach ( array_values( $row ) as $c => $v ) {
				$style = 0 === $i ? ' s="1"' : ( in_array( $c, $text, true ) ? ' s="2"' : '' );
				$xml  .= is_int( $v ) || is_float( $v ) ? '<c' . $style . '><v>' . $v . '</v></c>' : '<c t="inlineStr"' . $style . '><is><t xml:space="preserve">' . htmlspecialchars( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v ), ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</t></is></c>';
			}
			$xml .= '</row>';
		}
		return $xml;
	}
}
