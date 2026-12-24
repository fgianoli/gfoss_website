<?php
/**
 * Bootstrap dei test del plugin RNDT Manager.
 *
 * Fornisce il minimo indispensabile per far girare il codice del plugin fuori
 * da WordPress, dentro un container php:8.3-cli:
 *  - stub delle funzioni e classi WordPress usate dal plugin;
 *  - un database finto in memoria (RNDT_Database) che, come PostgreSQL,
 *    rifiuta le colonne che non esistono nella tabella. Le colonne sono lette
 *    dagli stessi CREATE TABLE del driver PostgreSQL e dalle migrazioni dello
 *    schema, così il test si accorge se il codice scrive su colonne mancanti;
 *  - un piccolo sistema di asserzioni.
 *
 * @package RNDT_Manager
 */

// ============================================================================
// Costanti WordPress e del plugin
// ============================================================================

define( 'ABSPATH', '/tmp/wp/' );
define( 'RNDT_MANAGER_PATH', dirname( __DIR__ ) . '/' );
define( 'RNDT_MANAGER_PLUGIN_DIR', RNDT_MANAGER_PATH );
define( 'RNDT_MANAGER_VERSION', 'test' );
define( 'HOUR_IN_SECONDS', 3600 );

// ============================================================================
// Stub delle funzioni WordPress
// ============================================================================

$GLOBALS['rndt_test_options'] = array();

function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function absint( $n ) { return abs( (int) $n ); }
function get_current_user_id() { return 1; }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function sanitize_file_name( $name ) { return preg_replace( '/[^A-Za-z0-9._-]/', '_', $name ); }
function sanitize_text_field( $text ) { return trim( (string) $text ); }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function post_type_exists( $type ) { return false; }
function wp_update_post( $data ) { return 1; }
function update_post_meta( $id, $key, $value ) { return true; }
function current_time( $type ) { return gmdate( 'Y-m-d H:i:s' ); }

function get_option( $name, $default = false ) {
    return array_key_exists( $name, $GLOBALS['rndt_test_options'] ) ? $GLOBALS['rndt_test_options'][ $name ] : $default;
}
function update_option( $name, $value ) {
    $GLOBALS['rndt_test_options'][ $name ] = $value;
    return true;
}
function delete_option( $name ) {
    unset( $GLOBALS['rndt_test_options'][ $name ] );
    return true;
}

/** Errore WordPress minimale. */
class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }
    public function get_error_message() { return $this->message; }
}

/** Risposta REST minimale. */
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct( $data = null, $status = 200 ) {
        $this->data   = $data;
        $this->status = $status;
    }
    public function get_data() { return $this->data; }
}

/** Richiesta REST minimale: i parametri sono quelli che il form invia in JSON. */
class WP_REST_Request implements ArrayAccess {
    private $params;
    public function __construct( $params = array() ) { $this->params = $params; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function get_params() { return $this->params; }
    public function offsetExists( $key ): bool { return isset( $this->params[ $key ] ); }
    public function offsetGet( $key ): mixed { return $this->params[ $key ] ?? null; }
    public function offsetSet( $key, $value ): void { $this->params[ $key ] = $value; }
    public function offsetUnset( $key ): void { unset( $this->params[ $key ] ); }
}

/** Controller REST base di WordPress (qui non serve alcun comportamento). */
abstract class WP_REST_Controller {}

// ============================================================================
// Database finto in memoria
// ============================================================================

/**
 * Sostituto di RNDT_Database con tabelle in memoria.
 *
 * Supporta le sole forme di query usate dal plugin sui metadati:
 * "SELECT ... FROM tabella WHERE colonna = :id [ORDER BY ...]".
 */
class RNDT_Database {

    /** @var RNDT_Database|null */
    private static $instance = null;

    /** @var array<string,array<int,array>> Righe per tabella */
    public $tables = array();

    /** @var array<string,string[]> Colonne ammesse per tabella */
    public $columns = array();

    /** @var array<string,int> Contatori per gli id seriali */
    public $serial = array();

