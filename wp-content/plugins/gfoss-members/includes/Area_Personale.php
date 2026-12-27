<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Shortcode [gfoss_area_personale] — dashboard del socio loggato.
 * Sezioni: tessera digitale + stato quota / rinnovo, dati personali editabili,
 * storico quote, link documenti riservati.
 */
class Area_Personale {

    public static function init(): void {
        add_shortcode( 'gfoss_area_personale', [ __CLASS__, 'render' ] );
        add_action( 'wp_enqueue_scripts', [ __CLASS__, 'maybe_enqueue' ] );
    }

    public static function maybe_enqueue(): void {
        if ( ! is_singular() ) { return; }
        global $post;
        if ( ! $post ) { return; }
        // Sul singolo progetto la pagina è renderizzata via the_content (no shortcode).
        if ( is_singular( 'gfoss_progetto' ) ) {
            wp_enqueue_style( 'gfoss-members-form', GFOSS_MEMBERS_URL . 'assets/css/form.css', [], GFOSS_MEMBERS_VERSION );
            wp_enqueue_style( 'gfoss-members-area', GFOSS_MEMBERS_URL . 'assets/css/area.css', [ 'gfoss-members-form' ], GFOSS_MEMBERS_VERSION );
            return;
        }
        $shortcodes = [
            'gfoss_area_personale', 'gfoss_iscrizione_form', 'gfoss_verifica_tessera',
            'gfoss_eventi', 'gfoss_materiali', 'gfoss_mappa_soci', 'gfoss_convocazioni',
            'gfoss_documenti_riservati', 'gfoss_progetti', 'gfoss_sondaggi',
            'gfoss_registro_volontari', 'gfoss_gestione_eventi', 'gfoss_gestione_soci', 'gfoss_scrivi_news', 'gfoss_gestione_documenti',
            'gfoss_console_direttivo', 'gfoss_comunicazioni_soci', 'gfoss_votazioni', 'gfoss_elenco_soci', 'gfoss_bilanci',
            // QGIS Italia
            'gfoss_qgis_psc', 'gfoss_qgis_news', 'gfoss_qgis_area', 'gfoss_qgis_console', 'gfoss_qgis_membri', 'gfoss_qgis_testi', 'gfoss_gestione_progetti',
        ];
        foreach ( $shortcodes as $sc ) {
            if ( has_shortcode( $post->post_content, $sc ) ) {
                wp_enqueue_style( 'gfoss-members-form', GFOSS_MEMBERS_URL . 'assets/css/form.css',  [], GFOSS_MEMBERS_VERSION );
                wp_enqueue_style( 'gfoss-members-area', GFOSS_MEMBERS_URL . 'assets/css/area.css',  [ 'gfoss-members-form' ], GFOSS_MEMBERS_VERSION );
                return;
            }
        }
    }

