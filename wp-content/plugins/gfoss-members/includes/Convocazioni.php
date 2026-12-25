<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Convocazioni d'assemblea + gestione deleghe (propedeutico al voto online).
 *
 *   - CPT 'gfoss_convocazione' gestito da admin/CD (data, luogo, tipo, modalità, o.d.g.)
 *   - Shortcode [gfoss_convocazioni] per i soci loggati: dettagli + gestione delega
 *   - Delega: un socio in regola può delegare un altro socio per una convocazione.
 *     Vincolo statutario (art. 11): ogni socio può rappresentare al massimo 3 deleghe.
 */
class Convocazioni {

    public const CPT = 'gfoss_convocazione';
    public const MAX_DELEGHE = 3;

    public static function init(): void {
        add_action( 'init',                   [ __CLASS__, 'register_cpt' ] );
        add_action( 'add_meta_boxes',         [ __CLASS__, 'metabox' ] );
        add_action( 'save_post_' . self::CPT, [ __CLASS__, 'save' ], 10, 2 );
        add_shortcode( 'gfoss_convocazioni',  [ __CLASS__, 'shortcode' ] );
        add_action( 'admin_post_gfoss_delega', [ __CLASS__, 'handle_delega' ] );
        add_action( 'admin_post_gfoss_conv_save',   [ __CLASS__, 'handle_conv_save' ] );
        add_action( 'admin_post_gfoss_conv_delete', [ __CLASS__, 'handle_conv_delete' ] );
        add_filter( 'manage_' . self::CPT . '_posts_columns',       [ __CLASS__, 'columns' ] );
        add_action( 'manage_' . self::CPT . '_posts_custom_column', [ __CLASS__, 'column_value' ], 10, 2 );
    }

    public static function register_cpt(): void {
        register_post_type( self::CPT, [
            'labels' => [
                'name'          => 'Convocazioni',
                'singular_name' => 'Convocazione',
                'add_new'       => 'Aggiungi convocazione',
                'add_new_item'  => 'Nuova convocazione',
                'edit_item'     => 'Modifica convocazione',
                'menu_name'     => 'Convocazioni',
            ],
            'public'          => false,
            'show_ui'         => true,
            'show_in_menu'    => 'gfoss-associazione',
            'capability_type' => 'post',
            'map_meta_cap'    => true,
            'capabilities'    => [
                'edit_posts'        => Roles::CAP_MANAGE_ASSEMBLEE,
                'edit_others_posts' => Roles::CAP_MANAGE_ASSEMBLEE,
                'publish_posts'     => Roles::CAP_MANAGE_ASSEMBLEE,
            ],
            'supports'        => [ 'title' ],
            'rewrite'         => false,
            'menu_icon'       => 'dashicons-bank',
        ] );
    }

    public static function metabox(): void {
        add_meta_box( 'gfoss_conv_meta', 'Dettagli convocazione', [ __CLASS__, 'render_metabox' ], self::CPT, 'normal', 'high' );
        add_meta_box( 'gfoss_conv_deleghe', 'Deleghe ricevute', [ __CLASS__, 'render_deleghe_admin' ], self::CPT, 'side', 'default' );
    }

    public static function render_metabox( \WP_Post $post ): void {
        $data  = (string) get_post_meta( $post->ID, '_gf_cv_data', true );
        $luogo = (string) get_post_meta( $post->ID, '_gf_cv_luogo', true );
        $tipo  = (string) get_post_meta( $post->ID, '_gf_cv_tipo', true ) ?: 'ordinaria';
        $mod   = (string) get_post_meta( $post->ID, '_gf_cv_modalita', true ) ?: 'presenza';
        $odg   = (string) get_post_meta( $post->ID, '_gf_cv_odg', true );
        wp_nonce_field( 'gfoss_conv_meta_' . $post->ID, '_gfoss_conv_nonce' );
        ?>
        <p><label><strong>Data e ora</strong></label><br>
            <input type="datetime-local" name="gf_cv_data" value="<?php echo esc_attr( $data ); ?>"></p>
        <p><label><strong>Luogo</strong></label>
            <input type="text" name="gf_cv_luogo" value="<?php echo esc_attr( $luogo ); ?>" class="widefat" placeholder="es. Padova / piattaforma online"></p>
        <p><label><strong>Tipo</strong></label>
            <select name="gf_cv_tipo">
                <option value="ordinaria" <?php selected( $tipo, 'ordinaria' ); ?>>Ordinaria</option>
                <option value="straordinaria" <?php selected( $tipo, 'straordinaria' ); ?>>Straordinaria</option>
            </select>
            <label style="margin-left:1rem"><strong>Modalità</strong></label>
            <select name="gf_cv_modalita">
                <option value="presenza" <?php selected( $mod, 'presenza' ); ?>>In presenza</option>
                <option value="online" <?php selected( $mod, 'online' ); ?>>Online</option>
                <option value="mista" <?php selected( $mod, 'mista' ); ?>>Mista</option>
            </select>
        </p>
        <p><label><strong>Ordine del giorno</strong></label><br>
            <textarea name="gf_cv_odg" rows="6" class="widefat" placeholder="Un punto per riga"><?php echo esc_textarea( $odg ); ?></textarea></p>
        <?php
    }