    /** @var string Ultimo errore */
    private $last_error = '';

    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Svuota tutte le tabelle tra un test e l'altro.
     *
     * Svuota l'istanza esistente invece di crearne una nuova: repository e
     * controller tengono un riferimento al database ricevuto all'avvio.
     */
    public static function reset() {
        $db = self::get_instance();
        $db->tables = array();
        $db->serial = array();
    }

    private function __construct() {
        $this->columns = rndt_test_schema_columns();
    }

    /** @var string[] SQL passato a query(), per i test della migrazione */
    public $queries = array();

    /** @var bool Se true, query() fallisce come un utente senza permessi */
    public $fail_queries = false;

    public function get_connection() { return true; }
    public function get_last_error() { return $this->last_error; }
    public function get_driver_type() { return 'postgresql'; }
    public function get_schema() { return 'rndt'; }

    /** Registra lo statement; non lo esegue. */
    public function query( $sql, $params = array() ) {
        $this->queries[] = $sql;
        if ( $this->fail_queries ) {
            $this->last_error = 'permission denied for table rndt_metadata';
            return false;
        }
        return true;
    }

    /**
     * Inserisce una riga; fallisce come PostgreSQL se una colonna non esiste.
     */
    public function insert( $table, $data ) {
        $this->check_columns( $table, array_keys( $data ) );
        $this->serial[ $table ] = ( $this->serial[ $table ] ?? 0 ) + 1;
        $id = $this->serial[ $table ];

        // Come SELECT * su PostgreSQL: ogni colonna c'è, a NULL se non scritta.
        $row = array_fill_keys( $this->columns[ $table ], null );
        if ( 'rndt_metadata' === $table ) {
            // Default reali della tabella (gen_random_uuid(), CURRENT_TIMESTAMP...).
            $row['file_identifier']   = sprintf( '%08x-0000-4000-8000-%012x', $id, $id );
            $row['metadata_date']     = '2026-12-24 10:00:00';
            $row['validation_status'] = 'not_validated';
        }
        $this->tables[ $table ][ $id ] = array_merge( $row, array( 'id' => $id ), array_filter( $data, function ( $v ) {
            return null !== $v;
        } ) );
        return $id;
    }

    public function update( $table, $data, $where ) {
        $this->check_columns( $table, array_keys( $data ) );
        $count = 0;
        foreach ( $this->tables[ $table ] ?? array() as $id => $row ) {
            if ( $this->matches( $row, $where ) ) {
                $this->tables[ $table ][ $id ] = array_merge( $row, $data );
                $count++;
            }
        }
        return $count;
    }

    public function delete( $table, $where ) {
        foreach ( $this->tables[ $table ] ?? array() as $id => $row ) {
            if ( $this->matches( $row, $where ) ) {
                unset( $this->tables[ $table ][ $id ] );
            }
        }
        return true;
    }

    public function get_results( $sql, $params = array() ) {
        if ( ! preg_match( '/FROM\s+(\w+)\s+WHERE\s+(\w+)\s*=\s*(:\w+)/i', $sql, $m ) ) {
            throw new RuntimeException( "Query non supportata dal DB finto: $sql" );
        }
        $rows = array();
        foreach ( $this->tables[ $m[1] ] ?? array() as $row ) {
            if ( (string) ( $row[ $m[2] ] ?? '' ) === (string) $params[ $m[3] ] ) {
                $rows[] = $row;
            }
        }
        if ( stripos( $sql, 'ORDER BY sort_order' ) !== false ) {
            usort( $rows, function ( $a, $b ) {
                return ( $a['sort_order'] ?? 0 ) <=> ( $b['sort_order'] ?? 0 );
            } );
        }
        return $rows;
    }

    public function get_row( $sql, $params = array() ) {
        $rows = $this->get_results( $sql, $params );
        return $rows ? $rows[0] : null;
    }

    public function get_var( $sql, $params = array() ) {
        $row = $this->get_row( $sql, $params );
        if ( ! $row ) {
            return null;
        }
        preg_match( '/SELECT\s+(\w+)/i', $sql, $m );
        return $row[ $m[1] ] ?? null;
    }

