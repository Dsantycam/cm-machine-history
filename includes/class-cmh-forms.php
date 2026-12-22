<?php
/**
 * CMH_Forms — v2.0 Vinculador de formatos de Forminator.
 *
 * Hasta la v1.0.1 el mapeo de cada formulario (qué campo es la máquina, cuál el
 * horómetro, qué checkbox decide el tipo de mantenimiento…) vivía hardcodeado en
 * `CMH_Integration::config()`. Agregar un formato nuevo obligaba a tocar código,
 * publicar una versión y actualizar el plugin en el sitio, para algo que es
 * configuración y no lógica.
 *
 * Esta clase mueve esa configuración a la opción `cmh_forms` y le pone pantalla.
 * `CMH_Integration` ya leía todas las claves de forma defensiva (`?? ''`), así que
 * el cambio es de FUENTE, no de comportamiento.
 *
 * SIEMBRA Y RESPALDO. La primera vez, la opción se siembra desde el mapeo que
 * estaba en código (`legacy_seed()`), de modo que los formatos 215/225/226 quedan
 * exactamente como estaban. Si la opción se pierde o queda corrupta, `all()` cae
 * de nuevo a la siembra: la integración nunca se queda sin mapeo.
 *
 * FORMA DE UNA CONFIGURACIÓN (por form_id):
 *   enabled          bool     ¿se captura este formulario?
 *   label            string   nombre legible
 *   form_type        string   se guarda en interventions.form_type
 *   maintenance_type string   tipo por defecto si no hay campo que lo decida
 *   page_url         string   página donde está incrustado ('' = autodetectar)
 *   fields           array    destino => slug del campo (captura)
 *   type_field       string   campo que decide el tipo de mantenimiento
 *   type_map         array    valor del formulario => tipo del plugin
 *   system_map       array    valor del formulario => clave de sistema/falla
 *   prefill          array    slug del campo => fuente de dato (autorrelleno)
 *
 * PUENTE CON FORMINATOR. Listar formularios y sus campos se hace contra la API de
 * Forminator, envuelto en comprobaciones: si la API cambia o no está, la pantalla
 * degrada a escribir los slugs a mano en vez de romperse.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class CMH_Forms {

    /** Opción donde vive la configuración de todos los formatos. */
    const OPTION = 'cmh_forms';

    /** Opción de una build intermedia que guardó solo las URLs; se absorbe aquí si existe. */
    const LEGACY_URL_OPTION = 'cmh_form_urls';

    // =========================================================================
    // Init
    // =========================================================================

    public static function init() {
        add_action( 'admin_post_cm_save_form_map',   [ __CLASS__, 'save_form_map' ] );
        add_action( 'admin_post_cm_delete_form_map', [ __CLASS__, 'delete_form_map' ] );
        add_action( 'admin_post_cm_toggle_form_map', [ __CLASS__, 'toggle_form_map' ] );
        add_action( 'admin_post_cm_duplicate_form_map', [ __CLASS__, 'duplicate_form_map' ] );
        add_action( 'admin_post_cm_reprocess_entry', [ __CLASS__, 'reprocess_entry' ] );
    }

    // =========================================================================
    // Catálogos: qué se puede capturar y qué se puede prellenar
    // =========================================================================

    /**
     * Destinos de captura: lo que el plugin sabe guardar de un envío.
     * La clave es el destino interno; el valor, cómo se le llama en la pantalla.
     */
    public static function capture_targets() {
        return [
            'machine'        => [ 'label' => 'Código de máquina',      'req' => true,  'hint' => 'Obligatorio. Sin esto no se puede registrar la intervención.' ],
            'date'           => [ 'label' => 'Fecha',                  'req' => false, 'hint' => 'Si falta, se usa la fecha del envío.' ],
            'hourmeter'      => [ 'label' => 'Horómetro',              'req' => false, 'hint' => 'Actualiza el horómetro de la máquina.' ],
            'technician'     => [ 'label' => 'Técnico',                'req' => false, 'hint' => '' ],
            'contact'        => [ 'label' => 'Contacto',               'req' => false, 'hint' => '' ],
            'remission'      => [ 'label' => 'Remisión / consecutivo', 'req' => false, 'hint' => 'Se anexa a las observaciones y ayuda a evitar duplicados.' ],
            'worked_hours'   => [ 'label' => 'Horas trabajadas',       'req' => false, 'hint' => '' ],
            'downtime_hours' => [ 'label' => 'Horas de parada',        'req' => false, 'hint' => 'Es lo que descuenta disponibilidad cuando el tipo es avería.' ],
            'failure_system' => [ 'label' => 'Sistema / falla',        'req' => false, 'hint' => 'Alimenta la gráfica «Averías por sistema».' ],
            'mtto_level'     => [ 'label' => 'Tipo de mantenimiento preventivo', 'req' => false, 'hint' => '250H, 500H… Se muestra como «MTTO PREVENTIVO 250H». Si el formato no lo trae, no se muestra nada.' ],
            'parts'          => [ 'label' => 'Repuestos',              'req' => false, 'hint' => '' ],
            'services'       => [ 'label' => 'Servicios',              'req' => false, 'hint' => '' ],
            'observations'   => [ 'label' => 'Observaciones',          'req' => false, 'hint' => '' ],
            'cost'           => [ 'label' => 'Costo',                  'req' => false, 'hint' => 'Opcional. Si se mapea, la intervención nace con su valor.' ],
            'paid_amount'    => [ 'label' => 'Monto abonado',          'req' => false, 'hint' => 'Opcional. El estado de pago se concilia solo.' ],
        ];
    }
    /**
     * Fuentes de dato para el autorrelleno, agrupadas para el desplegable.
     *
     * Los datos de sucursal HEREDAN de la empresa: si la sucursal no tiene el
     * dato lleno, se usa el de su empresa (decisión del usuario). Así se escribe
     * una sola vez lo que se repite.
     *
     * Aparte de estas, existe la fuente `literal:` — un texto fijo que escribe
     * el administrador y que no depende de ningún dato.
     */
    public static function prefill_sources() {
        return [
            'Máquina' => [
                'machine_code'            => 'Código',
                'brand'                   => 'Marca',
                'model'                   => 'Modelo',
                'serial'                  => 'Serial',
                'contact'                 => 'Contacto de la máquina',
                'current_hourmeter'       => 'Horómetro actual',
                'scheduled_hours_monthly' => 'Horas programadas / mes',
                'next_maintenance_date'   => 'Próximo mantenimiento',
                'maintenance_interval_days' => 'Recurrencia (días)',
                'status'                  => 'Estado',
                'notes'                   => 'Notas',
            ],
            'Empresa' => [
                'company_name'           => 'Nombre',
                'company_code'           => 'Código',
                'company_contact_name'   => 'Encargado',
                'company_contact_role'   => 'Cargo del encargado',
                'company_contact_phone'  => 'Teléfono',
                'company_contact_mobile' => 'Celular / WhatsApp',
                'company_contact_email'  => 'Correo',
                'company_contact2_name'  => 'Segundo contacto — nombre',
                'company_contact2_phone' => 'Segundo contacto — teléfono',
                'company_contact2_email' => 'Segundo contacto — correo',
                'company_address'        => 'Dirección',
                'company_area'           => 'Barrio / zona',
                'company_access_notes'   => 'Notas de acceso',
                'company_tax_id'         => 'NIT / identificación',
                'company_legal_name'     => 'Razón social',
                'company_billing_email'  => 'Correo de facturación',
                'company_payment_terms'  => 'Condiciones de pago',
            ],
            'Ciudad / Sucursal (hereda de la empresa si está vacío)' => [
                'city_name'           => 'Nombre',
                'city_code'           => 'Código',
                'city_contact_name'   => 'Encargado',
                'city_contact_role'   => 'Cargo del encargado',
                'city_contact_phone'  => 'Teléfono',
                'city_contact_mobile' => 'Celular / WhatsApp',
                'city_contact_email'  => 'Correo',
                'city_contact2_name'  => 'Segundo contacto — nombre',
                'city_contact2_phone' => 'Segundo contacto — teléfono',
                'city_contact2_email' => 'Segundo contacto — correo',
                'city_address'        => 'Dirección',
                'city_area'           => 'Barrio / zona',
                'city_access_notes'   => 'Notas de acceso',
            ],
            'Última intervención' => [
                'last_hourmeter'         => 'Horómetro anterior',
                'last_intervention_date' => 'Fecha',
                'last_technician'        => 'Técnico que la atendió',
                'last_maintenance_type'  => 'Tipo de mantenimiento',
                'days_since_last'        => 'Días transcurridos',
            ],
            'Tarea y usuario' => [
                'task_title'    => 'Título de la tarea',
                'task_notes'    => 'Notas de la tarea',
                'task_due_date' => 'Fecha de vencimiento de la tarea',
                'user_name'     => 'Usuario que abre el formato',
                'user_email'    => 'Correo del usuario que abre',
                'today'         => 'Fecha de hoy',
                'now_time'      => 'Hora actual',
            ],
        ];
    }

    /** Las mismas fuentes en lista plana, para validar lo que llega del formulario. */
    public static function prefill_source_keys() {
        $out = [];
        foreach ( self::prefill_sources() as $group ) {
            foreach ( $group as $k => $label ) $out[ $k ] = $label;
        }
        return $out;
    }

    /**
     * Operadores del motor de reglas del tipo de mantenimiento.
     * `unary` marca los que no necesitan valor de comparación.
     */
    public static function rule_operators() {
        return [
            'equals'      => [ 'label' => 'es igual a',      'unary' => false ],
            'contains'    => [ 'label' => 'contiene',        'unary' => false ],
            'starts_with' => [ 'label' => 'empieza por',     'unary' => false ],
            'not_equals'  => [ 'label' => 'no es igual a',   'unary' => false ],
            'filled'      => [ 'label' => 'no está vacío',   'unary' => true  ],
            'empty'       => [ 'label' => 'está vacío',      'unary' => true  ],
            'gt'          => [ 'label' => 'es mayor que',    'unary' => false ],
            'lt'          => [ 'label' => 'es menor que',    'unary' => false ],
        ];
    }
    /** Tipos de mantenimiento que entiende el plugin. */
    public static function maintenance_types() {
        return CMH_Taxonomy::mtype_labels();   // v2.3 — configurables desde Ajustes
    }

    // =========================================================================
    // Almacenamiento
    // =========================================================================

    /** Forma de una configuración vacía. */
    public static function blank() {
        return [
            'enabled'          => 1,
            'label'            => '',
            'form_type'        => '',
            'maintenance_type' => 'preventivo',
            'page_url'         => '',
            'fields'           => [],
            'type_field'       => '',
            'type_map'         => [],
            'system_map'       => [],
            'level_map'        => [],
            'type_rules'       => [],
            'prefill'          => [],
        ];
    }

    /**
     * Mapeo que estaba hardcodeado hasta la v1.0.1, en la forma nueva.
     * Es la siembra inicial y también el respaldo si la opción se pierde.
     */
    public static function legacy_seed() {
        return [
            215 => [
                'enabled'          => 1,
                'label'            => 'Preventivo — Combustión',
                'form_type'        => 'combustion',
                'maintenance_type' => 'preventivo',
                'page_url'         => '',
                'fields'           => [
                    'machine'      => 'text-14',
                    'hourmeter'    => 'number-1',
                    'date'         => 'date-1',
                    'technician'   => 'name-2',
                    'remission'    => 'hidden-1',
                    'contact'      => 'text-12',
                    'observations' => 'textarea-1',
                ],
                'type_field' => '',
                'type_map'   => [],
                'system_map' => [],
                // v2.2 — El prellenado se siembra desde el mismo mapeo de captura:
                // el plugin ya sabía dónde va la máquina y el contacto, solo faltaba
                // decírselo al autorrelleno. Editable desde la pantalla.
                'prefill'    => [
                    'text-14'  => 'machine_code',
                    'text-12'  => 'contact',
                    'date-1'   => 'today',
                    'name-2'   => 'user_name',
                    'number-1' => 'current_hourmeter',
                ],
            ],
            225 => [
                'enabled'          => 1,
                'label'            => 'Preventivo — Eléctricos',
                'form_type'        => 'electricos',
                'maintenance_type' => 'preventivo',
                'page_url'         => '',
                'fields'           => [
                    'machine'      => 'text-14',
                    'hourmeter'    => 'number-1',
                    'date'         => 'date-1',
                    'technician'   => 'name-2',
                    'remission'    => 'hidden-1',
                    'contact'      => 'text-12',
                    'observations' => 'textarea-1',
                ],
                'type_field' => '',
                'type_map'   => [],
                'system_map' => [],
                // v2.2 — El prellenado se siembra desde el mismo mapeo de captura:
                // el plugin ya sabía dónde va la máquina y el contacto, solo faltaba
                // decírselo al autorrelleno. Editable desde la pantalla.
                'prefill'    => [
                    'text-14'  => 'machine_code',
                    'text-12'  => 'contact',
                    'date-1'   => 'today',
                    'name-2'   => 'user_name',
                    'number-1' => 'current_hourmeter',
                ],
            ],
            226 => [
                'enabled'          => 1,
                'label'            => 'Avería / Evaluación / Rep. planificada',
                'form_type'        => 'correctivo',
                'maintenance_type' => 'preventivo',   // respaldo si el checkbox viene vacío
                'page_url'         => '',
                'fields'           => [
                    'machine'        => 'text-6',
                    'hourmeter'      => 'text-5',
                    'date'           => 'date-1',
                    'technician'     => 'name-2',
                    'remission'      => 'hidden-1',
                    'contact'        => 'text-4',
                    'parts'          => 'textarea-1',
                    'worked_hours'   => 'number-1',
                    'downtime_hours' => 'number-2',
                    'services'       => 'textarea-2',
                    'observations'   => 'textarea-3',
                ],
                'type_field' => 'checkbox-1',
                // El orden es prioridad: correctivo primero, como en el config original.
                'type_map'   => [
                    'correctivo' => 'averia',
                    'evaluacion' => 'evaluacion',
                    'remision'   => 'preventivo',
                    'preventivo' => 'preventivo',
                ],
                'system_map' => [],
                'prefill'    => [
                    'text-6' => 'machine_code',
                    'text-4' => 'contact',
                    'date-1' => 'today',
                    'name-2' => 'user_name',
                    'text-5' => 'current_hourmeter',
                ],
            ],
        ];
    }

    /** Todas las configuraciones guardadas (incluidas las desactivadas). */
    public static function all() {
        $saved = get_option( self::OPTION, null );
        // v2.9 — La siembra es solo para cuando la opción NO EXISTE. Si existe y
        // está vacía es porque se borraron todos los formatos a propósito: antes
        // eso resucitaba el mapeo de la v1 y su prellenado sin que nadie lo pidiera.
        if ( ! is_array( $saved ) ) return self::legacy_seed();

        $out = [];
        foreach ( $saved as $id => $cfg ) {
            $id = (int) $id;
            if ( $id > 0 && is_array( $cfg ) ) $out[ $id ] = self::normalize( $cfg );
        }
        return $out;
    }

    /** Solo los formatos activos: es lo que la integración debe capturar. */
    public static function enabled() {
        return array_filter( self::all(), function ( $c ) { return ! empty( $c['enabled'] ); } );
    }

    public static function get( $form_id ) {
        $all = self::all();
        return $all[ (int) $form_id ] ?? null;
    }

    public static function exists( $form_id ) {
        return self::get( $form_id ) !== null;
    }

    /** Completa las claves que falten para que ningún consumidor tenga que adivinar. */
    public static function normalize( $cfg ) {
        $c = array_merge( self::blank(), is_array( $cfg ) ? $cfg : [] );
        $c['enabled']          = ! empty( $c['enabled'] ) ? 1 : 0;
        $c['fields']           = is_array( $c['fields'] )     ? $c['fields']     : [];
        $c['type_map']         = is_array( $c['type_map'] )   ? $c['type_map']   : [];
        $c['system_map']       = is_array( $c['system_map'] ) ? $c['system_map'] : [];
        $c['level_map']        = is_array( $c['level_map'] )  ? $c['level_map']  : [];
        $c['prefill']          = is_array( $c['prefill'] )    ? $c['prefill']    : [];
        $c['type_rules']       = is_array( $c['type_rules'] ) ? self::clean_rules( $c['type_rules'] ) : [];
        $c['maintenance_type'] = isset( self::maintenance_types()[ $c['maintenance_type'] ] )
            ? $c['maintenance_type'] : 'preventivo';

        // v2.2 — Migración: lo que hasta la v2.1 era «un campo + tabla de valores»
        // pasa a ser la primera tanda de reglas, con el operador «es igual a».
        // Se conserva el orden, que era y sigue siendo la prioridad.
        // Ocurre al LEER, así que las configuraciones guardadas antes de la v2.2
        // siguen funcionando sin tocarlas. Al guardar desde la pantalla nueva, las
        // reglas pasan a ser la única fuente y el mapa viejo deja de usarse.
        if ( ! $c['type_rules'] && ! empty( $c['type_field'] ) && $c['type_map'] ) {
            foreach ( $c['type_map'] as $value => $type ) {
                if ( ! isset( self::maintenance_types()[ $type ] ) ) continue;
                $c['type_rules'][] = [
                    'field' => $c['type_field'],
                    'op'    => 'equals',
                    'value' => (string) $value,
                    'type'  => $type,
                ];
            }
        }
        return $c;
    }

    /** Descarta reglas incompletas o con operador/tipo desconocido. */
    private static function clean_rules( $rules ) {
        $ops  = self::rule_operators();
        $type = self::maintenance_types();
        $out  = [];
        foreach ( (array) $rules as $r ) {
            if ( ! is_array( $r ) ) continue;
            $field = self::clean_slug( $r['field'] ?? '' );
            $op    = (string) ( $r['op'] ?? '' );
            $to    = (string) ( $r['type'] ?? '' );
            if ( $field === '' || ! isset( $ops[ $op ] ) || ! isset( $type[ $to ] ) ) continue;

            $value = (string) ( $r['value'] ?? '' );
            // Un operador que compara necesita contra qué comparar.
            if ( ! $ops[ $op ]['unary'] && $value === '' ) continue;
            if ( $ops[ $op ]['unary'] ) $value = '';

            $out[] = [ 'field' => $field, 'op' => $op, 'value' => $value, 'type' => $to ];
        }
        return $out;
    }

    /** Guarda (o reemplaza) la configuración de un formato. */
    public static function save( $form_id, $cfg ) {
        $all = self::all();
        $all[ (int) $form_id ] = self::normalize( $cfg );
        ksort( $all );
        update_option( self::OPTION, $all, true );
        self::flush_caches();
    }

    public static function remove( $form_id ) {
        $all = self::all();
        unset( $all[ (int) $form_id ] );
        update_option( self::OPTION, $all, true );
        self::flush_caches();
    }

    /**
     * Siembra inicial, absorbiendo la opción de URLs de una build intermedia si existiera.
     * Idempotente: se puede llamar en cada activación.
     */
    public static function maybe_seed() {
        $saved = get_option( self::OPTION, null );
        if ( ! is_array( $saved ) ) {
            $seed = self::legacy_seed();

            // Una build intermedia guardó las páginas aparte; se absorben aquí.
            $urls = get_option( self::LEGACY_URL_OPTION, [] );
            if ( is_array( $urls ) ) {
                foreach ( $urls as $id => $url ) {
                    if ( isset( $seed[ (int) $id ] ) && $url ) $seed[ (int) $id ]['page_url'] = $url;
                }
            }
            update_option( self::OPTION, $seed, true );
        }
    }

    private static function flush_caches() {
        foreach ( array_keys( self::all() ) as $id ) delete_transient( 'cmh_form_url_' . $id );
    }

    // =========================================================================
    // Puente con Forminator — siempre defensivo
    // =========================================================================

    public static function forminator_available() {
        return class_exists( 'Forminator_API' );
    }

    /** [ form_id => nombre ] de los formularios de Forminator, o [] si no se puede. */
    public static function forminator_forms() {
        if ( ! self::forminator_available() ) return [];
        try {
            $forms = Forminator_API::get_forms( null, 1, 300 );
        } catch ( \Throwable $e ) {
            return [];
        }
        $out = [];
        foreach ( (array) $forms as $f ) {
            $id = 0; $name = '';
            if ( is_object( $f ) ) {
                $id = isset( $f->id ) ? (int) $f->id : 0;
                if ( method_exists( $f, 'get_name' ) )        $name = (string) $f->get_name();
                elseif ( isset( $f->name ) )                  $name = (string) $f->name;
                elseif ( isset( $f->settings['formName'] ) )  $name = (string) $f->settings['formName'];
            } elseif ( is_array( $f ) ) {
                $id   = (int) ( $f['id'] ?? 0 );
                $name = (string) ( $f['name'] ?? '' );
            }
            if ( $id ) $out[ $id ] = $name !== '' ? $name : ( 'Formulario ' . $id );
        }
        return $out;
    }

    /**
     * [ slug => etiqueta ] de los campos de un formulario.
     * Devuelve [] si Forminator no está o si su API no responde como esperamos:
     * en ese caso la pantalla deja escribir los slugs a mano.
     */
    /** Partes del campo «Dirección» de Forminator: opción que la activa → sufijo del input. */
    const ADDRESS_PARTS = [
        'street_address'  => 'street_address',
        'address_line'    => 'address_line',
        'address_city'    => 'city',
        'address_state'   => 'state',
        'address_zip'     => 'zip',
        'address_country' => 'country',
    ];

    /**
     * Datos de un campo de Forminator como array. En Forminator_Form_Field_Model
     * «raw» es protegido: get_object_vars() desde fuera solo ve slug/form_id, así
     * que se usa to_array() (slug + raw) cuando existe.
     */
    private static function field_raw( $f ) {
        if ( is_array( $f ) ) return $f;
        if ( ! is_object( $f ) ) return [];
        if ( method_exists( $f, 'to_array' ) ) {
            try {
                $a = $f->to_array();
                if ( is_array( $a ) && $a ) return $a;
            } catch ( \Throwable $e ) {}
        }
        $raw = get_object_vars( $f );
        if ( empty( $raw['element_id'] ) && isset( $f->slug ) ) $raw['element_id'] = $f->slug;
        return $raw;
    }

    private static function truthy( $v ) {
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

    /**
     * v2.14.0 — Opciones [ valor => etiqueta ] de un campo de selección
     * (radio, checkbox, select) de un formato. [] si no se pueden leer.
     */
    public static function forminator_options( $form_id, $slug ) {
        if ( ! self::forminator_available() ) return [];
        try {
            $model = Forminator_API::get_form( (int) $form_id );
        } catch ( \Throwable $e ) {
            return [];
        }
        if ( ! is_object( $model ) || ! method_exists( $model, 'get_fields' ) ) return [];
        foreach ( (array) $model->get_fields() as $f ) {
            $raw = self::field_raw( $f );
            if ( (string) ( $raw['element_id'] ?? '' ) !== (string) $slug ) continue;
            $out = [];
            foreach ( (array) ( $raw['options'] ?? [] ) as $o ) {
                $o = (array) $o;
                $v = (string) ( $o['value'] ?? '' );
                $l = (string) ( $o['label'] ?? '' );
                if ( $v === '' ) $v = $l;
                if ( $v !== '' ) $out[ $v ] = $l !== '' ? $l : $v;
            }
            return $out;
        }
        return [];
    }

    /** Clave de nivel (250h…) que representa un texto del formato, sin dar de alta nada. */
    private static function level_of_text( $text, $cfg ) {
        $text = trim( (string) $text );
        if ( $text === '' ) return '';
        $n = self::norm_txt( $text );
        foreach ( (array) ( $cfg['level_map'] ?? [] ) as $needle => $mapped ) {
            if ( $mapped !== '' && self::norm_txt( $needle ) === $n ) return (string) $mapped;
        }
        $key = CMH_Taxonomy::mlevel_key( $text );
        if ( $key === '' ) return '';
        foreach ( CMH_Taxonomy::mlevels() as $slug => $l ) {
            if ( CMH_Taxonomy::mlevel_key( $l['label'] ) === $key || CMH_Taxonomy::mlevel_key( $slug ) === $key ) return (string) $slug;
        }
        return '';
    }

    private static function norm_txt( $v ) {
        $v = remove_accents( strtolower( trim( (string) $v ) ) );
        return preg_replace( '/[^a-z0-9]+/', '', $v );
    }

    /**
     * v2.14.0 — Valor de la opción del formato que corresponde a un nivel de
     * mantenimiento. Primero contra las opciones reales del campo (valor o
     * etiqueta); si no se pueden leer, la primera traducción configurada.
     */
    public static function level_option( $form_id, $cfg, $slug, $level ) {
        $level = (string) $level;
        foreach ( self::forminator_options( $form_id, $slug ) as $v => $l ) {
            if ( self::level_of_text( $v, $cfg ) === $level || self::level_of_text( $l, $cfg ) === $level ) return (string) $v;
        }
        foreach ( (array) ( $cfg['level_map'] ?? [] ) as $needle => $mapped ) {
            if ( (string) $mapped === $level ) return (string) $needle;
        }
        return '';
    }

    public static function forminator_fields( $form_id ) {
        if ( ! self::forminator_available() ) return [];
        try {
            $model = Forminator_API::get_form( (int) $form_id );
        } catch ( \Throwable $e ) {
            return [];
        }
        if ( ! is_object( $model ) || ! method_exists( $model, 'get_fields' ) ) return [];

        $out = [];
        foreach ( (array) $model->get_fields() as $f ) {
            $raw   = self::field_raw( $f );
            $slug  = (string) ( $raw['element_id'] ?? ( is_object( $f ) && isset( $f->slug ) ? $f->slug : '' ) );
            $label = (string) ( $raw['field_label'] ?? ( $raw['label'] ?? '' ) );
            if ( $slug === '' ) continue;
            $out[ $slug ] = $label !== '' ? $label : $slug;

            // v2.14.0 — Un campo «Dirección» de Forminator no tiene un input con su
            // slug: cada parte activa es su propio input (address-1-city…). Sin
            // listarlas, la ciudad no se podía prellenar.
            if ( ( $raw['type'] ?? '' ) === 'address' ) {
                foreach ( self::ADDRESS_PARTS as $key => $sub ) {
                    if ( ! self::truthy( $raw[ $key ] ?? '' ) ) continue;
                    $sub_label = (string) ( $raw[ $key . '_label' ] ?? $sub );
                    $out[ $slug . '-' . $sub ] = ( $label !== '' ? $label : $slug ) . ' — ' . $sub_label;
                }
            }
        }
        return $out;
    }

    /**
     * Último envío real del formulario, aplanado a [ slug => valor ].
     * Es lo que alimenta el probador de mapeo.
     */
    public static function forminator_last_entry( $form_id ) {
        if ( ! self::forminator_available() ) return [];
        try {
            $entries = Forminator_API::get_entries( (int) $form_id, 1 );
        } catch ( \Throwable $e ) {
            return [];
        }
        $entry = is_array( $entries ) ? reset( $entries ) : $entries;
        if ( ! is_object( $entry ) || ! isset( $entry->meta_data ) || ! is_array( $entry->meta_data ) ) return [];

        $out = [];
        foreach ( $entry->meta_data as $slug => $meta ) {
            $out[ $slug ] = is_array( $meta ) && array_key_exists( 'value', $meta ) ? $meta['value'] : $meta;
        }
        return $out;
    }

    /**
     * Sugerencia de mapeo a partir de las etiquetas del formulario.
     *
     * Es la misma heurística que usaba el autorrelleno hasta la v1.0.1, pero
     * degradada a lo que siempre debió ser: una propuesta al configurar, que se
     * revisa una vez, y no una adivinanza en cada envío.
     */
    public static function suggest_mapping( $form_id, $fields = null ) {
        $fields = $fields === null ? self::forminator_fields( $form_id ) : $fields;
        if ( ! $fields ) return [];

        $kw = [
            'machine'        => [ 'código de máquina', 'codigo de maquina', 'máquina', 'maquina', 'equipo', 'placa' ],
            'date'           => [ 'fecha' ],
            'hourmeter'      => [ 'horómetro', 'horometro', 'hourmeter', 'odómetro', 'odometro' ],
            'technician'     => [ 'técnico', 'tecnico', 'responsable', 'quien realiza' ],
            'contact'        => [ 'contacto', 'encargado', 'operador' ],
            'remission'      => [ 'remisión', 'remision', 'consecutivo', 'número de orden', 'numero de orden' ],
            'worked_hours'   => [ 'horas trabajadas', 'tiempo de trabajo', 'duración del trabajo' ],
            'downtime_hours' => [ 'detenida', 'parada', 'inactiv', 'fuera de servicio' ],
            'failure_system' => [ 'sistema', 'falla', 'componente' ],
            'parts'          => [ 'repuesto', 'parte', 'insumo' ],
            'services'       => [ 'servicio', 'trabajo realizado', 'actividad' ],
            'observations'   => [ 'observacion', 'observación', 'nota', 'comentario' ],
            'cost'           => [ 'costo', 'valor', 'precio', 'total a pagar' ],
        ];

        $out  = [];
        $used = [];
        foreach ( $kw as $target => $words ) {
            foreach ( $fields as $slug => $label ) {
                if ( in_array( $slug, $used, true ) ) continue;
                $l = strtolower( remove_accents( $label ) );
                foreach ( $words as $w ) {
                    if ( strpos( $l, strtolower( remove_accents( $w ) ) ) !== false ) {
                        $out[ $target ] = $slug;
                        $used[]         = $slug;
                        continue 3;
                    }
                }
            }
        }
        return $out;
    }

    /** Campos mapeados que ya no existen en el formulario (slug renumerado o borrado). */
    public static function broken_fields( $form_id, $cfg = null ) {
        $fields = self::forminator_fields( $form_id );
        if ( ! $fields ) return [];   // sin catálogo no se puede afirmar nada

        $cfg  = $cfg ?: self::get( $form_id );
        if ( ! $cfg ) return [];

        $used = array_filter( (array) $cfg['fields'] );
        if ( ! empty( $cfg['type_field'] ) ) $used['type_field'] = $cfg['type_field'];
        foreach ( array_keys( (array) $cfg['prefill'] ) as $slug ) $used[ 'prefill:' . $slug ] = $slug;
        // v2.2 — Los campos que usan las reglas del tipo también pueden romperse.
        foreach ( (array) $cfg['type_rules'] as $i => $r ) {
            if ( ! empty( $r['field'] ) ) $used[ 'regla ' . ( $i + 1 ) ] = $r['field'];
        }

        $broken = [];
        foreach ( $used as $target => $slug ) {
            if ( $slug !== '' && ! isset( $fields[ $slug ] ) ) $broken[ $target ] = $slug;
        }
        return $broken;
    }

    // =========================================================================
    // Autorrelleno — se resuelve en el servidor, no en el navegador
    // =========================================================================

    /**
     * Valores ya resueltos para prellenar, por formato: [ form_id => [ slug => valor ] ].
     *
     * Se calcula aquí y no en JavaScript a propósito: el navegador no tiene por qué
     * saber de qué máquina se trata ni pedirla por AJAX para poder pintar el
     * formulario. Si el usuario no está autenticado, las fuentes de usuario y de
     * tarea quedan vacías.
     */
    public static function resolve_prefill( $machine_code, $task_id = 0 ) {
        $machine_code = strtoupper( trim( (string) $machine_code ) );
        if ( $machine_code === '' ) return [];

        $ctx = self::prefill_context( $machine_code, $task_id );
        if ( ! $ctx ) return [];

        $out = [];
        foreach ( self::enabled() as $form_id => $cfg ) {
            $map = [];
            foreach ( (array) $cfg['prefill'] as $slug => $source ) {
                $v = self::prefill_value( $source, $ctx );
                if ( $v !== '' ) $map[ $slug ] = $v;
            }
            // v2.14.0 — La tarea trae tipo de mtto. (250H…): se marca la casilla
            // del campo mapeado como «Tipo de mantenimiento preventivo».
            $lvl_slug = (string) ( $cfg['fields']['mtto_level'] ?? '' );
            $level    = $ctx['task'] ? (string) ( $ctx['task']->mtto_level ?? '' ) : '';
            if ( $lvl_slug !== '' && $level !== '' && ! isset( $map[ $lvl_slug ] ) ) {
                $opt = self::level_option( $form_id, $cfg, $lvl_slug, $level );
                if ( $opt !== '' ) $map[ $lvl_slug ] = $opt;
            }
            if ( $map ) $out[ $form_id ] = $map;
        }
        return $out;
    }

    /**
     * Reúne de una sola vez todo lo que las fuentes pueden necesitar: la máquina
     * con su empresa y su sucursal completas, la última intervención, la tarea y
     * el usuario. Cinco consultas fijas, no una por fuente.
     */
    private static function prefill_context( $machine_code, $task_id = 0 ) {
        global $wpdb; $t = CMH_Core::tables();

        $machine = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$t['machines']} WHERE machine_code=%s", $machine_code
        ) );
        if ( ! $machine ) return null;

        $company = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$t['companies']} WHERE id=%d", (int) $machine->company_id ) );
        $city    = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$t['cities']} WHERE id=%d", (int) $machine->city_id ) );

        $last = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$t['interventions']} WHERE machine_id=%d
             ORDER BY intervention_date DESC, id DESC LIMIT 1", (int) $machine->id ) );

        $task = null;
        if ( $task_id ) {
            $task = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['tasks']} WHERE id=%d", (int) $task_id ) );
            // La tarea solo aporta datos si es de esta misma máquina.
            if ( $task && (int) $task->machine_id !== (int) $machine->id ) $task = null;
        }

        return [
            'machine' => $machine,
            'company' => $company,
            'city'    => $city,
            'last'    => $last,
            'task'    => $task,
            'user'    => is_user_logged_in() ? wp_get_current_user() : null,
        ];
    }

    /** Lee una columna de una fila que puede no existir o venir en NULL. */
    private static function col( $row, $field ) {
        return ( $row && isset( $row->$field ) && $row->$field !== null ) ? (string) $row->$field : '';
    }

    /**
     * Dato de sucursal con herencia: si la sucursal lo tiene vacío, se usa el de
     * la empresa (decisión del usuario). El nombre y el código NO heredan, porque
     * la sucursal siempre tiene los suyos y heredarlos confundiría.
     */
    private static function city_col( $ctx, $field ) {
        $v = self::col( $ctx['city'], $field );
        if ( $v !== '' ) return $v;
        return self::col( $ctx['company'], $field );
    }

    private static function prefill_value( $source, $ctx ) {
        $source = (string) $source;

        // Texto fijo escrito por el administrador: no depende de ningún dato.
        if ( strpos( $source, 'literal:' ) === 0 ) return substr( $source, 8 );

        $m    = $ctx['machine'];
        $task = $ctx['task'];
        $user = $ctx['user'];
        $last = $ctx['last'];

        switch ( $source ) {
            // -- Máquina ------------------------------------------------------
            case 'machine_code':              return self::col( $m, 'machine_code' );
            case 'brand':                     return self::col( $m, 'brand' );
            case 'model':                     return self::col( $m, 'model' );
            case 'serial':                    return self::col( $m, 'serial' );
            case 'contact':                   return self::col( $m, 'contact' );
            case 'current_hourmeter':         return (string) ( 0 + $m->current_hourmeter );
            case 'scheduled_hours_monthly':   return (string) ( 0 + $m->scheduled_hours_monthly );
            case 'next_maintenance_date':     return self::col( $m, 'next_maintenance_date' );
            case 'maintenance_interval_days': return self::col( $m, 'maintenance_interval_days' );
            case 'status':                    return self::col( $m, 'status' );
            case 'notes':                     return self::col( $m, 'notes' );

            // -- Empresa ------------------------------------------------------
            case 'company_name':           return self::col( $ctx['company'], 'name' );
            case 'company_code':           return self::col( $ctx['company'], 'code' );
            case 'company_contact_name':   return self::col( $ctx['company'], 'contact_name' );
            case 'company_contact_role':   return self::col( $ctx['company'], 'contact_role' );
            case 'company_contact_phone':  return self::col( $ctx['company'], 'contact_phone' );
            case 'company_contact_mobile': return self::col( $ctx['company'], 'contact_mobile' );
            case 'company_contact_email':  return self::col( $ctx['company'], 'contact_email' );
            case 'company_contact2_name':  return self::col( $ctx['company'], 'contact2_name' );
            case 'company_contact2_phone': return self::col( $ctx['company'], 'contact2_phone' );
            case 'company_contact2_email': return self::col( $ctx['company'], 'contact2_email' );
            case 'company_address':        return self::col( $ctx['company'], 'address' );
            case 'company_area':           return self::col( $ctx['company'], 'area' );
            case 'company_access_notes':   return self::col( $ctx['company'], 'access_notes' );
            case 'company_tax_id':         return self::col( $ctx['company'], 'tax_id' );
            case 'company_legal_name':     return self::col( $ctx['company'], 'legal_name' );
            case 'company_billing_email':  return self::col( $ctx['company'], 'billing_email' );
            case 'company_payment_terms':  return self::col( $ctx['company'], 'payment_terms' );

            // -- Sucursal (hereda de la empresa si está vacío) -----------------
            case 'city_name':           return self::col( $ctx['city'], 'name' );
            case 'city_code':           return self::col( $ctx['city'], 'code' );
            case 'city_contact_name':   return self::city_col( $ctx, 'contact_name' );
            case 'city_contact_role':   return self::city_col( $ctx, 'contact_role' );
            case 'city_contact_phone':  return self::city_col( $ctx, 'contact_phone' );
            case 'city_contact_mobile': return self::city_col( $ctx, 'contact_mobile' );
            case 'city_contact_email':  return self::city_col( $ctx, 'contact_email' );
            case 'city_contact2_name':  return self::city_col( $ctx, 'contact2_name' );
            case 'city_contact2_phone': return self::city_col( $ctx, 'contact2_phone' );
            case 'city_contact2_email': return self::city_col( $ctx, 'contact2_email' );
            case 'city_address':        return self::city_col( $ctx, 'address' );
            case 'city_area':           return self::city_col( $ctx, 'area' );
            case 'city_access_notes':   return self::city_col( $ctx, 'access_notes' );

            // -- Última intervención ------------------------------------------
            case 'last_hourmeter':         return $last ? (string) ( 0 + $last->hourmeter ) : '';
            case 'last_intervention_date': return self::col( $last, 'intervention_date' );
            case 'last_technician':        return self::col( $last, 'technician' );
            case 'last_maintenance_type':  return self::col( $last, 'maintenance_type' );
            case 'days_since_last':
                $d = self::col( $last, 'intervention_date' );
                if ( ! $d ) return '';
                $diff = floor( ( strtotime( current_time( 'Y-m-d' ) ) - strtotime( $d ) ) / DAY_IN_SECONDS );
                return (string) max( 0, (int) $diff );

            // -- Tarea y usuario ----------------------------------------------
            case 'task_title':    return self::col( $task, 'title' );
            case 'task_notes':    return self::col( $task, 'notes' );
            case 'task_due_date': return self::col( $task, 'due_date' );
            case 'user_name':     return $user ? (string) $user->display_name : '';
            case 'user_email':    return $user ? (string) $user->user_email : '';
            case 'today':         return current_time( 'Y-m-d' );
            case 'now_time':      return current_time( 'H:i' );
        }
        return '';
    }

    /**
     * Propone un prellenado a partir de lo que el formato ya sabe capturar.
     * Es lo que faltaba en la v2.1: el plugin conocía el mapeo de captura pero
     * nunca lo copiaba al de prellenado, así que el autorrelleno nacía vacío.
     */
    public static function suggest_prefill( $cfg ) {
        $cfg = self::normalize( $cfg );

        // Destino de captura -> fuente equivalente para prellenar.
        $pairs = [
            'machine'    => 'machine_code',
            'contact'    => 'contact',
            'date'       => 'today',
            'technician' => 'user_name',
            'hourmeter'  => 'current_hourmeter',
        ];

        $out = [];
        foreach ( $pairs as $target => $source ) {
            $slug = $cfg['fields'][ $target ] ?? '';
            if ( $slug !== '' ) $out[ $slug ] = $source;
        }
        return $out;
    }

    // =========================================================================
    // Página «Máquinas → Formatos»
    // =========================================================================

    public static function page_forms() {
        if ( ! current_user_can( 'edit_others_posts' ) ) wp_die( 'Sin permisos.' );

        $edit = isset( $_GET['form'] ) ? (int) $_GET['form'] : 0;
        if ( $edit ) return self::page_edit( $edit );

        $all       = self::all();
        $available = self::forminator_forms();

        CMH_Admin::page_header( 'Formatos', [ [ 'label' => 'Formatos' ] ] );

        echo '<div class="cmh-hero-block"><div>'
            . '<div class="cmh-kicker">Integración</div>'
            . '<h2>Formatos de Forminator vinculados</h2>'
            . '<p>Qué formularios se capturan, qué campo es qué, y con qué datos llegan prellenados.</p>'
            . '</div></div>';

        if ( ! self::forminator_available() ) {
            echo '<div class="cmh-note" style="border-left:4px solid #dba617;margin-bottom:16px">'
                . 'No se pudo hablar con Forminator, así que no hay lista de formularios ni de campos: '
                . 'los slugs se escriben a mano (por ejemplo <code>text-14</code>). Todo lo demás funciona igual.</div>';
        }

        echo '<div class="cmh-layout"><div class="cmh-main"><div class="cmh-panel">'
            . '<h2>Formatos vinculados <small style="font-weight:400;font-size:13px;color:#646970">— ' . count( $all ) . '</small></h2>'
            . '<table class="widefat cmh"><thead><tr>'
            . '<th>Formato</th><th>ID</th><th>Tipo por defecto</th><th>Página</th><th>Estado</th><th></th>'
            . '</tr></thead><tbody>';

        foreach ( $all as $id => $cfg ) {
            $broken = self::broken_fields( $id, $cfg );
            $url    = CMH_Integration::form_url( $id );
            echo '<tr>'
                . '<td><strong>' . esc_html( $cfg['label'] ?: ( 'Formulario ' . $id ) ) . '</strong>'
                . ( $broken ? '<br><span class="cmh-badge" style="background:#fce8e8;color:#d63638">'
                    . count( $broken ) . ' campo(s) que ya no existen</span>' : '' )
                . '</td>'
                . '<td><code>' . intval( $id ) . '</code></td>'
                . '<td>' . esc_html( self::maintenance_types()[ $cfg['maintenance_type'] ] ?? '—' )
                . ( $cfg['type_field'] ? ' <span style="font-size:11px;color:#646970">(lo decide ' . esc_html( $cfg['type_field'] ) . ')</span>' : '' )
                . '</td>'
                . '<td style="font-size:12px">' . ( $url
                    ? '<a target="_blank" rel="noopener" href="' . esc_url( $url ) . '">Ver</a>'
                    : '<span style="color:#d63638">Sin página</span>' ) . '</td>'
                . '<td>' . ( $cfg['enabled']
                    ? '<span class="cmh-badge" style="background:#e6f4ea;color:#1a6630">Activo</span>'
                    : '<span class="cmh-badge" style="background:#f0f0f1;color:#3c434a">Inactivo</span>' ) . '</td>'
                . '<td style="display:flex;gap:6px;flex-wrap:wrap">'
                . '<a class="button button-small" href="' . esc_url( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $id ] ) ) . '">Editar</a>'
                . self::mini_form( 'cm_toggle_form_map', $id, $cfg['enabled'] ? 'Desactivar' : 'Activar' )
                . self::mini_form( 'cm_delete_form_map', $id, 'Eliminar', '¿Eliminar la configuración de este formato? Los envíos dejarán de capturarse.' )
                . '</td></tr>';
        }
        if ( ! $all ) echo '<tr><td colspan="6"><em style="color:#646970">Sin formatos vinculados.</em></td></tr>';
        echo '</tbody></table></div></div>';

        // ── Vincular uno nuevo ────────────────────────────────────────────────
        echo '<div class="cmh-side"><div class="cmh-panel"><h2>Vincular formato nuevo</h2>';
        CMH_Admin::form_start( 'cm_save_form_map' );
        echo '<input type="hidden" name="is_new" value="1">';

        $free = array_diff_key( $available, $all );
        if ( $free ) {
            echo '<label>Formulario de Forminator<select name="form_id" required>'
                . '<option value="">— Seleccionar —</option>';
            foreach ( $free as $id => $name )
                echo '<option value="' . intval( $id ) . '">' . esc_html( $name . ' (' . $id . ')' ) . '</option>';
            echo '</select></label>'
                . '<p style="font-size:12px;color:#646970;margin:6px 0 12px">Al guardar se abre la pantalla de mapeo con los campos del formulario ya sugeridos.</p>';
        } else {
            echo '<label>ID del formulario<input type="number" name="form_id" min="1" required placeholder="231"></label>'
                . '<p style="font-size:12px;color:#646970;margin:6px 0 12px">'
                . ( $available ? 'Todos los formularios detectados ya están vinculados.' : 'Escribe el ID que aparece en Forminator.' )
                . '</p>';
        }
        echo '<button class="button button-primary">Vincular y mapear</button></form></div>';

        // ── Duplicar ──────────────────────────────────────────────────────────
        if ( $all ) {
            echo '<div class="cmh-panel"><h2>Duplicar configuración</h2>'
                . '<p style="font-size:12px;color:#646970;margin:-6px 0 10px">Copia el mapeo completo de un formato a otro formulario. Útil cuando el nuevo se parece a uno que ya funciona.</p>';
            CMH_Admin::form_start( 'cm_duplicate_form_map' );
            echo '<label>Copiar de<select name="from" required>';
            foreach ( $all as $id => $cfg )
                echo '<option value="' . intval( $id ) . '">' . esc_html( ( $cfg['label'] ?: $id ) . ' (' . $id . ')' ) . '</option>';
            echo '</select></label>'
                . '<label>Al formulario con ID<input type="number" name="to" min="1" required placeholder="231"></label>'
                . '<button class="button button-primary">Duplicar</button></form></div>';
        }

        echo '</div></div>';
        CMH_Admin::page_footer();
    }

    /** Formulario mínimo de una sola acción sobre un formato. */
    private static function mini_form( $action, $form_id, $label, $confirm = '' ) {
        $onsub = $confirm ? ' onsubmit="return confirm(' . esc_attr( json_encode( $confirm ) ) . ')"' : '';
        $style = $action === 'cm_delete_form_map' ? ' style="color:#d63638;border-color:#d63638"' : '';
        return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $onsub . '>'
            . '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
            . '<input type="hidden" name="form_id" value="' . intval( $form_id ) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . wp_create_nonce( 'cmh_action' ) . '">'
            . '<button class="button button-small"' . $style . '>' . esc_html( $label ) . '</button></form>';
    }

    // =========================================================================
    // Pantalla de mapeo de un formato
    // =========================================================================

    private static function page_edit( $form_id ) {
        $cfg    = self::get( $form_id );
        $is_new = ! $cfg;
        if ( $is_new ) {
            $cfg           = self::blank();
            $cfg['fields'] = self::suggest_mapping( $form_id );
            $names         = self::forminator_forms();
            $cfg['label']  = $names[ $form_id ] ?? ( 'Formulario ' . $form_id );
        }

        $fields = self::forminator_fields( $form_id );
        $broken = self::broken_fields( $form_id, $cfg );
        $back   = CMH_Admin::admin_url( CMH_SLUG . '-forms' );

        CMH_Admin::page_header( $cfg['label'] ?: ( 'Formulario ' . $form_id ), [
            [ 'label' => 'Formatos', 'url' => $back ],
            [ 'label' => $cfg['label'] ?: ( 'Formulario ' . $form_id ) ],
        ] );

        if ( $is_new ) {
            echo '<div class="cmh-note" style="border-left:4px solid #2271b1;margin-bottom:16px">'
                . 'Formato nuevo. ' . ( $fields
                    ? 'Los campos vienen <strong>sugeridos</strong> por el nombre de cada campo del formulario: revísalos antes de guardar.'
                    : 'No se pudieron leer los campos del formulario, así que hay que escribir los slugs a mano.' )
                . '</div>';
        }

        if ( $broken ) {
            echo '<div class="cmh-note" style="border-left:4px solid #d63638;margin-bottom:16px">'
                . '<strong>Hay campos mapeados que ya no existen en el formulario.</strong> '
                . 'Forminator renumera los slugs cuando se borra y se vuelve a crear un campo, y un campo perdido llega vacío sin avisar. Revisa: <code>'
                . esc_html( implode( '</code>, <code>', array_values( $broken ) ) ) . '</code>.</div>';
        }

        echo '<div class="cmh-layout"><div class="cmh-main">';

        CMH_Admin::form_start( 'cm_save_form_map' );
        echo '<input type="hidden" name="form_id" value="' . intval( $form_id ) . '">'
            . '<input type="hidden" name="redirect_to" value="' . esc_url( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $form_id ] ) ) . '">';

        // ── Datos generales ───────────────────────────────────────────────────
        echo '<div class="cmh-panel"><h2>Datos del formato</h2><div class="cmh-form-grid">'
            . '<label>Nombre <em>*</em><input name="label" value="' . esc_attr( $cfg['label'] ) . '" required></label>'
            . '<label>Etiqueta interna <span class="cmh-optional">(form_type)</span>'
            . '<input name="form_type" value="' . esc_attr( $cfg['form_type'] ) . '" placeholder="combustion"></label>'
            . '<label>Tipo de mantenimiento por defecto<select name="maintenance_type">';
        foreach ( self::maintenance_types() as $k => $v )
            echo '<option value="' . esc_attr( $k ) . '" ' . selected( $cfg['maintenance_type'], $k, false ) . '>' . esc_html( $v ) . '</option>';
        echo '</select></label>'
            . '<label>Página donde está el formulario<input type="url" name="page_url" value="' . esc_attr( $cfg['page_url'] ) . '" placeholder="' . esc_attr( CMH_Integration::detect_form_url( $form_id ) ?: 'https://tusitio.com/formato-…' ) . '"></label>'
            . '</div>'
            . '<label style="margin-top:10px"><input type="checkbox" name="enabled" value="1" ' . checked( $cfg['enabled'], 1, false ) . '> '
            . 'Capturar los envíos de este formulario</label>'
            . '<p style="font-size:12px;color:#646970;margin:6px 0 0">La página se usa para abrir el formato prellenado desde una tarea. Vacío = se detecta sola.</p>'
            . '</div>';

        // ── Captura ───────────────────────────────────────────────────────────
        echo '<div class="cmh-panel"><h2>Qué se guarda de cada envío</h2>'
            . '<p style="font-size:12px;color:#646970;margin:-8px 0 12px">Cada dato del sistema se toma del campo que elijas. Lo que dejes vacío simplemente no se guarda.</p>'
            . '<table class="widefat cmh"><thead><tr><th style="width:32%">Dato</th><th>Campo del formulario</th></tr></thead><tbody>';
        foreach ( self::capture_targets() as $key => $meta ) {
            echo '<tr><td><strong>' . esc_html( $meta['label'] ) . '</strong>'
                . ( $meta['req'] ? ' <em style="color:#d63638">*</em>' : '' )
                . ( $meta['hint'] ? '<br><span style="font-size:11px;color:#646970">' . esc_html( $meta['hint'] ) . '</span>' : '' )
                . '</td><td>' . self::field_input( 'fields[' . $key . ']', $cfg['fields'][ $key ] ?? '', $fields, $meta['req'] ) . '</td></tr>';
        }
        echo '</tbody></table></div>';

        // ── Reglas del tipo de mantenimiento ─────────────────────────────────
        echo '<div class="cmh-panel"><h2>Reglas del tipo de mantenimiento</h2>'
            . '<p style="font-size:12px;color:#646970;margin:-8px 0 12px">Se evalúan <strong>de arriba abajo y gana la primera que se cumpla</strong>. '
            . 'Si ninguna se cumple, queda el tipo por defecto del formato («' . esc_html( self::maintenance_types()[ $cfg['maintenance_type'] ] ?? '—' ) . '», arriba). '
            . 'Marcar «avería» descuenta disponibilidad automáticamente.</p>';
        self::rule_rows( $cfg['type_rules'], $fields );
        echo '<p style="font-size:12px;color:#646970;margin:10px 0 0">Los operadores <em>está vacío</em> y <em>no está vacío</em> ignoran la columna del valor. '
            . '<em>Es mayor que</em> y <em>es menor que</em> comparan números: sirven, por ejemplo, para marcar avería cuando las horas de parada superan cero.</p>'
            . '</div>';

        // ── Sistema / falla ───────────────────────────────────────────────────
        echo '<div class="cmh-panel"><h2>Traducción del sistema / falla</h2>'
            . '<p style="font-size:12px;color:#646970;margin:-8px 0 12px">Traduce lo que dice el formulario a la taxonomía del plugin, que es la que alimenta «Averías por sistema». '
            . 'Si un valor no está en la tabla se intenta reconocer solo y, si no existe, se agrega a la lista. Si el formato no trae sistema, simplemente no se muestra.</p>';
        self::map_rows( 'system_map', $cfg['system_map'], CMH_Admin::failure_systems(), 'Valor en el formulario', 'Sistema del plugin' );
        echo '</div>';

        // ── v2.9 — Tipo de mantenimiento preventivo ──────────────────────────
        echo '<div class="cmh-panel"><h2>Traducción del tipo de mantenimiento preventivo</h2>'
            . '<p style="font-size:12px;color:#646970;margin:-8px 0 12px">Funciona igual que los sistemas: elige arriba, en «Captura», qué campo trae el tipo (250H, 500H…). '
            . 'Si el valor del formulario se escribe distinto al de la lista, tradúcelo aquí; si no, se reconoce solo y, si no existe, se agrega a la lista. '
            . 'Un formato que no lo traiga simplemente no lo muestra. Si lo trae, la intervención queda como <strong>Preventivo</strong>, salvo que las reglas la hayan marcado como avería.</p>';
        self::map_rows( 'level_map', $cfg['level_map'], CMH_Taxonomy::mlevel_labels(), 'Valor en el formulario', 'Tipo de mantenimiento' );
        echo '</div>';

        // ── Autorrelleno ──────────────────────────────────────────────────────
        echo '<div class="cmh-panel"><h2>Qué llega prellenado</h2>'
            . '<p style="font-size:12px;color:#646970;margin:-8px 0 12px">Cuando el formato se abre desde una tarea o desde la ficha de la máquina, estos campos llegan llenos. '
            . 'Elige exactamente qué campo recibe qué dato: nada se adivina. Los datos de sucursal que estén vacíos heredan los de la empresa.</p>';
        self::prefill_rows( $cfg['prefill'], $fields );
        echo '<p style="font-size:12px;color:#646970;margin:10px 0 0">¿Prefieres empezar de una base? '
            . 'El botón <strong>Sugerir prellenado</strong> (abajo, junto a Guardar) rellena la tabla a partir del mapeo de captura que ya definiste arriba, sin pisar lo que hayas puesto.</p>'
            . '</div>';

        echo '<p><button class="button button-primary">Guardar mapeo</button> '
            . '<button class="button" name="suggest_prefill" value="1">Sugerir prellenado</button> '
            . '<a class="button" href="' . esc_url( $back ) . '">Volver</a></p></form>';

        echo '</div><div class="cmh-side">';

        // ── Probador ──────────────────────────────────────────────────────────
        echo '<div class="cmh-panel"><h2>Probador de mapeo</h2>';
        if ( $is_new ) {
            echo '<p style="font-size:13px;color:#646970;margin:0">Guarda el mapeo para poder probarlo.</p>';
        } else {
            echo '<p style="font-size:12px;color:#646970;margin:-6px 0 10px">Toma el <strong>último envío real</strong> de este formulario y muestra qué extraería el plugin. No crea ni modifica nada.</p>';
            self::render_tester( $form_id, $cfg );
        }
        echo '</div>';

        // ── Campos del formulario, como referencia ────────────────────────────
        if ( $fields ) {
            echo '<div class="cmh-panel"><h2>Campos del formulario</h2>'
                . '<table class="widefat cmh"><thead><tr><th>Slug</th><th>Etiqueta</th></tr></thead><tbody>';
            foreach ( $fields as $slug => $label )
                echo '<tr><td><code>' . esc_html( $slug ) . '</code></td><td style="font-size:12px">' . esc_html( $label ) . '</td></tr>';
            echo '</tbody></table></div>';
        }

        echo '</div></div>';
        CMH_Admin::page_footer();
    }

    /**
     * Selector de campo. Con catálogo, un <select>; sin catálogo, texto libre.
     * Un slug guardado que ya no existe se conserva y se marca, en vez de perderse
     * silenciosamente al guardar.
     */
    private static function field_input( $name, $current, $fields, $required = false ) {
        $req = $required ? ' required' : '';
        if ( ! $fields ) {
            return '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $current ) . '" placeholder="text-14"' . $req . '>';
        }

        $html = '<select name="' . esc_attr( $name ) . '"' . $req . '><option value="">— Ninguno —</option>';
        foreach ( $fields as $slug => $label ) {
            $html .= '<option value="' . esc_attr( $slug ) . '" ' . selected( $current, $slug, false ) . '>'
                . esc_html( $slug . ' — ' . CMH_Charts::truncate( $label, 45 ) ) . '</option>';
        }
        if ( $current !== '' && ! isset( $fields[ $current ] ) ) {
            $html .= '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current ) . ' — ya no existe</option>';
        }
        return $html . '</select>';
    }

    /**
     * Filas «valor del formulario → opción del plugin».
     * Se pintan las existentes más tres vacías: al guardar se conservan las llenas.
     * Sin JavaScript a propósito, que es como funciona el resto del panel.
     */
    private static function map_rows( $name, $current, $options, $left, $right ) {
        $rows = [];
        foreach ( (array) $current as $k => $v ) $rows[] = [ $k, $v ];
        for ( $i = 0; $i < 20; $i++ ) $rows[] = [ '', '' ];

        echo '<table class="widefat cmh"><thead><tr><th style="width:50%">' . esc_html( $left ) . '</th><th>' . esc_html( $right ) . '</th></tr></thead><tbody>';
        foreach ( $rows as $i => $row ) {
            echo '<tr><td><input type="text" name="' . esc_attr( $name ) . '[' . $i . '][k]" value="' . esc_attr( $row[0] ) . '" placeholder="Como aparece en el formulario"></td>'
                . '<td><select name="' . esc_attr( $name ) . '[' . $i . '][v]"><option value="">— Ignorar —</option>';
            foreach ( $options as $ok => $ov )
                echo '<option value="' . esc_attr( $ok ) . '" ' . selected( $row[1], $ok, false ) . '>' . esc_html( $ov ) . '</option>';
            echo '</select></td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Filas «campo del formulario → fuente de dato» para el autorrelleno. */
    /**
     * Tabla de reglas del tipo de mantenimiento. Se evalúan de arriba abajo y
     * gana la primera que se cumpla; si ninguna lo hace, aplica el tipo por
     * defecto del formato.
     */
    private static function rule_rows( $current, $fields ) {
        $rows = [];
        foreach ( (array) $current as $r ) $rows[] = $r;
        for ( $i = 0; $i < 15; $i++ ) $rows[] = [ 'field' => '', 'op' => 'equals', 'value' => '', 'type' => '' ];

        echo '<table class="widefat cmh"><thead><tr>'
            . '<th style="width:34px">#</th><th>Si el campo…</th><th style="width:150px">…cumple que…</th>'
            . '<th style="width:200px">…este valor</th><th style="width:150px">entonces el tipo es</th>'
            . '</tr></thead><tbody>';

        foreach ( $rows as $i => $r ) {
            $field = $r['field'] ?? '';
            $op    = $r['op']    ?? 'equals';
            $value = $r['value'] ?? '';
            $type  = $r['type']  ?? '';

            echo '<tr><td style="color:#646970">' . ( $i + 1 ) . '</td>'
                . '<td>' . self::field_input( 'rules[' . $i . '][field]', $field, $fields ) . '</td>'
                . '<td><select name="rules[' . $i . '][op]" class="cmh-rule-op">';
            foreach ( self::rule_operators() as $ok => $ov )
                echo '<option value="' . esc_attr( $ok ) . '" data-unary="' . ( $ov['unary'] ? '1' : '0' ) . '" '
                    . selected( $op, $ok, false ) . '>' . esc_html( $ov['label'] ) . '</option>';
            echo '</select></td>'
                . '<td><input type="text" name="rules[' . $i . '][value]" value="' . esc_attr( $value ) . '" '
                . 'class="cmh-rule-value" placeholder="valor a comparar" style="width:100%"></td>'
                . '<td><select name="rules[' . $i . '][type]"><option value="">— Ninguno —</option>';
            foreach ( self::maintenance_types() as $tk => $tv )
                echo '<option value="' . esc_attr( $tk ) . '" ' . selected( $type, $tk, false ) . '>' . esc_html( $tv ) . '</option>';
            echo '</select></td></tr>';
        }
        echo '</tbody></table>';
    }

    /**
     * Tabla de autorrelleno. Cada fila dice qué campo del formulario recibe qué
     * dato. La fuente «Texto fijo» habilita el cuadro de la derecha para escribir
     * un valor que no depende de ningún dato.
     */
    private static function prefill_rows( $current, $fields ) {
        $rows = [];
        foreach ( (array) $current as $slug => $source ) {
            $literal = strpos( (string) $source, 'literal:' ) === 0;
            $rows[]  = [
                'slug'   => $slug,
                'source' => $literal ? 'literal' : $source,
                'text'   => $literal ? substr( $source, 8 ) : '',
            ];
        }
        for ( $i = 0; $i < 30; $i++ ) $rows[] = [ 'slug' => '', 'source' => '', 'text' => '' ];

        echo '<table class="widefat cmh"><thead><tr>'
            . '<th style="width:40%">Campo del formulario</th><th>Se llena con</th>'
            . '<th style="width:26%">Texto fijo</th></tr></thead><tbody>';

        foreach ( $rows as $i => $row ) {
            echo '<tr><td>' . self::field_input( 'prefill[' . $i . '][k]', $row['slug'], $fields ) . '</td>'
                . '<td><select name="prefill[' . $i . '][v]" class="cmh-prefill-source"><option value="">— Nada —</option>';

            foreach ( self::prefill_sources() as $group => $items ) {
                echo '<optgroup label="' . esc_attr( $group ) . '">';
                foreach ( $items as $sk => $sv )
                    echo '<option value="' . esc_attr( $sk ) . '" ' . selected( $row['source'], $sk, false ) . '>' . esc_html( $sv ) . '</option>';
                echo '</optgroup>';
            }
            echo '<optgroup label="Otro">'
                . '<option value="literal" ' . selected( $row['source'], 'literal', false ) . '>Texto fijo que escribo aquí →</option>'
                . '</optgroup></select></td>'
                . '<td><input type="text" name="prefill[' . $i . '][t]" value="' . esc_attr( $row['text'] ) . '" '
                . 'class="cmh-prefill-literal" placeholder="solo si eliges «Texto fijo»" style="width:100%"></td>'
                . '</tr>';
        }
        echo '</tbody></table>';
    }

    /** Resultado del probador: qué extraería el plugin del último envío real. */
    private static function render_tester( $form_id, $cfg ) {
        $data = self::forminator_last_entry( $form_id );
        if ( ! $data ) {
            echo '<p style="font-size:13px;color:#646970;margin:0">No hay envíos de este formulario para probar '
                . ( self::forminator_available() ? '(o Forminator no los devolvió).' : '— Forminator no está disponible.' ) . '</p>';
            return;
        }

        $parsed = CMH_Integration::parse_entry( $form_id, $data, $cfg );

        echo '<table class="widefat cmh"><tbody>';
        foreach ( [
            'machine_code'     => 'Código de máquina',
            'machine_found'    => '¿Existe la máquina?',
            'intervention_date'=> 'Fecha',
            'maintenance_type' => 'Tipo',
            'affects'          => '¿Descuenta disponibilidad?',
            'hourmeter'        => 'Horómetro',
            'worked_hours'     => 'Horas trabajadas',
            'downtime_hours'   => 'Horas de parada',
            'failure_system'   => 'Sistema',
            'mtto_level'       => 'Tipo de mtto. preventivo',
            'technician'       => 'Técnico',
            'cost'             => 'Costo',
        ] as $k => $label ) {
            $v = $parsed[ $k ] ?? '';
            if ( $k === 'machine_found' ) $v = $parsed['machine_found'] ? 'Sí' : 'NO — no se registraría';
            if ( $k === 'affects' )       $v = $parsed['affects'] ? 'Sí' : 'No';
            if ( $k === 'mtto_level' )    $v = CMH_Taxonomy::mlevel_label( $v );
            if ( $k === 'failure_system' ) $v = CMH_Taxonomy::systems_label( $v );
            $color = ( $k === 'machine_found' && ! $parsed['machine_found'] ) ? 'color:#d63638;font-weight:600' : '';
            echo '<tr><td style="width:48%;font-size:12px;color:#646970">' . esc_html( $label ) . '</td>'
                . '<td style="' . $color . '">' . esc_html( $v === '' ? '—' : (string) $v ) . '</td></tr>';
        }
        echo '</tbody></table>';

        if ( ! empty( $parsed['warnings'] ) ) {
            echo '<div class="cmh-note" style="border-left:4px solid #dba617;margin-top:10px;font-size:12px">'
                . esc_html( implode( ' · ', $parsed['warnings'] ) ) . '</div>';
        }
    }

    // =========================================================================
    // Handlers
    // =========================================================================

    public static function save_form_map() {
        CMH_Admin::check();
        $form_id = (int) ( $_POST['form_id'] ?? 0 );
        if ( ! $form_id ) wp_die( 'Falta el ID del formulario.' );

        // Al vincular uno nuevo se guarda el esqueleto y se abre el mapeo sugerido.
        if ( ! empty( $_POST['is_new'] ) ) {
            if ( self::exists( $form_id ) ) {
                CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $form_id ] ), '', 'Ese formulario ya estaba vinculado.' );
            }
            $names = self::forminator_forms();
            $cfg   = self::blank();
            $cfg['label']   = $names[ $form_id ] ?? ( 'Formulario ' . $form_id );
            $cfg['fields']  = self::suggest_mapping( $form_id );
            // v2.2 — El prellenado nace propuesto desde el mapeo de captura, no vacío.
            $cfg['prefill'] = self::suggest_prefill( $cfg );
            self::save( $form_id, $cfg );
            CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $form_id ] ), 'Formato vinculado. Revisa el mapeo antes de usarlo.' );
        }

        $cfg = self::blank();
        $cfg['enabled']          = isset( $_POST['enabled'] ) ? 1 : 0;
        $cfg['label']            = sanitize_text_field( $_POST['label'] ?? '' );
        $cfg['form_type']        = sanitize_key( $_POST['form_type'] ?? '' ) ?: 'formato';
        $cfg['maintenance_type'] = sanitize_key( $_POST['maintenance_type'] ?? 'preventivo' );
        $cfg['page_url']         = esc_url_raw( trim( $_POST['page_url'] ?? '' ) );

        foreach ( array_keys( self::capture_targets() ) as $key ) {
            $slug = self::clean_slug( $_POST['fields'][ $key ] ?? '' );
            if ( $slug !== '' ) $cfg['fields'][ $key ] = $slug;
        }

        $cfg['system_map'] = self::collect_map( $_POST['system_map'] ?? [], array_keys( CMH_Admin::failure_systems() ) );
        $cfg['level_map']  = self::collect_map( $_POST['level_map'] ?? [], array_keys( CMH_Taxonomy::mlevel_labels() ) );
        $cfg['type_rules'] = self::collect_rules( $_POST['rules'] ?? [] );
        $cfg['prefill']    = self::collect_prefill( $_POST['prefill'] ?? [] );

        // v2.2 — «Sugerir prellenado» completa lo que falte sin pisar lo puesto.
        $suggested = 0;
        if ( ! empty( $_POST['suggest_prefill'] ) ) {
            foreach ( self::suggest_prefill( $cfg ) as $slug => $source ) {
                if ( ! isset( $cfg['prefill'][ $slug ] ) ) { $cfg['prefill'][ $slug ] = $source; $suggested++; }
            }
        }

        $warn = empty( $cfg['fields']['machine'] )
            ? 'Ojo: sin campo de máquina los envíos de este formato no se pueden registrar.' : '';

        $msg = 'Mapeo guardado.';
        if ( ! empty( $_POST['suggest_prefill'] ) ) {
            $msg = $suggested
                ? sprintf( 'Mapeo guardado y %d campo(s) de prellenado propuestos. Revísalos.', $suggested )
                : 'Mapeo guardado. No había nada nuevo que proponer: el prellenado ya cubre lo que el formato sabe capturar.';
        }

        self::save( $form_id, $cfg );
        CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $form_id ] ), $msg, $warn );
    }

    /** Reglas del tipo de mantenimiento tal como llegan del formulario. */
    private static function collect_rules( $rows ) {
        $out = [];
        foreach ( (array) $rows as $r ) {
            if ( ! is_array( $r ) ) continue;
            $out[] = [
                'field' => self::clean_slug( $r['field'] ?? '' ),
                'op'    => sanitize_key( $r['op'] ?? '' ),
                'value' => sanitize_text_field( $r['value'] ?? '' ),
                'type'  => sanitize_key( $r['type'] ?? '' ),
            ];
        }
        // clean_rules descarta las filas incompletas y valida operador y tipo.
        return self::clean_rules( $out );
    }

    /**
     * Autorrelleno tal como llega del formulario. La fuente «literal» se guarda
     * como `literal:<texto>`, que es como la lee prefill_value().
     */
    private static function collect_prefill( $rows ) {
        $valid = self::prefill_source_keys();
        $out   = [];
        foreach ( (array) $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $slug   = self::clean_slug( $row['k'] ?? '' );
            $source = sanitize_key( $row['v'] ?? '' );
            if ( $slug === '' || $source === '' ) continue;

            if ( $source === 'literal' ) {
                $text = sanitize_text_field( $row['t'] ?? '' );
                if ( $text === '' ) continue;   // texto fijo sin texto no sirve de nada
                $out[ $slug ] = 'literal:' . $text;
                continue;
            }
            if ( isset( $valid[ $source ] ) ) $out[ $slug ] = $source;
        }
        return $out;
    }
    /** Filas [k,v] del POST → mapa limpio, conservando el orden (que es prioridad). */
    private static function collect_map( $rows, $valid_values ) {
        $out = [];
        foreach ( (array) $rows as $row ) {
            $k = sanitize_text_field( $row['k'] ?? '' );
            $v = sanitize_key( $row['v'] ?? '' );
            if ( $k === '' || $v === '' ) continue;
            if ( ! in_array( $v, $valid_values, true ) ) continue;
            $out[ $k ] = $v;
        }
        return $out;
    }

    /** Los slugs de Forminator son del tipo `text-14`: nada más pasa. */
    private static function clean_slug( $v ) {
        $v = strtolower( trim( (string) $v ) );
        return preg_match( '/^[a-z0-9_\-]+$/', $v ) ? $v : '';
    }

    public static function delete_form_map() {
        CMH_Admin::check();
        self::remove( (int) ( $_POST['form_id'] ?? 0 ) );
        CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms' ), 'Formato eliminado.' );
    }

    public static function toggle_form_map() {
        CMH_Admin::check();
        $id  = (int) ( $_POST['form_id'] ?? 0 );
        $cfg = self::get( $id );
        if ( ! $cfg ) wp_die( 'Formato no encontrado.' );
        $cfg['enabled'] = empty( $cfg['enabled'] ) ? 1 : 0;
        self::save( $id, $cfg );
        CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms' ),
            $cfg['enabled'] ? 'Formato activado.' : 'Formato desactivado.' );
    }

    public static function duplicate_form_map() {
        CMH_Admin::check();
        $from = (int) ( $_POST['from'] ?? 0 );
        $to   = (int) ( $_POST['to'] ?? 0 );
        $src  = self::get( $from );
        if ( ! $src )        wp_die( 'Formato de origen no encontrado.' );
        if ( ! $to )         wp_die( 'Falta el ID de destino.' );
        if ( $to === $from ) CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms' ), '', 'El origen y el destino son el mismo formulario.' );
        if ( self::exists( $to ) ) {
            CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms' ), '', 'El formulario ' . $to . ' ya está vinculado: edítalo en vez de duplicar sobre él.' );
        }

        $names = self::forminator_forms();
        // La página NO se copia: son formularios distintos y viven en páginas distintas.
        $src['page_url'] = '';
        $src['label']    = $names[ $to ] ?? ( $src['label'] . ' (copia)' );
        self::save( $to, $src );
        CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-forms', [ 'form' => $to ] ),
            'Configuración duplicada. Revisa los campos: los slugs pueden no coincidir entre formularios.' );
    }

    /**
     * Reprocesa un envío guardado en los logs.
     *
     * Sirve cuando un envío se perdió porque el mapeo estaba mal: se corrige el
     * mapeo y se vuelve a procesar el payload original. La protección contra
     * duplicados por `e2pdf_entry_id` evita que se registre dos veces.
     */
    public static function reprocess_entry() {
        CMH_Admin::check();
        global $wpdb; $t = CMH_Core::tables();
        $log_id = (int) ( $_POST['log_id'] ?? 0 );

        $log = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['logs']} WHERE id=%d", $log_id ) );
        if ( ! $log ) wp_die( 'Registro de log no encontrado.' );

        $data = maybe_unserialize( $log->payload );
        if ( ! is_array( $data ) || ! $data ) {
            CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-integration' ), '', 'Ese registro no guardó el contenido del envío, así que no se puede reprocesar.' );
        }

        $form_id = (int) $log->form_id;
        if ( ! self::exists( $form_id ) ) {
            CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-integration' ), '', 'El formulario ' . $form_id . ' ya no está vinculado.' );
        }

        // v2.10.1 — Con la hora del envío original: con la de ahora, el PDF real
        // (de hace días) quedaba fuera de la búsqueda. created_at lo pone MySQL y su
        // zona horaria no se conoce: 12 h de margen (la remisión decide el archivo).
        $orig   = $log->created_at ? (int) strtotime( $log->created_at ) - 12 * HOUR_IN_SECONDS : 0;
        $result = CMH_Integration::process_entry( $form_id, $data, 0, 0, max( 0, $orig ) );
        $msg    = $result['created']
            ? 'Envío reprocesado: intervención #' . $result['intervention_id'] . ' creada.'
            : '';
        $warn   = $result['created'] ? '' : ( 'No se pudo reprocesar: ' . $result['message'] );
        CMH_Admin::redirect_to( CMH_Admin::admin_url( CMH_SLUG . '-integration' ), $msg, $warn );
    }
}
