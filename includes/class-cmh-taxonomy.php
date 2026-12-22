<?php
/**
 * CMH_Taxonomy — v2.3 Fuente única de las dos listas que antes estaban cableadas:
 * los tipos de mantenimiento y los estados de pago.
 *
 * Hasta la v2.2 ambas vivían repetidas en media docena de sitios (etiquetas,
 * colores, badges, filtros del timeline, la regla de disponibilidad, el CSV…).
 * Agregar un tipo obligaba a tocar todos. Ahora salen de aquí y se configuran
 * desde «Máquinas → Ajustes».
 *
 * TIPOS DE MANTENIMIENTO. Cada uno decide si **descuenta disponibilidad**, que
 * es la única propiedad con consecuencias sobre los indicadores: lo que descuenta
 * se comporta como una avería en el cálculo. Los cuatro de siempre se pueden
 * renombrar y reconfigurar (decisión del usuario), pero su clave interna no
 * cambia nunca: es la que está escrita en las intervenciones ya registradas.
 *
 * ESTADOS DE PAGO. Son etapas del proceso de cobro —pendiente de cotización, de
 * orden de compra, de formato…—, no formas de pago. El dinero se sigue calculando
 * igual que siempre, costo menos abonado; el estado solo cuenta en qué punto del
 * proceso está. Cuatro comportamientos:
 *   · pendiente  → el saldo sigue contando en «Por cobrar» (el de casi todos).
 *   · pagado     → al guardar, lo abonado se iguala al costo.
 *   · anulado    → el saldo deja de contar en «Por cobrar», sin tocar lo abonado.
 *   · en trámite → cotizado, todavía sin aprobar. Sale de «Por cobrar» y suma en
 *                  su propio indicador: una cotización no es una deuda, pero
 *                  tampoco es algo anulado, y esconderla dejaría plata sin ver.
 *   · no contab. → no entra en NINGÚN indicador de dinero, ni siquiera en el
 *                  costo total. Para lo que no es plata: garantías, cortesías,
 *                  trabajo interno. La intervención se registra igual y su
 *                  historial técnico —horas, parada, disponibilidad— no cambia.
 *
 * Las claves internas nunca se renumeran ni se reutilizan: si se borra un estado
 * que ya está en uso, las intervenciones que lo tenían lo conservan y se muestran
 * con la clave cruda, en vez de quedar mudas.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CMH_Taxonomy {

    const OPTION_MTYPES  = 'cmh_mtypes';
    const OPTION_PSTATES = 'cmh_pstates';
    const OPTION_SYSTEMS = 'cmh_systems';
    const OPTION_MLEVELS = 'cmh_mlevels';   // v2.9 — 250H, 500H… («MTTO PREVENTIVO 250H»)

    /** Lo que antecede a cada tipo de mantenimiento preventivo al mostrarlo. */
    const MLEVEL_PREFIX = 'MTTO PREVENTIVO';

    /** Paleta compartida por ambas listas, para no inventar colores sueltos. */
    const COLORS = [
        'ok'     => [ 'label' => 'Verde',    'bg' => '#e6f4ea', 'fg' => '#1a6630' ],
        'warn'   => [ 'label' => 'Ámbar',    'bg' => '#fff3cd', 'fg' => '#7a4f00' ],
        'danger' => [ 'label' => 'Rojo',     'bg' => '#fce8e8', 'fg' => '#d63638' ],
        'blue'   => [ 'label' => 'Azul',     'bg' => '#e7f0fb', 'fg' => '#1c4d80' ],
        'gray'   => [ 'label' => 'Gris',     'bg' => '#f0f0f1', 'fg' => '#3c434a' ],
    ];

    /** Comportamientos posibles de un estado de pago frente al dinero. */
    const MONEY_MODES = [
        'pending' => 'Sigue por cobrar',
        'paid'    => 'Cobrado (iguala lo abonado al costo)',
        'quote'   => 'En trámite (cotizado, todavía no se cobra)',
        'void'    => 'Anulado (deja de contar en Por cobrar)',
        'ignore'  => 'No contabilizar (no entra en ningún indicador de dinero)',
    ];

    // =========================================================================
    // Tipos de mantenimiento
    // =========================================================================

    /** Los cuatro de siempre. Es la siembra y también el respaldo. */
    public static function mtype_seed() {
        return [
            'preventivo' => [ 'label' => 'Preventivo', 'affects' => 0, 'color' => 'ok'     ],
            'correctivo' => [ 'label' => 'Avería (sin parada)', 'affects' => 0, 'color' => 'warn'   ],
            'averia'     => [ 'label' => 'Avería',     'affects' => 1, 'color' => 'danger' ],
            'evaluacion' => [ 'label' => 'Evaluación', 'affects' => 0, 'color' => 'gray'   ],
        ];
    }

    public static function mtypes() {
        return self::read_list( 'mtypes' );
    }

    /** [ slug => etiqueta ], que es lo que consumen los desplegables. */
    public static function mtype_labels() {
        $out = [];
        foreach ( self::mtypes() as $slug => $cfg ) $out[ $slug ] = $cfg['label'];
        return $out;
    }

    public static function mtype_label( $slug ) {
        $slug = strtolower( (string) $slug );
        $all  = self::mtypes();
        // Un tipo borrado que aún vive en intervenciones viejas se muestra crudo
        // en vez de desaparecer del informe.
        return $all[ $slug ]['label'] ?? ( $slug !== '' ? ucfirst( $slug ) : '—' );
    }

    /** ¿Este tipo descuenta disponibilidad? */
    public static function mtype_affects( $slug ) {
        $all  = self::mtypes();
        $slug = strtolower( (string) $slug );
        return ! empty( $all[ $slug ]['affects'] );
    }

    /** Claves de los tipos que descuentan disponibilidad. */
    public static function affecting_mtypes() {
        $out = [];
        foreach ( self::mtypes() as $slug => $cfg ) if ( ! empty( $cfg['affects'] ) ) $out[] = $slug;
        return $out;
    }

    /**
     * v2.9 — Si la intervención trae tipo de mantenimiento preventivo (250H…),
     * el badge dice «MTTO PREVENTIVO 250H» en vez del genérico «Preventivo».
     */
    public static function mtype_badge( $slug, $level = '' ) {
        $color = self::mtypes()[ strtolower( (string) $slug ) ]['color'] ?? 'gray';
        $base  = self::badge( self::mtype_label( $slug ), $color );
        if ( (string) $level === '' ) return $base;
        if ( strtolower( (string) $slug ) === 'preventivo' ) return self::badge( self::mlevel_label( $level ), $color );
        // Otro tipo con nivel (una avería que el formato marcó como tal): se ven
        // los dos, para no hacer pasar una avería por preventivo.
        return $base . ' ' . self::badge( self::mlevel_label( $level ), 'gray' );
    }

    // =========================================================================
    // Estados de pago
    // =========================================================================

    public static function pstate_seed() {
        return [
            'pendiente' => [ 'label' => 'Pendiente', 'money' => 'pending', 'color' => 'danger' ],
            'parcial'   => [ 'label' => 'Parcial',   'money' => 'pending', 'color' => 'warn'   ],
            'pagado'    => [ 'label' => 'Pagado',    'money' => 'paid',    'color' => 'ok'     ],
        ];
    }

    public static function pstates() {
        return self::read_list( 'pstates' );
    }

    public static function pstate_labels() {
        $out = [];
        foreach ( self::pstates() as $slug => $cfg ) $out[ $slug ] = $cfg['label'];
        return $out;
    }

    public static function pstate_label( $slug ) {
        $slug = strtolower( (string) $slug );
        $all  = self::pstates();
        return $all[ $slug ]['label'] ?? ( $slug !== '' ? ucfirst( $slug ) : '—' );
    }

    /** Comportamiento frente al dinero: 'pending' | 'paid' | 'void'. */
    public static function pstate_money( $slug ) {
        $all = self::pstates();
        return $all[ strtolower( (string) $slug ) ]['money'] ?? 'pending';
    }

    /** Claves de los estados que se comportan de una manera dada frente al dinero. */
    public static function pstates_by_money( $mode ) {
        $out = [];
        foreach ( self::pstates() as $slug => $cfg ) if ( ( $cfg['money'] ?? 'pending' ) === $mode ) $out[] = $slug;
        return $out;
    }

    /** Claves de los estados anulados: su saldo no cuenta en «Por cobrar». */
    public static function void_pstates() { return self::pstates_by_money( 'void' ); }

    /** Claves de lo cotizado: tampoco cuenta en «Por cobrar», pero no está anulado. */
    public static function quote_pstates() { return self::pstates_by_money( 'quote' ); }

    /** Claves de lo que no se contabiliza en absoluto: ni siquiera como costo. */
    public static function ignore_pstates() { return self::pstates_by_money( 'ignore' ); }

    /**
     * Todo lo que NO es un cobro en firme: lo anulado, lo que sigue en trámite y
     * lo que no se contabiliza. Es la lista que «Por cobrar» deja fuera.
     */
    public static function unbilled_pstates() {
        return array_merge( self::void_pstates(), self::quote_pstates(), self::ignore_pstates() );
    }

    /** Lista de claves lista para un IN (…) de SQL. */
    private static function states_in_list( $states ) {
        return implode( ',', array_map( function ( $s ) {
            return "'" . esc_sql( $s ) . "'";
        }, $states ) );
    }

    /**
     * Fragmento SQL que excluye unos estados de una suma de saldo.
     * Devuelve '' si la lista está vacía, para no ensuciar la consulta.
     */
    private static function not_in_states_sql( $states, $alias ) {
        if ( ! $states ) return '';
        return " AND ( {$alias}payment_status IS NULL OR {$alias}payment_status NOT IN ("
            . self::states_in_list( $states ) . ') )';
    }

    /**
     * Excluye solo los estados anulados.
     *
     * @param string $alias Prefijo de la tabla de intervenciones ('i.' o '').
     */
    public static function not_void_sql( $alias = '' ) {
        return self::not_in_states_sql( self::void_pstates(), $alias );
    }

    /** Excluye todo lo que no es un cobro en firme: anulado y en trámite. */
    public static function not_billable_sql( $alias = '' ) {
        return self::not_in_states_sql( self::unbilled_pstates(), $alias );
    }

    /**
     * Suma del saldo por cobrar, dejando fuera lo anulado y lo que sigue en
     * trámite. Un único sitio para que el KPI de la ficha, el dashboard y los
     * reportes no puedan divergir.
     *
     * @param string $alias Prefijo de la tabla de intervenciones ('i.' o '').
     */
    public static function balance_sum_sql( $alias = '' ) {
        $a = $alias;
        return "COALESCE(SUM(CASE WHEN {$a}cost>{$a}paid_amount" . self::not_billable_sql( $a )
            . " THEN {$a}cost-{$a}paid_amount ELSE 0 END),0)";
    }

    /**
     * Suma de una columna de dinero (costo, abonado…) dejando fuera lo que el
     * usuario marcó como «no contabilizar». Sin estados así devuelve la suma de
     * siempre, para no meter un CASE en cada consulta sin necesidad.
     *
     * @param string $column Columna a sumar: 'cost', 'paid_amount'.
     * @param string $alias  Prefijo de la tabla de intervenciones ('i.' o '').
     */
    public static function money_sum_sql( $column, $alias = '' ) {
        $a      = $alias;
        $ignore = self::ignore_pstates();
        if ( ! $ignore ) return "COALESCE(SUM({$a}{$column}),0)";

        return "COALESCE(SUM(CASE WHEN ( {$a}payment_status IS NULL OR {$a}payment_status NOT IN ("
            . self::states_in_list( $ignore ) . ") ) THEN {$a}{$column} ELSE 0 END),0)";
    }

    /**
     * Suma de lo cotizado que todavía no es un cobro: el indicador «En trámite».
     * Sin estados en trámite devuelve un 0 literal, para que la consulta siga
     * teniendo la misma forma y la columna exista siempre.
     */
    public static function quote_sum_sql( $alias = '' ) {
        $quotes = self::quote_pstates();
        if ( ! $quotes ) return '0';
        $a = $alias;
        return "COALESCE(SUM(CASE WHEN {$a}payment_status IN (" . self::states_in_list( $quotes ) . ")"
            . " AND {$a}cost>{$a}paid_amount THEN {$a}cost-{$a}paid_amount ELSE 0 END),0)";
    }
    public static function pstate_badge( $slug ) {
        return self::badge( self::pstate_label( $slug ), self::pstates()[ strtolower( (string) $slug ) ]['color'] ?? 'gray' );
    }

    // =========================================================================
    // Sistemas / fallas (v2.3.1)
    // =========================================================================

    /**
     * La taxonomía de fallas que estaba fija en el código. Alimenta la gráfica
     * «Averías por sistema» y la traducción de valores de cada formato.
     */
    public static function system_seed() {
        return [
            'frenos'        => [ 'label' => 'Frenos',           'color' => 'danger' ],
            'potencia'      => [ 'label' => 'Potencia',         'color' => 'warn'   ],
            'traccion'      => [ 'label' => 'Tracción',         'color' => 'warn'   ],
            'seguridad'     => [ 'label' => 'Seguridad',        'color' => 'danger' ],
            'encendido'     => [ 'label' => 'Encendido',        'color' => 'blue'   ],
            'refrigeracion' => [ 'label' => 'Refrigeración',    'color' => 'blue'   ],
            'mastil'        => [ 'label' => 'Mástil',           'color' => 'warn'   ],
            'direccion'     => [ 'label' => 'Dirección',        'color' => 'warn'   ],
            'combustible'   => [ 'label' => 'Combustible',      'color' => 'blue'   ],
            'hidraulico'    => [ 'label' => 'Sist. Hidráulico', 'color' => 'blue'   ],
            'electronico'   => [ 'label' => 'Electrónico',      'color' => 'blue'   ],
            'otro'          => [ 'label' => 'Otro',             'color' => 'gray'   ],
        ];
    }

    public static function systems() {
        return self::read_list( 'systems' );
    }

    public static function system_labels() {
        $out = [];
        foreach ( self::systems() as $slug => $cfg ) $out[ $slug ] = $cfg['label'];
        return $out;
    }

    public static function system_label( $slug ) {
        $slug = strtolower( (string) $slug );
        $all  = self::systems();
        return $all[ $slug ]['label'] ?? ( $slug !== '' ? ucfirst( str_replace( '_', ' ', $slug ) ) : '—' );
    }

    public static function system_badge( $slug ) {
        return self::badge( self::system_label( $slug ), self::systems()[ strtolower( (string) $slug ) ]['color'] ?? 'gray' );
    }

    // -------------------------------------------------------------------------
    // Varios sistemas a la vez (v2.6)
    //
    // Una avería puede tocar más de un sistema, y en el formulario eso suele ser
    // un checkbox. La columna guarda las claves separadas por coma; una celda con
    // un solo valor —todo lo registrado hasta ahora— se lee igual que siempre.
    // -------------------------------------------------------------------------

    /** Claves de una celda, venga con uno o con varios. */
    public static function systems_from_string( $value ) {
        $out = [];
        foreach ( explode( ',', (string) $value ) as $slug ) {
            $slug = self::clean_slug( $slug );
            if ( $slug !== '' && ! in_array( $slug, $out, true ) ) $out[] = $slug;
        }
        return $out;
    }

    /**
     * Arma la celda a partir de una lista de claves. La columna admite 190
     * caracteres, así que se corta por entradas completas y nunca a mitad de una
     * clave: media clave no significa nada y ensuciaría los reportes.
     */
    public static function systems_to_string( $slugs ) {
        $str = '';
        foreach ( self::systems_from_string( implode( ',', (array) $slugs ) ) as $slug ) {
            $try = ( $str === '' ) ? $slug : $str . ',' . $slug;
            if ( strlen( $try ) > 190 ) break;
            $str = $try;
        }
        return $str;
    }

    /** Etiquetas legibles de una celda: «Frenos · Sist. Hidráulico». */
    public static function systems_label( $value ) {
        $labels = array_map( [ __CLASS__, 'system_label' ], self::systems_from_string( $value ) );
        return $labels ? implode( ' · ', $labels ) : '';
    }

    /** Un badge por sistema. */
    public static function systems_badges( $value ) {
        $out = '';
        foreach ( self::systems_from_string( $value ) as $slug ) $out .= self::system_badge( $slug ) . ' ';
        return trim( $out );
    }

    /**
     * Clave de un sistema, dándolo de alta si no existía.
     *
     * Hasta la v2.5 un valor que no estuviera escrito en la tabla de traducción
     * se descartaba en silencio, así que la gráfica de averías por sistema salía
     * incompleta sin que nada lo dijera. Ahora la lista se alimenta sola y el
     * usuario puede renombrar después lo que llegue, sin perder el registro.
     */
    public static function ensure_system( $label ) {
        $label = trim( (string) $label );
        $slug  = self::slugify( $label );
        if ( $slug === '' ) return '';

        $all = self::systems();
        if ( isset( $all[ $slug ] ) ) return $slug;

        $all[ $slug ] = [ 'label' => $label, 'color' => 'gray' ];
        update_option( self::OPTION_SYSTEMS, $all, true );
        return $slug;
    }

    // =========================================================================
    // Tipos de mantenimiento preventivo (v2.9)
    //
    // 250H, 500H, 1000H… Se escribe solo lo que va después del prefijo: en
    // pantalla, reportes y CSV siempre se lee «MTTO PREVENTIVO 250H». Funciona
    // igual que los sistemas: se mapea en cada formato y, si un formato no lo
    // trae, la intervención simplemente no lo muestra.
    // =========================================================================

    public static function mlevel_seed() {
        return [
            '250h'  => [ 'label' => '250H',  'color' => 'ok' ],
            '500h'  => [ 'label' => '500H',  'color' => 'ok' ],
            '1000h' => [ 'label' => '1000H', 'color' => 'ok' ],
            '2000h' => [ 'label' => '2000H', 'color' => 'ok' ],
        ];
    }

    public static function mlevels() {
        return self::read_list( 'mlevels' );
    }

    /** [ slug => «MTTO PREVENTIVO 250H» ], para los desplegables. */
    public static function mlevel_labels() {
        $out = [];
        foreach ( self::mlevels() as $slug => $cfg ) $out[ $slug ] = self::MLEVEL_PREFIX . ' ' . $cfg['label'];
        return $out;
    }

    /** «MTTO PREVENTIVO 250H». Vacío si no hay nivel. */
    public static function mlevel_label( $slug ) {
        $slug = strtolower( (string) $slug );
        if ( $slug === '' ) return '';
        $all  = self::mlevels();
        // Un nivel borrado que sigue en intervenciones viejas se muestra con su clave.
        $name = $all[ $slug ]['label'] ?? strtoupper( str_replace( '_', ' ', $slug ) );
        return self::MLEVEL_PREFIX . ' ' . $name;
    }

    /**
     * Clave de un nivel, dándolo de alta si no existía —igual que ensure_system—.
     * Si el formato ya trae el prefijo («MTTO PREVENTIVO 250H»), se quita para
     * no guardarlo dos veces.
     */
    public static function ensure_mlevel( $label ) {
        $label = trim( (string) $label );
        $label = trim( preg_replace( '/^\s*(mtto\.?|mantenimiento)\s+preventivo\s*/iu', '', $label ) );
        // «3000 h» y «3000H» son lo mismo: se escribe pegado, como el resto.
        $label = preg_replace( '/(\d)\s+h\b/iu', '$1H', $label );
        $slug  = self::slugify( $label );
        if ( $slug === '' ) return '';

        $all = self::mlevels();
        if ( isset( $all[ $slug ] ) ) return $slug;
        foreach ( $all as $k => $cfg ) {
            if ( self::mlevel_key( $cfg['label'] ) === self::mlevel_key( $label ) ) return $k;
        }

        $all[ $slug ] = [ 'label' => strtoupper( $label ), 'color' => 'ok' ];
        update_option( self::OPTION_MLEVELS, $all, true );
        return $slug;
    }

    /**
     * Forma comparable de un nivel: sin prefijo, espacios ni signos.
     * «MTTO PREVENTIVO 250 H», «250h» y «250H» dan lo mismo.
     */
    public static function mlevel_key( $value ) {
        $v = preg_replace( '/^\s*(mtto\.?|mantenimiento)\s+preventivo\s*/iu', '', (string) $value );
        // v2.12.0 — «250 horas», «250 hrs» y «2000-horas» son el mismo 250H / 2000H
        // de la lista: los formatos escriben la palabra completa.
        $v = preg_replace( '/(\d)[\s\-]*(horas?|hrs?)\b/iu', '$1h', $v );
        return strtolower( preg_replace( '/[^a-z0-9]/i', '', remove_accents( $v ) ) );
    }

    // =========================================================================
    // Plumbing común a las listas
    // =========================================================================

    /**
     * Qué distingue a cada lista: dónde se guarda, de dónde sale su siembra, y
     * qué campo propio tiene además del nombre y el color.
     */
    private static function list_config( $which ) {
        switch ( $which ) {
            case 'mlevels':
                return [
                    'option' => self::OPTION_MLEVELS, 'seed' => 'mlevel_seed', 'extra' => '',
                    'title'  => 'Tipos de mantenimiento preventivo',
                    'column' => 'mtto_level',
                    'head'   => '',
                    'ph'     => '250H, 500H, 3000H…',
                    'intro'  => 'Escribe solo lo que va después de <strong>' . self::MLEVEL_PREFIX . '</strong>: si pones «250H», en la ficha, los reportes y el CSV se verá «' . self::MLEVEL_PREFIX . ' 250H». '
                              . 'Se mapea en cada formato, igual que los sistemas, desde «Máquinas → Formatos». Un formato que no lo traiga simplemente no lo muestra. '
                              . 'Una intervención con tipo de mantenimiento preventivo se registra como <strong>Preventivo</strong> (salvo que el formato la haya marcado como avería).',
                    'foot'   => 'Si retiras uno, las intervenciones que ya lo tenían lo conservan.',
                ];
            case 'mtypes':
                return [
                    'option' => self::OPTION_MTYPES,  'seed' => 'mtype_seed',  'extra' => 'affects',
                    'title'  => 'Tipos de mantenimiento',
                    'column' => 'maintenance_type',
                    'head'   => '¿Descuenta disponibilidad?',
                    'ph'     => 'Garantía, Siniestro, Instalación…',
                    'intro'  => 'Cada tipo decide si <strong>descuenta disponibilidad</strong>, que es lo único con consecuencias sobre los indicadores: lo que descuenta se calcula como una avería. Puedes renombrar los de siempre y agregar los tuyos.',
                    'foot'   => 'Ojo: cambiar si un tipo descuenta disponibilidad altera los indicadores ya calculados de todas las máquinas que lo usen.',
                ];
            case 'pstates':
                return [
                    'option' => self::OPTION_PSTATES, 'seed' => 'pstate_seed', 'extra' => 'money',
                    'title'  => 'Estados de pago',
                    'column' => 'payment_status',
                    'head'   => 'Frente al dinero',
                    'ph'     => 'Pendiente de cotización…',
                    'intro'  => 'Son las etapas del proceso de cobro —pendiente de cotización, de orden de compra, de formato…—. El dinero se sigue calculando como costo menos abonado; la etapa solo dice en qué punto va. Usa <strong>En trámite</strong> para lo que todavía es una cotización sin aprobar: sale de «Por cobrar» y suma en su propio indicador. Marca «Anulado» solo en lo que ya no se piensa cobrar. Y <strong>No contabilizar</strong> para lo que no es plata —garantías, cortesías, trabajo interno—: la intervención se registra igual y sigue contando para la disponibilidad, pero no entra en ningún indicador de dinero, ni siquiera en el costo total.',
                    'foot'   => 'La clave interna no cambia aunque renombres la etapa, así que no se pierde nada de lo ya guardado. Cambiar una etapa a «En trámite» sí mueve plata de «Por cobrar» a «En trámite» en todos los indicadores.',
                ];
            default:
                return [
                    'option' => self::OPTION_SYSTEMS, 'seed' => 'system_seed', 'extra' => '',
                    'title'  => 'Sistemas y fallas',
                    'column' => 'failure_system',
                    'head'   => '',
                    'ph'     => 'Transmisión, Cadenas, Neumáticos…',
                    'intro'  => 'La lista que alimenta la gráfica «Averías por sistema» y la traducción de valores de cada formato. Agrega los sistemas que manejes; el plugin intenta reconocer solos los que lleguen escritos parecido.',
                    'foot'   => 'Si retiras un sistema, las intervenciones que ya lo usaban lo conservan y se siguen viendo en los reportes.',
                ];
        }
    }

    /** Lectura genérica de cualquiera de las tres listas. */
    private static function read_list( $which ) {
        $c     = self::list_config( $which );
        $saved = get_option( $c['option'], null );
        $seed  = call_user_func( [ __CLASS__, $c['seed'] ] );
        if ( ! is_array( $saved ) || ! $saved ) return $seed;

        $out = [];
        foreach ( $saved as $slug => $cfg ) {
            $slug = self::clean_slug( $slug );
            if ( $slug === '' || ! is_array( $cfg ) ) continue;

            $row = [
                'label' => (string) ( $cfg['label'] ?? ucfirst( $slug ) ),
                'color' => isset( self::COLORS[ $cfg['color'] ?? '' ] ) ? $cfg['color'] : 'gray',
            ];
            if ( $c['extra'] === 'affects' ) {
                $row['affects'] = ! empty( $cfg['affects'] ) ? 1 : 0;
            } elseif ( $c['extra'] === 'money' ) {
                $row['money'] = isset( self::MONEY_MODES[ $cfg['money'] ?? '' ] ) ? $cfg['money'] : 'pending';
            }
            $out[ $slug ] = $row;
        }
        return $out ?: $seed;
    }

    // =========================================================================
    // Guardado
    // =========================================================================

    /**
     * Guarda una lista tal como llega del formulario de ajustes.
     *
     * `$extra` nombra el campo propio de cada lista ('affects' o 'money'). Una
     * fila sin nombre se descarta; una clave repetida se ignora en vez de pisar
     * a la primera.
     */
    /**
     * Guarda una lista tal como llega del formulario de ajustes.
     *
     * Una fila sin nombre se descarta —así se borra una entrada— y una clave
     * repetida se ignora en vez de pisar a la primera. Nunca se guarda una lista
     * vacía: dejaría al plugin sin taxonomía.
     */
    public static function save_list( $which, $rows ) {
        $c    = self::list_config( $which );
        $seed = call_user_func( [ __CLASS__, $c['seed'] ] );
        $out  = [];

        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $label = trim( sanitize_text_field( $row['label'] ?? '' ) );
            if ( $label === '' ) continue;

            // La clave viene del formulario para lo ya existente y se deriva del
            // nombre para lo nuevo. Nunca se recalcula para lo existente: es la
            // que está guardada en las intervenciones.
            $slug = self::clean_slug( $row['slug'] ?? '' );
            if ( $slug === '' ) $slug = self::slugify( $label );
            if ( $slug === '' || isset( $out[ $slug ] ) ) continue;

            $entry = [
                'label' => $label,
                'color' => isset( self::COLORS[ $row['color'] ?? '' ] ) ? $row['color'] : 'gray',
            ];
            if ( $c['extra'] === 'affects' ) {
                $entry['affects'] = ! empty( $row['affects'] ) ? 1 : 0;
            } elseif ( $c['extra'] === 'money' ) {
                $entry['money'] = isset( self::MONEY_MODES[ $row['money'] ?? '' ] ) ? $row['money'] : 'pending';
            }
            $out[ $slug ] = $entry;
        }

        if ( ! $out ) $out = $seed;

        update_option( $c['option'], $out, true );
        return $out;
    }

    /** Cuántas intervenciones usan una clave. Sirve para avisar antes de borrar. */
    public static function usage_counts( $column ) {
        global $wpdb; $t = CMH_Core::tables();
        $allowed = [ 'maintenance_type', 'payment_status', 'failure_system', 'mtto_level' ];
        if ( ! in_array( $column, $allowed, true ) ) $column = 'maintenance_type';

        $rows = $wpdb->get_results(
            "SELECT $column AS k, COUNT(*) AS n FROM {$t['interventions']} GROUP BY $column"
        );
        $out = [];
        foreach ( $rows as $r ) $out[ strtolower( (string) $r->k ) ] = (int) $r->n;
        return $out;
    }
    // =========================================================================
    // Helpers
    // =========================================================================

    public static function badge( $label, $color = 'gray' ) {
        $c = self::COLORS[ $color ] ?? self::COLORS['gray'];
        return '<span class="cmh-badge" style="background:' . $c['bg'] . ';color:' . $c['fg'] . '">'
            . esc_html( $label ) . '</span>';
    }

    public static function color_options() {
        $out = [];
        foreach ( self::COLORS as $k => $c ) $out[ $k ] = $c['label'];
        return $out;
    }

    /** Clave interna: minúsculas, sin acentos, solo letras, números y guion bajo. */
    public static function clean_slug( $v ) {
        $v = strtolower( remove_accents( trim( (string) $v ) ) );
        // El mismo tope que slugify(): la clave viaja a payment_status y a
        // maintenance_type, y una más larga que la columna no se puede guardar.
        return trim( substr( preg_replace( '/[^a-z0-9_]/', '', $v ), 0, 40 ), '_' );
    }

    /** Clave derivada de un nombre escrito por una persona. */
    public static function slugify( $label ) {
        $v = strtolower( remove_accents( trim( (string) $label ) ) );
        $v = preg_replace( '/[^a-z0-9]+/', '_', $v );
        return trim( substr( $v, 0, 40 ), '_' );
    }
    // =========================================================================
    // Pantalla — se pinta dentro de «Máquinas → Ajustes»
    // =========================================================================

    public static function init() {
        add_action( 'admin_post_cm_save_taxonomy', [ __CLASS__, 'save_taxonomy' ] );
    }

    public static function render_settings_panels() {
        foreach ( [ 'mtypes', 'pstates', 'systems', 'mlevels' ] as $which ) self::render_list_panel( $which );
    }

    private static function render_list_panel( $which ) {
        $c     = self::list_config( $which );
        $rows  = self::read_list( $which );
        $usage = self::usage_counts( $c['column'] );

        echo '<div class="cmh-panel"><h2>' . esc_html( $c['title'] ) . '</h2>'
            . '<p class="cmh-hint">' . $c['intro'] . '</p>';

        CMH_Admin::form_start( 'cm_save_taxonomy' );
        echo '<input type="hidden" name="which" value="' . esc_attr( $which ) . '">';

        echo '<div class="cmh-table-scroll"><table class="widefat cmh cmh-taxonomy-table"><thead><tr>'
            . '<th>Nombre</th><th style="width:120px">Color</th>'
            . ( $c['head'] ? '<th style="width:230px">' . esc_html( $c['head'] ) . '</th>' : '' )
            . '<th style="width:150px">En uso</th>'
            . '</tr></thead><tbody>';

        $i = 0;
        foreach ( $rows as $slug => $cfg ) self::render_list_row( $which, $i++, $slug, $cfg, $usage[ $slug ] ?? 0 );
        // Filas en blanco de sobra: agregar entradas es justo el punto de esta pantalla.
        for ( $n = 0; $n < 12; $n++ ) self::render_list_row( $which, $i++, '', [], 0 );

        echo '</tbody></table></div>'
            . '<p class="cmh-hint" style="margin-top:10px">Para <strong>quitar</strong> una fila, borra su nombre y guarda. '
            . 'Lo que ya esté registrado con esa clave se sigue viendo. ' . $c['foot'] . '</p>'
            . '<button class="button button-primary">Guardar ' . esc_html( mb_strtolower( $c['title'] ) ) . '</button></form></div>';
    }

    private static function render_list_row( $which, $i, $slug, $cfg, $used ) {
        $c     = self::list_config( $which );
        $name  = 'rows[' . $i . ']';
        $label = $cfg['label'] ?? '';

        echo '<tr>'
            . '<td><input type="hidden" name="' . esc_attr( $name ) . '[slug]" value="' . esc_attr( $slug ) . '">'
            . '<input type="text" name="' . esc_attr( $name ) . '[label]" value="' . esc_attr( $label ) . '" '
            . 'placeholder="' . esc_attr( $c['ph'] ) . '" style="width:100%">'
            . ( $slug ? '<br><code class="cmh-slug">' . esc_html( $slug ) . '</code>' : '' )
            . '</td>'
            . '<td><select name="' . esc_attr( $name ) . '[color]">';
        foreach ( self::color_options() as $ck => $cl )
            echo '<option value="' . esc_attr( $ck ) . '" ' . selected( $cfg['color'] ?? 'gray', $ck, false ) . '>' . esc_html( $cl ) . '</option>';
        echo '</select></td>';

        if ( $c['extra'] === 'affects' ) {
            echo '<td><label class="cmh-inline-check"><input type="checkbox" name="' . esc_attr( $name ) . '[affects]" value="1" '
                . checked( ! empty( $cfg['affects'] ), true, false ) . '> Sí, cuenta como avería</label></td>';
        } elseif ( $c['extra'] === 'money' ) {
            echo '<td><select name="' . esc_attr( $name ) . '[money]">';
            foreach ( self::MONEY_MODES as $mk => $ml )
                echo '<option value="' . esc_attr( $mk ) . '" ' . selected( $cfg['money'] ?? 'pending', $mk, false ) . '>' . esc_html( $ml ) . '</option>';
            echo '</select></td>';
        }

        echo '<td>' . ( $used
            ? '<span class="cmh-badge" style="background:#e7f0fb;color:#1c4d80">' . intval( $used ) . ' registro(s)</span>'
            : '<span class="cmh-muted">—</span>' ) . '</td></tr>';
    }

    public static function save_taxonomy() {
        CMH_Admin::check();
        $which = sanitize_key( $_POST['which'] ?? '' );
        if ( ! in_array( $which, [ 'mtypes', 'pstates', 'systems', 'mlevels' ], true ) ) $which = 'mtypes';

        $c     = self::list_config( $which );
        $saved = self::save_list( $which, $_POST['rows'] ?? [] );

        CMH_Admin::redirect_to(
            CMH_Admin::admin_url( CMH_SLUG . '-settings' ),
            sprintf( '%s guardados: %d en la lista.', $c['title'], count( $saved ) )
        );
    }
}