    /** Verifica le colonne contro lo schema reale. */
    private function check_columns( $table, $keys ) {
        if ( ! isset( $this->columns[ $table ] ) ) {
            throw new RuntimeException( "Tabella sconosciuta: $table" );
        }
        $unknown = array_diff( $keys, $this->columns[ $table ] );
        if ( $unknown ) {
            throw new RuntimeException( "Colonne inesistenti in $table: " . implode( ', ', $unknown ) );
        }
    }

    private function matches( $row, $where ) {
        foreach ( $where as $col => $value ) {
            if ( (string) ( $row[ $col ] ?? '' ) !== (string) $value ) {
                return false;
            }
        }
        return true;
    }
}

/**
 * Colonne di ogni tabella, lette dai CREATE TABLE del driver PostgreSQL
 * e dalle colonne aggiunte dalle migrazioni dello schema (se presenti).
 *
 * @return array<string,string[]>
 */
function rndt_test_schema_columns() {
    $source = file_get_contents( RNDT_MANAGER_PATH . 'includes/database/class-rndt-database-postgresql.php' );
    preg_match_all( '/CREATE TABLE IF NOT EXISTS \{\$schema\}\.(\w+)\s*\((.*?)\n\s*\);?\s*"/s', $source, $tables, PREG_SET_ORDER );

    $columns = array();
    foreach ( $tables as $t ) {
        foreach ( preg_split( '/\n/', $t[2] ) as $line ) {
            if ( preg_match( '/^\s*([a-z_]+)\s+[A-Z]/', $line, $c ) && ! in_array( $c[1], array( 'unique', 'constraint', 'primary', 'foreign' ), true ) ) {
                $columns[ $t[1] ][] = $c[1];
            }
        }
    }

    // Colonne aggiunte dalle migrazioni dello schema.
    $upgrade = RNDT_MANAGER_PATH . 'includes/database/class-rndt-schema-upgrade.php';
    if ( file_exists( $upgrade ) ) {
        require_once $upgrade;
        foreach ( RNDT_Schema_Upgrade::get_added_columns() as $table => $defs ) {
            foreach ( array_keys( $defs ) as $col ) {
                $columns[ $table ][] = $col;
            }
        }
    }

    return $columns;
}

// ============================================================================
// Asserzioni
// ============================================================================

$GLOBALS['rndt_test_failures'] = 0;
$GLOBALS['rndt_test_passes']   = 0;

/**
 * Registra l'esito di un controllo.
 *
 * @param bool   $condition Condizione attesa vera
 * @param string $message   Descrizione del controllo
 */
function rndt_assert( $condition, $message ) {
    if ( $condition ) {
        $GLOBALS['rndt_test_passes']++;
        echo "  ok    $message\n";
    } else {
        $GLOBALS['rndt_test_failures']++;
        echo "  FAIL  $message\n";
    }
}

/** Stampa il riepilogo ed esce con codice d'errore se qualcosa è fallito. */
function rndt_test_done() {
    printf( "\n%d controlli ok, %d falliti\n", $GLOBALS['rndt_test_passes'], $GLOBALS['rndt_test_failures'] );
    exit( $GLOBALS['rndt_test_failures'] ? 1 : 0 );
}

// ============================================================================
// Classi del plugin
// ============================================================================

foreach ( array(
    'includes/codelists/class-rndt-inspire-themes.php',
    'includes/codelists/class-rndt-topic-categories.php',
    'includes/metadata/class-rndt-metadata-model.php',
    'includes/metadata/class-rndt-metadata-repository.php',
    'includes/xml/class-rndt-xml-namespaces.php',
    'includes/xml/class-rndt-xml-codelists.php',
    'includes/xml/class-rndt-xml-generator.php',
    'includes/validation/class-rndt-validation-result.php',
    'includes/validation/class-rndt-validation-rules.php',
    'includes/validation/class-rndt-validator.php',
    'includes/api/class-rndt-rest-controller.php',
    'includes/api/class-rndt-rest-metadata.php',
) as $file ) {
    require_once RNDT_MANAGER_PATH . $file;
}
// File aggiunti dalla correzione: caricati solo se esistono.
foreach ( array( 'includes/metadata/class-rndt-field-map.php' ) as $file ) {
    if ( file_exists( RNDT_MANAGER_PATH . $file ) ) {
        require_once RNDT_MANAGER_PATH . $file;
    }
}
