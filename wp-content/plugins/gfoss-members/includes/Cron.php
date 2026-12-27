<?php
namespace GFOSS_Members;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Promemoria rinnovo quota.
 *
 * Trigger giornaliero alle 06:00. Dal 2 gennaio al termine di rinnovo (31 marzo,
 * vedi Rinnovo) chi non ha ancora versato la quota dell'anno riceve un promemoria
 * ogni due settimane: 2, 16 e 30 gennaio, 13 e 27 febbraio, 13 e 27 marzo.
 * L'ultimo è l'"ultima chiamata" prima della decadenza.
 *
 * Non ricevono nulla: chi ha pagato, chi si è disiscritto dai promemoria, chi è
 * già decaduto e chi è stato ammesso nell'anno in corso.
 *
 * Idempotente: per ogni socio un user_meta ricorda l'ultimo promemoria inviato.
 * Riepilogo amministrativo settimanale al CD ogni lunedì.
 */
class Cron {

    public const HOOK_DAILY = 'gfoss_members_daily_check';

    /** Primo promemoria dell'anno (mm-gg) e intervallo in giorni tra un invio e l'altro. */
    public const PROMEMORIA_INIZIO_MD = '01-02';
    public const PROMEMORIA_OGNI_GG   = 14;

    /** Prefisso user meta (+ anno): numero dell'ultimo promemoria di rinnovo inviato. */
    public const META_PROMEMORIA = 'gfoss_reminder_rinnovo_';
    public const EVENT_REMINDER_DAYS = 5; // giorni prima dell'evento per il promemoria al direttivo

    public static function init(): void {
        add_action( self::HOOK_DAILY, [ __CLASS__, 'run_daily' ] );
    }

