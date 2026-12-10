<?php
/** Read-only Google Sheets timetable, with a persistent last-known-good snapshot. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Fisica_Horarios_Sheets {
	const SOURCE = 'https://docs.google.com/spreadsheets/d/1buaxPsdWUCCfy7bFeWKP3UtI6fDviGYcNRl2GEngn2U/export?format=xlsx';
	const LINK = 'https://docs.google.com/spreadsheets/d/1buaxPsdWUCCfy7bFeWKP3UtI6fDviGYcNRl2GEngn2U/edit?gid=127475738#gid=127475738';
	const CACHE = 'fisica_horarios_sheets_127475738_v1';
	const INTERVAL = 30;

	/** Parse the export in memory. WordPress already ships PclZip; no extension is required. */
	public static function parse_file( $path ) {
		require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		$zip = new PclZip( $path );
		$list = $zip->listContent();
		if ( ! is_array( $list ) ) {
			return new WP_Error( 'horarios_zip', 'Exportação XLSX inválida ou incompleta.' );
		}
		$size = 0;
		foreach ( $list as $entry ) {
			$size += $entry['size'];
		}
		if ( $size > 32 * 1024 * 1024 ) {
			return new WP_Error( 'horarios_size', 'Exportação excedeu o limite de leitura.' );
		}
		$files = $zip->extract( PCLZIP_OPT_EXTRACT_AS_STRING, PCLZIP_OPT_BY_PREG, '~^xl/(workbook\.xml|_rels/workbook\.xml\.rels|sharedStrings\.xml|worksheets/[^/]+\.xml)$~' );
		if ( ! is_array( $files ) ) {
			return new WP_Error( 'horarios_zip', 'Não foi possível ler a exportação completa.' );
		}
		$parts = [];
		foreach ( $files as $file ) {
			if ( $file['status'] !== 'ok' ) {
				return new WP_Error( 'horarios_zip', 'Arquivo XLSX incompleto.' );
			}
			$parts[ $file['filename'] ] = $file['content'];
		}
		return self::parse_parts( $parts );
	}

	private static function xml( $text ) {
		if ( ! is_string( $text ) || stripos( $text, '<!DOCTYPE' ) !== false || stripos( $text, '<!ENTITY' ) !== false ) {
			return false;
		}
		$previous = libxml_use_internal_errors( true );
		$xml = simplexml_load_string( $text, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $xml;
	}

	private static function plain( $value ) {
		return trim( str_replace( [ "\r\n", "\r", "\xc2\xa0" ], [ "\n", "\n", ' ' ], $value ) );
	}

	private static function key( $value ) {
		return strtolower( remove_accents( preg_replace( '/\s+/u', ' ', self::plain( $value ) ) ) );
	}

	private static function position( $ref ) {
		if ( ! preg_match( '/^([A-Z]+)([1-9][0-9]*)$/', $ref, $match ) ) {
			throw new RuntimeException( 'Coordenada de célula inválida.' );
		}
		$column = 0;
		foreach ( str_split( $match[1] ) as $letter ) {
			$column = $column * 26 + ord( $letter ) - 64;
		}
		return [ $column, (int) $match[2] ];
	}

	/** Discover requested timetable categories by tab name on every complete export. */
	private static function requested_tab( $name ) {
		return (bool) preg_match( '/^(?:\d+\s*[º°o]?\s*periodo(?:\s+.*)?|eletivas(?:[-_\s].*)?|eng(?:[-_\s].*)?|qui_eng|mat_com|geo_oce_bio)$/u', self::key( $name ) );
	}

	public static function parse_parts( $parts ) {
		try {
			$book = self::xml( $parts['xl/workbook.xml'] ?? null );
			$rels = self::xml( $parts['xl/_rels/workbook.xml.rels'] ?? null );
			if ( ! $book || ! $rels || ! count( $book->sheets->sheet ) ) {
				throw new RuntimeException( 'Exportação sem a relação completa de abas.' );
			}
			$strings = [];
			if ( isset( $parts['xl/sharedStrings.xml'] ) ) {
				$shared = self::xml( $parts['xl/sharedStrings.xml'] );
				if ( ! $shared ) {
					throw new RuntimeException( 'Textos da planilha incompletos.' );
				}
				foreach ( $shared->si as $si ) {
					$si->registerXPathNamespace( 's', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main' );
					$strings[] = implode( '', array_map( 'strval', $si->xpath( './/s:t' ) ) );
				}
			}
			$result = [ 'lessons' => [], 'periodo' => '', 'semestre' => '', 'slots' => [], 'slots_por_periodo' => [], 'inconsistencias' => [], 'abas' => [] ];
			foreach ( $book->sheets->sheet as $tab ) {
				$period = (string) $tab['name'];
				if ( ! self::requested_tab( $period ) ) {
					continue;
				}
				try {
					if ( isset( $result['slots_por_periodo'][ $period ] ) ) {
						throw new RuntimeException( 'Nome de aba repetido.' );
					}
					$id = (string) $tab->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
					$target = '';
					foreach ( $rels->Relationship as $rel ) {
						if ( (string) $rel['Id'] === $id ) {
							$target = (string) $rel['Target'];
						}
					}
					$sheet_path = strpos( $target, '/' ) === 0 ? ltrim( $target, '/' ) : 'xl/' . $target;
					$sheet = self::xml( $parts[ $sheet_path ] ?? null );
					if ( ! $sheet ) {
						throw new RuntimeException( 'Aba ausente ou XML incompleto.' );
					}
					$parsed = self::parse_sheet( $sheet, $strings, $period );
					if ( $result['semestre'] && $result['semestre'] !== $parsed['semestre'] ) {
						throw new RuntimeException( 'Semestre diferente das demais abas de horários.' );
					}
					$result['semestre'] = $parsed['semestre'];
					$result['lessons'] = array_merge( $result['lessons'], $parsed['lessons'] );
					$result['slots_por_periodo'][ $period ] = $parsed['slots'];
					foreach ( $parsed['inconsistencias'] as $issue ) {
						$result['inconsistencias'][] = array_merge( $issue, [ 'aba' => $period ] );
					}
					$result['abas'][] = [ 'nome' => $period, 'ocorrencias' => count( $parsed['lessons'] ) ];
				} catch ( Throwable $error ) {
					throw new RuntimeException( $period . ': ' . $error->getMessage() );
				}
			}
			if ( ! $result['abas'] ) {
				throw new RuntimeException( 'Nenhuma aba dos períodos ou categorias solicitados foi encontrada.' );
			}
			$result['slots'] = reset( $result['slots_por_periodo'] );
			$result['periodo'] = count( $result['abas'] ) === 1 ? $result['abas'][0]['nome'] : '';
			return $result;
		} catch ( Throwable $error ) {
			return new WP_Error( 'horarios_structure', $error->getMessage() );
		}
	}

	/** Keep coordinates and real merge ranges; never fill arbitrary blank cells. */
	private static function parse_sheet( $sheet, $strings, $period ) {
			$cells = [];
			foreach ( $sheet->sheetData->row as $row ) {
				foreach ( $row->c as $cell ) {
					$ref = (string) $cell['r'];
					list( $column, $number ) = self::position( $ref );
					$value = (string) $cell->v;
					if ( (string) $cell['t'] === 'e' ) {
						throw new RuntimeException( 'Erro de célula em ' . $ref . ': ' . $value );
					}
					if ( (string) $cell['t'] === 's' ) {
						if ( ! isset( $strings[ (int) $value ] ) ) {
							throw new RuntimeException( 'Texto ausente em ' . $ref );
						}
						$value = $strings[ (int) $value ];
					} elseif ( (string) $cell['t'] === 'inlineStr' ) {
						$cell->registerXPathNamespace( 's', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main' );
						$value = implode( '', array_map( 'strval', $cell->xpath( './/s:is//s:t' ) ) );
					}
					$value = self::plain( $value );
					if ( $value !== '' ) {
						$cells[ $number ][ $column ] = [ 'value' => $value, 'ref' => $ref ];
					}
				}
			}
			$merges = [];
			foreach ( $sheet->mergeCells->mergeCell ?? [] as $merge ) {
				list( $start, $end ) = explode( ':', (string) $merge['ref'] );
				$merges[ $start ] = self::position( $end );
			}
			ksort( $cells );
			return self::parse_grid( $cells, $merges, $period );
	}

	private static function parse_grid( $cells, $merges, $period ) {
		$names = [ 'segunda-feira', 'terca-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sabado', 'domingo' ];
		$days = [];
		$header = 0;
		foreach ( $cells as $row => $columns ) {
			$found = [];
			foreach ( $columns as $column => $cell ) {
				$day = array_search( self::key( $cell['value'] ), $names, true );
				if ( $day !== false ) {
					$end = $merges[ $cell['ref'] ][0] ?? 0;
					if ( $end <= $column || ( $end - $column + 1 ) % 2 ) {
						throw new RuntimeException( 'Cabeçalho de dia sem pares sala/disciplina em ' . $cell['ref'] );
					}
					$found[] = [ 'day' => $day, 'start' => $column, 'end' => $end ];
				}
			}
			if ( count( $found ) >= 5 ) {
				$days = $found;
				$header = $row;
				break;
			}
		}
		if ( ! $days || count( array_unique( array_column( $days, 'day' ) ) ) !== count( $days ) ) {
			throw new RuntimeException( 'Cabeçalho semanal incompleto ou ambíguo.' );
		}
		$time_column = min( array_column( $days, 'start' ) ) - 1;
		$semester = $cells[ $header ][ $time_column ]['value'] ?? '';
		if ( ! preg_match( '~^\d{4}[/\.]([12])$~', $semester ) || $period === '' ) {
			throw new RuntimeException( 'Semestre ou nome da aba não identificado.' );
		}
		$bands = [];
		$slots = [];
		foreach ( $cells as $row => $columns ) {
			if ( $row <= $header || empty( $columns[ $time_column ] ) ) {
				continue;
			}
			$cell = $columns[ $time_column ];
			if ( ! preg_match( '/^([MTN]\d+)\s+([0-2]\d:[0-5]\d)\s+([0-2]\d:[0-5]\d)$/u', $cell['value'], $time ) || $time[2] >= $time[3] || $time[3] > '23:59' ) {
				throw new RuntimeException( 'Horário não reconhecido em ' . $cell['ref'] );
			}
			$end = $merges[ $cell['ref'] ][1] ?? $row;
			if ( $end <= $row || isset( $slots[ $time[1] ] ) ) {
				throw new RuntimeException( 'Bloco sem linha de professor em ' . $cell['ref'] );
			}
			$slots[ $time[1] ] = true;
			$bands[] = [ 'row' => $row, 'end' => $end, 'slot' => $time[1], 'inicio' => $time[2], 'fim' => $time[3] ];
		}
		if ( ! $bands ) {
			throw new RuntimeException( 'Nenhum bloco de horário válido.' );
		}
		$sequence = $bands;
		usort( $sequence, fn( $a, $b ) => strcmp( $a['inicio'], $b['inicio'] ) );
		foreach ( $sequence as $index => $band ) {
			if ( $index && $sequence[ $index - 1 ]['fim'] > $band['inicio'] ) {
				throw new RuntimeException( 'Tempos oficiais sobrepostos na coluna de horários.' );
			}
		}
		// Auxiliary catalog only supplies codes with an unambiguous subject match.
		$catalog = [];
		foreach ( $cells as $columns ) {
			foreach ( $columns as $column => $cell ) {
				if ( $column > max( array_column( $days, 'end' ) ) && preg_match( '/^(.+?)\s*\(([A-Z]{2,}\s*\d+\s*-\s*\d+)\)$/su', $cell['value'], $match ) ) {
					$catalog[ self::key( $match[1] ) ][ preg_replace( '/\s+/', '', $match[2] ) ] = $match[2];
				}
			}
		}
		$lessons = [];
		$used = [];
		$consumed = [];
		foreach ( $bands as $band ) {
			foreach ( $days as $day ) {
				for ( $column = $day['start']; $column <= $day['end']; $column += 2 ) {
					$row = $band['row'];
					$room = $cells[ $row ][ $column ]['value'] ?? '';
					$title = $cells[ $row ][ $column + 1 ]['value'] ?? '';
					$consumed[ $row ][ $column ] = true;
					$consumed[ $row ][ $column + 1 ] = true;
					$teachers = [];
					for ( $line = $row + 1; $line <= $band['end']; $line++ ) {
						$consumed[ $line ][ $column + 1 ] = true;
						if ( isset( $cells[ $line ][ $column + 1 ] ) ) {
							$teachers[] = $cells[ $line ][ $column + 1 ]['value'];
						}
					}
					if ( $title === '' ) {
						if ( $room !== '' || $teachers ) {
							throw new RuntimeException( 'Sala ou professor sem disciplina na linha ' . $row );
						}
						continue;
					}
					$subject = $title;
					$group = '';
					$notes = '';
					$date = '';
					if ( preg_match( '/^(.*?)\n?\bTurma\s+([^\n]+)(?:\n(.*))?$/isu', $title, $match ) ) {
						$subject = self::plain( $match[1] );
						$group = self::plain( $match[2] );
						$notes = self::plain( $match[3] ?? '' );
					}
					if ( $subject === '' ) {
						throw new RuntimeException( 'Disciplina vazia na linha ' . $row );
					}
					$explicit_code = '';
					if ( preg_match( '/^(.+?)\s*\(([A-Z]{2,}\s*\d+\s*-\s*\d+)\)$/su', $subject, $match ) ) {
						$subject = self::plain( $match[1] );
						$explicit_code = $match[2];
					}
					if ( preg_match( '/(?:^|\n)Data:\s*(\d{2}\/\d{2}\/\d{4})(?:\n|$)/iu', $notes, $match ) ) {
						$date = $match[1];
						list( $d, $m, $y ) = array_map( 'intval', explode( '/', $date ) );
						if ( ! checkdate( $m, $d, $y ) ) {
							throw new RuntimeException( 'Data inválida na linha ' . $row );
						}
						$notes = trim( str_replace( trim( $match[0] ), '', $notes ) );
					}
					$base = self::key( preg_replace( '/\s+(?:Teo\.|Lab\.)$/iu', '', $subject ) );
					$codes = $catalog[ $base ] ?? [];
					// A shared cell can explicitly list more than one catalog subject.
					$shared_codes = [];
					$subject_lines = array_values( array_filter( array_map( 'trim', explode( "\n", $subject ) ), 'strlen' ) );
					if ( ! $codes && count( $subject_lines ) > 1 ) {
						foreach ( $subject_lines as $line ) {
							$line_codes = $catalog[ self::key( preg_replace( '/\s+(?:Teo\.|Lab\.)$/iu', '', $line ) ) ] ?? [];
							if ( count( $line_codes ) !== 1 ) {
								$shared_codes = [];
								break;
							}
							$shared_codes[] = reset( $line_codes );
						}
					}
					$ref = $cells[ $row ][ $column + 1 ]['ref'];
					$lesson = [
						'periodo' => $period, 'dia' => $day['day'], 'inicio' => $band['inicio'], 'fim' => $band['fim'],
						'slot' => $band['slot'], 'disciplina' => preg_replace( '/\s+/u', ' ', $subject ),
						'turma' => $group, 'sala' => $room, 'professor' => implode( ' / ', $teachers ),
						'codigo' => $explicit_code !== '' ? $explicit_code : ( count( $codes ) === 1 ? reset( $codes ) : implode( ' / ', array_unique( $shared_codes ) ) ), 'data' => $date,
						'observacoes' => $notes, 'original' => $title, 'origem' => $ref,
					];
					// Include every field plus a multiplicity counter: even identical entries survive.
					$hash = hash( 'sha256', wp_json_encode( array_diff_key( $lesson, [ 'origem' => true ] ) ) );
					$used[ $hash ] = ( $used[ $hash ] ?? 0 ) + 1;
					$lesson['id'] = $hash . '-' . $used[ $hash ];
					$lessons[] = $lesson;
				}
			}
		}
		// Reject unconsumed rows inside the weekly grid instead of silently dropping classes.
		foreach ( $cells as $row => $columns ) {
			if ( $row <= $header ) {
				continue;
			}
			foreach ( $days as $day ) {
				foreach ( $columns as $column => $cell ) {
					if ( $column >= $day['start'] && $column <= $day['end'] ) {
						if ( empty( $consumed[ $row ][ $column ] ) ) {
							throw new RuntimeException( 'Conteúdo fora de um horário reconhecido em ' . $cell['ref'] );
						}
					}
				}
			}
		}
		$issues = [];
		// Room changes must not conceal conflicts for the same explicitly identified class.
		$classes = [];
		foreach ( $lessons as $lesson ) {
			if ( $lesson['turma'] === '' ) {
				continue;
			}
			$key = wp_json_encode( [ self::key( $lesson['disciplina'] ), preg_replace( '/\s+/', '', $lesson['codigo'] ), $lesson['turma'], $lesson['dia'], $lesson['data'] ] );
			foreach ( $classes[ $key ] ?? [] as $previous ) {
				if ( $lesson['inicio'] < $previous['fim'] && $previous['inicio'] < $lesson['fim'] ) {
					$issues[] = [ 'tipo' => 'sobreposicao', 'ocorrencias' => [ $previous['id'], $lesson['id'] ], 'celulas' => [ $previous['origem'], $lesson['origem'] ] ];
				}
			}
			$classes[ $key ][] = $lesson;
		}
		return [
			'lessons' => $lessons, 'periodo' => $period, 'semestre' => $semester,
			// Includes empty slots, so a missing class never closes a gap in the sequence.
			'slots' => array_map( fn( $band ) => array_intersect_key( $band, array_flip( [ 'slot', 'inicio', 'fim' ] ) ), $sequence ),
			'inconsistencias' => $issues,
		];
	}

	/** A DB advisory lock prevents concurrent refreshes, including persistent object caches. */
	public static function snapshot() {
		global $wpdb;
		$cached = get_option( self::CACHE, [] );
		if ( time() - (int) get_option( self::CACHE . '_attempt', 0 ) < self::INTERVAL ) {
			return self::available( $cached );
		}
		$lock = 'fisica_horarios_' . md5( $wpdb->prefix . DB_NAME );
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== 1 ) {
			return self::available( $cached );
		}
		try {
			// Re-read options after acquiring the lock; another request may have refreshed them.
			wp_cache_delete( self::CACHE, 'options' );
			wp_cache_delete( self::CACHE . '_attempt', 'options' );
			$cached = get_option( self::CACHE, [] );
			if ( time() - (int) get_option( self::CACHE . '_attempt', 0 ) < self::INTERVAL ) {
				return self::available( $cached );
			}
			update_option( self::CACHE . '_attempt', time(), false );
			$parsed = self::download();
			if ( is_wp_error( $parsed ) ) {
				return self::failure( $cached, $parsed );
			}
			$version = hash( 'sha256', wp_json_encode( $parsed ) );
			// Confirm a fully empty timetable in a second independent export before clearing it.
			if ( ! $parsed['lessons'] && ! empty( $cached['lessons'] ) && get_option( self::CACHE . '_empty', '' ) !== $version ) {
				update_option( self::CACHE . '_empty', $version, false );
				return self::failure( $cached, new WP_Error( 'horarios_empty', 'Grade vazia aguardando confirmação na próxima consulta.' ) );
			}
			delete_option( self::CACHE . '_empty' );
			$parsed['version'] = $version;
			$parsed['updated_at'] = $version === ( $cached['version'] ?? '' ) ? $cached['updated_at'] : gmdate( 'c' );
			$parsed['checked_at'] = gmdate( 'c' );
			$parsed['stale'] = false;
			if ( $version !== ( $cached['version'] ?? '' ) && $parsed['inconsistencias'] ) {
				error_log( '[fisica-horarios] inconsistencias: ' . wp_json_encode( $parsed['inconsistencias'] ) );
			}
			// One option row is replaced atomically only after the entire export passes validation.
			update_option( self::CACHE, $parsed, false );
			return $parsed;
		} catch ( Throwable $error ) {
			return self::failure( $cached, new WP_Error( 'horarios_sync', $error->getMessage() ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function available( $cached ) {
		return isset( $cached['lessons'] ) ? $cached : new WP_Error( 'horarios_unavailable', 'Aguardando a primeira leitura válida da planilha.', [ 'status' => 503 ] );
	}

	private static function failure( $cached, $error ) {
		error_log( '[fisica-horarios] ' . $error->get_error_code() . ': ' . $error->get_error_message() );
		if ( $error->get_error_code() !== 'horarios_empty' ) {
			delete_option( self::CACHE . '_empty' );
		}
		if ( isset( $cached['lessons'] ) ) {
			$cached['stale'] = true;
			update_option( self::CACHE, $cached, false );
		}
		return self::available( $cached );
	}

	private static function download() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$path = wp_tempnam( 'fisica-horarios.xlsx' );
		if ( ! $path ) {
			return new WP_Error( 'horarios_temp', 'Não foi possível criar o arquivo temporário.' );
		}
		try {
			$response = wp_remote_get( self::SOURCE . '&_=' . time(), [
				'timeout' => 15, 'redirection' => 3, 'stream' => true, 'filename' => $path,
				'limit_response_size' => 5 * 1024 * 1024, 'headers' => [ 'Cache-Control' => 'no-cache' ],
			] );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
				return new WP_Error( 'horarios_http', 'Google Sheets respondeu HTTP ' . wp_remote_retrieve_response_code( $response ) );
			}
			return self::parse_file( $path );
		} finally {
			wp_delete_file( $path );
		}
	}

	public static function register_route() {
		register_rest_route( 'fisica/v1', '/horarios', [
			'methods' => 'GET', 'permission_callback' => '__return_true',
			'callback' => function () {
				$data = self::snapshot();
				if ( is_wp_error( $data ) ) {
					$response = new WP_REST_Response( [ 'message' => $data->get_error_message() ], 503 );
				} else {
					$response = new WP_REST_Response( $data );
				}
				$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0' );
				return $response;
			},
		] );
	}
}
add_action( 'rest_api_init', [ 'Fisica_Horarios_Sheets', 'register_route' ] );
