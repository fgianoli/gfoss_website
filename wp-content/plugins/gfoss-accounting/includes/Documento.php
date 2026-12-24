<?php
namespace GFOSS_Accounting;

if ( ! defined( 'ABSPATH' ) ) { exit; }

use GFOSS_Members\Roles;

/**
 * Allegati contabili (ricevute, fatture) in una cartella non pubblica.
 *
 * I file stanno in uploads/gfoss-acc-private/ protetta da .htaccess e si
 * scaricano solo da admin-post.php?action=gfoss_acc_doc, che controlla
 * CAP_VIEW_ACCOUNTING. Prima finivano nella Media Library, con URL statici
 * apribili da chiunque li conoscesse.
 */
class Documento {

    public const DIR = 'gfoss-acc-private';

    /** Estensioni ammesse per gli allegati. */
    private const EXT = [ 'pdf', 'jpg', 'jpeg', 'png', 'xml', 'p7m', 'odt', 'ods', 'docx', 'xlsx' ];

    /** Dimensione massima di un allegato (10 MB). */
    private const MAX_BYTES = 10485760;

    public static function init(): void {
        add_action( 'admin_post_gfoss_acc_doc', [ __CLASS__, 'handle_download' ] );
    }

    // ------------------------------------------------------------------
    // Cartella e percorsi
    // ------------------------------------------------------------------

    /** Cartella protetta, creata al primo uso con .htaccess e index.php. */
    public static function dir(): string {
        $up  = wp_upload_dir( null, false );
        $dir = trailingslashit( $up['basedir'] ) . self::DIR;
        if ( ! is_dir( $dir ) ) { wp_mkdir_p( $dir ); }
        if ( ! file_exists( $dir . '/.htaccess' ) ) {
            @file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
        }
        if ( ! file_exists( $dir . '/index.php' ) ) {
            @file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
        }
        return $dir;
    }

    /** Percorso assoluto di un file della cartella ('' se il nome e' vuoto). */
    public static function path( string $disk_name ): string {
        $name = basename( $disk_name );
        return $name === '' ? '' : self::dir() . '/' . $name;
    }

    /** Link di download protetto per l'allegato di un movimento. */
    public static function download_url( int $movement_id ): string {
        return wp_nonce_url(
            admin_url( 'admin-post.php?action=gfoss_acc_doc&id=' . $movement_id ),
            'gfoss_acc_doc_' . $movement_id
        );
    }

    /** Nome leggibile del file (senza il prefisso casuale). */
    public static function display_name( string $disk_name ): string {
        return (string) preg_replace( '/^[A-Za-z0-9]{12}-/', '', basename( $disk_name ) );
    }

    // ------------------------------------------------------------------
    // Caricamento e cancellazione
    // ------------------------------------------------------------------

    /**
     * Salva nella cartella protetta il file caricato col campo $field.
     *
     * @return string|\WP_Error|null nome su disco, errore, oppure null se non e' stato caricato nulla
     */
    public static function store_upload( string $field ) {
        $f = $_FILES[ $field ] ?? null;
        if ( ! is_array( $f ) || ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) { return null; }
        if ( $f['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file( $f['tmp_name'] ) ) {
            return new \WP_Error( 'upload', 'Caricamento dell\'allegato non riuscito.' );
        }
        if ( (int) $f['size'] > self::MAX_BYTES ) {
            return new \WP_Error( 'size', 'Allegato troppo grande (massimo 10 MB).' );
        }
        $orig = sanitize_file_name( wp_unslash( (string) $f['name'] ) );
        $ext  = strtolower( pathinfo( $orig, PATHINFO_EXTENSION ) );
        if ( ! in_array( $ext, self::EXT, true ) ) {
            return new \WP_Error( 'ext', 'Formato non ammesso: ' . implode( ', ', self::EXT ) . '.' );
        }
        $disk = wp_generate_password( 12, false ) . '-' . $orig;
        if ( ! move_uploaded_file( $f['tmp_name'], self::dir() . '/' . $disk ) ) {
            return new \WP_Error( 'move', 'Impossibile salvare l\'allegato.' );
        }
        return $disk;
    }

    /** Elimina un file dalla cartella protetta, se esiste. */
    public static function delete_file( ?string $disk_name ): void {
        $path = self::path( (string) $disk_name );
        if ( $path !== '' && is_file( $path ) ) { @unlink( $path ); }
    }

    // ------------------------------------------------------------------
    // Download
    // ------------------------------------------------------------------

    /** Serve l'allegato di un movimento a chi puo' vedere la contabilita'. */
    public static function handle_download(): void {
        if ( ! current_user_can( Roles::CAP_VIEW_ACCOUNTING ) ) { wp_die( 'Permesso negato.', 403 ); }
        $id = (int) ( $_GET['id'] ?? 0 );
        check_admin_referer( 'gfoss_acc_doc_' . $id );

        $mov  = Movement::get( $id );
        $path = $mov ? self::path( (string) $mov['documento_file'] ) : '';
        if ( $path === '' || ! is_file( $path ) ) { wp_die( 'Allegato non trovato.', 404 ); }

        $name = self::display_name( (string) $mov['documento_file'] );
        $type = wp_check_filetype( $name );
        nocache_headers();
        header( 'Content-Type: ' . ( $type['type'] ?: 'application/octet-stream' ) );
        header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $name ) . '"' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Length: ' . (string) filesize( $path ) );
        readfile( $path );
        exit;
    }
}