    public static function schedule(): void {
        if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
            wp_schedule_event( strtotime( 'tomorrow 06:00' ), 'daily', self::HOOK_DAILY );
        }
    }

    public static function unschedule(): void {
        $ts = wp_next_scheduled( self::HOOK_DAILY );
        if ( $ts ) { wp_unschedule_event( $ts, self::HOOK_DAILY ); }
    }

    public static function run_daily(): void {
        $tz    = wp_timezone();
        $today = new \DateTimeImmutable( 'today', $tz );
        $year  = (int) $today->format( 'Y' );
        $eoy   = new \DateTimeImmutable( $year . '-12-31', $tz );
        $days  = (int) $today->diff( $eoy )->format( '%r%a' );

        // Promemoria di rinnovo ogni due settimane, dal 2 gennaio al termine.
        self::promemoria_rinnovo( $today );

        // Accessi GIS dei soci non più in regola.
        Gis::sweep();

        // Riepilogo settimanale al CD ogni lunedì
        if ( (int) $today->format( 'N' ) === 1 ) {
            Email::admin_quota_summary( $year, Quote::unpaid_for_year( $year ) );
        }

        // Promemoria al direttivo per compilare il registro volontari prima degli eventi
        self::event_reminders();

        do_action( 'gfoss_members_daily_check_done', [ 'year' => $year, 'days_to_eoy' => $days ] );
    }

    /**
     * Per ogni evento imminente (entro EVENT_REMINDER_DAYS) invia una volta sola
     * un promemoria al direttivo: "ricordati di compilare il registro volontari".
     */
    private static function event_reminders(): void {
        if ( ! class_exists( __NAMESPACE__ . '\\Eventi' ) ) { return; }
        $tz    = wp_timezone();
        $today = new \DateTimeImmutable( 'today', $tz );

        $events = get_posts( [ 'post_type' => Eventi::CPT, 'numberposts' => 100, 'post_status' => 'publish', 'meta_key' => '_gf_ev_data' ] );
        foreach ( $events as $ev ) {
            $ini = (string) get_post_meta( $ev->ID, '_gf_ev_data', true );
            if ( ! $ini ) { continue; }
            if ( get_post_meta( $ev->ID, '_gfoss_vol_reminded', true ) ) { continue; }
            try { $evDay = new \DateTimeImmutable( substr( $ini, 0, 10 ), $tz ); } catch ( \Throwable $e ) { continue; }
            $days = (int) $today->diff( $evDay )->format( '%r%a' );
            if ( $days >= 1 && $days <= self::EVENT_REMINDER_DAYS ) {
                self::send_event_reminder( $ev, $days, $ini );
                update_post_meta( $ev->ID, '_gfoss_vol_reminded', '1' );
            }
        }
    }

    private static function send_event_reminder( \WP_Post $ev, int $days, string $ini ): void {
        $dest = get_users( [ 'role__in' => [ 'gfoss_consigliere','gfoss_presidente','gfoss_tesoriere','gfoss_segreteria','administrator' ] ] );
        if ( ! $dest ) { return; }

        $pg  = get_posts( [ 'post_type' => 'page', 'name' => 'registro-volontari', 'post_status' => 'publish', 'numberposts' => 1 ] );
        $url = $pg ? add_query_arg( 'ev', $ev->ID, get_permalink( $pg[0] ) ) : admin_url( 'admin.php?page=gfoss-volontari' );
        $when = date_i18n( 'd/m/Y', strtotime( $ini ) );

        $oggetto = sprintf( '[GFOSS] Tra %d giorni: «%s» — compila il registro volontari', $days, $ev->post_title );
        $body = '<p>Ciao,</p>'
            . '<p>Tra <strong>' . (int) $days . ' giorni</strong> (' . esc_html( $when ) . ') si terrà l\'evento <strong>' . esc_html( $ev->post_title ) . '</strong>.</p>'
            . '<p>Ricordati di <strong>compilare il registro dei volontari</strong> per la copertura assicurativa: aggiungi i presenti (soci e occasionali) e genera il PDF.</p>'
            . '<p><a href="' . esc_url( $url ) . '">Apri il registro volontari per questo evento →</a></p>'
            . '<p>Dopo l\'evento: genera il PDF con l\'impronta, mettilo a verbale del Direttivo e invialo via PEC per la data certa.</p>'
            . '<hr><p style="font-size:12px;color:#777">GFOSS.it APS — promemoria automatico per il Consiglio Direttivo.</p>';
        $headers = [ 'Content-Type: text/html; charset=UTF-8' ];
        foreach ( $dest as $u ) {
            if ( is_email( $u->user_email ) ) { wp_mail( $u->user_email, $oggetto, $body, $headers ); }
        }
    }

    /**
     * Promemoria di rinnovo della quota dell'anno in corso.
     *
     * Il periodo 2 gennaio → termine è diviso in finestre di PROMEMORIA_OGNI_GG
     * giorni, numerate da 0. Si lavora per finestre e non per giorni esatti: se
     * WP-cron salta un giorno (sito con poco traffico) l'invio parte al primo giro
     * utile della stessa finestra. Per ogni socio si ricorda il numero dell'ultima
     * finestra servita, quindi al massimo un'email per finestra.
     */
    private static function promemoria_rinnovo( \DateTimeImmutable $today ): void {
        $tz    = wp_timezone();
        $year  = (int) $today->format( 'Y' );
        $start = new \DateTimeImmutable( $year . '-' . self::PROMEMORIA_INIZIO_MD, $tz );
        $end   = ( new \DateTimeImmutable( '@' . Rinnovo::termine_ts( $year ) ) )->setTimezone( $tz );
        if ( $today < $start || $today > $end ) { return; }

        $slot = intdiv( (int) $start->diff( $today )->days, self::PROMEMORIA_OGNI_GG );
        // Ultima chiamata: prima del termine non ci sarà un'altra finestra.
        $ultimo = $start->modify( '+' . ( ( $slot + 1 ) * self::PROMEMORIA_OGNI_GG ) . ' days' ) > $end;

        $meta_key = self::META_PROMEMORIA . $year;
        foreach ( Quote::unpaid_for_year( $year ) as $u ) {
            $user_id = (int) $u['ID'];

            // Solo chi può ancora rinnovare e vuole essere avvisato.
            if ( ! Rinnovo::promemoria_attivi( $user_id ) ) { continue; }
            if ( Archivio::is_lapsed( $user_id ) ) { continue; }
            // Ammesso quest'anno: il suo termine è il 31 marzo dell'anno prossimo.
            if ( (int) substr( (string) get_user_meta( $user_id, 'gf_data_ammissione', true ), 0, 4 ) === $year ) { continue; }

            $sent = get_user_meta( $user_id, $meta_key, true );
            if ( $sent !== '' && (int) $sent >= $slot ) { continue; }

            if ( $ultimo ) {
                Email::quota_last_call( $user_id, $year );
            } else {
                Email::quota_renewal_reminder( $user_id, $year );
            }
            update_user_meta( $user_id, $meta_key, (string) $slot );
        }
    }
}
