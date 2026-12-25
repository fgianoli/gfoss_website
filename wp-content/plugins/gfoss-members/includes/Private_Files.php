<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * File riservati fuori dalla Media Library.
 *
 * Documenti riservati, verbali del direttivo, bilanci preventivi e materiali
 * dell'area soci erano allegati della Media Library: il loro URL statico in
 * /wp-content/uploads/ si apriva senza login. Questa classe:
 *
 * - sposta l'allegato di un contenuto riservato nella cartella protetta
 *   (Doc_Riservato_Frontend::dir()) e cancella l'allegato pubblico;
 * - lo fa da sola al salvataggio del contenuto in wp-admin, e per i contenuti
 *   esistenti con il pulsante "Proteggi i file riservati" (pagina Associazione);
 * - serve i file da admin-post.php?action=gfoss_file&id=N dopo aver controllato
 *   chi può vederli.
 */
class Private_Files {

    /** Per ogni tipo: meta dell'allegato, meta del file privato e meta del nome originale. */
    private const KEYS = [
        Doc_Riservato::CPT => [ 'att' => '_gfoss_doc_file', 'path' => '_gfoss_doc_path', 'name' => '_gfoss_doc_name' ],
        Trasparenza::CPT   => [ 'att' => '_gf_file',        'path' => '_gfoss_private_path', 'name' => '_gfoss_private_name' ],
        Materiali::CPT     => [ 'att' => '_gf_ris_file',    'path' => '_gfoss_private_path', 'name' => '_gfoss_private_name' ],
    ];

    public static function init(): void {
        add_action( 'admin_post_gfoss_file',          [ __CLASS__, 'handle_download' ] );
        add_action( 'admin_post_nopriv_gfoss_file',   [ __CLASS__, 'handle_download' ] );
        add_action( 'admin_post_gfoss_files_migrate', [ __CLASS__, 'handle_migrate' ] );
        foreach ( array_keys( self::KEYS ) as $cpt ) {
            // Priorità 20: dopo il salvataggio dei meta fatto dalle singole classi.
            add_action( 'save_post_' . $cpt, [ __CLASS__, 'on_save' ], 20, 1 );
        }
        add_action( 'before_delete_post', [ __CLASS__, 'on_delete' ] );
    }

    /** Eliminato definitivamente il contenuto, via anche il suo file privato. */
    public static function on_delete( int $post_id ): void {
        $post = get_post( $post_id );
        $k    = $post ? ( self::KEYS[ $post->post_type ] ?? null ) : null;
        if ( ! $k ) { return; }
        $disk = basename( (string) get_post_meta( $post_id, $k['path'], true ) );
        if ( $disk !== '' ) { @unlink( Doc_Riservato_Frontend::dir() . '/' . $disk ); }
    }

    // ------------------------------------------------------------------
    // Regole di accesso
    // ------------------------------------------------------------------

    /** Il contenuto ha un file che non deve essere pubblico? */
    public static function is_reserved( \WP_Post $p ): bool {
        switch ( $p->post_type ) {
            case Doc_Riservato::CPT:
                return true;
            case Materiali::CPT:
                // Le risorse collegate a una pagina o news pubblica sono pubbliche.
                return (int) get_post_meta( $p->ID, '_gf_ris_post', true ) <= 0;
            case Trasparenza::CPT:
                return in_array( (string) get_post_meta( $p->ID, '_gf_tipo', true ), [ 'verbale_direttivo', 'bilancio_preventivo' ], true );
        }
        return false;
    }

