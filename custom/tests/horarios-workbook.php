<?php
/** Independent, read-only cell reconciliation for an official XLSX export. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 404 ); exit; }

function audit_column( $letters ) {
    $column = 0;
    foreach ( str_split( $letters ) as $letter ) { $column = $column * 26 + ord( $letter ) - 64; }
    return $column;
}
function audit_ref( $column, $row ) {
    $letters = '';
    while ( $column > 0 ) { $column--; $letters = chr( 65 + $column % 26 ) . $letters; $column = intdiv( $column, 26 ); }
    return $letters . $row;
}
function audit_key( $s ) { return strtolower( remove_accents( preg_replace( '/\s+/u', ' ', trim( $s ) ) ) ); }

function verify_workbook( $path, $api_path = null ) {
    $official = Fisica_Horarios_Sheets::parse_file( $path );
    check( ! is_wp_error( $official ), 'official complete export passes validation' );
    $zip = new PclZip( $path );
    $files = $zip->extract( PCLZIP_OPT_EXTRACT_AS_STRING );
    $xmls = array_column( $files, 'content', 'filename' );
    $book = simplexml_load_string( $xmls['xl/workbook.xml'] );
    $rels = simplexml_load_string( $xmls['xl/_rels/workbook.xml.rels'] );
    $strings = simplexml_load_string( $xmls['xl/sharedStrings.xml'] ); $texts = [];
    foreach ( $strings->si as $si ) { $si->registerXPathNamespace( 's', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main' ); $texts[] = implode( '', array_map( 'strval', $si->xpath( './/s:t' ) ) ); }
    $by_source = [];
    foreach ( $official['lessons'] as $lesson ) { $by_source[$lesson['periodo']][$lesson['origem']][] = $lesson; }
    $source_counts = []; $verified = []; $merge_count = 0; $missing_codes = [];
    $day_names = [ 'segunda-feira', 'terca-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sabado', 'domingo' ];
    foreach ( $book->sheets->sheet as $tab ) {
        $name = (string) $tab['name'];
        if ( ! preg_match( '/^\d+[º°o]?\s+período(?:\s+.*)?$|^Eletivas[-_\s]|^Eng[-_\s]|^(?:Qui_Eng|Mat_Com|Geo_Oce_Bio)$/u', $name ) ) { continue; }
        $id = (string) $tab->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
        $target = '';
        foreach ( $rels->Relationship as $r ) { if ( (string) $r['Id'] === $id ) { $target = (string) $r['Target']; } }
        $target = str_starts_with( $target, '/' ) ? ltrim( $target, '/' ) : 'xl/' . $target;
        $sheet = simplexml_load_string( $xmls[$target] ); $raw = []; $positions = []; $merges = [];
        foreach ( $sheet->sheetData->row as $r ) {
            foreach ( $r->c as $c ) {
                $ref = (string) $c['r']; $value = (string) $c->v;
                if ( (string) $c['t'] === 's' ) { $value = $texts[(int) $value]; }
                if ( (string) $c['t'] === 'inlineStr' ) { $value = (string) $c->is->t; }
                $value = trim( str_replace( [ "\r\n", "\r", "\xc2\xa0" ], [ "\n", "\n", ' ' ], $value ) );
                if ( $value !== '' ) {
                    preg_match( '/^([A-Z]+)(\d+)$/', $ref, $m );
                    $raw[$ref] = $value; $positions[$ref] = [ audit_column( $m[1] ), (int) $m[2] ];
                }
            }
        }
        foreach ( $sheet->mergeCells->mergeCell as $m ) { [ $anchor, $end ] = explode( ':', (string) $m['ref'] ); $merges[$anchor] = $end; }
        $merge_count += count( $merges ); $days = [];
        foreach ( $raw as $ref => $value ) {
            $day = array_search( audit_key( $value ), $day_names, true );
            if ( $day !== false ) {
                preg_match( '/^([A-Z]+)(\d+)$/', $merges[$ref], $m );
                $days[] = [ $day, $positions[$ref][0], audit_column( $m[1] ), $positions[$ref][1] ];
            }
        }
        $time_column = min( array_column( $days, 1 ) ) - 1;
        $last_day_column = max( array_column( $days, 2 ) ); $catalog = [];
        foreach ( $raw as $ref => $value ) {
            if ( $positions[$ref][0] > $last_day_column && preg_match( '/^(.+?)\s*\(([A-Z]{2,}\s*\d+\s*-\s*\d+)\)$/su', $value, $m ) ) { $catalog[audit_key( $m[1] )][preg_replace( '/\s+/', '', $m[2] )] = $m[2]; }
        }
        $source_counts[$name] = 0; $source_slots = [];
        foreach ( $raw as $ref => $value ) {
            [ $column, $row ] = $positions[$ref];
            if ( $column !== $time_column || ! preg_match( '/^([MTN]\d+)\s+(\d{2}:\d{2})\s+(\d{2}:\d{2})$/u', $value, $time ) ) { continue; }
            preg_match( '/(\d+)$/', $merges[$ref], $m ); $end_row = (int) $m[1];
            $source_slots[] = [ 'slot' => $time[1], 'inicio' => $time[2], 'fim' => $time[3] ];
            foreach ( $days as [ $day, $start, $end ] ) {
                for ( $room_column = $start; $room_column < $end; $room_column += 2 ) {
                    $title_ref = audit_ref( $room_column + 1, $row ); $title = $raw[$title_ref] ?? '';
                    if ( $title === '' ) { continue; }
                    $source_counts[$name]++;
                    check( count( $by_source[$name][$title_ref] ?? [] ) === 1, 'one occurrence for source cell ' . $name . '!' . $title_ref );
                    $lesson = $by_source[$name][$title_ref][0]; $verified[] = $lesson['id'];
                    $teachers = [];
                    for ( $line = $row + 1; $line <= $end_row; $line++ ) { $teacher = $raw[audit_ref( $room_column + 1, $line )] ?? ''; if ( $teacher !== '' ) { $teachers[] = $teacher; } }
                    $parts = preg_split( '/\bTurma\s+/u', $title, 2 ); $subject = trim( $parts[0] ); $class = isset( $parts[1] ) ? trim( explode( "\n", $parts[1] )[0] ) : '';
                    $code = '';
                    if ( preg_match( '/^(.+?)\s*\(([A-Z]{2,}\s*\d+\s*-\s*\d+)\)$/su', $subject, $m ) ) { $subject = trim( $m[1] ); $code = $m[2]; }
                    if ( $code === '' ) {
                        $candidates = $catalog[audit_key( preg_replace( '/\s+(?:Teo\.|Lab\.)$/iu', '', $subject ) )] ?? [];
                        if ( count( $candidates ) === 1 ) { $code = reset( $candidates ); }
                        elseif ( substr_count( $subject, "\n" ) ) {
                            $shared = [];
                            foreach ( explode( "\n", $subject ) as $subject_line ) {
                                if ( trim( $subject_line ) === '' ) { continue; }
                                $one = $catalog[audit_key( preg_replace( '/\s+(?:Teo\.|Lab\.)$/iu', '', trim( $subject_line ) ) )] ?? [];
                                if ( count( $one ) !== 1 ) { $shared = []; break; }
                                $shared[] = reset( $one );
                            }
                            $code = implode( ' / ', array_unique( $shared ) );
                        }
                    }
                    if ( $code === '' ) { $missing_codes[$name][$lesson['disciplina']] = true; }
                    check( $lesson['original'] === $title && $lesson['disciplina'] === preg_replace( '/\s+/u', ' ', $subject ) && $lesson['turma'] === $class && $lesson['sala'] === ( $raw[audit_ref( $room_column, $row )] ?? '' ) && $lesson['professor'] === implode( ' / ', $teachers ) && $lesson['dia'] === $day && $lesson['slot'] === $time[1] && $lesson['inicio'] === $time[2] && $lesson['fim'] === $time[3] && $lesson['codigo'] === $code, 'all original fields and catalog/inline codes ' . $name . '!' . $title_ref );
                }
            }
        }
        usort( $source_slots, fn( $a, $b ) => strcmp( $a['inicio'], $b['inicio'] ) );
        check( $official['slots_por_periodo'][$name] === $source_slots, 'all official time definitions for ' . $name );
    }
    $counts = array_column( $official['abas'], 'ocorrencias', 'nome' );
    check( $source_counts === $counts, 'all requested tabs and source occurrence counts match the complete export' );
    check( count( $verified ) === count( $official['lessons'] ) && count( array_unique( $verified ) ) === count( $verified ), 'no omitted, overwritten or accidentally duplicated source occurrence' );
    if ( $api_path ) {
        $api = json_decode( file_get_contents( $api_path ), true, 512, JSON_THROW_ON_ERROR );
        $expected = $official['lessons']; $actual = $api['lessons'];
        usort( $expected, fn( $a, $b ) => strcmp( $a['id'], $b['id'] ) );
        usort( $actual, fn( $a, $b ) => strcmp( $a['id'], $b['id'] ) );
        check( $actual === $expected, 'live WordPress endpoint matches every field of every independently audited source occurrence' );
        check( $api['abas'] === $official['abas'] && $api['slots_por_periodo'] === $official['slots_por_periodo'], 'live endpoint preserves every category and its own official time definitions' );
    }
    echo 'OFFICIAL: ', count( $source_counts ), ' tabs; ', count( $verified ), ' occurrences; ', $merge_count, " merges\n";
    foreach ( $source_counts as $name => $count ) { echo $name, ': ', $count, "\n"; }
    foreach ( $missing_codes as $name => $subjects ) { echo 'SOURCE NAME/CODE MISMATCH: ', $name, ' / ', implode( ' | ', array_keys( $subjects ) ), "\n"; }
}
