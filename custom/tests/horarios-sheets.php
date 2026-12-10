<?php
/** CLI only. Offline regression tests; never boots WordPress or changes its database. */
if ( PHP_SAPI !== 'cli' ) { http_response_code( 404 ); exit; }
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'DB_NAME', 'offline_test' );
define( 'PCLZIP_TEMPORARY_DIR', sys_get_temp_dir() . '/' );
function add_action( ...$args ) {}
function __( $s ) { return $s; }
function get_locale() { return 'pt_BR'; }
function wp_is_valid_utf8( $s ) { return preg_match( '//u', $s ) === 1; }
require_once ABSPATH . 'wp-includes/formatting.php';
function wp_json_encode( $v ) { return json_encode( $v ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['options'][ $k ] = $v; }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); }
function wp_cache_delete( ...$args ) {}
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
function wp_generate_password( ...$args ) { return bin2hex( random_bytes( 4 ) ); }
function wp_unique_filename( $dir, $name ) { return $name; }
function wp_delete_file( $path ) { unlink( $path ); }
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code']; }
class WP_Error {
    public function __construct( private $code, private $message, ...$args ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}
$wpdb = new class {
    public $prefix = 'test_';
    public $locked = false;
    public function prepare( $sql, ...$args ) { return $sql; }
    public function get_var( $sql ) { return strpos( $sql, 'GET_LOCK' ) !== false ? (int) ! $this->locked : 1; }
};
require ABSPATH . 'wp-content/themes/hello-elementor/includes/class-fisica-horarios-sheets.php';
require ABSPATH . 'wp-admin/includes/class-pclzip.php';
$options = [];
$requests = 0;
$mode = 'valid';
$fixture = '';
function wp_remote_get( $url, $args ) {
    $GLOBALS['requests']++;
    if ( $GLOBALS['mode'] === 'network' ) { return new WP_Error( 'network', 'Simulated outage' ); }
    if ( $GLOBALS['mode'] === 'html' ) { file_put_contents( $args['filename'], '<html>Sign in</html>' ); }
    elseif ( $GLOBALS['mode'] === 'truncated' ) { file_put_contents( $args['filename'], substr( file_get_contents( $GLOBALS['fixture'] ), 0, 150 ) ); }
    else { copy( $GLOBALS['fixture'], $args['filename'] ); }
    return [ 'response' => [ 'code' => $GLOBALS['mode'] === 'http' ? 503 : 200 ] ];
}
function check( $condition, $label ) {
    if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
    $GLOBALS['passed'] = ( $GLOBALS['passed'] ?? 0 ) + 1;
    echo 'PASS: ', $label, "\n";
}
function parts( $values, $offset = 0, $column_offset = 0 ) {
    $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $move = function( $ref ) use ( $offset, $column_offset ) {
        preg_match( '/([A-Z]+)(\d+)/', $ref, $m );
        $number = 0;
        foreach ( str_split( $m[1] ) as $letter ) { $number = $number * 26 + ord( $letter ) - 64; }
        $number += $column_offset;
        $letters = '';
        while ( $number > 0 ) { $number--; $letters = chr( 65 + $number % 26 ) . $letters; $number = intdiv( $number, 26 ); }
        return $letters . ( (int) $m[2] + $offset );
    };
    $rows = [];
    foreach ( $values as $ref => $value ) {
        preg_match( '/([A-Z]+)(\d+)/', $ref, $m );
        $row = (int) $m[2] + $offset;
        $rows[ $row ][] = '<c r="' . $move( $ref ) . '" t="inlineStr"><is><t>' . htmlspecialchars( $value, ENT_XML1, 'UTF-8' ) . '</t></is></c>';
    }
    ksort( $rows );
    $data = '';
    foreach ( $rows as $row => $cells ) { $data .= '<row r="' . $row . '">' . implode( '', $cells ) . '</row>'; }
    $merges = '';
    foreach ( [ 'B1:E1', 'F1:I1', 'J1:M1', 'N1:Q1', 'R1:U1', 'A2:A3', 'A4:A5' ] as $merge ) {
        $merge = implode( ':', array_map( $move, explode( ':', $merge ) ) );
        $merges .= '<mergeCell ref="' . $merge . '"/>';
    }
    return [
        'xl/workbook.xml' => '<workbook xmlns="' . $ns . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="1º período" r:id="s1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="s1" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet xmlns="' . $ns . '"><sheetData>' . $data . '</sheetData><mergeCells>' . $merges . '</mergeCells></worksheet>',
    ];
}
function zip_fixture( $parts ) {
    $path = tempnam( sys_get_temp_dir(), 'horarios-test-' );
    unlink( $path );
    $files = [];
    foreach ( $parts as $name => $content ) { $files[] = [ PCLZIP_ATT_FILE_NAME => $name, PCLZIP_ATT_FILE_CONTENT => $content ]; }
    $zip = new PclZip( $path );
    if ( ! $zip->create( $files ) ) { throw new RuntimeException( $zip->errorInfo() ); }
    $GLOBALS['temporary'][] = $path;
    return $path;
}
function workbook_parts( $tabs ) {
    $result = []; $sheets = ''; $relationships = ''; $index = 0;
    foreach ( $tabs as $name => $values ) {
        $index++;
        $one = parts( $values );
        $result['xl/worksheets/sheet' . $index . '.xml'] = $one['xl/worksheets/sheet1.xml'];
        $sheets .= '<sheet name="' . htmlspecialchars( $name, ENT_XML1, 'UTF-8' ) . '" r:id="r' . $index . '"/>';
        $relationships .= '<Relationship Id="r' . $index . '" Target="/xl/worksheets/sheet' . $index . '.xml"/>';
    }
    $result['xl/workbook.xml'] = '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $sheets . '</sheets></workbook>';
    $result['xl/_rels/workbook.xml.rels'] = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relationships . '</Relationships>';
    return $result;
}
function refresh() {
    update_option( Fisica_Horarios_Sheets::CACHE . '_attempt', 0 );
    return Fisica_Horarios_Sheets::snapshot();
}
try {
    $values = [
        'A1' => '2026/2', 'B1' => 'SEGUNDA-FEIRA', 'F1' => 'TERÇA-FEIRA', 'J1' => 'QUARTA-FEIRA', 'N1' => 'QUINTA-FEIRA', 'R1' => 'SEXTA-FEIRA',
        'A2' => "M1 07:00\n07:50", 'A4' => "T1 12:30\n13:20",
        'B2' => 'Sala A', 'C2' => "Física Teo.\nTurma 1", 'C3' => 'Professor A',
        'D2' => 'Sala B', 'E2' => "Física Teo.\nTurma 1", 'E3' => 'Professor B',
        'B4' => 'Lab C', 'C4' => "Física Lab.\nTurma 2", 'C5' => 'Professor C',
        'Y6' => "Física\n(FIS 01-12345)",
    ];
    $base = Fisica_Horarios_Sheets::parse_parts( parts( $values ) );
    check( ! is_wp_error( $base ) && count( $base['lessons'] ) === 3, 'all occurrences, including simultaneous classes and repeated subject on same day' );
    check( count( array_unique( array_column( $base['lessons'], 'id' ) ) ) === 3, 'unique occurrence IDs' );
    check( $base['lessons'][1]['sala'] === 'Sala B' && $base['lessons'][1]['professor'] === 'Professor B', 'simultaneous class keeps its own room and teacher' );
    check( $base['lessons'][2]['turma'] === '2' && $base['lessons'][2]['slot'] === 'T1', 'laboratory, group and shift' );
    check( $base['lessons'][0]['codigo'] === 'FIS 01-12345' && $base['lessons'][0]['data'] === '', 'catalog code; absent dates stay absent' );
    check( $base['slots'] === [ [ 'slot' => 'M1', 'inicio' => '07:00', 'fim' => '07:50' ], [ 'slot' => 'T1', 'inicio' => '12:30', 'fim' => '13:20' ] ], 'official slot metadata is read from the grid without an arbitrary gap tolerance' );
    check( count( $base['inconsistencias'] ) === 1 && $base['inconsistencias'][0]['celulas'] === [ 'C2', 'E2' ], 'overlap for one subject and class across rooms is recorded without deleting either occurrence' );
    $separate = $values; $separate['E2'] = "Física Teo.\nTurma 2";
    check( Fisica_Horarios_Sheets::parse_parts( parts( $separate ) )['inconsistencias'] === [], 'simultaneous distinct classes are not reported as an overlap' );
    $reordered = Fisica_Horarios_Sheets::parse_parts( parts( $values, 3 ) );
    check( array_column( $reordered['lessons'], 'id' ) === array_column( $base['lessons'], 'id' ), 'moving the entire grid retains occurrence identity' );
    $reordered = Fisica_Horarios_Sheets::parse_parts( parts( $values, 4, 3 ) );
    check( array_column( $reordered['lessons'], 'id' ) === array_column( $base['lessons'], 'id' ), 'moving rows and columns preserves rooms, days, codes and occurrence identity' );
    $swapped = [];
    foreach ( $values as $ref => $value ) {
        preg_match( '/([A-Z]+)(\d+)/', $ref, $m );
        $row = (int) $m[2];
        if ( $row >= 2 && $row <= 5 ) { $row = $row <= 3 ? $row + 2 : $row - 2; }
        $swapped[$m[1] . $row] = $value;
    }
    $reordered = Fisica_Horarios_Sheets::parse_parts( parts( $swapped ) );
    $expected_ids = array_column( $base['lessons'], 'id' ); sort( $expected_ids );
    $actual_ids = array_column( $reordered['lessons'], 'id' ); sort( $actual_ids );
    check( $actual_ids === $expected_ids, 'reordering complete time blocks does not lose or merge classes' );
    $identical = $values;
    $identical['D2'] = 'Sala A'; $identical['E3'] = 'Professor A';
    $same = Fisica_Horarios_Sheets::parse_parts( parts( $identical ) );
    check( count( $same['lessons'] ) === 3 && $same['lessons'][0]['id'] !== $same['lessons'][1]['id'], 'even identical simultaneous occurrences are preserved' );
    $fixture = zip_fixture( parts( $values ) );
    $first = refresh();
    check( count( $first['lessons'] ) === 3 && ! $first['stale'], 'XLSX read through the WordPress bundled PclZip' );
    $before = $requests;
    Fisica_Horarios_Sheets::snapshot(); Fisica_Horarios_Sheets::snapshot();
    check( $requests === $before, 'shared cache avoids repeat upstream requests within 30 seconds' );
    $changed = $values;
    $changed['A2'] = "M1 07:10\n08:00"; $changed['C3'] = 'Novo professor'; $changed['B2'] = 'Nova sala';
    $changed['C2'] = "Nova disciplina\nTurma 9\nData: 10/12/2026\nObservação de teste";
    $fixture = zip_fixture( parts( $changed ) );
    $next = refresh();
    $lesson = $next['lessons'][0];
    check( $next['version'] !== $first['version'] && $lesson['inicio'] === '07:10' && $lesson['fim'] === '08:00', 'automatic time update invalidates the snapshot version' );
    check( $lesson['professor'] === 'Novo professor' && $lesson['sala'] === 'Nova sala' && $lesson['turma'] === '9' && $lesson['disciplina'] === 'Nova disciplina', 'teacher, room, group and subject update together' );
    check( $lesson['data'] === '10/12/2026' && $lesson['observacoes'] === 'Observação de teste', 'explicit dates and observations' );
    $added = $changed;
    $added['J4'] = 'Outra sala'; $added['K4'] = "Nova aula\nTurma 8"; $added['K5'] = 'Outro professor';
    $fixture = zip_fixture( parts( $added ) );
    check( count( refresh()['lessons'] ) === 4, 'inclusion and different weekday' );
    unset( $added['D2'], $added['E2'], $added['E3'] );
    $fixture = zip_fixture( parts( $added ) );
    $valid = refresh();
    check( count( $valid['lessons'] ) === 3 && $valid['lessons'][1]['sala'] === 'Lab C', 'deletion does not remove other occurrences' );
    foreach ( [ 'network', 'http', 'html', 'truncated' ] as $failure ) {
        $mode = $failure;
        $stale = refresh();
        check( $stale['stale'] && $stale['lessons'] === $valid['lessons'] && $stale['version'] === $valid['version'], $failure . ' preserves last valid snapshot' );
    }
    $mode = 'valid';
    check( ! refresh()['stale'], 'automatic recovery after an outage' );
    $wpdb->locked = true; $before = $requests;
    check( count( refresh()['lessons'] ) === 3 && $requests === $before, 'concurrent refresh returns cache without a second download' );
    $wpdb->locked = false;
    $invalid = $values; unset( $invalid['C2'] );
    $fixture = zip_fixture( parts( $invalid ) );
    check( refresh()['lessons'] === $valid['lessons'], 'partially edited class with dangling room is rejected atomically' );
    $empty = array_filter( $values, fn( $ref ) => in_array( $ref, [ 'A1', 'B1', 'F1', 'J1', 'N1', 'R1', 'A2', 'A4' ], true ), ARRAY_FILTER_USE_KEY );
    $fixture = zip_fixture( parts( $empty ) );
    check( count( refresh()['lessons'] ) === 3, 'first empty export cannot erase valid classes' );
    $mode = 'network'; refresh(); $mode = 'valid';
    check( count( refresh()['lessons'] ) === 3, 'failure between empty exports resets empty-deletion confirmation' );
    check( refresh()['lessons'] === [], 'confirmed complete deletion is accepted on the second export' );
    $invalid = parts( $values ); $invalid['xl/worksheets/sheet1.xml'] = '<worksheet>';
    check( is_wp_error( Fisica_Horarios_Sheets::parse_parts( $invalid ) ), 'incomplete XML rejected' );
    $invalid = $values; $invalid['A2'] = "M1 29:00\n30:00";
    check( is_wp_error( Fisica_Horarios_Sheets::parse_parts( parts( $invalid ) ) ), 'invalid times rejected' );
    $invalid = $values; $invalid['A4'] = "T1 07:40\n08:30";
    check( is_wp_error( Fisica_Horarios_Sheets::parse_parts( parts( $invalid ) ) ), 'overlapping definitions of official slots reject the incomplete update' );
    $invalid = $values; $invalid['D3'] = 'Unconsumed information';
    check( is_wp_error( Fisica_Horarios_Sheets::parse_parts( parts( $invalid ) ) ), 'unexpected nonempty grid cells cannot be silently dropped' );
    check( ! str_contains( Fisica_Horarios_Sheets::SOURCE, 'gid=' ), 'synchronization downloads one complete workbook instead of a single tab' );
    $categories = [ '1º período', '1º período veteranos', '8º período', 'Eletivas-DFT', 'Eletivas-DEQ', 'Eng-1', 'Eng-4', 'Qui_Eng', 'Mat_Com', 'Geo_Oce_Bio' ];
    $tabs = array_fill_keys( $categories, $separate );
    $tabs['Sobre'] = []; $tabs['PPGF'] = []; $tabs['Quadro de salas'] = [];
    $multi = Fisica_Horarios_Sheets::parse_parts( workbook_parts( $tabs ) );
    check( ! is_wp_error( $multi ) && count( $multi['lessons'] ) === 30 && array_column( $multi['abas'], 'nome' ) === $categories, 'all requested categories discovered while reference and unrequested tabs are excluded' );
    check( count( array_unique( array_column( $multi['lessons'], 'id' ) ) ) === 30, 'identical lesson fields and coordinates on different tabs never overwrite each other' );
    $reversed = Fisica_Horarios_Sheets::parse_parts( workbook_parts( array_reverse( $tabs, true ) ) );
    $expected_ids = array_column( $multi['lessons'], 'id' ); sort( $expected_ids );
    $actual_ids = array_column( $reversed['lessons'], 'id' ); sort( $actual_ids );
    check( $actual_ids === $expected_ids, 'reordering tabs preserves every occurrence identity' );
    $fixture = zip_fixture( workbook_parts( $tabs ) ); $all = refresh();
    check( count( $all['lessons'] ) === 30 && ! $all['stale'], 'complete workbook is cached in one atomic snapshot' );
    foreach ( $categories as $category ) {
        $edited = $tabs; $edited[$category]['C3'] = 'Professor alterado em ' . $category;
        $fixture = zip_fixture( workbook_parts( $edited ) ); $next = refresh();
        $selected = array_values( array_filter( $next['lessons'], fn( $l ) => $l['periodo'] === $category ) );
        check( count( $next['lessons'] ) === 30 && $selected[0]['professor'] === 'Professor alterado em ' . $category && ! $next['stale'], 'automatic changes are read from category ' . $category );
    }
    $edited = $tabs;
    $edited['Eng-1']['J4'] = 'Sala extra'; $edited['Eng-1']['K4'] = "Aula extra\nTurma 3"; $edited['Eng-1']['K5'] = 'Professor extra';
    unset( $edited['Mat_Com']['D2'], $edited['Mat_Com']['E2'], $edited['Mat_Com']['E3'] );
    $edited['Qui_Eng']['A2'] = "M1 07:10\n08:00";
    $edited['Eletivas-nova'] = $separate;
    $fixture = zip_fixture( workbook_parts( $edited ) ); $expanded = refresh();
    check( count( $expanded['lessons'] ) === 33 && count( $expanded['abas'] ) === 11, 'inclusion, deletion and a newly added requested tab synchronize together' );
    check( $expanded['slots_por_periodo']['Qui_Eng'][0]['inicio'] === '07:10' && $expanded['slots_por_periodo']['Eng-1'][0]['inicio'] === '07:00', 'each category retains its own source-defined time slots' );
    $broken = workbook_parts( $edited ); $broken['xl/worksheets/sheet8.xml'] = '<worksheet>';
    $fixture = zip_fixture( $broken ); $failed = refresh();
    check( $failed['stale'] && $failed['lessons'] === $expanded['lessons'] && $failed['version'] === $expanded['version'], 'one incomplete requested tab cannot partially overwrite any cached category' );
    $fixture = zip_fixture( workbook_parts( $edited ) );
    check( ! refresh()['stale'], 'all-category synchronization recovers automatically after a failed tab' );
    unset( $edited['Eng-4'] ); $fixture = zip_fixture( workbook_parts( $edited ) );
    check( count( refresh()['lessons'] ) === 30, 'deleting a requested source tab removes only its own lessons' );
    $invalid = workbook_parts( [ 'Sobre' => [] ] );
    check( is_wp_error( Fisica_Horarios_Sheets::parse_parts( $invalid ) ), 'a workbook with no requested categories is a read failure rather than an empty timetable' );
    foreach ( [ 'IME01-00508', 'QUI 01-03981' ] as $code ) {
        $coded = $values; $coded['Y6'] = "Física\n(" . $code . ')';
        check( Fisica_Horarios_Sheets::parse_parts( parts( $coded ) )['lessons'][0]['codigo'] === $code, 'catalog supports official non-FIS code ' . $code );
    }
    $coded = $values; $coded['C2'] = "Monografia\n(FIS 04-09754)\nTurma 1";
    $explicit = Fisica_Horarios_Sheets::parse_parts( parts( $coded ) )['lessons'][0];
    check( $explicit['codigo'] === 'FIS 04-09754' && $explicit['disciplina'] === 'Monografia' && $explicit['original'] === $coded['C2'], 'inline codes identify monographs without losing the original cell or confusing different codes' );
    $coded['C2'] = "Física A\nFísica B\nTurma 1";
    $coded['Y6'] = 'Física A (FIS 01-12345)'; $coded['Y7'] = 'Física B (FIS 01-67890)';
    $shared = Fisica_Horarios_Sheets::parse_parts( parts( $coded ) );
    check( count( $shared['lessons'] ) === 3 && $shared['lessons'][0]['codigo'] === 'FIS 01-12345 / FIS 01-67890', 'explicit multiline shared subject preserves both unambiguous catalog codes without duplicating occurrences' );
    if ( isset( $argv[1] ) ) {
        require __DIR__ . '/horarios-workbook.php';
        verify_workbook( $argv[1], $argv[2] ?? null );
    }
    echo "TOTAL: ", $passed, " checks passed\n";
} finally {
    foreach ( $GLOBALS['temporary'] ?? [] as $path ) { if ( is_file( $path ) ) { unlink( $path ); } }
}