    /** L'utente corrente può scaricare il file di questo contenuto? */
    public static function can_access( \WP_Post $p ): bool {
        if ( current_user_can( Roles::CAP_MANAGE_SOCI ) ) { return true; }
        if ( $p->post_status !== 'publish' && $p->post_status !== 'private' ) { return false; }
        if ( ! self::is_reserved( $p ) ) { return true; }

        $uid = get_current_user_id();
        switch ( $p->post_type ) {
            case Doc_Riservato::CPT:
                return Doc_Riservato::can_read( $p );   // soci, oppure gruppo/PSC QGIS Italia
            case Materiali::CPT:
                return $uid > 0 && gfoss_members_is_socio( $uid );
            case Trasparenza::CPT:
                if ( (string) get_post_meta( $p->ID, '_gf_tipo', true ) === 'verbale_direttivo' ) {
                    return Trasparenza::user_is_board();
                }
                return ( $uid > 0 && gfoss_members_is_socio( $uid ) ) || Trasparenza::user_is_board();
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Link
    // ------------------------------------------------------------------

    /**
     * Link al file del contenuto ('' se non ha file): il download protetto se il
     * file è nella cartella privata, altrimenti l'URL dell'allegato pubblico.
     */
    public static function url( int $post_id ): string {
        $post = get_post( $post_id );
        $k    = $post ? ( self::KEYS[ $post->post_type ] ?? null ) : null;
        if ( ! $k ) { return ''; }
        if ( (string) get_post_meta( $post_id, $k['path'], true ) !== '' ) {
            return admin_url( 'admin-post.php?action=gfoss_file&id=' . $post_id );
        }
        $att = (int) get_post_meta( $post_id, $k['att'], true );
        return $att ? (string) wp_get_attachment_url( $att ) : '';
    }

    /** Nome del file da mostrare ('' se non c'è). */
    public static function name( int $post_id ): string {
        $post = get_post( $post_id );
        $k    = $post ? ( self::KEYS[ $post->post_type ] ?? null ) : null;
        if ( ! $k ) { return ''; }
        $name = (string) get_post_meta( $post_id, $k['name'], true );
        if ( $name !== '' ) { return $name; }
        $att = (int) get_post_meta( $post_id, $k['att'], true );
        return $att ? basename( (string) get_attached_file( $att ) ) : '';
    }

    // ------------------------------------------------------------------
    // Spostamento nella cartella protetta
    // ------------------------------------------------------------------

    public static function on_save( int $post_id ): void {
        if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) { return; }
        self::secure( $post_id );
    }

    /**
     * Se il contenuto è riservato e ha un allegato della Media Library, copia il
     * file nella cartella protetta, collega la copia e cancella l'allegato
     * pubblico (salvo che serva anche a un contenuto pubblico).
     *
     * @return string 'moved' | 'copied' (allegato tenuto perché usato altrove) | 'skip' | 'error'
     */
    public static function secure( int $post_id ): string {
        $post = get_post( $post_id );
        $k    = $post ? ( self::KEYS[ $post->post_type ] ?? null ) : null;
        if ( ! $k || ! self::is_reserved( $post ) ) { return 'skip'; }

        $att = (int) get_post_meta( $post_id, $k['att'], true );
        if ( ! $att ) { return 'skip'; }
        $src = (string) get_attached_file( $att );
        if ( $src === '' || ! is_readable( $src ) ) { return 'error'; }

        $orig = sanitize_file_name( basename( $src ) );
        $disk = wp_generate_password( 12, false ) . '-' . $orig;
        if ( ! @copy( $src, Doc_Riservato_Frontend::dir() . '/' . $disk ) ) { return 'error'; }

        // Sostituisce un eventuale file privato precedente.
        $old = (string) get_post_meta( $post_id, $k['path'], true );
        if ( $old !== '' ) { @unlink( Doc_Riservato_Frontend::dir() . '/' . basename( $old ) ); }

        update_post_meta( $post_id, $k['path'], $disk );
        update_post_meta( $post_id, $k['name'], $orig );
        update_post_meta( $post_id, $k['att'], 0 );

        if ( self::attachment_used_elsewhere( $att, $post_id ) ) { return 'copied'; }
        wp_delete_attachment( $att, true );
        return 'moved';
    }

    /** L'allegato è collegato anche ad altri contenuti (o al contenuto di un articolo)? */
    private static function attachment_used_elsewhere( int $att, int $except_post ): bool {
        global $wpdb;
        $keys = array_unique( array_column( self::KEYS, 'att' ) );
        $in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $refs = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ($in) AND meta_value = %s AND post_id <> %d",
            array_merge( $keys, [ (string) $att, $except_post ] )
        ) );
        if ( $refs > 0 ) { return true; }
        // Usato come immagine in evidenza.
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s LIMIT 1", (string) $att
        ) );
    }

    /**
     * Protegge tutti i contenuti riservati esistenti.
     * @return array{moved:int, copied:int, error:int}
     */
    public static function migrate_all(): array {
        $out = [ 'moved' => 0, 'copied' => 0, 'error' => 0 ];
        foreach ( self::KEYS as $cpt => $k ) {
            $ids = get_posts( [
                'post_type'   => $cpt,
                'post_status' => 'any',
                'numberposts' => -1,
                'fields'      => 'ids',
                'meta_query'  => [ [ 'key' => $k['att'], 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC' ] ],
            ] );
            foreach ( $ids as $id ) {
                $r = self::secure( (int) $id );
                if ( isset( $out[ $r ] ) ) { $out[ $r ]++; }
            }
        }
        return $out;
    }

    /** Quanti contenuti riservati hanno ancora il file nella Media Library. */
    public static function pending_count(): int {
        $n = 0;
        foreach ( self::KEYS as $cpt => $k ) {
            $ids = get_posts( [
                'post_type' => $cpt, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids',
                'meta_query' => [ [ 'key' => $k['att'], 'value' => 0, 'compare' => '>', 'type' => 'NUMERIC' ] ],
            ] );
            foreach ( $ids as $id ) {
                $p = get_post( (int) $id );
                if ( $p && self::is_reserved( $p ) ) { $n++; }
            }
        }
        return $n;
    }

    public static function handle_migrate(): void {
        if ( ! current_user_can( Roles::CAP_MANAGE_SOCI ) ) { wp_die( 'Permesso negato.', 403 ); }
        check_admin_referer( 'gfoss_files_migrate' );
        $r    = self::migrate_all();
        $back = wp_get_referer() ?: admin_url();
        wp_safe_redirect( add_query_arg( [ 'gf_files' => 'done', 'm' => $r['moved'], 'c' => $r['copied'], 'e' => $r['error'] ], $back ) );
        exit;
    }

    /** Riquadro per la dashboard dell'associazione. */
    public static function render_box(): string {
        if ( ! current_user_can( Roles::CAP_MANAGE_SOCI ) ) { return ''; }
        $html = '';
        if ( ( $_GET['gf_files'] ?? '' ) === 'done' ) {
            $html .= '<div class="notice notice-success"><p>File protetti: ' . (int) ( $_GET['m'] ?? 0 ) . ' spostati, '
                . (int) ( $_GET['c'] ?? 0 ) . ' copiati (allegato tenuto perché usato anche da un contenuto pubblico), '
                . (int) ( $_GET['e'] ?? 0 ) . ' errori.</p></div>';
        }
        $n = self::pending_count();
        if ( $n === 0 ) { return $html; }
        $html .= '<div class="notice notice-warning"><p><strong>' . $n . ' documenti riservati</strong> hanno ancora il file nella Media Library, apribile da chiunque abbia il link.</p>'
            . '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-bottom:.6em">'
            . wp_nonce_field( 'gfoss_files_migrate', '_wpnonce', true, false )
            . '<input type="hidden" name="action" value="gfoss_files_migrate">'
            . '<button class="button button-primary">Proteggi i file riservati</button></form></div>';
        return $html;
    }

    // ------------------------------------------------------------------
    // Download
    // ------------------------------------------------------------------

    public static function handle_download(): void {
        $post = get_post( (int) ( $_GET['id'] ?? 0 ) );
        $k    = $post ? ( self::KEYS[ $post->post_type ] ?? null ) : null;
        if ( ! $k ) { wp_die( 'File non trovato.', 404 ); }
        if ( ! self::can_access( $post ) ) {
            if ( ! is_user_logged_in() ) { auth_redirect(); }
            wp_die( 'Permesso negato.', 403 );
        }

        $disk = basename( (string) get_post_meta( $post->ID, $k['path'], true ) );
        $path = $disk !== '' ? Doc_Riservato_Frontend::dir() . '/' . $disk : '';
        if ( $path === '' || ! is_readable( $path ) ) { wp_die( 'File non trovato.', 404 ); }

        $name = str_replace( [ '"', "\r", "\n" ], '', self::name( $post->ID ) ?: $disk );
        $type = wp_check_filetype( $name );
        nocache_headers();
        header( 'Content-Type: ' . ( $type['type'] ?: 'application/octet-stream' ) );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Length: ' . (string) filesize( $path ) );
        readfile( $path );
        exit;
    }
}