    public static function render_deleghe_admin( \WP_Post $post ): void {
        $deleghe = self::deleghe( $post->ID );
        if ( ! $deleghe ) { echo '<p>Nessuna delega.</p>'; return; }
        echo '<ul>';
        foreach ( $deleghe as $delegante => $delegato ) {
            $a = get_userdata( (int) $delegante ); $b = get_userdata( (int) $delegato );
            echo '<li>' . esc_html( $a ? $a->display_name : "#$delegante" ) . ' → <strong>' . esc_html( $b ? $b->display_name : "#$delegato" ) . '</strong></li>';
        }
        echo '</ul>';
    }

    public static function save( int $post_id, \WP_Post $post ): void {
        if ( ! isset( $_POST['_gfoss_conv_nonce'] )
             || ! wp_verify_nonce( $_POST['_gfoss_conv_nonce'], 'gfoss_conv_meta_' . $post_id ) ) { return; }
        if ( ! current_user_can( Roles::CAP_MANAGE_ASSEMBLEE ) ) { return; }
        update_post_meta( $post_id, '_gf_cv_data',     sanitize_text_field( wp_unslash( $_POST['gf_cv_data'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_cv_luogo',    sanitize_text_field( wp_unslash( $_POST['gf_cv_luogo'] ?? '' ) ) );
        update_post_meta( $post_id, '_gf_cv_tipo',     sanitize_key( $_POST['gf_cv_tipo'] ?? 'ordinaria' ) );
        update_post_meta( $post_id, '_gf_cv_modalita', sanitize_key( $_POST['gf_cv_modalita'] ?? 'presenza' ) );
        update_post_meta( $post_id, '_gf_cv_odg',      sanitize_textarea_field( wp_unslash( $_POST['gf_cv_odg'] ?? '' ) ) );
    }

    /** @return array<int,int> delegante_id => delegato_id */
    public static function deleghe( int $conv_id ): array {
        $v = get_post_meta( $conv_id, '_gfoss_deleghe', true );
        return is_array( $v ) ? $v : [];
    }

    private static function count_deleghe_for( int $conv_id, int $delegato_id ): int {
        return count( array_filter( self::deleghe( $conv_id ), static fn( $d ) => (int) $d === $delegato_id ) );
    }

    public static function columns( array $cols ): array {
        $new = [];
        foreach ( $cols as $k => $v ) {
            $new[ $k ] = $v;
            if ( $k === 'title' ) { $new['gf_cv_data'] = 'Data'; $new['gf_cv_deleghe'] = 'Deleghe'; }
        }
        return $new;
    }

    public static function column_value( string $col, int $post_id ): void {
        if ( $col === 'gf_cv_data' ) {
            $d = (string) get_post_meta( $post_id, '_gf_cv_data', true );
            echo $d ? esc_html( date_i18n( 'd/m/Y H:i', strtotime( $d ) ) ) : '—';
        }
        if ( $col === 'gf_cv_deleghe' ) { echo esc_html( (string) count( self::deleghe( $post_id ) ) ); }
    }

    // ---------------------------------------------------------------------

    public static function handle_delega(): void {
        if ( ! is_user_logged_in() ) { wp_die( 'login richiesto', 403 ); }
        $conv_id = (int) ( $_POST['convocazione'] ?? 0 );
        $azione  = sanitize_key( (string) ( $_POST['azione'] ?? 'delega' ) );
        check_admin_referer( 'gfoss_delega_' . $conv_id );

        $me   = get_current_user_id();
        $back = wp_get_referer() ?: home_url( '/area-soci/' );
        $post = get_post( $conv_id );
        if ( ! $post || $post->post_type !== self::CPT || ! self::in_regola( $me ) ) {
            wp_safe_redirect( add_query_arg( 'dlg', 'errore', $back ) ); exit;
        }

        // Deleghe ferme dopo l'inizio dell'assemblea o dopo l'apertura di una sua
        // votazione (l'elettorato è già stato congelato).
        if ( ! self::deleghe_aperte( $conv_id ) ) {
            wp_safe_redirect( add_query_arg( 'dlg', 'chiuse', $back ) ); exit;
        }

        // Lettura-modifica-scrittura del meta sotto lock: senza, richieste
        // simultanee superavano il limite di 3 deleghe.
        global $wpdb;
        $lock = 'gfoss_deleghe_' . $conv_id;
        if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
            wp_safe_redirect( add_query_arg( 'dlg', 'errore', $back ) ); exit;
        }
        wp_cache_delete( $conv_id, 'post_meta' );
        $esito = self::apply_delega( $conv_id, $me, $azione, (int) ( $_POST['delegato'] ?? 0 ) );
        $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );

        wp_safe_redirect( add_query_arg( 'dlg', $esito, $back ) ); exit;
    }

    /** Applica delega o revoca e ritorna l'esito da mostrare (chiave di $notes). */
    private static function apply_delega( int $conv_id, int $me, string $azione, int $delegato ): string {
        $deleghe = self::deleghe( $conv_id );

        if ( $azione === 'revoca' ) {
            unset( $deleghe[ $me ] );
            update_post_meta( $conv_id, '_gfoss_deleghe', $deleghe );
            return 'revocata';
        }

        if ( ! $delegato || $delegato === $me || ! self::in_regola( $delegato ) ) { return 'invalido'; }

        // Niente catene: chi ha delegato non può ricevere deleghe (il voto del suo
        // delegante sparirebbe), e chi ne ha ricevute non può delegare a sua volta.
        if ( isset( $deleghe[ $delegato ] ) || self::count_deleghe_for( $conv_id, $me ) > 0 ) { return 'catena'; }

        // Vincolo: max 3 deleghe per delegato (art. 11).
        $current = self::count_deleghe_for( $conv_id, $delegato ) - ( ( isset( $deleghe[ $me ] ) && (int) $deleghe[ $me ] === $delegato ) ? 1 : 0 );
        if ( $current >= self::MAX_DELEGHE ) { return 'limite'; }

        $deleghe[ $me ] = $delegato;
        update_post_meta( $conv_id, '_gfoss_deleghe', $deleghe );
        return 'ok';
    }

    /** Vero finché l'assemblea non è iniziata e nessuna sua votazione è stata aperta. */
    public static function deleghe_aperte( int $conv_id ): bool {
        $data = (string) get_post_meta( $conv_id, '_gf_cv_data', true );
        if ( $data !== '' && strtotime( $data ) !== false && str_replace( 'T', ' ', $data ) <= current_time( 'mysql' ) ) { return false; }
        global $wpdb;
        $avviate = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Schema::table_votazioni() . " WHERE convocazione_id = %d AND stato <> 'bozza'", $conv_id
        ) );
        return $avviate === 0;
    }

