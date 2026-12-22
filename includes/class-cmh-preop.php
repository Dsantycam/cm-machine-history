<?php
/**
 * CMH_Preop — v2.13.0 Inspecciones preoperacionales de vehículos.
 *
 * Reemplaza los Excel FT-SST-118 (motocicleta) y FT-SST-117 (camioneta):
 *
 * - Cada día el conductor diligencia la inspección desde el celular: elige el
 *   vehículo y marca cada ítem Cumple / No cumple / No aplica. No se genera PDF
 *   ni se envía correo por cada registro: todo queda guardado.
 * - Coordinadores y editores (edit_others_posts) ven todos los registros,
 *   sacan el reporte del rango que quieran (semana, quincena, mes, a medida),
 *   lo imprimen o lo descargan en CSV, y administran vehículos y ajustes.
 * - El primer día de cada mes se envía el reporte del mes anterior a los
 *   destinatarios configurados.
 * - Alertas: ítems «No cumple» (al guardar la inspección) y vencimientos de
 *   SOAT, Revisión técnico-mecánica y certificado de manejo defensivo.
 *
 * Acceso: rol adicional «Preoperacional (CM)» (capacidad cmh_preop), que se
 * combina con cualquier otro rol. Quien lo tiene diligencia y ve SUS registros.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CMH_Preop {

    const CAP        = 'cmh_preop';
    const CRON_HOOK  = 'cmh_preop_daily';
    const OPT        = 'cmh_preop_settings';
    const DRIVER_META = 'cmh_preop_driver';
    const MAX_GRID_DAYS = 62;

    const VALUES = [ 'C' => 'Cumple', 'NC' => 'No cumple', 'NA' => 'No aplica' ];
    const TYPES  = [ 'moto' => 'Motocicleta', 'camioneta' => 'Camioneta' ];

    // =========================================================================
    // Init, tablas, rol
    // =========================================================================

    public static function init() {
        add_action( 'admin_menu', [ __CLASS__, 'admin_menu' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'run_daily' ] );
        foreach ( [ 'save', 'vehicle_save', 'vehicle_delete', 'settings_save', 'verify', 'delete', 'csv', 'send_monthly' ] as $a ) {
            add_action( 'admin_post_cmh_preop_' . $a, [ __CLASS__, 'handle_' . $a ] );
        }
    }

    public static function tables() {
        global $wpdb;
        return [
            'vehicles'    => $wpdb->prefix . 'cmh_preop_vehicles',
            'inspections' => $wpdb->prefix . 'cmh_preop_inspections',
        ];
    }

    /** Llamado desde CMH_Core::activate(): tablas, rol y cron. Seguro de repetir. */
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        $t = self::tables();

        dbDelta( "CREATE TABLE {$t['vehicles']} (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            vtype         VARCHAR(20)     NOT NULL DEFAULT 'moto',
            plate         VARCHAR(20)     NOT NULL,
            brand         VARCHAR(80)     NULL,
            model         VARCHAR(80)     NULL,
            color         VARCHAR(60)     NULL,
            service       VARCHAR(60)     NULL,
            property_card VARCHAR(60)     NULL,
            displacement  VARCHAR(20)     NULL,
            city          VARCHAR(120)    NULL,
            branch        VARCHAR(120)    NULL,
            soat_due      DATE            NULL,
            rtm_due       DATE            NULL,
            active        TINYINT(1)      NOT NULL DEFAULT 1,
            notes         TEXT            NULL,
            created_at    DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            KEY plate (plate)
        ) $c;" );

        dbDelta( "CREATE TABLE {$t['inspections']} (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            vehicle_id    BIGINT UNSIGNED NOT NULL,
            user_id       BIGINT UNSIGNED NOT NULL,
            inspect_date  DATE            NOT NULL,
            km            INT UNSIGNED    NULL,
            driver_name   VARCHAR(190)    NULL,
            driver        LONGTEXT        NULL,
            items         LONGTEXT        NULL,
            nc_count      SMALLINT        NOT NULL DEFAULT 0,
            observations  TEXT            NULL,
            corrective    TEXT            NULL,
            handover      TEXT            NULL,
            verified_by   BIGINT UNSIGNED NULL,
            verified_at   DATETIME        NULL,
            created_at    DATETIME        NOT NULL,
            updated_at    DATETIME        NOT NULL,
            PRIMARY KEY  (id),
            KEY vehicle_date (vehicle_id, inspect_date),
            KEY user_id (user_id),
            KEY inspect_date (inspect_date)
        ) $c;" );

        self::setup_role();

        // El primer reporte mensual que sale es el del mes en curso: nada de
        // mandar al instalar un reporte vacío del mes pasado.
        if ( ! get_option( 'cmh_preop_last_monthly' ) ) {
            update_option( 'cmh_preop_last_monthly', gmdate( 'Y-m', strtotime( current_time( 'Y-m-01' ) . ' -1 day' ) ), false );
        }
        self::schedule_cron();
    }

    public static function setup_role() {
        if ( ! get_role( 'cmh_preop' ) ) {
            add_role( 'cmh_preop', 'Preoperacional (CM)', [ 'read' => true, self::CAP => true ] );
        } else {
            $r = get_role( 'cmh_preop' );
            $r->add_cap( 'read' );
            $r->add_cap( self::CAP );
        }
        $admin = get_role( 'administrator' );
        if ( $admin ) $admin->add_cap( self::CAP );
    }

    public static function schedule_cron() {
        if ( wp_next_scheduled( self::CRON_HOOK ) ) return;
        $offset = (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS;
        $ts     = strtotime( current_time( 'Y-m-d' ) . ' 06:30:00' ) - $offset + DAY_IN_SECONDS;
        wp_schedule_event( $ts, 'daily', self::CRON_HOOK );
    }

    public static function unschedule_cron() {
        $ts = wp_next_scheduled( self::CRON_HOOK );
        if ( $ts ) wp_unschedule_event( $ts, self::CRON_HOOK );
    }

    /** Coordinador, editor o superior: ve y administra todo. */
    public static function can_manage( $user_id = 0 ) {
        return user_can( $user_id ?: get_current_user_id(), 'edit_others_posts' );
    }

    /** Puede diligenciar inspecciones (rol preoperacional o coordinador). */
    public static function can_fill( $user_id = 0 ) {
        $user_id = $user_id ?: get_current_user_id();
        return $user_id && ( user_can( $user_id, self::CAP ) || self::can_manage( $user_id ) );
    }

    public static function admin_menu() {
        if ( ! self::can_fill() ) return;
        add_menu_page( 'Preoperacionales', 'Preoperacionales', 'read', 'cmh-preop', [ __CLASS__, 'page_main' ], 'dashicons-car', 29 );
        add_submenu_page( 'cmh-preop', 'Preoperacionales', self::can_manage() ? 'Resumen' : 'Nueva inspección', 'read', 'cmh-preop', [ __CLASS__, 'page_main' ] );
        // v2.14.0 — Quien solo diligencia entra únicamente por «Nueva inspección»:
        // vehículo → formulario. Los registros y reportes son de los coordinadores.
        if ( self::can_manage() ) {
            add_submenu_page( 'cmh-preop', 'Registros', 'Registros', 'edit_others_posts', 'cmh-preop-records', [ __CLASS__, 'page_records' ] );
            add_submenu_page( 'cmh-preop', 'Reportes',  'Reportes',  'edit_others_posts', 'cmh-preop-reports',  [ __CLASS__, 'page_reports' ] );
            add_submenu_page( 'cmh-preop', 'Vehículos', 'Vehículos', 'edit_others_posts', 'cmh-preop-vehicles', [ __CLASS__, 'page_vehicles' ] );
            add_submenu_page( 'cmh-preop', 'Ajustes',   'Ajustes',   'edit_others_posts', 'cmh-preop-settings', [ __CLASS__, 'page_settings' ] );
        }
    }

    // =========================================================================
    // Listas de chequeo (tomadas de los Excel FT-SST-118 y FT-SST-117)
    // =========================================================================

    /** [ grupo => [ clave => etiqueta ] ] para un tipo de vehículo. */
    public static function checklist( $type ) {
        if ( $type === 'moto' ) {
            return [
                'Elementos de protección' => [
                    'casco' => 'Casco', 'guantes' => 'Guantes', 'botas' => 'Botas', 'impermeable' => 'Impermeable',
                    'gafas' => 'Gafas formuladas', 'chaleco' => 'Chaleco',
                ],
                'Motocicleta' => [
                    'direccion' => 'Dirección', 'direccionales' => 'Direccionales', 'pito' => 'Pito',
                    'combustible' => 'Nivel de combustible', 'aceite' => 'Nivel de aceite',
                    'luces' => 'Estado y funcionamiento de luces', 'manilares' => 'Manilares', 'guardabarros' => 'Guardabarros',
                    'chasis' => 'Chasis', 'suspension' => 'Suspensión', 'frenos' => 'Frenos', 'llantas' => 'Llantas',
                    'rines' => 'Rines', 'tren' => 'Tren de arrastre', 'embrague' => 'Embrague', 'exosto' => 'Exosto',
                    'retrovisores' => 'Retrovisores', 'otro' => 'Otro (detallar en observaciones)',
                ],
            ];
        }
        return [
            'Documentos' => [
                'doc_rtm'     => 'Revisión técnico-mecánica y de gases',
                'doc_licencia'=> 'Licencia de tránsito o tarjeta de propiedad',
                'doc_soat'    => 'Seguro obligatorio (SOAT)',
            ],
            'Paso 1 · Frente del vehículo' => [
                'fluidos'      => 'Niveles de fluidos (hidráulico, agua, aceite)',
                'parachoques'  => 'Parachoques',
                'luces_frente' => 'Luces (todas prenden)',
                'parabrisas'   => 'Parabrisas (sin grietas que dificulten la visibilidad)',
                'mangueras'    => 'Mangueras de aire (sin fugas ni cortaduras)',
            ],
            'Paso 2 · Lado izquierdo' => [
                'espejos'    => 'Espejos retrovisores (fijos y sin grietas)',
                'rines'      => 'Rines (pernos partidos, tuercas sueltas)',
                'direccion'  => 'Dirección, terminales',
                'neumaticos' => 'Neumáticos (profundidad no menor a 1,6 mm), presión de aire, cortaduras',
                'baterias'   => 'Baterías',
                'suspension' => 'Suspensión / amortiguación',
                'montado'    => 'Bien montado y sin fugas',
            ],
            'Paso 3 · Tanque de combustible' => [
                'tanque_fijo'  => 'Bien fijo',
                'tanque_fugas' => 'Sin fugas en tanque, tapa o mangueras',
            ],
            'Paso 6 · Parte trasera' => [
                'luces_traseras' => 'Luces direccionales, traseras y de freno',
                'repuesto'       => 'Llanta de repuesto',
                'antivolco'      => 'Barra antivuelco',
            ],
            'Paso 7 · Lado derecho' => [
                'lado_derecho' => 'Las mismas partes revisadas en el costado izquierdo',
            ],
            'Paso 9 · Dentro del vehículo' => [
                'cinturones'   => 'Cinturones de seguridad (todos)',
                'indicadores'  => 'Funcionamiento normal de indicadores',
                'manijas'      => 'Manijas, elevación de vidrios, seguros',
                'volante'      => 'Volante (juego excesivo)',
                'sillas'       => 'Sillas, apoyacabezas, tapicería',
                'visibilidad'  => 'Visibilidad con los espejos retrovisores',
                'pito'         => 'Pito, pito de reversa',
                'extintor'     => 'Extintor (accesibilidad y carga)',
                'limpiabrisas' => 'Limpiabrisas',
                'puertas'      => 'Puertas de acceso sin problemas',
                'kit_derrames' => 'Kit de derrames',
                'encendido'    => 'Encendido del vehículo',
            ],
            'Equipo de carretera' => [
                'gato'          => 'Gato con capacidad para el vehículo (1)',
                'copa'          => 'Copa de ruedas (1)',
                'palanca'       => 'Palanca (1)',
                'conos'         => 'Conos de 90 cm con reflectivo (2)',
                'botiquin'      => 'Botiquín de primeros auxilios (1)',
                'tacos'         => 'Tacos de bloqueo del vehículo (2)',
                'herramienta'   => 'Caja de herramientas (alicate, destornilladores, hombre solo, llaves mixtas, martillo de caucho, calibrador y manguera de aire)',
                'extintor_10lb' => 'Extintor de 10 lb (rótulo, presión, pasador)',
                'linterna'      => 'Linterna (1)',
                'chaleco'       => 'Chaleco reflectivo (1)',
            ],
        ];
    }

    /** [ clave => etiqueta ] plano. */
    public static function items_flat( $type ) {
        $out = [];
        foreach ( self::checklist( $type ) as $items ) $out += $items;
        return $out;
    }

    /** Datos del conductor que pide cada formato. */
    public static function driver_fields( $type ) {
        $common = [ 'name' => 'Nombre', 'doc' => 'Cédula', 'role' => 'Cargo' ];
        if ( $type === 'moto' ) return $common + [ 'boss' => 'Jefe inmediato' ];
        return $common + [
            'age' => 'Edad', 'license_cat' => 'Categoría de licencia', 'phone' => 'Celular',
            'defensive' => 'Cert. manejo defensivo', 'defensive_due' => 'Cert. manejo defensivo vence',
            'eps' => 'EPS', 'arl' => 'ARL',
        ];
    }

    // =========================================================================
    // Ajustes
    // =========================================================================

    public static function settings() {
        $s = get_option( self::OPT, [] );
        return wp_parse_args( is_array( $s ) ? $s : [], [
            'recipients'  => [ 'Coordinador@technicalservicefyt.com' ],
            'monthly'     => 1,
            'nc_alert'    => 1,
            'expiry_days' => 30,
        ] );
    }

    public static function recipients() {
        return array_values( array_filter( (array) self::settings()['recipients'], 'is_email' ) );
    }

    // =========================================================================
    // Datos
    // =========================================================================

    public static function vehicles( $only_active = false ) {
        global $wpdb; $t = self::tables();
        return $wpdb->get_results( "SELECT * FROM {$t['vehicles']}" . ( $only_active ? ' WHERE active=1' : '' ) . " ORDER BY active DESC, vtype, plate" );
    }

    public static function vehicle( $id ) {
        global $wpdb; $t = self::tables();
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['vehicles']} WHERE id=%d", $id ) );
    }

    public static function inspection( $id ) {
        global $wpdb; $t = self::tables();
        $r = $wpdb->get_row( $wpdb->prepare(
            "SELECT i.*, v.plate, v.vtype, v.brand, v.model FROM {$t['inspections']} i
             JOIN {$t['vehicles']} v ON v.id=i.vehicle_id WHERE i.id=%d", $id
        ) );
        return $r ? self::decode( $r ) : null;
    }

    private static function decode( $r ) {
        $r->items_arr  = json_decode( (string) $r->items, true ) ?: [];
        $r->driver_arr = json_decode( (string) $r->driver, true ) ?: [];
        $r->handover_arr = json_decode( (string) $r->handover, true ) ?: [];
        return $r;
    }

    /** Inspecciones de un rango, opcionalmente de un vehículo / usuario. */
    public static function inspections( $from, $to, $vehicle_id = 0, $user_id = 0, $only_nc = false, $limit = 0 ) {
        global $wpdb; $t = self::tables();
        $w = $wpdb->prepare( 'i.inspect_date BETWEEN %s AND %s', $from, $to );
        if ( $vehicle_id ) $w .= $wpdb->prepare( ' AND i.vehicle_id=%d', $vehicle_id );
        if ( $user_id )    $w .= $wpdb->prepare( ' AND i.user_id=%d', $user_id );
        if ( $only_nc )    $w .= ' AND i.nc_count>0';
        $rows = $wpdb->get_results(
            "SELECT i.*, v.plate, v.vtype, v.brand, v.model FROM {$t['inspections']} i
             JOIN {$t['vehicles']} v ON v.id=i.vehicle_id
             WHERE $w ORDER BY i.inspect_date DESC, v.plate, i.id DESC" . ( $limit ? ' LIMIT ' . (int) $limit : '' )
        );
        return array_map( [ __CLASS__, 'decode' ], $rows );
    }

    /** Etiquetas de los ítems «No cumple» de una inspección. */
    public static function nc_labels( $r ) {
        $flat = self::items_flat( $r->vtype );
        $out  = [];
        foreach ( (array) $r->items_arr as $k => $v ) if ( $v === 'NC' ) $out[] = $flat[ $k ] ?? $k;
        return $out;
    }

    private static function valid_date( $v, $fallback = '' ) {
        $v = sanitize_text_field( wp_unslash( (string) $v ) );
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) && strtotime( $v ) ? $v : $fallback;
    }

    public static function fmt_date( $d ) {
        return $d ? date_i18n( 'd/m/Y', strtotime( $d ) ) : '—';
    }

    /** Días que faltan para una fecha (negativo: vencida). null si no hay fecha. */
    public static function days_left( $date ) {
        if ( ! $date || $date === '0000-00-00' ) return null;
        return (int) floor( ( strtotime( $date ) - strtotime( current_time( 'Y-m-d' ) ) ) / DAY_IN_SECONDS );
    }

    /**
     * v2.14.0 — Avisos de SOAT y RTMyG de un vehículo para las tarjetas y el
     * formulario: rojo si está vencido, amarillo si vence dentro del margen de
     * Ajustes. ['html' => badges, 'expired' => bool].
     */
    public static function expiry_alerts( $v ) {
        $lim  = (int) self::settings()['expiry_days'];
        $html = ''; $expired = false;
        foreach ( [ 'soat_due' => [ 'SOAT', 'VENCIDO' ], 'rtm_due' => [ 'RTMyG', 'VENCIDA' ] ] as $col => $def ) {
            list( $name, $venc ) = $def;
            $d = self::days_left( $v->$col ?? '' );
            if ( $d === null ) continue;
            if ( $d < 0 ) {
                $expired = true;
                $html .= '<em class="cmh-badge cmh-badge-xs cmh-preop-due is-expired">⚠ ' . esc_html( $name ) . ' ' . $venc . ' desde ' . esc_html( self::fmt_date( $v->$col ) ) . '</em>';
            } elseif ( $d <= $lim ) {
                $html .= '<em class="cmh-badge cmh-badge-xs cmh-preop-due is-soon">' . esc_html( $name ) . ' vence ' . ( $d === 0 ? 'hoy' : 'en ' . $d . ' d' ) . '</em>';
            }
        }
        return [ 'html' => $html, 'expired' => $expired ];
    }

    public static function due_badge( $date ) {
        $d = self::days_left( $date );
        if ( $d === null ) return '<span class="cmh-muted">—</span>';
        $txt = self::fmt_date( $date );
        $lim = (int) self::settings()['expiry_days'];
        if ( $d < 0 )      return '<span class="cmh-badge" style="background:#fcf0f1;color:#8a1f11">' . esc_html( $txt ) . ' · vencido</span>';
        if ( $d <= $lim )  return '<span class="cmh-badge" style="background:#fff3cd;color:#7a4f00">' . esc_html( $txt ) . ' · en ' . $d . ' d</span>';
        return '<span class="cmh-badge" style="background:#e6f4ea;color:#1a6630">' . esc_html( $txt ) . '</span>';
    }

    public static function value_badge( $v ) {
        $styles = [ 'C' => 'background:#e6f4ea;color:#1a6630', 'NC' => 'background:#fcf0f1;color:#8a1f11', 'NA' => 'background:#f0f0f1;color:#50575e' ];
        if ( ! isset( $styles[ $v ] ) ) return '<span class="cmh-muted">—</span>';
        return '<span class="cmh-badge cmh-badge-xs" style="' . $styles[ $v ] . '">' . ( $v === 'NA' ? 'N/A' : $v ) . '</span>';
    }

    private static function back( $page, $args = [], $msg = '', $warn = '' ) {
        $url = CMH_Admin::admin_url( $page, $args );
        if ( $msg )  $url = add_query_arg( 'cmh_msg', rawurlencode( $msg ), $url );
        if ( $warn ) $url = add_query_arg( 'cmh_warn', rawurlencode( $warn ), $url );
        wp_safe_redirect( $url ); exit;
    }

    // =========================================================================
    // Página principal: resumen (coordinador) o nueva inspección (conductor)
    // =========================================================================

    public static function page_main() {
        if ( ! self::can_fill() ) wp_die( 'Sin permisos.' );
        $vid = intval( $_GET['vehicle_id'] ?? 0 );
        if ( $vid ) return self::page_form( $vid );
        if ( self::can_manage() && empty( $_GET['new'] ) ) return self::page_overview();
        self::page_pick();
    }

    /** Elegir el vehículo a inspeccionar. */
    private static function page_pick() {
        CMH_Admin::page_header( 'Nueva inspección preoperacional', [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ], [ 'label' => 'Nueva inspección' ],
        ] );
        $vehicles = self::vehicles( true );
        if ( ! $vehicles ) {
            echo '<div class="cmh-panel"><p>Aún no hay vehículos registrados.'
                . ( self::can_manage() ? ' <a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-vehicles' ) ) . '">Agrega el primero</a>.' : ' Pídele a un coordinador que los registre.' )
                . '</p></div>';
            CMH_Admin::page_footer();
            return;
        }
        global $wpdb; $t = self::tables();
        $today = current_time( 'Y-m-d' );
        $done  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT vehicle_id FROM {$t['inspections']} WHERE inspect_date=%s", $today ) ) );
        $last  = (int) get_user_meta( get_current_user_id(), 'cmh_preop_last_vehicle', true );

        echo '<p class="cmh-muted">Elige el vehículo que vas a inspeccionar hoy.</p><div class="cmh-preop-pick">';
        foreach ( $vehicles as $v ) {
            $is_done = in_array( (int) $v->id, $done, true );
            $alerts  = self::expiry_alerts( $v );
            echo '<a class="cmh-preop-vcard' . ( $v->id == $last ? ' is-last' : '' ) . ( $alerts['expired'] ? ' is-expired' : '' ) . '" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop', [ 'vehicle_id' => (int) $v->id ] ) ) . '">'
                . '<span class="dashicons ' . ( $v->vtype === 'moto' ? 'dashicons-performance' : 'dashicons-car' ) . '"></span>'
                . '<strong>' . esc_html( $v->plate ) . '</strong>'
                . '<span>' . esc_html( self::TYPES[ $v->vtype ] ?? $v->vtype ) . ' · ' . esc_html( trim( $v->brand . ' ' . $v->model ) ) . '</span>'
                . ( $is_done ? '<em class="cmh-badge cmh-badge-xs" style="background:#e6f4ea;color:#1a6630">Hoy ya tiene inspección</em>' : '' )
                . $alerts['html']
                . '</a>';
        }
        echo '</div>';

        // Últimos registros: solo para coordinadores (quien diligencia no consulta).
        $mine = ! self::can_manage() ? [] : self::inspections( gmdate( 'Y-m-d', strtotime( $today . ' -60 days' ) ), $today, 0, get_current_user_id(), false, 10 );
        if ( $mine ) {
            echo '<div class="cmh-panel" style="margin-top:18px"><h2>Tus últimas inspecciones</h2>';
            self::render_list( $mine, false );
            echo '</div>';
        }
        CMH_Admin::page_footer();
    }

    /** Formulario de inspección de un vehículo. */
    private static function page_form( $vid ) {
        $v = self::vehicle( $vid );
        if ( ! $v || ! $v->active ) wp_die( 'Vehículo no encontrado o inactivo.' );
        $uid   = get_current_user_id();
        $today = current_time( 'Y-m-d' );
        $date  = self::valid_date( $_GET['date'] ?? '', $today );
        if ( $date > $today ) $date = $today;

        // Si el mismo usuario ya registró este vehículo ese día, se edita esa.
        global $wpdb; $t = self::tables();
        $existing_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$t['inspections']} WHERE vehicle_id=%d AND inspect_date=%s AND user_id=%d ORDER BY id DESC LIMIT 1", $vid, $date, $uid
        ) );
        $ex = $existing_id ? self::inspection( $existing_id ) : null;

        $driver = $ex ? $ex->driver_arr : (array) get_user_meta( $uid, self::DRIVER_META, true );
        if ( empty( $driver['name'] ) ) $driver['name'] = wp_get_current_user()->display_name;
        $last_km = (int) $wpdb->get_var( $wpdb->prepare( "SELECT km FROM {$t['inspections']} WHERE vehicle_id=%d AND km IS NOT NULL ORDER BY inspect_date DESC, id DESC LIMIT 1", $vid ) );

        CMH_Admin::page_header( 'Inspección preoperacional · ' . $v->plate, [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ],
            [ 'label' => 'Nueva inspección', 'url' => CMH_Admin::admin_url( 'cmh-preop', [ 'new' => 1 ] ) ],
            [ 'label' => $v->plate ],
        ] );

        $alerts = self::expiry_alerts( $v );
        if ( $alerts['html'] ) {
            echo '<div class="notice ' . ( $alerts['expired'] ? 'notice-error' : 'notice-warning' ) . ' inline cmh-preop-expiry" style="margin:0 0 14px"><p><strong>'
                . ( $alerts['expired'] ? 'Atención: este vehículo tiene documentos vencidos.' : 'Atención: documentos por vencer.' )
                . '</strong> ' . $alerts['html'] . '</p></div>';
        }
        if ( $ex ) echo '<div class="notice notice-info inline" style="margin:0 0 14px"><p>Ya registraste este vehículo el ' . esc_html( self::fmt_date( $date ) ) . '. Lo que guardes reemplaza ese registro.</p></div>';

        echo '<form method="post" class="cmh-preop-form cmh-guard" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
            . '<input type="hidden" name="action" value="cmh_preop_save">'
            . '<input type="hidden" name="vehicle_id" value="' . intval( $vid ) . '">'
            . wp_nonce_field( 'cmh_preop', '_wpnonce', true, false );

        // Vehículo
        echo '<div class="cmh-panel"><h2>Vehículo</h2><div class="cmh-preop-facts">'
            . self::fact( 'Tipo', esc_html( self::TYPES[ $v->vtype ] ?? $v->vtype ) )
            . self::fact( 'Placa', esc_html( $v->plate ) )
            . self::fact( 'Marca / modelo', esc_html( trim( $v->brand . ' ' . $v->model ) ?: '—' ) )
            . ( $v->vtype === 'moto' ? self::fact( 'Cilindraje', esc_html( $v->displacement ?: '—' ) ) : self::fact( 'Color', esc_html( $v->color ?: '—' ) ) )
            . self::fact( 'SOAT vence', self::due_badge( $v->soat_due ) )
            . self::fact( 'RTMyG vence', self::due_badge( $v->rtm_due ) )
            . '</div><div class="cmh-preop-row">'
            . '<label>Fecha<input type="date" name="inspect_date" value="' . esc_attr( $date ) . '" max="' . esc_attr( $today ) . '" required></label>'
            . '<label>Kilometraje' . ( $v->vtype === 'camioneta' ? ' *' : '' ) . '<input type="number" inputmode="numeric" min="0" step="1" name="km" value="' . esc_attr( $ex ? (string) $ex->km : '' ) . '"'
            . ( $last_km ? ' placeholder="Último: ' . esc_attr( number_format( $last_km, 0, ',', '.' ) ) . '"' : '' )
            . ( $v->vtype === 'camioneta' ? ' required' : '' ) . '></label>'
            . '</div></div>';

        // Conductor
        echo '<div class="cmh-panel"><h2>Conductor</h2><div class="cmh-preop-row">';
        foreach ( self::driver_fields( $v->vtype ) as $k => $label ) {
            $type = $k === 'defensive_due' ? 'date' : ( $k === 'age' ? 'number' : 'text' );
            echo '<label>' . esc_html( $label ) . ( $k === 'name' ? ' *' : '' )
                . '<input type="' . $type . '" name="driver[' . esc_attr( $k ) . ']" value="' . esc_attr( $driver[ $k ] ?? '' ) . '"' . ( $k === 'name' ? ' required' : '' ) . '></label>';
        }
        echo '</div><p class="cmh-muted" style="margin:6px 0 0;font-size:12px">Se recuerdan para la próxima vez.</p></div>';

        // Lista de chequeo
        $items = $ex ? $ex->items_arr : [];
        echo '<div class="cmh-panel"><div class="cmh-preop-head"><h2>Revisión</h2>'
            . '<button type="button" class="button" id="cmh-preop-allc">Marcar todo «Cumple»</button></div>'
            . '<p class="cmh-muted" style="margin-top:0">C = cumple · NC = no cumple · N/A = no aplica. Lo que no cumpla, detállalo abajo.</p>';
        foreach ( self::checklist( $v->vtype ) as $group => $list ) {
            echo '<h3 class="cmh-preop-group">' . esc_html( $group ) . '</h3><div class="cmh-preop-items">';
            foreach ( $list as $k => $label ) {
                echo '<div class="cmh-preop-item"><span>' . esc_html( $label ) . '</span><span class="cmh-seg">';
                foreach ( [ 'C' => 'C', 'NC' => 'NC', 'NA' => 'N/A' ] as $val => $txt ) {
                    $id = 'it-' . $k . '-' . $val;
                    echo '<input type="radio" id="' . esc_attr( $id ) . '" name="items[' . esc_attr( $k ) . ']" value="' . $val . '" ' . checked( $items[ $k ] ?? '', $val, false ) . ' required>'
                        . '<label for="' . esc_attr( $id ) . '" class="v-' . strtolower( $val ) . '">' . $txt . '</label>';
                }
                echo '</span></div>';
            }
            echo '</div>';
        }
        echo '</div>';

        // Observaciones
        echo '<div class="cmh-panel"><h2>Observaciones</h2>'
            . '<label class="cmh-preop-block">Fallas presentadas<textarea name="observations" rows="3">' . esc_textarea( $ex->observations ?? '' ) . '</textarea></label>'
            . '<label class="cmh-preop-block">Acción de corrección (si se efectuó)<textarea name="corrective" rows="2">' . esc_textarea( $ex->corrective ?? '' ) . '</textarea></label>';
        $h = $ex ? $ex->handover_arr : [];
        echo '<details' . ( array_filter( $h ) ? ' open' : '' ) . '><summary>Entrega del vehículo (si cambió de conductor)</summary><div class="cmh-preop-row">'
            . '<label>Entregó<input type="text" name="handover[from]" value="' . esc_attr( $h['from'] ?? '' ) . '"></label>'
            . '<label>Recibió<input type="text" name="handover[to]" value="' . esc_attr( $h['to'] ?? '' ) . '"></label>'
            . '<label>Cargo<input type="text" name="handover[role]" value="' . esc_attr( $h['role'] ?? '' ) . '"></label>'
            . '</div></details></div>';

        echo '<p><button class="button button-primary button-hero">Guardar inspección</button></p></form>';
        echo "<script>document.getElementById('cmh-preop-allc').addEventListener('click',function(){document.querySelectorAll('.cmh-preop-form input[type=radio][value=C]').forEach(function(r){var g=document.querySelectorAll('input[name=\"'+r.name+'\"]:checked');if(!g.length){r.checked=true;}});});</script>";
        CMH_Admin::page_footer();
    }

    private static function fact( $label, $html ) {
        return '<div><span>' . esc_html( $label ) . '</span><strong>' . $html . '</strong></div>';
    }

    public static function handle_save() {
        if ( ! self::can_fill() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        global $wpdb; $t = self::tables();
        $uid = get_current_user_id();
        $vid = intval( $_POST['vehicle_id'] ?? 0 );
        $v   = self::vehicle( $vid );
        if ( ! $v || ! $v->active ) wp_die( 'Vehículo no encontrado o inactivo.' );

        $today = current_time( 'Y-m-d' );
        $date  = self::valid_date( $_POST['inspect_date'] ?? '', $today );
        if ( $date > $today ) $date = $today;

        $raw   = (array) ( $_POST['items'] ?? [] );
        $items = [];
        $nc    = 0;
        $missing = [];
        foreach ( self::items_flat( $v->vtype ) as $k => $label ) {
            $val = strtoupper( sanitize_key( $raw[ $k ] ?? '' ) );
            if ( ! isset( self::VALUES[ $val ] ) ) { $missing[] = $label; continue; }
            $items[ $k ] = $val;
            if ( $val === 'NC' ) $nc++;
        }
        if ( $missing ) {
            self::back( 'cmh-preop', [ 'vehicle_id' => $vid, 'date' => $date ], '', 'Faltan ítems por marcar: ' . implode( ', ', array_slice( $missing, 0, 5 ) ) . ( count( $missing ) > 5 ? '…' : '' ) );
        }

        $driver = [];
        foreach ( array_keys( self::driver_fields( $v->vtype ) ) as $k ) {
            $val = sanitize_text_field( wp_unslash( $_POST['driver'][ $k ] ?? '' ) );
            if ( $k === 'defensive_due' ) $val = self::valid_date( $val );
            $driver[ $k ] = $val;
        }
        // El perfil se guarda completo: lo que no pide este formato se conserva.
        $profile = (array) get_user_meta( $uid, self::DRIVER_META, true );
        update_user_meta( $uid, self::DRIVER_META, array_merge( $profile, $driver ) );
        update_user_meta( $uid, 'cmh_preop_last_vehicle', $vid );

        $km = isset( $_POST['km'] ) && $_POST['km'] !== '' ? max( 0, (int) $_POST['km'] ) : null;
        $handover = array_map( function ( $x ) { return sanitize_text_field( wp_unslash( $x ) ); }, (array) ( $_POST['handover'] ?? [] ) );
        $handover = array_intersect_key( $handover, array_flip( [ 'from', 'to', 'role' ] ) );

        $data = [
            'vehicle_id'   => $vid,
            'user_id'      => $uid,
            'inspect_date' => $date,
            'km'           => $km,
            'driver_name'  => $driver['name'] ?: wp_get_current_user()->display_name,
            'driver'       => wp_json_encode( $driver ),
            'items'        => wp_json_encode( $items ),
            'nc_count'     => $nc,
            'observations' => sanitize_textarea_field( wp_unslash( $_POST['observations'] ?? '' ) ),
            'corrective'   => sanitize_textarea_field( wp_unslash( $_POST['corrective'] ?? '' ) ),
            'handover'     => array_filter( $handover ) ? wp_json_encode( $handover ) : null,
            'updated_at'   => current_time( 'mysql' ),
        ];

        $existing = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, items FROM {$t['inspections']} WHERE vehicle_id=%d AND inspect_date=%s AND user_id=%d ORDER BY id DESC LIMIT 1", $vid, $date, $uid
        ) );
        $prev_nc = [];
        if ( $existing ) {
            foreach ( (array) json_decode( (string) $existing->items, true ) as $k => $val ) if ( $val === 'NC' ) $prev_nc[] = $k;
            $wpdb->update( $t['inspections'], $data, [ 'id' => (int) $existing->id ] );
            $id = (int) $existing->id;
        } else {
            $data['created_at'] = current_time( 'mysql' );
            $wpdb->insert( $t['inspections'], $data );
            $id = (int) $wpdb->insert_id;
        }

        // Alerta de «No cumple»: solo si aparece algo que no estaba antes.
        $now_nc = array_keys( array_filter( $items, function ( $x ) { return $x === 'NC'; } ) );
        $sent   = ( $nc && array_diff( $now_nc, $prev_nc ) ) ? self::send_nc_alert( $id ) : false;

        $msg = $nc
            ? 'Inspección guardada con ' . $nc . ' ítem(s) «No cumple».' . ( $sent ? ' Se avisó por correo.' : '' )
            : 'Inspección guardada. Todo cumple.';
        // v2.14.0 — Quien solo diligencia vuelve a escoger vehículo.
        if ( ! self::can_manage() ) self::back( 'cmh-preop', [], $msg );
        self::back( 'cmh-preop-records', [ 'view' => $id ], $msg );
    }

    // =========================================================================
    // Resumen del coordinador
    // =========================================================================

    private static function page_overview() {
        global $wpdb; $t = self::tables();
        $today    = current_time( 'Y-m-d' );
        $week_ago = gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) );
        $vehicles = self::vehicles( true );
        $lim      = (int) self::settings()['expiry_days'];

        CMH_Admin::page_header( 'Preoperacionales', [ [ 'label' => 'Preoperacionales' ] ] );

        echo '<div class="cmh-hero-block"><div><div class="cmh-kicker">Inspecciones preoperacionales</div>'
            . '<h2>Vehículos y conductores</h2><p>Registro diario de motocicletas y camionetas, sin PDF ni correo por cada inspección.</p></div>'
            . '<div class="cmh-hero-actions"><a class="button button-primary" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop', [ 'new' => 1 ] ) ) . '">Nueva inspección</a> '
            . '<a class="button" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-reports' ) ) . '">Reportes</a></div></div>';

        $today_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT vehicle_id, MAX(nc_count) nc, GROUP_CONCAT(DISTINCT driver_name SEPARATOR ', ') drivers FROM {$t['inspections']} WHERE inspect_date=%s GROUP BY vehicle_id", $today
        ), OBJECT_K );
        $last = $wpdb->get_results(
            "SELECT vehicle_id, MAX(inspect_date) d FROM {$t['inspections']} GROUP BY vehicle_id", OBJECT_K
        );
        $nc_week = self::inspections( $week_ago, $today, 0, 0, true );
        $expiring = self::expiring_items( $lim );

        echo '<div class="cmh-grid">';
        CMH_Admin::metric_card( 'Vehículos activos', count( $vehicles ), '', '', CMH_Admin::admin_url( 'cmh-preop-vehicles' ) );
        $done_today = count( array_intersect( array_map( 'intval', array_keys( $today_rows ) ), array_map( function ( $v ) { return (int) $v->id; }, $vehicles ) ) );
        CMH_Admin::metric_card( 'Inspeccionados hoy', $done_today . ' / ' . count( $vehicles ), self::fmt_date( $today ) );
        CMH_Admin::metric_card( '«No cumple» · 7 días', count( $nc_week ), 'inspecciones con fallas', count( $nc_week ) ? 'danger' : 'ok',
            CMH_Admin::admin_url( 'cmh-preop-records', [ 'from' => $week_ago, 'to' => $today, 'nc' => 1 ] ) );
        CMH_Admin::metric_card( 'Documentos por vencer', count( $expiring ), 'próximos ' . $lim . ' días o vencidos', count( $expiring ) ? 'warn' : 'ok' );
        echo '</div>';

        echo '<div class="cmh-panel"><h2>Hoy</h2>';
        if ( ! $vehicles ) {
            echo '<p>No hay vehículos. <a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-vehicles' ) ) . '">Agrega el primero</a>.</p>';
        } else {
            echo '<div class="cmh-table-scroll"><table class="widefat cmh"><thead><tr><th>Vehículo</th><th>Tipo</th><th>Hoy</th><th>Última inspección</th><th>SOAT</th><th>RTMyG</th></tr></thead><tbody>';
            foreach ( $vehicles as $v ) {
                $tr = $today_rows[ $v->id ] ?? null;
                $st = $tr
                    ? ( $tr->nc ? '<span class="cmh-badge" style="background:#fcf0f1;color:#8a1f11">Registrada · con fallas</span>' : '<span class="cmh-badge" style="background:#e6f4ea;color:#1a6630">Registrada</span>' )
                      . '<br><span class="cmh-muted" style="font-size:12px">' . esc_html( $tr->drivers ) . '</span>'
                    : '<span class="cmh-badge" style="background:#fff3cd;color:#7a4f00">Pendiente</span>';
                echo '<tr><td><strong>' . esc_html( $v->plate ) . '</strong><br><span class="cmh-muted" style="font-size:12px">' . esc_html( trim( $v->brand . ' ' . $v->model ) ) . '</span></td>'
                    . '<td>' . esc_html( self::TYPES[ $v->vtype ] ?? $v->vtype ) . '</td><td>' . $st . '</td>'
                    . '<td>' . esc_html( isset( $last[ $v->id ] ) ? self::fmt_date( $last[ $v->id ]->d ) : '—' ) . '</td>'
                    . '<td>' . self::due_badge( $v->soat_due ) . '</td><td>' . self::due_badge( $v->rtm_due ) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';

        echo '<div class="cmh-layout"><div class="cmh-panel"><h2>«No cumple» de los últimos 7 días</h2>';
        if ( $nc_week ) self::render_list( $nc_week, true ); else echo '<p class="cmh-muted">Sin fallas reportadas.</p>';
        echo '</div><div class="cmh-panel"><h2>Vencimientos</h2>';
        if ( $expiring ) {
            echo '<table class="widefat cmh"><thead><tr><th>Qué</th><th>De</th><th>Vence</th></tr></thead><tbody>';
            foreach ( $expiring as $e ) echo '<tr><td>' . esc_html( $e['what'] ) . '</td><td>' . esc_html( $e['who'] ) . '</td><td>' . self::due_badge( $e['date'] ) . '</td></tr>';
            echo '</tbody></table>';
        } else {
            echo '<p class="cmh-muted">Nada vence en los próximos ' . $lim . ' días.</p>';
        }
        echo '<p class="cmh-muted" style="font-size:12px">SOAT y RTMyG salen de la ficha de cada vehículo; el certificado de manejo defensivo, de lo que registró cada conductor en su última inspección.</p></div></div>';
        CMH_Admin::page_footer();
    }

    /**
     * Documentos vencidos o por vencer en $days días:
     * SOAT y RTMyG de cada vehículo activo, y certificado de manejo defensivo
     * de cada conductor (del perfil que se guarda con sus inspecciones).
     */
    public static function expiring_items( $days ) {
        $out = [];
        foreach ( self::vehicles( true ) as $v ) {
            foreach ( [ 'soat_due' => 'SOAT', 'rtm_due' => 'Revisión técnico-mecánica' ] as $col => $what ) {
                $d = self::days_left( $v->$col );
                if ( $d !== null && $d <= $days ) $out[] = [ 'key' => 'v' . $v->id . '_' . $col . '_' . $v->$col, 'what' => $what, 'who' => $v->plate, 'date' => $v->$col, 'days' => $d ];
            }
        }
        $users = get_users( [ 'meta_key' => self::DRIVER_META, 'fields' => [ 'ID', 'display_name' ] ] );
        foreach ( $users as $u ) {
            $p = (array) get_user_meta( $u->ID, self::DRIVER_META, true );
            $date = $p['defensive_due'] ?? '';
            $d = self::days_left( $date );
            if ( $d !== null && $d <= $days ) $out[] = [ 'key' => 'u' . $u->ID . '_def_' . $date, 'what' => 'Cert. manejo defensivo', 'who' => $p['name'] ?: $u->display_name, 'date' => $date, 'days' => $d ];
        }
        usort( $out, function ( $a, $b ) { return $a['days'] <=> $b['days']; } );
        return $out;
    }

    // =========================================================================
    // Registros
    // =========================================================================

    public static function page_records() {
        if ( ! self::can_fill() ) wp_die( 'Sin permisos.' );
        if ( ! self::can_manage() ) return self::page_pick();
        $view = intval( $_GET['view'] ?? 0 );
        if ( $view ) return self::page_detail( $view );

        $mgr   = self::can_manage();
        $today = current_time( 'Y-m-d' );
        $from  = self::valid_date( $_GET['from'] ?? '', gmdate( 'Y-m-d', strtotime( $today . ' -30 days' ) ) );
        $to    = self::valid_date( $_GET['to'] ?? '', $today );
        if ( $from > $to ) { $x = $from; $from = $to; $to = $x; }
        $vid   = intval( $_GET['vehicle_id'] ?? 0 );
        $nc    = ! empty( $_GET['nc'] );

        CMH_Admin::page_header( 'Registros preoperacionales', [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ], [ 'label' => 'Registros' ],
        ] );
        $rows = self::inspections( $from, $to, $vid, $mgr ? 0 : get_current_user_id(), $nc, 500 );

        echo '<form method="get" class="cmh-filters cmh-preop-row" style="align-items:flex-end"><input type="hidden" name="page" value="cmh-preop-records">'
            . '<label>Vehículo<select name="vehicle_id"><option value="0">Todos</option>';
        foreach ( self::vehicles() as $v ) echo '<option value="' . intval( $v->id ) . '" ' . selected( $vid, (int) $v->id, false ) . '>' . esc_html( $v->plate ) . '</option>';
        echo '</select></label><label>Desde<input type="date" name="from" value="' . esc_attr( $from ) . '"></label>'
            . '<label>Hasta<input type="date" name="to" value="' . esc_attr( $to ) . '"></label>'
            . '<label style="flex-direction:row;gap:6px;align-items:center"><input type="checkbox" name="nc" value="1" ' . checked( $nc, true, false ) . '> Solo con «No cumple»</label>'
            . '<span class="cmh-preop-actions"><button class="button">Filtrar</button></span></form>';

        echo '<div class="cmh-panel"><h2>' . count( $rows ) . ' inspección(es)</h2>';
        if ( $rows ) self::render_list( $rows, $mgr ); else echo '<p class="cmh-muted">No hay inspecciones con ese filtro.</p>';
        echo '</div>';
        CMH_Admin::page_footer();
    }

    private static function render_list( $rows, $show_driver ) {
        echo '<div class="cmh-table-scroll"><table class="widefat cmh"><thead><tr><th>Fecha</th><th>Vehículo</th>' . ( $show_driver ? '<th>Conductor</th>' : '' ) . '<th>Km</th><th>Resultado</th><th></th></tr></thead><tbody>';
        foreach ( $rows as $r ) {
            $nc  = self::nc_labels( $r );
            $res = $nc
                ? '<span class="cmh-badge" style="background:#fcf0f1;color:#8a1f11">' . count( $nc ) . ' no cumple</span><br><span style="font-size:12px;color:#8a1f11">' . esc_html( implode( ', ', array_slice( $nc, 0, 4 ) ) . ( count( $nc ) > 4 ? '…' : '' ) ) . '</span>'
                : '<span class="cmh-badge" style="background:#e6f4ea;color:#1a6630">Todo cumple</span>';
            echo '<tr><td>' . esc_html( self::fmt_date( $r->inspect_date ) ) . '</td>'
                . '<td><strong>' . esc_html( $r->plate ) . '</strong> <span class="cmh-muted" style="font-size:12px">' . esc_html( self::TYPES[ $r->vtype ] ?? '' ) . '</span></td>'
                . ( $show_driver ? '<td>' . esc_html( $r->driver_name ) . '</td>' : '' )
                . '<td>' . ( $r->km !== null ? esc_html( number_format( (int) $r->km, 0, ',', '.' ) ) : '—' ) . '</td>'
                . '<td>' . $res . ( $r->verified_at ? ' <span class="cmh-badge cmh-badge-xs" style="background:#e7f0fb;color:#1c4d80">Verificada</span>' : '' ) . '</td>'
                . '<td><a class="button button-small" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-records', [ 'view' => (int) $r->id ] ) ) . '">Ver</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }

    private static function page_detail( $id ) {
        $r = self::inspection( $id );
        if ( ! $r ) wp_die( 'Inspección no encontrada.' );
        $mgr = self::can_manage();
        if ( ! $mgr && (int) $r->user_id !== get_current_user_id() ) wp_die( 'No tienes acceso a esta inspección.' );

        CMH_Admin::page_header( 'Inspección ' . $r->plate . ' · ' . self::fmt_date( $r->inspect_date ), [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ],
            [ 'label' => 'Registros', 'url' => CMH_Admin::admin_url( 'cmh-preop-records' ) ],
            [ 'label' => $r->plate . ' · ' . self::fmt_date( $r->inspect_date ) ],
        ] );

        $v = self::vehicle( $r->vehicle_id );
        echo '<div class="cmh-panel"><div class="cmh-preop-facts">'
            . self::fact( 'Vehículo', esc_html( $r->plate . ' · ' . ( self::TYPES[ $r->vtype ] ?? '' ) ) )
            . self::fact( 'Marca / modelo', esc_html( trim( $r->brand . ' ' . $r->model ) ?: '—' ) )
            . self::fact( 'Fecha', esc_html( self::fmt_date( $r->inspect_date ) ) )
            . self::fact( 'Kilometraje', $r->km !== null ? esc_html( number_format( (int) $r->km, 0, ',', '.' ) ) : '—' );
        foreach ( self::driver_fields( $r->vtype ) as $k => $label ) {
            $val = $r->driver_arr[ $k ] ?? '';
            echo self::fact( $label, $k === 'defensive_due' ? self::due_badge( $val ) : esc_html( $val !== '' ? $val : '—' ) );
        }
        echo '</div></div>';

        echo '<div class="cmh-panel"><h2>Revisión</h2>';
        foreach ( self::checklist( $r->vtype ) as $group => $list ) {
            echo '<h3 class="cmh-preop-group">' . esc_html( $group ) . '</h3><div class="cmh-preop-items">';
            foreach ( $list as $k => $label ) {
                echo '<div class="cmh-preop-item' . ( ( $r->items_arr[ $k ] ?? '' ) === 'NC' ? ' is-nc' : '' ) . '"><span>' . esc_html( $label ) . '</span>' . self::value_badge( $r->items_arr[ $k ] ?? '' ) . '</div>';
            }
            echo '</div>';
        }
        echo '</div>';

        echo '<div class="cmh-panel"><h2>Observaciones</h2>'
            . '<p><strong>Fallas presentadas:</strong><br>' . ( $r->observations ? nl2br( esc_html( $r->observations ) ) : '<span class="cmh-muted">—</span>' ) . '</p>'
            . '<p><strong>Acción de corrección:</strong><br>' . ( $r->corrective ? nl2br( esc_html( $r->corrective ) ) : '<span class="cmh-muted">—</span>' ) . '</p>';
        if ( array_filter( $r->handover_arr ) ) {
            echo '<p><strong>Entrega del vehículo:</strong> entregó ' . esc_html( $r->handover_arr['from'] ?? '—' ) . ' · recibió ' . esc_html( $r->handover_arr['to'] ?? '—' )
                . ( ! empty( $r->handover_arr['role'] ) ? ' (' . esc_html( $r->handover_arr['role'] ) . ')' : '' ) . '</p>';
        }
        $who = get_userdata( (int) $r->user_id );
        echo '<p class="cmh-muted" style="font-size:12px">Registró: ' . esc_html( $who ? $who->display_name : '#' . $r->user_id ) . ' · ' . esc_html( mysql2date( 'd/m/Y H:i', $r->updated_at ) ) . '</p>';
        if ( $r->verified_at ) {
            $vb = get_userdata( (int) $r->verified_by );
            echo '<p><span class="cmh-badge" style="background:#e7f0fb;color:#1c4d80">Verificada por ' . esc_html( $vb ? $vb->display_name : '—' ) . ' · ' . esc_html( mysql2date( 'd/m/Y H:i', $r->verified_at ) ) . '</span></p>';
        }
        echo '</div>';

        echo '<p class="cmh-noprint">';
        if ( (int) $r->user_id === get_current_user_id() && $v && $v->active ) {
            echo '<a class="button" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop', [ 'vehicle_id' => (int) $r->vehicle_id, 'date' => $r->inspect_date ] ) ) . '">Corregir</a> ';
        }
        echo '<button type="button" class="button" onclick="window.print()">Imprimir</button> ';
        if ( $mgr ) {
            echo self::post_button( 'verify', [ 'id' => (int) $r->id ], $r->verified_at ? 'Quitar verificación' : 'Marcar como verificada', ! $r->verified_at ) . ' '
                . self::post_button( 'delete', [ 'id' => (int) $r->id ], 'Eliminar', false, '¿Eliminar esta inspección? No se puede deshacer.' );
        }
        echo '</p>';
        CMH_Admin::page_footer();
    }

    private static function post_button( $action, $fields, $label, $primary = false, $confirm = '' ) {
        $h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"'
           . ( $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '' ) . '>'
           . '<input type="hidden" name="action" value="cmh_preop_' . esc_attr( $action ) . '">'
           . wp_nonce_field( 'cmh_preop', '_wpnonce', true, false );
        foreach ( $fields as $k => $v ) $h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
        return $h . '<button class="button' . ( $primary ? ' button-primary' : '' ) . ( $action === 'delete' || $action === 'vehicle_delete' ? ' cmh-danger' : '' ) . '">' . esc_html( $label ) . '</button></form>';
    }

    public static function handle_verify() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        global $wpdb; $t = self::tables();
        $id = intval( $_POST['id'] ?? 0 );
        $r  = self::inspection( $id );
        if ( ! $r ) wp_die( 'Inspección no encontrada.' );
        $wpdb->update( $t['inspections'],
            $r->verified_at ? [ 'verified_by' => null, 'verified_at' => null ] : [ 'verified_by' => get_current_user_id(), 'verified_at' => current_time( 'mysql' ) ],
            [ 'id' => $id ] );
        self::back( 'cmh-preop-records', [ 'view' => $id ], $r->verified_at ? 'Verificación quitada.' : 'Inspección verificada.' );
    }

    public static function handle_delete() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        global $wpdb; $t = self::tables();
        $wpdb->delete( $t['inspections'], [ 'id' => intval( $_POST['id'] ?? 0 ) ] );
        self::back( 'cmh-preop-records', [], 'Inspección eliminada.' );
    }

    // =========================================================================
    // Reportes por rango
    // =========================================================================

    /** Rangos rápidos: [ clave => [ etiqueta, desde, hasta ] ]. */
    public static function presets() {
        $today = current_time( 'Y-m-d' );
        $ts    = strtotime( $today );
        $mon   = gmdate( 'Y-m-d', strtotime( 'monday this week', $ts ) );
        $day   = (int) gmdate( 'j', $ts );
        $ym    = gmdate( 'Y-m', $ts );
        $pm    = gmdate( 'Y-m', strtotime( $ym . '-01 -1 day' ) );
        return [
            'week'      => [ 'Esta semana',     $mon, $today ],
            'lastweek'  => [ 'Semana pasada',   gmdate( 'Y-m-d', strtotime( $mon . ' -7 days' ) ), gmdate( 'Y-m-d', strtotime( $mon . ' -1 day' ) ) ],
            'fortnight' => [ 'Esta quincena',   $day <= 15 ? $ym . '-01' : $ym . '-16', $today ],
            'lastfort'  => [ 'Quincena pasada', $day <= 15 ? $pm . '-16' : $ym . '-01', $day <= 15 ? gmdate( 'Y-m-t', strtotime( $pm . '-01' ) ) : $ym . '-15' ],
            'month'     => [ 'Este mes',        $ym . '-01', $today ],
            'lastmonth' => [ 'Mes pasado',      $pm . '-01', gmdate( 'Y-m-t', strtotime( $pm . '-01' ) ) ],
        ];
    }

    private static function range_from_request() {
        $presets = self::presets();
        $p = sanitize_key( $_GET['preset'] ?? '' );
        if ( isset( $presets[ $p ] ) ) return [ $presets[ $p ][1], $presets[ $p ][2], $p ];
        $today = current_time( 'Y-m-d' );
        $from  = self::valid_date( $_GET['from'] ?? '', $presets['month'][1] );
        $to    = self::valid_date( $_GET['to'] ?? '', $today );
        if ( $from > $to ) { $x = $from; $from = $to; $to = $x; }
        return [ $from, $to, '' ];
    }

    /** Resumen por vehículo de un rango. */
    public static function summary( $from, $to ) {
        $days = (int) floor( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
        $rows = self::inspections( $from, $to );
        $out  = [];
        foreach ( self::vehicles() as $v ) {
            $out[ $v->id ] = [ 'v' => $v, 'n' => 0, 'days' => [], 'nc' => 0, 'nc_items' => [], 'km_min' => null, 'km_max' => null, 'drivers' => [] ];
        }
        foreach ( $rows as $r ) {
            if ( ! isset( $out[ $r->vehicle_id ] ) ) continue;
            $s =& $out[ $r->vehicle_id ];
            $s['n']++;
            $s['days'][ $r->inspect_date ] = true;
            $s['nc'] += (int) $r->nc_count;
            foreach ( self::nc_labels( $r ) as $l ) $s['nc_items'][ $l ] = ( $s['nc_items'][ $l ] ?? 0 ) + 1;
            if ( $r->km !== null ) {
                $s['km_min'] = $s['km_min'] === null ? (int) $r->km : min( $s['km_min'], (int) $r->km );
                $s['km_max'] = $s['km_max'] === null ? (int) $r->km : max( $s['km_max'], (int) $r->km );
            }
            $s['drivers'][ $r->driver_name ] = true;
            unset( $s );
        }
        // Fuera los vehículos inactivos sin registros en el rango.
        foreach ( $out as $id => $s ) if ( ! $s['v']->active && ! $s['n'] ) unset( $out[ $id ] );
        return [ $out, $days, $rows ];
    }

    public static function page_reports() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        list( $from, $to, $preset ) = self::range_from_request();
        $vid = intval( $_GET['vehicle_id'] ?? 0 );

        CMH_Admin::page_header( 'Reportes preoperacionales', [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ], [ 'label' => 'Reportes' ],
        ] );

        echo '<div class="cmh-noprint"><div class="cmh-preop-presets">';
        foreach ( self::presets() as $k => $p ) {
            echo '<a class="button' . ( $preset === $k ? ' button-primary' : '' ) . '" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-reports', array_filter( [ 'preset' => $k, 'vehicle_id' => $vid ] ) ) ) . '">' . esc_html( $p[0] ) . '</a>';
        }
        echo '</div><form method="get" class="cmh-preop-row" style="align-items:flex-end;margin:10px 0 16px"><input type="hidden" name="page" value="cmh-preop-reports">'
            . '<label>Vehículo<select name="vehicle_id"><option value="0">Todos (resumen)</option>';
        foreach ( self::vehicles() as $v ) echo '<option value="' . intval( $v->id ) . '" ' . selected( $vid, (int) $v->id, false ) . '>' . esc_html( $v->plate . ' · ' . ( self::TYPES[ $v->vtype ] ?? '' ) ) . '</option>';
        echo '</select></label><label>Desde<input type="date" name="from" value="' . esc_attr( $from ) . '"></label>'
            . '<label>Hasta<input type="date" name="to" value="' . esc_attr( $to ) . '"></label>'
            . '<span class="cmh-preop-actions"><button class="button button-primary">Ver reporte</button> '
            . '<button type="button" class="button" onclick="window.print()">Imprimir / PDF</button> '
            . '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?' . http_build_query( [ 'action' => 'cmh_preop_csv', 'vehicle_id' => $vid, 'from' => $from, 'to' => $to ] ) ), 'cmh_preop' ) ) . '">Descargar CSV (Excel)</a></span>'
            . '</form></div>';

        echo '<div class="cmh-preop-print-head"><strong>Inspecciones preoperacionales</strong> · ' . esc_html( self::fmt_date( $from ) . ' al ' . self::fmt_date( $to ) ) . '</div>';

        if ( $vid ) {
            $v = self::vehicle( $vid );
            if ( ! $v ) { echo '<p>Vehículo no encontrado.</p>'; CMH_Admin::page_footer(); return; }
            self::render_grid( $v, $from, $to );
        } else {
            list( $sum, $days ) = self::summary( $from, $to );
            echo self::summary_html( $sum, $days, $from, $to, true );
        }
        CMH_Admin::page_footer();
    }

    /** Tabla resumen por vehículo (también va en el correo mensual). */
    public static function summary_html( $sum, $days, $from, $to, $links = false ) {
        $th = 'style="text-align:left;padding:7px 9px;border-bottom:2px solid #dcdcde;font-size:12px;color:#646970;text-transform:uppercase"';
        $td = 'style="padding:7px 9px;border-bottom:1px solid #f0f0f1;vertical-align:top"';
        $h  = '<table class="widefat cmh" style="border-collapse:collapse;width:100%"><thead><tr>'
            . '<th ' . $th . '>Vehículo</th><th ' . $th . '>Días con inspección</th><th ' . $th . '>Inspecciones</th><th ' . $th . '>«No cumple»</th><th ' . $th . '>Kilometraje</th><th ' . $th . '>Conductores</th></tr></thead><tbody>';
        if ( ! $sum ) $h .= '<tr><td ' . $td . ' colspan="6">No hay vehículos registrados.</td></tr>';
        foreach ( $sum as $s ) {
            $v   = $s['v'];
            $pct = $days ? round( count( $s['days'] ) * 100 / $days ) : 0;
            arsort( $s['nc_items'] );
            $top = [];
            foreach ( array_slice( $s['nc_items'], 0, 4, true ) as $l => $n ) $top[] = $l . ' (' . $n . ')';
            $name = esc_html( $v->plate ) . ' <span style="color:#646970;font-size:12px">' . esc_html( self::TYPES[ $v->vtype ] ?? '' ) . '</span>';
            if ( $links ) $name = '<a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-reports', [ 'vehicle_id' => (int) $v->id, 'from' => $from, 'to' => $to ] ) ) . '"><strong>' . esc_html( $v->plate ) . '</strong></a> <span style="color:#646970;font-size:12px">' . esc_html( self::TYPES[ $v->vtype ] ?? '' ) . '</span>';
            $h .= '<tr><td ' . $td . '>' . $name . '</td>'
                . '<td ' . $td . '>' . count( $s['days'] ) . ' de ' . $days . ' (' . $pct . '%)</td>'
                . '<td ' . $td . '>' . $s['n'] . '</td>'
                . '<td ' . $td . '>' . ( $s['nc'] ? '<strong style="color:#8a1f11">' . $s['nc'] . '</strong><br><span style="font-size:12px;color:#8a1f11">' . esc_html( implode( ', ', $top ) ) . '</span>' : '0' ) . '</td>'
                . '<td ' . $td . '>' . ( $s['km_min'] !== null ? esc_html( number_format( $s['km_min'], 0, ',', '.' ) . ' → ' . number_format( $s['km_max'], 0, ',', '.' ) ) . '<br><span style="font-size:12px;color:#646970">' . esc_html( number_format( $s['km_max'] - $s['km_min'], 0, ',', '.' ) ) . ' km</span>' : '—' ) . '</td>'
                . '<td ' . $td . '>' . esc_html( implode( ', ', array_keys( $s['drivers'] ) ) ?: '—' ) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    }

    /** Cuadrícula estilo Excel: ítems en filas, días en columnas. */
    private static function render_grid( $v, $from, $to ) {
        $days = (int) floor( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
        if ( $days > self::MAX_GRID_DAYS ) {
            echo '<div class="notice notice-warning inline"><p>La cuadrícula día por día admite hasta ' . self::MAX_GRID_DAYS . ' días. Elige un rango más corto o descarga el CSV.</p></div>';
            return;
        }
        $rows = array_reverse( self::inspections( $from, $to, $v->id ) );
        $by = [];
        foreach ( $rows as $r ) $by[ $r->inspect_date ] = $r;   // si hay dos el mismo día, queda la última
        $dates = [];
        for ( $i = 0; $i < $days; $i++ ) $dates[] = gmdate( 'Y-m-d', strtotime( $from . ' +' . $i . ' days' ) );
        $dn = [ 1 => 'L', 'M', 'X', 'J', 'V', 'S', 'D' ];

        echo '<div class="cmh-panel"><h2>' . esc_html( $v->plate . ' · ' . ( self::TYPES[ $v->vtype ] ?? '' ) . ' ' . trim( $v->brand . ' ' . $v->model ) ) . '</h2>'
            . '<p class="cmh-muted">' . count( $by ) . ' de ' . $days . ' días con inspección · SOAT ' . self::due_badge( $v->soat_due ) . ' · RTMyG ' . self::due_badge( $v->rtm_due ) . '</p>'
            . '<div class="cmh-table-scroll"><table class="cmh-preop-grid"><thead><tr><th class="it">Ítem</th>';
        foreach ( $dates as $d ) echo '<th title="' . esc_attr( self::fmt_date( $d ) ) . '">' . $dn[ (int) gmdate( 'N', strtotime( $d ) ) ] . '<br>' . (int) gmdate( 'j', strtotime( $d ) ) . '</th>';
        echo '</tr></thead><tbody>';
        echo '<tr class="km"><td class="it">Kilometraje</td>';
        foreach ( $dates as $d ) echo '<td>' . ( isset( $by[ $d ] ) && $by[ $d ]->km !== null ? esc_html( number_format( (int) $by[ $d ]->km, 0, ',', '.' ) ) : '' ) . '</td>';
        echo '</tr><tr class="km"><td class="it">Conductor</td>';
        foreach ( $dates as $d ) echo '<td title="' . esc_attr( $by[ $d ]->driver_name ?? '' ) . '">' . ( isset( $by[ $d ] ) ? esc_html( self::initials( $by[ $d ]->driver_name ) ) : '' ) . '</td>';
        echo '</tr>';
        foreach ( self::checklist( $v->vtype ) as $group => $list ) {
            echo '<tr class="grp"><td colspan="' . ( $days + 1 ) . '">' . esc_html( $group ) . '</td></tr>';
            foreach ( $list as $k => $label ) {
                echo '<tr><td class="it">' . esc_html( $label ) . '</td>';
                foreach ( $dates as $d ) {
                    $val = isset( $by[ $d ] ) ? ( $by[ $d ]->items_arr[ $k ] ?? '' ) : '';
                    echo '<td class="v-' . strtolower( $val ) . '">' . ( $val === 'NA' ? 'N/A' : esc_html( $val ) ) . '</td>';
                }
                echo '</tr>';
            }
        }
        echo '</tbody></table></div>';

        $obs = array_filter( $by, function ( $r ) { return $r->observations || $r->corrective || $r->nc_count; } );
        echo '<h3>Observaciones y acciones de corrección</h3>';
        if ( ! $obs ) {
            echo '<p class="cmh-muted">Sin observaciones en el rango.</p>';
        } else {
            echo '<table class="widefat cmh"><thead><tr><th>Día</th><th>Conductor</th><th>No cumple</th><th>Fallas</th><th>Corrección</th></tr></thead><tbody>';
            foreach ( $obs as $d => $r ) {
                echo '<tr><td>' . esc_html( date_i18n( 'D d/m', strtotime( $d ) ) ) . '</td><td>' . esc_html( $r->driver_name ) . '</td>'
                    . '<td style="color:#8a1f11">' . esc_html( implode( ', ', self::nc_labels( $r ) ) ) . '</td>'
                    . '<td>' . nl2br( esc_html( $r->observations ) ) . '</td><td>' . nl2br( esc_html( $r->corrective ) ) . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p class="cmh-muted" style="font-size:12px">C = cumple · NC = no cumple · N/A = no aplica. Iniciales del conductor; pasa el cursor para ver el nombre.</p></div>';
    }

    private static function initials( $name ) {
        $parts = preg_split( '/\s+/', trim( (string) $name ) );
        $out = '';
        foreach ( array_slice( $parts, 0, 3 ) as $p ) $out .= mb_strtoupper( mb_substr( $p, 0, 1 ) );
        return $out;
    }

    /** CSV de un rango: una fila por inspección, un ítem por columna. */
    public static function handle_csv() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        list( $from, $to ) = self::range_from_request();
        $vid  = intval( $_GET['vehicle_id'] ?? 0 );
        $csv  = self::csv_string( $from, $to, $vid );
        $name = 'preoperacionales-' . $from . '-a-' . $to . '.csv';
        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . $name . '"' );
        echo $csv; // phpcs:ignore
        exit;
    }

    public static function csv_string( $from, $to, $vid = 0 ) {
        $rows = array_reverse( self::inspections( $from, $to, $vid ) );
        $types = [];
        foreach ( $rows as $r ) $types[ $r->vtype ] = true;
        if ( ! $types ) $types = [ 'moto' => true ];
        $cols = [];
        foreach ( array_keys( self::TYPES ) as $type ) {
            if ( empty( $types[ $type ] ) ) continue;
            foreach ( self::items_flat( $type ) as $k => $l ) $cols[ $type . ':' . $k ] = ( count( $types ) > 1 ? ( $type === 'moto' ? 'Moto · ' : 'Camioneta · ' ) : '' ) . $l;
        }
        $fh = fopen( 'php://temp', 'w+' );
        fwrite( $fh, "\xEF\xBB\xBF" );   // BOM: Excel abre las tildes bien
        fputcsv( $fh, array_merge( [ 'Fecha', 'Placa', 'Tipo', 'Conductor', 'Cédula', 'Km', 'No cumple' ], array_values( $cols ), [ 'Observaciones', 'Corrección', 'Verificada' ] ), ';' );
        foreach ( $rows as $r ) {
            $line = [ $r->inspect_date, $r->plate, self::TYPES[ $r->vtype ] ?? $r->vtype, $r->driver_name, $r->driver_arr['doc'] ?? '', $r->km, $r->nc_count ];
            foreach ( array_keys( $cols ) as $ck ) {
                list( $type, $k ) = explode( ':', $ck, 2 );
                $line[] = $type === $r->vtype ? ( $r->items_arr[ $k ] ?? '' ) : '';
            }
            $line[] = $r->observations; $line[] = $r->corrective; $line[] = $r->verified_at ? 'Sí' : '';
            fputcsv( $fh, $line, ';' );
        }
        rewind( $fh );
        $out = stream_get_contents( $fh );
        fclose( $fh );
        return $out;
    }

    // =========================================================================
    // Vehículos
    // =========================================================================

    public static function page_vehicles() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        $edit = intval( $_GET['edit'] ?? 0 );
        $v    = $edit ? self::vehicle( $edit ) : null;
        global $wpdb; $t = self::tables();
        $counts = $wpdb->get_results( "SELECT vehicle_id, COUNT(*) n FROM {$t['inspections']} GROUP BY vehicle_id", OBJECT_K );

        CMH_Admin::page_header( 'Vehículos', [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ], [ 'label' => 'Vehículos' ],
        ] );

        echo '<div class="cmh-layout"><div class="cmh-panel"><h2>' . ( $v ? 'Editar ' . esc_html( $v->plate ) : 'Agregar vehículo' ) . '</h2>'
            . '<form method="post" class="cmh-guard" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
            . '<input type="hidden" name="action" value="cmh_preop_vehicle_save"><input type="hidden" name="id" value="' . intval( $v->id ?? 0 ) . '">'
            . wp_nonce_field( 'cmh_preop', '_wpnonce', true, false ) . '<div class="cmh-preop-row">'
            . '<label>Tipo *<select name="vtype" required>';
        foreach ( self::TYPES as $k => $l ) echo '<option value="' . esc_attr( $k ) . '" ' . selected( $v->vtype ?? 'moto', $k, false ) . '>' . esc_html( $l ) . '</option>';
        echo '</select></label>';
        $fields = [
            'plate' => 'Placa *', 'brand' => 'Marca', 'model' => 'Modelo', 'color' => 'Color', 'service' => 'Servicio (particular / público)',
            'property_card' => 'Tarjeta de propiedad', 'displacement' => 'Cilindraje', 'city' => 'Ciudad', 'branch' => 'Sede',
        ];
        foreach ( $fields as $k => $l ) {
            echo '<label>' . esc_html( $l ) . '<input type="text" name="' . $k . '" value="' . esc_attr( $v->$k ?? '' ) . '"' . ( $k === 'plate' ? ' required maxlength="20" style="text-transform:uppercase"' : '' ) . '></label>';
        }
        echo '<label>SOAT vence<input type="date" name="soat_due" value="' . esc_attr( $v->soat_due ?? '' ) . '"></label>'
            . '<label>Revisión técnico-mecánica vence<input type="date" name="rtm_due" value="' . esc_attr( $v->rtm_due ?? '' ) . '"></label>'
            . '</div><label class="cmh-preop-block">Notas<textarea name="notes" rows="2">' . esc_textarea( $v->notes ?? '' ) . '</textarea></label>'
            . '<label><input type="checkbox" name="active" value="1" ' . checked( $v ? (int) $v->active : 1, 1, false ) . '> Activo (aparece para inspeccionar)</label>'
            . '<p><button class="button button-primary">' . ( $v ? 'Guardar cambios' : 'Agregar vehículo' ) . '</button>'
            . ( $v ? ' <a class="button" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-vehicles' ) ) . '">Cancelar</a>' : '' ) . '</p></form></div>';

        echo '<div class="cmh-panel"><h2>Vehículos registrados</h2>';
        $all = self::vehicles();
        if ( ! $all ) {
            echo '<p class="cmh-muted">Aún no hay vehículos.</p>';
        } else {
            echo '<div class="cmh-table-scroll"><table class="widefat cmh"><thead><tr><th>Placa</th><th>Tipo</th><th>SOAT</th><th>RTMyG</th><th>Inspecciones</th><th></th></tr></thead><tbody>';
            foreach ( $all as $x ) {
                $n = (int) ( $counts[ $x->id ]->n ?? 0 );
                echo '<tr' . ( $x->active ? '' : ' style="opacity:.6"' ) . '><td><strong>' . esc_html( $x->plate ) . '</strong><br><span class="cmh-muted" style="font-size:12px">' . esc_html( trim( $x->brand . ' ' . $x->model ) ) . ( $x->active ? '' : ' · inactivo' ) . '</span></td>'
                    . '<td>' . esc_html( self::TYPES[ $x->vtype ] ?? $x->vtype ) . '</td>'
                    . '<td>' . self::due_badge( $x->soat_due ) . '</td><td>' . self::due_badge( $x->rtm_due ) . '</td><td>' . $n . '</td>'
                    . '<td style="white-space:nowrap"><a class="button button-small" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-vehicles', [ 'edit' => (int) $x->id ] ) ) . '">Editar</a> '
                    . self::post_button( 'vehicle_delete', [ 'id' => (int) $x->id ], $n ? 'Retirar' : 'Eliminar', false,
                        $n ? '¿Retirar ' . $x->plate . '? Deja de aparecer para inspeccionar; sus ' . $n . ' inspecciones se conservan.' : '¿Eliminar ' . $x->plate . '?' )
                    . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div>';
        CMH_Admin::page_footer();
    }

    public static function handle_vehicle_save() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        global $wpdb; $t = self::tables();
        $id = intval( $_POST['id'] ?? 0 );
        $txt = function ( $k, $len = 120 ) { return mb_substr( sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ), 0, $len ); };
        $data = [
            'vtype'         => isset( self::TYPES[ $_POST['vtype'] ?? '' ] ) ? sanitize_key( $_POST['vtype'] ) : 'moto',
            'plate'         => strtoupper( preg_replace( '/\s+/', '', $txt( 'plate', 20 ) ) ),
            'brand'         => $txt( 'brand', 80 ), 'model' => $txt( 'model', 80 ), 'color' => $txt( 'color', 60 ),
            'service'       => $txt( 'service', 60 ), 'property_card' => $txt( 'property_card', 60 ), 'displacement' => $txt( 'displacement', 20 ),
            'city'          => $txt( 'city' ), 'branch' => $txt( 'branch' ),
            'soat_due'      => self::valid_date( $_POST['soat_due'] ?? '' ) ?: null,
            'rtm_due'       => self::valid_date( $_POST['rtm_due'] ?? '' ) ?: null,
            'active'        => empty( $_POST['active'] ) ? 0 : 1,
            'notes'         => sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) ),
        ];
        if ( $data['plate'] === '' ) self::back( 'cmh-preop-vehicles', [], '', 'La placa es obligatoria.' );
        $dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['vehicles']} WHERE plate=%s AND id<>%d", $data['plate'], $id ) );
        if ( $dup ) self::back( 'cmh-preop-vehicles', [ 'edit' => $id ?: null ], '', 'Ya existe un vehículo con la placa ' . $data['plate'] . '.' );
        if ( $id ) {
            $wpdb->update( $t['vehicles'], $data, [ 'id' => $id ] );
            self::back( 'cmh-preop-vehicles', [], 'Vehículo ' . $data['plate'] . ' actualizado.' );
        }
        $data['created_at'] = current_time( 'mysql' );
        $wpdb->insert( $t['vehicles'], $data );
        self::back( 'cmh-preop-vehicles', [], 'Vehículo ' . $data['plate'] . ' agregado.' );
    }

    /** Sin inspecciones se borra; con inspecciones solo se retira (inactivo). */
    public static function handle_vehicle_delete() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        global $wpdb; $t = self::tables();
        $id = intval( $_POST['id'] ?? 0 );
        $v  = self::vehicle( $id );
        if ( ! $v ) self::back( 'cmh-preop-vehicles' );
        $n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['inspections']} WHERE vehicle_id=%d", $id ) );
        if ( $n ) {
            $wpdb->update( $t['vehicles'], [ 'active' => 0 ], [ 'id' => $id ] );
            self::back( 'cmh-preop-vehicles', [], $v->plate . ' retirado. Sus ' . $n . ' inspecciones se conservan en los reportes.' );
        }
        $wpdb->delete( $t['vehicles'], [ 'id' => $id ] );
        self::back( 'cmh-preop-vehicles', [], $v->plate . ' eliminado.' );
    }

    // =========================================================================
    // Ajustes
    // =========================================================================

    public static function page_settings() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        $s = self::settings();
        CMH_Admin::page_header( 'Ajustes de preoperacionales', [
            [ 'label' => 'Preoperacionales', 'url' => CMH_Admin::admin_url( 'cmh-preop' ) ], [ 'label' => 'Ajustes' ],
        ] );
        $prev = gmdate( 'Y-m', strtotime( current_time( 'Y-m-01' ) . ' -1 day' ) );
        $preop_users = get_users( [ 'role' => 'cmh_preop', 'fields' => [ 'display_name' ] ] );

        echo '<div class="cmh-layout"><div class="cmh-panel"><h2>Correos</h2>'
            . '<form method="post" class="cmh-guard" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
            . '<input type="hidden" name="action" value="cmh_preop_settings_save">' . wp_nonce_field( 'cmh_preop', '_wpnonce', true, false )
            . '<label class="cmh-preop-block">Destinatarios (uno por línea)<textarea name="recipients" rows="4">' . esc_textarea( implode( "\n", (array) $s['recipients'] ) ) . '</textarea></label>'
            . '<p><label><input type="checkbox" name="monthly" value="1" ' . checked( $s['monthly'], 1, false ) . '> Enviar el reporte del mes anterior el día 1 de cada mes (con el CSV adjunto)</label></p>'
            . '<p><label><input type="checkbox" name="nc_alert" value="1" ' . checked( $s['nc_alert'], 1, false ) . '> Avisar por correo cuando una inspección trae ítems «No cumple»</label></p>'
            . '<p><label>Avisar vencimientos (SOAT, RTMyG, manejo defensivo) con <input type="number" min="1" max="120" name="expiry_days" value="' . intval( $s['expiry_days'] ) . '" style="width:70px"> días de anticipación</label></p>'
            . '<p class="cmh-muted" style="font-size:12px">Cada vencimiento se avisa una vez al entrar en ese plazo y otra cuando vence. No se envía nada por cada inspección que todo cumple.</p>'
            . '<p><button class="button button-primary">Guardar ajustes</button></p></form></div>';

        echo '<div class="cmh-panel"><h2>Reporte mensual</h2>'
            . '<p>Último enviado: <strong>' . esc_html( get_option( 'cmh_preop_last_monthly' ) ?: '—' ) . '</strong>. Próximo envío automático: día 1, con el mes que termina.</p>'
            . '<p><a class="button" href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-reports', [ 'preset' => 'lastmonth' ] ) ) . '">Ver el reporte del mes pasado</a></p>'
            . '<p>' . self::post_button( 'send_monthly', [ 'month' => $prev ], 'Enviar ahora el reporte de ' . $prev, false,
                '¿Enviar el reporte de ' . $prev . ' a ' . implode( ', ', self::recipients() ) . '?' ) . '</p>'
            . '<h2>Acceso</h2><p>Diligencian inspecciones los usuarios con el rol adicional <strong>Preoperacional (CM)</strong> (se marca en el perfil de cada usuario, junto a su rol). '
            . 'Coordinadores, editores y administradores ven todo y administran vehículos y ajustes.</p>'
            . '<p>Con el rol hoy: ' . ( $preop_users ? esc_html( implode( ', ', wp_list_pluck( $preop_users, 'display_name' ) ) ) : '<em>nadie todavía</em>' ) . '</p></div></div>';
        CMH_Admin::page_footer();
    }

    public static function handle_settings_save() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        $mails = preg_split( '/[\s,;]+/', (string) wp_unslash( $_POST['recipients'] ?? '' ) );
        $mails = array_values( array_unique( array_filter( array_map( 'sanitize_email', $mails ), 'is_email' ) ) );
        update_option( self::OPT, [
            'recipients'  => $mails,
            'monthly'     => empty( $_POST['monthly'] ) ? 0 : 1,
            'nc_alert'    => empty( $_POST['nc_alert'] ) ? 0 : 1,
            'expiry_days' => max( 1, min( 120, intval( $_POST['expiry_days'] ?? 30 ) ) ),
        ], false );
        self::back( 'cmh-preop-settings', [], 'Ajustes guardados.' . ( $mails ? '' : ' Ojo: no hay destinatarios, no saldrá ningún correo.' ) );
    }

    public static function handle_send_monthly() {
        if ( ! self::can_manage() ) wp_die( 'Sin permisos.' );
        check_admin_referer( 'cmh_preop' );
        $m = sanitize_text_field( wp_unslash( $_POST['month'] ?? '' ) );
        if ( ! preg_match( '/^\d{4}-\d{2}$/', $m ) ) wp_die( 'Mes inválido.' );
        $ok = self::send_monthly( $m );
        self::back( 'cmh-preop-settings', [], $ok ? 'Reporte de ' . $m . ' enviado.' : '', $ok ? '' : 'No se pudo enviar (¿hay destinatarios?).' );
    }

    // =========================================================================
    // Correos y cron
    // =========================================================================

    private static function mail( $subject, $html, $attachments = [] ) {
        $to = self::recipients();
        if ( ! $to ) return false;
        $body = '<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:14px;color:#1d2327;max-width:820px">' . $html
              . '<p style="margin:22px 0 0;font-size:12px;color:#646970">Enviado automáticamente por CM Machine History · Preoperacionales · '
              . '<a href="' . esc_url( home_url() ) . '">' . esc_html( get_bloginfo( 'name' ) ) . '</a></p></div>';
        return (bool) wp_mail( $to, $subject, $body, [ 'Content-Type: text/html; charset=UTF-8' ], $attachments );
    }

    public static function send_nc_alert( $id ) {
        if ( ! self::settings()['nc_alert'] ) return false;
        $r = self::inspection( $id );
        if ( ! $r ) return false;
        $li = '';
        foreach ( self::nc_labels( $r ) as $l ) $li .= '<li>' . esc_html( $l ) . '</li>';
        $html = '<h2 style="margin:0 0 6px;font-size:18px">«No cumple» en ' . esc_html( $r->plate ) . '</h2>'
            . '<p style="color:#646970;margin:0 0 14px">' . esc_html( self::fmt_date( $r->inspect_date ) . ' · ' . $r->driver_name . ( $r->km !== null ? ' · ' . number_format( (int) $r->km, 0, ',', '.' ) . ' km' : '' ) ) . '</p>'
            . '<ul style="color:#8a1f11">' . $li . '</ul>'
            . ( $r->observations ? '<p><strong>Fallas:</strong> ' . nl2br( esc_html( $r->observations ) ) . '</p>' : '' )
            . ( $r->corrective ? '<p><strong>Corrección:</strong> ' . nl2br( esc_html( $r->corrective ) ) . '</p>' : '' )
            . '<p><a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-records', [ 'view' => (int) $r->id ] ) ) . '">Ver la inspección</a></p>';
        return self::mail( 'Preoperacional: ' . $r->plate . ' con ' . (int) $r->nc_count . ' ítem(s) «No cumple»', $html );
    }

    /** Reporte de un mes (YYYY-MM) con el CSV adjunto. */
    public static function send_monthly( $ym ) {
        $from = $ym . '-01';
        $to   = gmdate( 'Y-m-t', strtotime( $from ) );
        list( $sum, $days, $rows ) = self::summary( $from, $to );
        $nc = array_filter( $rows, function ( $r ) { return $r->nc_count > 0; } );

        $months = [ 1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre' ];
        $title  = $months[ (int) substr( $ym, 5, 2 ) ] . ' de ' . substr( $ym, 0, 4 );

        $html = '<h2 style="margin:0 0 6px;font-size:18px">Reporte preoperacional · ' . esc_html( $title ) . '</h2>'
            . '<p style="color:#646970;margin:0 0 16px">' . count( $rows ) . ' inspecciones · ' . count( $nc ) . ' con ítems «No cumple».</p>'
            . self::summary_html( $sum, $days, $from, $to );
        if ( $nc ) {
            $html .= '<h3 style="margin:22px 0 8px">Fallas reportadas</h3><table style="border-collapse:collapse;width:100%">';
            foreach ( array_reverse( $nc ) as $r ) {
                $html .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #f0f0f1;white-space:nowrap">' . esc_html( self::fmt_date( $r->inspect_date ) ) . '</td>'
                    . '<td style="padding:6px 8px;border-bottom:1px solid #f0f0f1"><strong>' . esc_html( $r->plate ) . '</strong> · ' . esc_html( $r->driver_name ) . '</td>'
                    . '<td style="padding:6px 8px;border-bottom:1px solid #f0f0f1;color:#8a1f11">' . esc_html( implode( ', ', self::nc_labels( $r ) ) ) . '</td>'
                    . '<td style="padding:6px 8px;border-bottom:1px solid #f0f0f1">' . esc_html( trim( $r->observations . ( $r->corrective ? ' → ' . $r->corrective : '' ) ) ) . '</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '<p style="margin-top:18px"><a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop-reports', [ 'from' => $from, 'to' => $to ] ) ) . '">Ver el reporte completo en el sitio</a> (allí se imprime o se guarda en PDF, por vehículo y día por día). El detalle de cada inspección va en el CSV adjunto.</p>';

        $file = '';
        $dir  = wp_upload_dir();
        if ( empty( $dir['error'] ) ) {
            $file = trailingslashit( $dir['basedir'] ) . 'preoperacionales-' . $ym . '-' . wp_generate_password( 8, false ) . '.csv';
            file_put_contents( $file, self::csv_string( $from, $to ) );
        }
        $ok = self::mail( 'Reporte preoperacional · ' . $title, $html, $file ? [ $file ] : [] );
        if ( $file && file_exists( $file ) ) wp_delete_file( $file );
        return $ok;
    }

    /** Vencimientos que entraron en una etapa nueva (por vencer / vencido). */
    public static function check_expiries() {
        $lim      = (int) self::settings()['expiry_days'];
        $notified = get_option( 'cmh_preop_notified', [] );
        $notified = is_array( $notified ) ? $notified : [];
        $fresh    = [];
        $keep     = [];
        foreach ( self::expiring_items( $lim ) as $e ) {
            $stage = $e['days'] < 0 ? 'expired' : 'soon';
            $keep[ $e['key'] ] = $stage;
            if ( ( $notified[ $e['key'] ] ?? '' ) !== $stage ) $fresh[] = $e;
        }
        if ( $fresh ) {
            $html = '<h2 style="margin:0 0 10px;font-size:18px">Documentos por vencer o vencidos</h2><table style="border-collapse:collapse">';
            foreach ( $fresh as $e ) {
                $when = $e['days'] < 0 ? 'venció hace ' . abs( $e['days'] ) . ' día(s)' : ( $e['days'] === 0 ? 'vence hoy' : 'vence en ' . $e['days'] . ' día(s)' );
                $html .= '<tr><td style="padding:6px 10px;border-bottom:1px solid #f0f0f1">' . esc_html( $e['what'] ) . '</td>'
                    . '<td style="padding:6px 10px;border-bottom:1px solid #f0f0f1"><strong>' . esc_html( $e['who'] ) . '</strong></td>'
                    . '<td style="padding:6px 10px;border-bottom:1px solid #f0f0f1">' . esc_html( self::fmt_date( $e['date'] ) ) . '</td>'
                    . '<td style="padding:6px 10px;border-bottom:1px solid #f0f0f1;color:' . ( $e['days'] < 0 ? '#8a1f11' : '#7a4f00' ) . '">' . esc_html( $when ) . '</td></tr>';
            }
            $html .= '</table><p><a href="' . esc_url( CMH_Admin::admin_url( 'cmh-preop' ) ) . '">Abrir preoperacionales</a></p>';
            if ( ! self::mail( 'Preoperacionales: ' . count( $fresh ) . ' documento(s) por vencer o vencidos', $html ) ) return 0;
        }
        update_option( 'cmh_preop_notified', $keep, false );
        return count( $fresh );
    }

    public static function run_daily() {
        self::check_expiries();
        $s    = self::settings();
        $prev = gmdate( 'Y-m', strtotime( current_time( 'Y-m-01' ) . ' -1 day' ) );
        $last = (string) get_option( 'cmh_preop_last_monthly' );
        if ( $s['monthly'] && $last < $prev ) {
            if ( self::send_monthly( $prev ) ) update_option( 'cmh_preop_last_monthly', $prev, false );
        } elseif ( $last < $prev ) {
            update_option( 'cmh_preop_last_monthly', $prev, false );
        }
    }
}
