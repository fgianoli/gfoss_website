<?php
namespace GFOSS_Accounting;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * CRUD movimenti contabili. Tutto in una tabella custom (Schema::table_movement()).
 */
class Movement {

    /** Campi che i form possono scrivere. quota_id/socio_id/donazione_id li scrivono solo gli hook. */
    private const FIELDS = [
        'data', 'tipo', 'categoria_slug', 'importo', 'descrizione', 'socio_id', 'quota_id',
        'donazione_id', 'documento_url', 'documento_file', 'metodo', 'fin_5x1000', 'note',
    ];

    public static function categories( ?string $tipo = null ): array {
        global $wpdb;
        $sql = "SELECT * FROM " . Schema::table_category() . " WHERE attivo = 1";
        $args = [];
        if ( $tipo ) { $sql .= " AND tipo = %s"; $args[] = $tipo; }
        $sql .= " ORDER BY tipo, label";
        $prepared = $args ? $wpdb->prepare( $sql, $args ) : $sql;
        return $wpdb->get_results( $prepared, ARRAY_A ) ?: [];
    }

    public static function get( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table_movement() . " WHERE id = %d", $id
        ), ARRAY_A );
        return $row ?: null;
    }

    // ------------------------------------------------------------------
    // Scrittura
    // ------------------------------------------------------------------

    /**
     * Crea un movimento. Ritorna 0 se l'insert fallisce, per esempio quando
     * il vincolo UNIQUE su quota_id o donazione_id scarta un doppione.
     */
    public static function create( array $data ): int {
        global $wpdb;
        $row = self::sanitize( $data, false );
        $row['created_at'] = current_time( 'mysql', true );
        $row['created_by'] = get_current_user_id() ?: null;

        // Un doppione respinto dal vincolo UNIQUE e' un esito previsto, non un errore da mostrare.
        $suppress = $wpdb->suppress_errors( true );
        $ok       = $wpdb->insert( Schema::table_movement(), $row );
        $wpdb->suppress_errors( $suppress );
        if ( ! $ok ) { return 0; }

        $id = (int) $wpdb->insert_id;
        do_action( 'gfoss_accounting_movement_created', $id, $row );
        return $id;
    }

    /**
     * Aggiorna solo i campi presenti in $data. Quelli assenti restano come sono:
     * i form non hanno quota_id/socio_id/note/allegato, e prima venivano azzerati,
     * scollegando il movimento dalla quota (e la riconciliazione lo duplicava).
     */
    public static function update( int $id, array $data ): bool {
        global $wpdb;
        $row = self::sanitize( $data, true );
        if ( ! $row ) { return true; }
        return false !== $wpdb->update( Schema::table_movement(), $row, [ 'id' => $id ] );
    }

    /** Elimina il movimento e il suo allegato privato. */
    public static function delete( int $id ): bool {
        global $wpdb;
        $mov = self::get( $id );
        $ok  = (bool) $wpdb->delete( Schema::table_movement(), [ 'id' => $id ] );
        if ( $ok && $mov && ! empty( $mov['documento_file'] ) ) {
            Documento::delete_file( $mov['documento_file'] );
        }
        // Eliminato l'ultimo doppione di una quota, il vincolo UNIQUE si puo' attivare subito.
        if ( $ok && $mov && ! empty( $mov['quota_id'] ) && ! Schema::has_unique_quota() ) {
            Schema::add_unique_quota();
        }
        return $ok;
    }

    /**
     * Pulisce i dati in ingresso.
     *
     * @param bool $partial true per update: considera solo le chiavi presenti in $d.
     */
    private static function sanitize( array $d, bool $partial ): array {
        $out = [];
        foreach ( self::FIELDS as $k ) {
            if ( $partial && ! array_key_exists( $k, $d ) ) { continue; }
            $v = $d[ $k ] ?? null;
            switch ( $k ) {
                case 'data':
                    $date = self::clean_date( $v );
                    if ( $date === null ) {
                        if ( $partial ) { continue 2; }
                        $date = current_time( 'Y-m-d' );
                    }
                    $out[ $k ] = $date;
                    break;
                case 'tipo':
                    $out[ $k ] = in_array( $v, [ 'entrata', 'uscita' ], true ) ? $v : 'entrata';
                    break;
                case 'categoria_slug':
                    $out[ $k ] = sanitize_key( (string) $v );
                    break;
                case 'importo':
                    $out[ $k ] = self::parse_amount( $v );
                    break;
                case 'descrizione':
                    $out[ $k ] = sanitize_text_field( (string) $v );
                    break;
                case 'socio_id':
                case 'quota_id':
                case 'donazione_id':
                    $out[ $k ] = ! empty( $v ) ? (int) $v : null;
                    break;
                case 'documento_url':
                    $out[ $k ] = ( $v !== null && $v !== '' ) ? esc_url_raw( (string) $v ) : null;
                    break;
                case 'documento_file':
                    $out[ $k ] = ( $v !== null && $v !== '' ) ? basename( (string) $v ) : null;
                    break;
                case 'metodo':
                    $out[ $k ] = $v !== null ? sanitize_text_field( (string) $v ) : null;
                    break;
                case 'fin_5x1000':
                    $out[ $k ] = ! empty( $v ) ? 1 : 0;
                    break;
                case 'note':
                    $out[ $k ] = $v !== null ? sanitize_textarea_field( (string) $v ) : null;
                    break;
            }
        }
        return $out;
    }

    /** Data in formato AAAA-MM-GG valida, oppure null. */
    private static function clean_date( $v ): ?string {
        if ( ! is_string( $v ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', trim( $v ), $m ) ) { return null; }
        return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? trim( $v ) : null;
    }

    /**
     * Converte un importo scritto all'italiana o all'inglese in float a 2 decimali.
     *
     * "1.234,56" → 1234.56, "1234,5" → 1234.5, "1,234.56" → 1234.56,
     * "1.234" → 1234 (punto come separatore delle migliaia), "12.5" → 12.5.
     * Prima "1.234,56" diventava 1.234.
     */
    public static function parse_amount( $v ): float {
        if ( is_int( $v ) || is_float( $v ) ) { return round( (float) $v, 2 ); }
        if ( ! is_string( $v ) ) { return 0.0; }
        $s = preg_replace( '/[^\d.,\-]/', '', $v ); // via spazi, simbolo €, apostrofi
        if ( $s === '' || $s === null ) { return 0.0; }

        $last_dot   = strrpos( $s, '.' );
        $last_comma = strrpos( $s, ',' );
        if ( $last_dot !== false && $last_comma !== false ) {
            // Entrambi: l'ultimo dei due e' il separatore decimale.
            $dec = $last_comma > $last_dot ? ',' : '.';
            $th  = $dec === ',' ? '.' : ',';
            $s   = str_replace( [ $th, $dec ], [ '', '.' ], $s );
        } elseif ( $last_comma !== false ) {
            $s = str_replace( ',', '.', $s );
        } elseif ( $last_dot !== false && preg_match( '/^-?\d{1,3}(\.\d{3})+$/', $s ) ) {
            // Solo punti a gruppi di tre cifre: migliaia ("1.234", "12.345.678").
            $s = str_replace( '.', '', $s );
        }
        return round( (float) $s, 2 );
    }

    // ------------------------------------------------------------------
    // Lettura
    // ------------------------------------------------------------------

    /**
     * Intervallo [1 gennaio, 1 gennaio successivo) per filtrare un anno.
     * A differenza di YEAR(data) permette a MySQL di usare l'indice su data.
     *
     * @return array{0:string,1:string}
     */
    private static function year_range( int $year ): array {
        return [ sprintf( '%04d-01-01', $year ), sprintf( '%04d-01-01', $year + 1 ) ];
    }

    /** @return array{rows: array, total_count: int} */
    public static function paginated( array $filters = [], int $page = 1, int $per_page = 50 ): array {
        global $wpdb;
        $where = [ '1=1' ]; $args = [];
        if ( ! empty( $filters['anno'] ) ) {
            $where[] = 'data >= %s AND data < %s';
            array_push( $args, ...self::year_range( (int) $filters['anno'] ) );
        }
        if ( ! empty( $filters['tipo'] ) )      { $where[] = 'tipo = %s';          $args[] = sanitize_key( $filters['tipo'] ); }
        if ( ! empty( $filters['categoria'] ) ) { $where[] = 'categoria_slug = %s'; $args[] = sanitize_key( $filters['categoria'] ); }
        $w = implode( ' AND ', $where );
        $offset = max( 0, ( $page - 1 ) * $per_page );

        $rows_sql = "SELECT * FROM " . Schema::table_movement() . " WHERE $w ORDER BY data DESC, id DESC LIMIT %d OFFSET %d";
        $cnt_sql  = "SELECT COUNT(*) FROM " . Schema::table_movement() . " WHERE $w";

        $rows = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $args, [ $per_page, $offset ] ) ), ARRAY_A ) ?: [];
        $tot  = (int) $wpdb->get_var( $args ? $wpdb->prepare( $cnt_sql, $args ) : $cnt_sql );

        return [ 'rows' => $rows, 'total_count' => $tot ];
    }

    public static function exists_for_quota( int $quota_id ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table_movement() . " WHERE quota_id = %d LIMIT 1", $quota_id
        ) );
    }

    public static function exists_for_donazione( int $don_id ): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table_movement() . " WHERE donazione_id = %d LIMIT 1", $don_id
        ) );
    }

    /** Spese finanziate dal 5×1000 in un anno (rows). */
    public static function spese_5x1000( int $year ): array {
        global $wpdb;
        [ $from, $to ] = self::year_range( $year );
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . Schema::table_movement() . "
             WHERE tipo = 'uscita' AND fin_5x1000 = 1 AND data >= %s AND data < %s
             ORDER BY data ASC",
            $from, $to
        ), ARRAY_A ) ?: [];
    }

    public static function totals_year( int $year ): array {
        global $wpdb;
        [ $from, $to ] = self::year_range( $year );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT tipo, categoria_slug, SUM(importo) AS tot
             FROM " . Schema::table_movement() . "
             WHERE data >= %s AND data < %s GROUP BY tipo, categoria_slug",
            $from, $to
        ), ARRAY_A ) ?: [];

        $entrate = []; $uscite = []; $tot_e = 0.0; $tot_u = 0.0;
        foreach ( $rows as $r ) {
            $imp = (float) $r['tot'];
            if ( $r['tipo'] === 'entrata' ) { $entrate[ $r['categoria_slug'] ] = $imp; $tot_e += $imp; }
            else                            { $uscite[  $r['categoria_slug'] ] = $imp; $tot_u += $imp; }
        }
        return [
            'entrate' => $entrate, 'tot_entrate' => $tot_e,
            'uscite'  => $uscite,  'tot_uscite'  => $tot_u,
            'saldo'   => $tot_e - $tot_u,
        ];
    }
}