    private static function in_regola( int $uid ): bool {
        return gfoss_members_is_socio( $uid )
            && in_array( Quote::status_for( $uid, (int) gmdate( 'Y' ) ), [ 'paid', 'expiring' ], true );
    }

    // --- Creazione/gestione convocazioni dal front-end (CAP_MANAGE_ASSEMBLEE) ---

    private static function back_manage( string $msg ): void {
        $url = wp_get_referer() ?: home_url( '/area-soci/convocazioni/' );
        wp_safe_redirect( add_query_arg( 'cvmsg', $msg, remove_query_arg( [ 'cvmsg', 'conv_edit' ], $url ) ) );
        exit;
    }

    public static function handle_conv_save(): void {
        if ( ! current_user_can( Roles::CAP_MANAGE_ASSEMBLEE ) ) { wp_die( 'Permesso negato.' ); }
        check_admin_referer( 'gfoss_conv_manage' );
        $id    = (int) ( $_POST['conv_id'] ?? 0 );
        $title = sanitize_text_field( wp_unslash( $_POST['titolo'] ?? '' ) );
        if ( $title === '' ) { self::back_manage( 'err' ); }

        $arr = [ 'post_type' => self::CPT, 'post_status' => 'publish', 'post_title' => $title ];
        if ( $id ) {
            // Solo convocazioni: un ID di altro tipo viene rifiutato.
            $arr['ID'] = Post_Guard::require( $id, self::CPT, 'edit_post' )->ID;
            wp_update_post( $arr );
        } else {
            $id = (int) wp_insert_post( $arr );
        }
        if ( ! $id ) { self::back_manage( 'err' ); }

        update_post_meta( $id, '_gf_cv_data',     sanitize_text_field( wp_unslash( $_POST['data'] ?? '' ) ) );
        update_post_meta( $id, '_gf_cv_luogo',    sanitize_text_field( wp_unslash( $_POST['luogo'] ?? '' ) ) );
        update_post_meta( $id, '_gf_cv_tipo',     sanitize_key( $_POST['tipo'] ?? 'ordinaria' ) );
        update_post_meta( $id, '_gf_cv_modalita', sanitize_key( $_POST['modalita'] ?? 'presenza' ) );
        update_post_meta( $id, '_gf_cv_odg',      sanitize_textarea_field( wp_unslash( $_POST['odg'] ?? '' ) ) );
        self::back_manage( 'saved' );
    }