    public static function render( $atts = [], $content = null ): string {
        if ( ! is_user_logged_in() ) {
            return self::login_panel();
        }

        $user = wp_get_current_user();
        if ( ! gfoss_members_is_socio( $user->ID ) && ! current_user_can( Roles::CAP_VIEW_OWN_QUOTA ) ) {
            // Ex socio archiviato: gli si spiega come rientrare.
            if ( Archivio::is_archived( (int) $user->ID ) ) {
                return self::avviso_rinnovo( $user, Rinnovo::stato( (int) $user->ID ) );
            }
            return '<div class="gf-card gf-card--warn">Il tuo account non è ancora associato a un profilo socio. Contatta <a href="mailto:info@gfoss.it">info@gfoss.it</a>.</div>';
        }

        $year      = (int) wp_date( 'Y' );
        $rinnovo   = Rinnovo::stato( (int) $user->ID ); // calendario del rinnovo per questo socio
        $status    = Quote::status_for( $user->ID, $year );
        $storico   = Quote::for_user( $user->ID );
        $msg       = sanitize_key( (string) ( $_GET['msg'] ?? '' ) );

        ob_start();
        ?>
        <div class="gf-area">
            <header class="gf-area__head">
                <div>
                    <p class="gf-area__eyebrow">Area soci</p>
                    <h1 class="gf-area__title">Ciao, <?php echo esc_html( $user->first_name ?: $user->display_name ); ?>!</h1>
                    <p class="gf-area__sub">
                        Numero socio <code><?php echo esc_html( (string) get_user_meta( $user->ID, 'gf_numero_socio', true ) ?: '—' ); ?></code>
                        · iscritto/a dal <?php echo esc_html( (string) get_user_meta( $user->ID, 'gf_data_ammissione', true ) ?: '—' ); ?>
                    </p>
                </div>
                <a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( wp_logout_url( home_url() ) ); ?>">Esci</a>
            </header>

            <?php if ( $msg === 'profile_saved' ) : ?>
                <div class="gf-card gf-card--success">Dati personali aggiornati.</div>
            <?php elseif ( $msg === 'paypal_ok' ) : ?>
                <div class="gf-card gf-card--success">Pagamento ricevuto. Lo stato della quota verrà aggiornato a breve (al ricevimento della notifica PayPal).</div>
            <?php elseif ( $msg === 'paypal_cancel' ) : ?>
                <div class="gf-card gf-card--warn">Pagamento annullato. Puoi riprovare quando vuoi.</div>
            <?php elseif ( $msg === 'gis_ok' ) : ?>
                <div class="gf-card gf-card--success">Spazio dati GIS attivato. Trovi i parametri di connessione qui sotto.</div>
            <?php elseif ( $msg === 'gis_partial' ) : ?>
                <div class="gf-card gf-card--warn">PostGIS attivato, ma GeoServer ha segnalato un problema (dettagli nella card GIS).</div>
            <?php elseif ( $msg === 'gis_err' ) : ?>
                <div class="gf-card gf-card--warn">Attivazione dello spazio GIS non riuscita (dettagli nella card GIS).</div>
            <?php elseif ( $msg === 'gis_not_eligible' ) : ?>
                <div class="gf-card gf-card--warn">Lo spazio GIS è riservato ai soci con quota in regola.</div>
            <?php elseif ( $msg === 'gis_unconfigured' ) : ?>
                <div class="gf-card gf-card--warn">Il servizio GIS non è ancora configurato. Riprova più tardi.</div>
            <?php endif; ?>

            <?php echo self::avviso_rinnovo( $user, $rinnovo ); // markup già escapato internamente ?>

            <div class="gf-area__grid">

                <!-- CONSOLE DEL DIRETTIVO (hub unico) ----------------- -->
                <?php
                $console_pg = get_posts( [ 'post_type' => 'page', 'name' => 'console', 'post_status' => 'publish', 'numberposts' => 1 ] );
                $is_board   = current_user_can( Roles::CAP_MANAGE_SOCI ) || current_user_can( Roles::CAP_MANAGE_VOLONTARI ) || current_user_can( Roles::CAP_MANAGE_QUOTE ) || current_user_can( 'edit_posts' );
                if ( $console_pg && $is_board ) : ?>
                    <section class="gf-area__card gf-area__card--wide">
                        <header class="gf-area__card-head"><h2>Console del Direttivo</h2></header>
                        <p class="gf-muted">Numeri chiave e tutti gli strumenti di gestione in un'unica pagina.</p>
                        <p><a class="gf-btn gf-btn--primary" href="<?php echo esc_url( get_permalink( $console_pg[0] ) ); ?>">Apri la Console →</a></p>
                    </section>
                <?php endif; ?>

                <!-- STRUMENTI DI GESTIONE (fallback se non c'è la Console) -->
                <?php
                $tools = [];
                // Risolve l'URL di una pagina front-end per slug, con fallback al backend.
                $pg_url = static function ( string $slug, string $fallback ): string {
                    $pg = get_posts( [ 'post_type' => 'page', 'name' => $slug, 'post_status' => 'publish', 'numberposts' => 1 ] );
                    return $pg ? get_permalink( $pg[0] ) : $fallback;
                };
                if ( current_user_can( 'publish_posts' ) ) {
                    $tools[] = [ $pg_url( 'scrivi-news', admin_url( 'post-new.php' ) ), '✍️', 'Scrivi una news',  'Scrivi e pubblica una notizia sul sito.' ];
                }
                if ( current_user_can( Roles::CAP_MANAGE_SOCI ) || current_user_can( Roles::CAP_MANAGE_QUOTE ) ) {
                    $tools[] = [ $pg_url( 'gestione-soci', admin_url( 'admin.php?page=gfoss-soci' ) ), '👥', 'Soci e quote', 'Quote, ricevute e panoramica soci.' ];
                }
                if ( current_user_can( Roles::CAP_MANAGE_VOLONTARI ) ) {
                    $rv_pg  = get_posts( [ 'post_type' => 'page', 'name' => 'registro-volontari', 'post_status' => 'publish', 'numberposts' => 1 ] );
                    $rv_url = $rv_pg ? get_permalink( $rv_pg[0] ) : admin_url( 'admin.php?page=gfoss-volontari' );
                    $tools[] = [ $rv_url, '🦺', 'Registro volontari', 'Liste volontari per evento e documento assicurativo (PDF).' ];
                }
                if ( current_user_can( 'edit_posts' ) ) {
                    $ge_pg  = get_posts( [ 'post_type' => 'page', 'name' => 'gestione-eventi', 'post_status' => 'publish', 'numberposts' => 1 ] );
                    if ( $ge_pg ) { $tools[] = [ get_permalink( $ge_pg[0] ), '📅', 'Gestione eventi', 'Crea e modifica gli eventi del sito dal front-end.' ]; }
                }
                if ( current_user_can( Roles::CAP_MANAGE_VOLONTARI ) ) {
                    $nc = defined( 'GFOSS_NEXTCLOUD_URL' ) ? GFOSS_NEXTCLOUD_URL : ( getenv( 'GFOSS_NEXTCLOUD_URL' ) ?: '' );
                    if ( $nc ) { $tools[] = [ $nc, '🗂️', 'Documenti del Direttivo', 'Verbali e documenti riservati (Nextcloud).' ]; }
                }
                if ( current_user_can( Roles::CAP_MANAGE_SOCI ) ) {
                    $tools[] = [ $pg_url( 'gestione-documenti', admin_url( 'edit.php?post_type=' . Doc_Riservato::CPT ) ), '📄', 'Documenti soci', 'Carica modulistica e documenti riservati ai soci.' ];
                }
                if ( current_user_can( 'edit_posts' ) ) {
                    $tools[] = [ admin_url( 'post-new.php?post_type=' . ( class_exists( __NAMESPACE__ . '\\Materiali' ) ? Materiali::CPT : 'gfoss_risorsa' ) ), '📎', 'Carica un documento', 'Aggiungi una risorsa/documento riservato ai soci.' ];
                }
                if ( current_user_can( Roles::CAP_REVIEW_CANDIDATURE ) ) {
                    $tools[] = [ admin_url( 'admin.php?page=gfoss-candidature' ),    '📝', 'Candidature',          'Approva o rifiuta le richieste di nuovi soci.' ];
                }
                if ( current_user_can( Roles::CAP_MANAGE_QUOTE ) ) {
                    $tools[] = [ admin_url( 'admin.php?page=gfoss-quote' ),          '💶', 'Quote',                'Stato dei versamenti e solleciti.' ];
                }
                if ( current_user_can( Roles::CAP_VIEW_ACCOUNTING ) ) {
                    $tools[] = [ admin_url( 'admin.php?page=gfoss-contabilita' ),    '📊', 'Contabilità',          'Movimenti, rendiconto e riconciliazione.' ];
                }
                if ( current_user_can( Roles::CAP_MANAGE_SOCI ) ) {
                    $tools[] = [ admin_url( 'admin.php?page=gfoss-comunicazioni' ),  '📣', 'Comunicazioni ai soci', 'Invia un messaggio o una convocazione ai soci.' ];
                }
                if ( current_user_can( Roles::CAP_EXPORT_REGISTRO ) ) {
                    $tools[] = [ admin_url( 'admin.php?page=gfoss-export' ),         '⬇️', 'Esporta registro',     'Scarica il registro soci in CSV.' ];
                }
                if ( $tools && ! $console_pg ) :
                ?>
                <section class="gf-area__card gf-area__card--wide">
                    <header class="gf-area__card-head"><h2>Strumenti di gestione</h2></header>
                    <p class="gf-muted">In base al tuo ruolo hai accesso a queste funzioni di amministrazione.</p>
                    <div class="gf-tools">
                        <?php foreach ( $tools as $t ) : ?>
                            <a class="gf-tool" href="<?php echo esc_url( $t[0] ); ?>">
                                <span class="gf-tool__ico" aria-hidden="true"><?php echo $t[1]; ?></span>
                                <span class="gf-tool__txt">
                                    <strong><?php echo esc_html( $t[2] ); ?></strong>
                                    <small><?php echo esc_html( $t[3] ); ?></small>
                                </span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <p style="margin-top:12px"><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( admin_url() ); ?>">Vai al pannello WordPress →</a></p>
                </section>
                <?php endif; ?>

                <!-- TESSERA DIGITALE ----------------------------------- -->
                <section class="gf-area__card">
                    <header class="gf-area__card-head">
                        <h2>Tessera digitale</h2>
                        <?php echo self::status_chip( $status ); ?>
                    </header>
                    <div class="gf-tessera-mini">
                        <?php echo Tessera::render_inline( $user->ID, $year ); ?>
                    </div>
                    <p>
                        <?php if ( in_array( $status, [ 'paid', 'expiring' ], true ) ) : ?>
                            <a class="gf-btn gf-btn--primary" href="<?php echo esc_url( Tessera::download_url( $user->ID ) ); ?>">⬇ Scarica PDF</a>
                        <?php else : ?>
                            <button class="gf-btn gf-btn--primary" disabled title="Disponibile dopo il pagamento della quota">⬇ Scarica PDF</button>
                        <?php endif; ?>
                    </p>
                    <p class="gf-muted">Il QR sulla tessera permette a chiunque di verificare in tempo reale che sei un socio in regola.</p>
                </section>

                <!-- QUOTA / RINNOVO ----------------------------------- -->
                <section class="gf-area__card">
                    <header class="gf-area__card-head"><h2>Quota associativa <?php echo esc_html( (string) $year ); ?></h2></header>
                    <?php
                    $importo_lbl = number_format_i18n( Quote::default_amount(), 2 );
                    $anno_rin    = (int) $rinnovo['anno'];                       // anno della quota da rinnovare
                    $termine_lbl = Rinnovo::termine_label( (int) wp_date( 'Y', $rinnovo['termine'] ) );
                    ?>
                    <?php if ( $rinnovo['codice'] === 'in_regola' ) : ?>
                        <p>Quota di <strong><?php echo esc_html( $importo_lbl ); ?> €</strong> regolarmente versata. Puoi votare in assemblea ✓</p>
                        <p class="gf-muted">Il rinnovo per il <?php echo esc_html( (string) ( $year + 1 ) ); ?> si apre il 1° dicembre <?php echo esc_html( (string) $year ); ?> e va fatto entro il <?php echo esc_html( $termine_lbl ); ?>.</p>
                    <?php elseif ( $rinnovo['codice'] === 'rinnovato' ) : ?>
                        <p>Sei in regola per il <?php echo esc_html( (string) $year ); ?> e hai già versato la quota <strong><?php echo esc_html( (string) $anno_rin ); ?></strong>, valida dal 1° gennaio <?php echo esc_html( (string) $anno_rin ); ?> ✓</p>
                    <?php elseif ( $rinnovo['codice'] === 'anticipo' ) : ?>
                        <p>Sei in regola per il <?php echo esc_html( (string) $year ); ?>. Puoi già rinnovare per il <strong><?php echo esc_html( (string) $anno_rin ); ?></strong>: la quota di <strong><?php echo esc_html( $importo_lbl ); ?> €</strong> sarà valida dal 1° gennaio <?php echo esc_html( (string) $anno_rin ); ?>.</p>
                        <?php echo self::blocco_pagamento( $user, $anno_rin ); ?>
                        <p class="gf-muted">Termine per il rinnovo: <?php echo esc_html( $termine_lbl ); ?>. Oltre tale data si perde la qualifica di socio.</p>
                    <?php elseif ( $rinnovo['codice'] === 'da_pagare' ) : ?>
                        <p>Quota <?php echo esc_html( (string) $anno_rin ); ?>: <strong><?php echo esc_html( $importo_lbl ); ?> €</strong>, da versare entro il <strong><?php echo esc_html( $termine_lbl ); ?></strong>.</p>
                        <?php echo self::blocco_pagamento( $user, $anno_rin ); ?>
                        <p class="gf-muted">Oltre il termine si perde la qualifica di socio e per rientrare serve una nuova domanda di iscrizione.</p>
                    <?php else : // decaduto ?>
                        <p>Il termine per il rinnovo è scaduto e la qualifica di socio è decaduta. Il rinnovo non è più possibile da qui.</p>
                        <p><a class="gf-btn gf-btn--primary" href="<?php echo esc_url( gfoss_members_iscrizione_url() ); ?>">Presenta una nuova domanda di iscrizione</a></p>
                    <?php endif; ?>

                    <h3>Storico</h3>
                    <div class="gf-tablewrap">
                    <table class="gf-table">
                        <thead><tr><th>Anno</th><th>Importo</th><th>Metodo</th><th>Stato</th><th>Ricevuta</th></tr></thead>
                        <tbody>
                            <?php if ( ! $storico ) : ?>
                                <tr><td colspan="5" class="gf-muted">Nessun pagamento registrato.</td></tr>
                            <?php else : foreach ( $storico as $q ) : ?>
                                <tr>
                                    <td><?php echo esc_html( $q['anno'] ); ?></td>
                                    <td><?php echo esc_html( number_format_i18n( (float) $q['importo'], 2 ) ); ?> €</td>
                                    <td><?php echo esc_html( Quote::metodo_label( (string) $q['metodo'] ) ); ?></td>
                                    <td><?php echo $q['stato'] === 'paid' ? '✓ pagata' : esc_html( $q['stato'] ); ?></td>
                                    <td>
                                        <?php if ( $q['stato'] === 'paid' && Quote::has_ricevuta( $q ) ) : ?>
                                            <a href="<?php echo esc_url( Ricevuta::download_url( $user->ID, (int) $q['anno'] ) ); ?>">⬇ PDF</a>
                                        <?php else : ?>
                                            <span class="gf-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                    </div>
                </section>

                <!-- DOCUMENTI RISERVATI ------------------------------- -->
                <section class="gf-area__card">
                    <header class="gf-area__card-head"><h2>Documenti riservati</h2></header>
                    <?php $docs_id = (int) get_option( 'gfoss_page_documenti_soci' ); ?>
                    <?php if ( $docs_id ) : ?>
                        <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( get_permalink( $docs_id ) ); ?>">Apri documenti riservati →</a></p>
                    <?php endif; ?>
                    <p class="gf-muted">Verbali del CD, bozze di bilancio, materiali di lavoro: visibili solo ai soci in regola.</p>
                </section>

                <!-- QGIS ITALIA (solo membri del gruppo) -------------- -->
                <?php if ( Qgis::has_member_role( (int) $user->ID ) && ( $qgis_area = Qgis::page_url( 'area' ) ) ) : ?>
                <section class="gf-area__card">
                    <header class="gf-area__card-head"><h2><span class="gf-badge gf-badge--qgis">QGIS Italia</span></h2></header>
                    <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( $qgis_area ); ?>">Area riservata del gruppo →</a></p>
                    <?php if ( Qgis::can_manage() && ( $qgis_console = Qgis::page_url( 'console' ) ) ) : ?>
                        <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( $qgis_console ); ?>">Console del PSC →</a></p>
                    <?php endif; ?>
                    <p class="gf-muted">Documenti del gruppo<?php echo Qgis::has_psc_role( (int) $user->ID ) ? ', strumenti e votazioni del PSC' : ''; ?>.</p>
                </section>
                <?php endif; ?>

                <!-- SERVIZIO METADATI RNDT ---------------------------- -->
                <?php
                $rndt_pages = get_posts( [ 'post_type' => 'page', 'name' => 'metadati-rndt', 'post_status' => 'publish', 'numberposts' => 1 ] );
                $rndt_page  = $rndt_pages ? $rndt_pages[0] : null;
                ?>
                <?php if ( $rndt_page && current_user_can( 'manage_rndt_metadata' ) ) : ?>
                <section class="gf-area__card">
                    <header class="gf-area__card-head"><h2>Metadati RNDT</h2></header>
                    <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( get_permalink( $rndt_page->ID ) ); ?>">Apri l'editor metadati →</a></p>
                    <p class="gf-muted">Crea ed esporta i tuoi metadati territoriali conformi al profilo RNDT 2020 (INSPIRE / ISO 19139).</p>
                </section>
                <?php endif; ?>

                <!-- ALTRI SERVIZI SOCI -------------------------------- -->
                <?php
                $servizi = [
                    'materiali-soci' => [ 'Materiali e risorse', 'Presentazioni, template, documentazione condivisa.' ],
                    'convocazioni'   => [ 'Convocazioni e deleghe', 'Assemblee convocate e gestione delle deleghe.' ],
                    'votazioni'      => [ 'Votazioni assemblea', 'Vota le delibere e le elezioni aperte (peso con deleghe).' ],
                    'mappa-soci'     => [ 'Mappa dei soci', 'La community sulla mappa (attiva il consenso nei tuoi dati).' ],
                    'rubrica-soci'   => [ 'Rubrica soci', 'Le bio degli altri soci della community.' ],
                    'sondaggi'       => [ 'Sondaggi', 'Esprimi la tua opinione nei sondaggi tra soci.' ],
                ];
                foreach ( $servizi as $slug => $info ) :
                    $pgs = get_posts( [ 'post_type' => 'page', 'name' => $slug, 'post_status' => 'publish', 'numberposts' => 1 ] );
                    if ( ! $pgs ) { continue; }
                    ?>
                    <section class="gf-area__card">
                        <header class="gf-area__card-head"><h2><?php echo esc_html( $info[0] ); ?></h2></header>
                        <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( get_permalink( $pgs[0]->ID ) ); ?>">Apri →</a></p>
                        <p class="gf-muted"><?php echo esc_html( $info[1] ); ?></p>
                    </section>
                <?php endforeach; ?>

                <?php if ( class_exists( __NAMESPACE__ . '\\Forum' ) && Forum::is_active() ) : ?>
                <section class="gf-area__card">
                    <header class="gf-area__card-head"><h2>Forum soci</h2></header>
                    <p><a class="gf-btn gf-btn--ghost" href="<?php echo esc_url( home_url( '/forums/' ) ); ?>">Apri il forum →</a></p>
                    <p class="gf-muted">Spazio di discussione riservato ai soci.</p>
                </section>
                <?php endif; ?>

                <!-- SPAZIO DATI GIS (PostGIS + GeoServer) ------------- -->
                <?php
                if ( class_exists( __NAMESPACE__ . '\\Gis' ) ) {
                    echo Gis::render_area_card( $user ); // markup già escapato internamente
                }
                ?>

                <!-- DATI PERSONALI ------------------------------------ -->
                <section class="gf-area__card gf-area__card--wide">
                    <header class="gf-area__card-head"><h2>I tuoi dati</h2></header>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gf-form">
                        <input type="hidden" name="action" value="gfoss_update_profile">
                        <?php wp_nonce_field( 'gfoss_profile_' . $user->ID ); ?>

                        <?php // Nome e cognome di un socio iscritto li corregge solo la segreteria (ricevute). ?>
                        <?php $name_locked = User_Fields::identity_locked( (int) $user->ID ); ?>
                        <div class="gf-grid">
                            <label class="gf-field">
                                <span class="gf-field__lbl">Nome</span>
                                <input type="text" name="first_name" value="<?php echo esc_attr( $user->first_name ); ?>"<?php echo $name_locked ? ' readonly' : ''; ?>>
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Cognome</span>
                                <input type="text" name="last_name" value="<?php echo esc_attr( $user->last_name ); ?>"<?php echo $name_locked ? ' readonly' : ''; ?>>
                                <?php if ( $name_locked ) : ?>
                                    <small class="gf-muted">Per correggere nome o cognome scrivi a <a href="mailto:info@gfoss.it">info@gfoss.it</a>.</small>
                                <?php endif; ?>
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Email</span>
                                <input type="email" value="<?php echo esc_attr( $user->user_email ); ?>" disabled>
                                <small class="gf-muted">Per cambiare email scrivi a <a href="mailto:info@gfoss.it">info@gfoss.it</a>.</small>
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Telefono</span>
                                <input type="tel" name="gf_telefono" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_telefono', true ) ); ?>">
                            </label>
                            <label class="gf-field gf-col-2">
                                <span class="gf-field__lbl">Indirizzo</span>
                                <input type="text" name="gf_indirizzo" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_indirizzo', true ) ); ?>">
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">CAP</span>
                                <input type="text" name="gf_cap" maxlength="5" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_cap', true ) ); ?>">
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Città</span>
                                <input type="text" name="gf_citta" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_citta', true ) ); ?>">
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Provincia</span>
                                <input type="text" name="gf_provincia" maxlength="2" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_provincia', true ) ); ?>">
                            </label>
                            <label class="gf-field">
                                <span class="gf-field__lbl">Professione</span>
                                <input type="text" name="gf_professione" value="<?php echo esc_attr( get_user_meta( $user->ID, 'gf_professione', true ) ); ?>">
                            </label>
                            <label class="gf-field gf-col-2">
                                <span class="gf-field__lbl">Aree di competenza</span>
                                <textarea name="gf_competenze" rows="3"><?php echo esc_textarea( get_user_meta( $user->ID, 'gf_competenze', true ) ); ?></textarea>
                            </label>
                            <label class="gf-field gf-col-2">
                                <span class="gf-field__lbl">Bio <small class="gf-muted">(visibile solo agli altri soci)</small></span>
                                <textarea name="gf_bio" rows="4" placeholder="Presentati agli altri soci: chi sei, di cosa ti occupi, i tuoi interessi GIS/open source…"><?php echo esc_textarea( get_user_meta( $user->ID, 'gf_bio', true ) ); ?></textarea>
                            </label>
                            <label class="gf-check gf-col-2">
                                <input type="checkbox" name="gf_volontario" value="1" <?php checked( get_user_meta( $user->ID, 'gf_volontario', true ), '1' ); ?>>
                                Sono disponibile a svolgere attività di volontariato per GFOSS.it APS
                            </label>
                            <label class="gf-check gf-col-2">
                                <input type="checkbox" name="gf_mappa_consenso" value="1" <?php checked( get_user_meta( $user->ID, 'gf_mappa_consenso', true ), '1' ); ?>>
                                Localizzami nella mappa dei soci (mostra nome, città e competenze agli altri soci)
                            </label>
                            <?php // Promemoria rinnovo: il campo nascosto segnala a Profile_Update che la casella è nel form. ?>
                            <input type="hidden" name="gf_promemoria_quota_presente" value="1">
                            <label class="gf-check gf-col-2">
                                <input type="checkbox" name="gf_promemoria_quota" value="1" <?php checked( Rinnovo::promemoria_attivi( (int) $user->ID ) ); ?>>
                                Inviami i promemoria email per il rinnovo della quota (da gennaio a fine marzo, solo finché non ho rinnovato)
                            </label>
                        </div>

                        <p class="gf-actions">
                            <button type="submit" class="gf-btn gf-btn--primary">Salva modifiche</button>
                        </p>

                        <p class="gf-muted" style="text-align:center">
                            Codice fiscale, data e luogo di nascita non sono modificabili. Per correzioni contatta <a href="mailto:info@gfoss.it">info@gfoss.it</a>.
                        </p>
                    </form>
                </section>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /**
     * Avviso sul rinnovo in testa all'area soci, ben visibile su ogni profilo
     * quando c'è qualcosa da fare: quota da versare, rinnovo anticipato aperto
     * oppure qualifica decaduta. Vuoto se il socio è a posto.
     *
     * @param array{codice:string,anno:int,termine:int} $rinnovo esito di Rinnovo::stato()
     */
    private static function avviso_rinnovo( \WP_User $user, array $rinnovo ): string {
        $anno    = (int) $rinnovo['anno'];
        $termine = esc_html( Rinnovo::termine_label( (int) wp_date( 'Y', $rinnovo['termine'] ) ) );
        $bottone = static function () use ( $user, $anno ): string {
            return '<p><a class="gf-btn gf-btn--orange gf-btn--lg" href="' . esc_url( Rinnovo::paypal_url( (int) $user->ID, $anno ) ) . '">'
                 . 'Rinnova la quota di iscrizione ' . $anno . ' con PayPal</a></p>'
                 . '<p>Preferisci il bonifico? Trovi IBAN e causale nella scheda «Quota associativa» qui sotto.</p>';
        };

        switch ( $rinnovo['codice'] ) {
            case 'da_pagare':
                $giorni = Rinnovo::giorni_al_termine( (int) $rinnovo['termine'] );
                return '<div class="gf-card gf-card--warn">'
                     . '<p><strong>Quota associativa ' . $anno . ' da versare.</strong> Puoi rinnovare fino al <strong>' . $termine . '</strong>'
                     . ( $giorni > 0 ? ' (mancano ' . (int) $giorni . ' giorni)' : ' (ultimo giorno utile)' ) . '. Oltre tale data si perde la qualifica di socio e per rientrare serve una nuova domanda di iscrizione.</p>'
                     . $bottone() . '</div>';

            case 'anticipo':
                return '<div class="gf-card gf-card--warn">'
                     . '<p><strong>Rinnovi ' . $anno . ' aperti.</strong> Dal 1° dicembre puoi versare la quota ' . $anno . ', valida dal 1° gennaio ' . $anno . '.'
                     . ' Il termine ultimo è il <strong>' . $termine . '</strong>. Oltre tale data si perde la qualifica di socio e per rientrare serve una nuova domanda di iscrizione.</p>'
                     . $bottone() . '</div>';

            case 'decaduto':
                return '<div class="gf-card gf-card--error">'
                     . '<p><strong>Qualifica di socio decaduta.</strong> La quota associativa non è stata rinnovata entro il termine del 31 marzo.'
                     . ' Per tornare socio occorre presentare una nuova domanda di iscrizione.</p>'
                     . '<p><a class="gf-btn gf-btn--primary" href="' . esc_url( gfoss_members_iscrizione_url() ) . '">Presenta una nuova domanda di iscrizione</a></p>'
                     . '</div>';
        }
        return '';
    }

    /** Pulsante PayPal + dati per il bonifico per la quota di $anno (scheda «Quota associativa»). */
    private static function blocco_pagamento( \WP_User $user, int $anno ): string {
        $iban = defined( 'GFOSS_ASSOC_IBAN' ) ? GFOSS_ASSOC_IBAN : '';
        return '<p><a class="gf-btn gf-btn--orange gf-btn--lg" href="' . esc_url( Rinnovo::paypal_url( (int) $user->ID, $anno ) ) . '">Rinnova la quota di iscrizione con PayPal</a></p>'
             . '<details class="gf-muted">'
             . '<summary>Preferisci il bonifico?</summary>'
             . '<p>IBAN <code>' . esc_html( $iban ) . '</code><br>'
             . 'Beneficiario: <em>Associazione Italiana per l\'Informazione Geografica Libera</em><br>'
             . 'Causale: <code>Rinnovo iscrizione anno ' . $anno . ' — ' . esc_html( $user->display_name ) . '</code></p>'
             . '</details>';
    }

    private static function login_panel(): string {
        $login_url = wp_login_url( get_permalink() );
        $iscrivi   = gfoss_members_iscrizione_url();
        return '<div class="gf-card">
            <h2 style="margin-top:0">Accesso area soci</h2>
            <p>Per accedere alla tua area personale devi effettuare il login con le credenziali ricevute via email al momento dell\'attivazione dell\'iscrizione.</p>
            <p><a class="gf-btn gf-btn--primary" href="' . esc_url( $login_url ) . '">Accedi</a> &nbsp;
            <a class="gf-btn gf-btn--ghost" href="' . esc_url( $iscrivi ) . '">Non sei socio? Iscriviti</a></p>
            <p class="gf-muted"><a href="' . esc_url( wp_lostpassword_url( get_permalink() ) ) . '">Password dimenticata?</a></p>
        </div>';
    }

    private static function status_chip( string $status ): string {
        return match ( $status ) {
            'paid'     => '<span class="chip chip--ok">IN REGOLA</span>',
            'expiring' => '<span class="chip chip--warn">IN SCADENZA</span>',
            'pending'  => '<span class="chip chip--warn">DA RINNOVARE</span>',
            'expired'  => '<span class="chip chip--bad">SCADUTA</span>',
            default    => '<span class="chip">N.D.</span>',
        };
    }
}