    public static function handle_conv_delete(): void {
        if ( ! current_user_can( Roles::CAP_MANAGE_ASSEMBLEE ) ) { wp_die( 'Permesso negato.' ); }
        check_admin_referer( 'gfoss_conv_manage' );
        $post = Post_Guard::require( (int) ( $_POST['conv_id'] ?? 0 ), self::CPT, 'edit_post' );
        wp_trash_post( $post->ID );
        self::back_manage( 'deleted' );
    }

    private static function render_manage(): string {
        $action = esc_url( admin_url( 'admin-post.php' ) );
        $nonce  = wp_nonce_field( 'gfoss_conv_manage', '_wpnonce', true, false );
        $msg    = sanitize_key( (string) ( $_GET['cvmsg'] ?? '' ) );
        $edit   = (int) ( $_GET['conv_edit'] ?? 0 );
        $ed     = Post_Guard::find( $edit, self::CPT, 'edit_post' );
        $m      = static fn( string $k ) => $ed ? esc_attr( (string) get_post_meta( $ed->ID, $k, true ) ) : '';
        $tipo   = $ed ? (string) get_post_meta( $ed->ID, '_gf_cv_tipo', true ) : 'ordinaria';
        $mod    = $ed ? (string) get_post_meta( $ed->ID, '_gf_cv_modalita', true ) : 'presenza';

        ob_start();
        echo '<section class="gf-card"><h2 style="margin-top:0">Gestione convocazioni (direttivo)</h2>';
        $notes = [ 'saved' => [ 'success', 'Convocazione salvata.' ], 'deleted' => [ 'success', 'Convocazione cestinata.' ], 'err' => [ 'warn', 'Il titolo è obbligatorio.' ] ];
        if ( isset( $notes[ $msg ] ) ) { echo '<div class="gf-card gf-card--' . esc_attr( $notes[ $msg ][0] ) . '">' . esc_html( $notes[ $msg ][1] ) . '</div>'; }

        echo '<form method="post" action="' . $action . '" class="gf-form">' . $nonce . '<input type="hidden" name="action" value="gfoss_conv_save">';
        if ( $ed ) { echo '<input type="hidden" name="conv_id" value="' . (int) $ed->ID . '">'; }
        echo '<div class="gf-grid">';
        echo '<label class="gf-field gf-col-2"><span class="gf-field__lbl">Titolo *</span><input type="text" name="titolo" value="' . ( $ed ? esc_attr( $ed->post_title ) : '' ) . '" required></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Data e ora</span><input type="datetime-local" name="data" value="' . $m( '_gf_cv_data' ) . '"></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Luogo</span><input type="text" name="luogo" value="' . $m( '_gf_cv_luogo' ) . '" placeholder="Padova / online"></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Tipo</span><select name="tipo"><option value="ordinaria" ' . selected( $tipo, 'ordinaria', false ) . '>Ordinaria</option><option value="straordinaria" ' . selected( $tipo, 'straordinaria', false ) . '>Straordinaria</option></select></label>';
        echo '<label class="gf-field"><span class="gf-field__lbl">Modalità</span><select name="modalita"><option value="presenza" ' . selected( $mod, 'presenza', false ) . '>In presenza</option><option value="online" ' . selected( $mod, 'online', false ) . '>Online</option><option value="mista" ' . selected( $mod, 'mista', false ) . '>Mista</option></select></label>';
        echo '<label class="gf-field gf-col-2"><span class="gf-field__lbl">Ordine del giorno</span><textarea name="odg" rows="4" placeholder="Un punto per riga">' . ( $ed ? esc_textarea( (string) get_post_meta( $ed->ID, '_gf_cv_odg', true ) ) : '' ) . '</textarea></label>';
        echo '</div><p class="gf-actions"><button class="gf-btn gf-btn--primary">' . ( $ed ? 'Salva modifiche' : 'Crea convocazione' ) . '</button>';
        if ( $ed ) { echo ' <a class="gf-btn gf-btn--ghost" href="' . esc_url( remove_query_arg( [ 'conv_edit', 'cvmsg' ] ) ) . '">Annulla</a>'; }
        echo '</p></form>';

        $all = get_posts( [ 'post_type' => self::CPT, 'numberposts' => 50, 'post_status' => 'publish' ] );
        if ( $all ) {
            echo '<div class="gf-tablewrap" style="margin-top:1rem"><table class="gf-table"><thead><tr><th>Convocazione</th><th>Data</th><th></th></tr></thead><tbody>';
            foreach ( $all as $c ) {
                $d = (string) get_post_meta( $c->ID, '_gf_cv_data', true );
                echo '<tr><td><strong>' . esc_html( $c->post_title ) . '</strong></td><td>' . ( $d ? esc_html( date_i18n( 'd/m/Y H:i', strtotime( $d ) ) ) : '—' ) . '</td>';
                echo '<td style="white-space:nowrap"><a class="gf-btn gf-btn--ghost gf-btn--sm" href="' . esc_url( add_query_arg( 'conv_edit', $c->ID, remove_query_arg( 'cvmsg' ) ) ) . '">Modifica</a> ';
                echo '<form method="post" action="' . $action . '" style="display:inline" onsubmit="return confirm(\'Cestinare questa convocazione?\')">' . $nonce . '<input type="hidden" name="action" value="gfoss_conv_delete"><input type="hidden" name="conv_id" value="' . (int) $c->ID . '"><button class="gf-btn gf-btn--ghost gf-btn--sm">Elimina</button></form></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
        return (string) ob_get_clean();
    }

    public static function shortcode( $atts = [] ): string {
        if ( ! is_user_logged_in() || ( ! gfoss_members_is_socio( get_current_user_id() ) && ! current_user_can( Roles::CAP_MANAGE_ASSEMBLEE ) ) ) {
            return '<div class="gf-card gf-card--warn">Sezione riservata ai soci. <a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">Accedi</a>.</div>';
        }
        $me     = get_current_user_id();
        $regola = self::in_regola( $me );
        $now    = time();
        $msg    = isset( $_GET['dlg'] ) ? sanitize_key( (string) $_GET['dlg'] ) : '';

        $convs = get_posts( [ 'post_type' => self::CPT, 'posts_per_page' => -1, 'post_status' => 'publish' ] );
        // Solo future (o senza data).
        $convs = array_filter( $convs, static function ( $c ) use ( $now ) {
            $d = (string) get_post_meta( $c->ID, '_gf_cv_data', true );
            return ! $d || strtotime( $d ) >= $now - DAY_IN_SECONDS;
        } );

        ob_start();
        echo '<div class="gf-convocazioni">';

        if ( current_user_can( Roles::CAP_MANAGE_ASSEMBLEE ) ) {
            echo self::render_manage();
            echo '<h2 style="margin-top:1.4rem">Le convocazioni</h2>';
        }

        $notes = [
            'ok' => [ 'ok', 'Delega registrata.' ], 'revocata' => [ 'warn', 'Delega revocata.' ],
            'limite' => [ 'warn', 'Il socio scelto ha già 3 deleghe (massimo statutario).' ],
            'invalido' => [ 'warn', 'Delega non valida.' ], 'errore' => [ 'warn', 'Operazione non riuscita.' ],
            'catena'   => [ 'warn', 'Delega non ammessa: chi ha delegato non può ricevere deleghe, e chi le ha ricevute non può delegare.' ],
            'chiuse'   => [ 'warn', 'Le deleghe per questa assemblea sono chiuse.' ],
        ];
        if ( $msg && isset( $notes[ $msg ] ) ) {
            echo '<div class="gf-card gf-card--' . esc_attr( $notes[ $msg ][0] ) . '">' . esc_html( $notes[ $msg ][1] ) . '</div>';
        }

        if ( ! $convs ) { echo '<p class="gf-muted">Nessuna convocazione in programma.</p></div>'; return ob_get_clean(); }

        // Elenco soci in regola per la delega (escluso me).
        $soci = get_users( [ 'role__in' => [ 'gfoss_socio','gfoss_consigliere','gfoss_presidente','gfoss_tesoriere','gfoss_revisore','gfoss_comunicazione','gfoss_segreteria' ], 'orderby' => 'display_name' ] );

        foreach ( $convs as $c ) {
            $d    = (string) get_post_meta( $c->ID, '_gf_cv_data', true );
            $luo  = (string) get_post_meta( $c->ID, '_gf_cv_luogo', true );
            $tipo = (string) get_post_meta( $c->ID, '_gf_cv_tipo', true );
            $mod  = (string) get_post_meta( $c->ID, '_gf_cv_modalita', true );
            $odg  = (string) get_post_meta( $c->ID, '_gf_cv_odg', true );
            $deleghe = self::deleghe( $c->ID );
            $mia  = $deleghe[ $me ] ?? 0;

            echo '<article class="gf-evento">';
            echo '<h3>' . esc_html( $c->post_title ) . ' <small class="gf-muted">(' . esc_html( ucfirst( $tipo ) ) . ')</small></h3>';
            echo '<p class="gf-evento__meta">';
            if ( $d )   { echo '📅 ' . esc_html( date_i18n( 'd/m/Y H:i', strtotime( $d ) ) ) . ' '; }
            if ( $luo ) { echo '📍 ' . esc_html( $luo ) . ' '; }
            echo '· ' . esc_html( ucfirst( $mod ) ) . '</p>';
            if ( $odg ) {
                echo '<details><summary>Ordine del giorno</summary><div>' . nl2br( esc_html( $odg ) ) . '</div></details>';
            }

            // Gestione delega.
            if ( ! $regola ) {
                echo '<p class="gf-muted">Per delegare devi essere in regola con la quota.</p>';
            } elseif ( $mia ) {
                $b = get_userdata( (int) $mia );
                echo '<p>Hai delegato: <strong>' . esc_html( $b ? $b->display_name : '' ) . '</strong></p>';
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
                wp_nonce_field( 'gfoss_delega_' . $c->ID );
                echo '<input type="hidden" name="action" value="gfoss_delega"><input type="hidden" name="convocazione" value="' . (int) $c->ID . '"><input type="hidden" name="azione" value="revoca">';
                echo '<button class="gf-btn gf-btn--ghost" type="submit">Revoca delega</button></form>';
            } else {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="gf-delega-form">';
                wp_nonce_field( 'gfoss_delega_' . $c->ID );
                echo '<input type="hidden" name="action" value="gfoss_delega"><input type="hidden" name="convocazione" value="' . (int) $c->ID . '"><input type="hidden" name="azione" value="delega">';
                echo '<label>Delega un altro socio: <select name="delegato"><option value="">— scegli —</option>';
                foreach ( $soci as $s ) {
                    if ( (int) $s->ID === $me ) { continue; }
                    echo '<option value="' . (int) $s->ID . '">' . esc_html( $s->display_name ) . '</option>';
                }
                echo '</select></label> <button class="gf-btn gf-btn--orange" type="submit">Delega</button>';
                echo '<p class="gf-muted">Ogni socio può rappresentare al massimo ' . (int) self::MAX_DELEGHE . ' deleghe (art. 11 Statuto).</p>';
                echo '</form>';
            }
            echo '</article>';
        }
        echo '</div>';
        return ob_get_clean();
    }
}
