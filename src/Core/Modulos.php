<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Módulos que se prenden o apagan por cliente desde el sitio master (Instalaciones de clientes → Módulos).
 * El master (la instalación principal) tiene siempre todo. En un cliente, cada módulo toma lo que diga su config
 * ('modulos' => ['stock' => false, ...]) y, si no dice nada, 'por_omision'.
 *
 * Al agregar una función nueva que NO tienen que tener todos los clientes: declararla acá con 'por_omision' => false, con sus
 * opciones de menú (claves de Core\Menu) y sus rutas (prefijos). Así llega apagada a todos y se prende por cliente.
 */
final class Modulos
{
    /**
     * 'grupo' ordena la lista en Instalaciones de clientes. 'requiere': submódulo que solo funciona con el otro prendido (si el otro está apagado, este también).
     * 'hereda': si la config del cliente no dice nada de este módulo, vale lo que diga ese otro (así un cliente que ya tenía la función entera no pierde la parte
     * que pasó a venderse aparte). Una misma ruta o una misma opción de menú puede estar en varios módulos: queda habilitada si alguno de ellos está prendido
     * (por ejemplo, la grilla de pre-facturas sirve a la planilla, a la lista pegada y a la foto).
     * @var array<string,array{nombre:string,menu:string[],rutas:string[],por_omision:bool,grupo?:string,requiere?:string,hereda?:string}>
     */
    public const LISTA = [
        'cuenta_corriente' => ['nombre' => 'Cuenta corriente, recibos y cheques', 'menu' => ['ctacte', 'recibos_nuevo', 'recibos', 'imputar', 'ctacte_ajuste', 'cheques'],
            'rutas' => ['/cuenta-corriente', '/recibos', '/cheques'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'stock' => ['nombre' => 'Stock', 'menu' => ['stock', 'stock_movimientos', 'stock_existencias', 'stock_ventas_sin_stock', 'stock_ajuste', 'stock_transferir', 'stock_depositos'],
            'rutas' => ['/stock'], 'por_omision' => true, 'grupo' => 'Stock'],
        // DECISIÓN D-185: cargar stock desde una imagen se vende aparte (necesita «Stock», no se prende solo). Sin la sección «ia» de la config no aparece en el menú.
        'stock_imagen' => ['nombre' => 'Cargar stock desde una imagen (remito, factura o conteo, lectura con IA)', 'menu' => ['stock_imagen'], 'rutas' => ['/stock/desde-imagen'],
            'por_omision' => false, 'grupo' => 'Stock', 'requiere' => 'stock'],
        'caja' => ['nombre' => 'Caja (turnos, arqueos, caja diaria)', 'menu' => ['caja', 'caja_turnos', 'caja_auditoria', 'caja_diaria'],
            'rutas' => ['/caja', '/listados/caja-diaria'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'listados' => ['nombre' => 'Listados (ventas, IVA ventas, Libro IVA Digital, estadística, rentabilidad y costos)', 'menu' => ['ventas_diarias', 'iva_ventas', 'libro_iva', 'estadistica', 'rentabilidad', 'lista_costos'],
            'rutas' => ['/listados'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'kiosco' => ['nombre' => 'Modo Kiosco', 'menu' => ['kiosco'], 'rutas' => ['/kiosco'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'cambios' => ['nombre' => 'Cambio de mercadería', 'menu' => ['cambios'], 'rutas' => ['/cambios'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'mercadopago' => ['nombre' => 'Mercado Pago (cobros e ingresos a la cuenta)', 'menu' => ['mp', 'mp_ingresos'], 'rutas' => ['/mercadopago', '/api/v1/mercadopago'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],
        'portal' => ['nombre' => 'Portal de clientes (bajan sus facturas)', 'menu' => [], 'rutas' => ['/portal'], 'por_omision' => true, 'grupo' => 'Ventas y cobranzas'],

        // DECISIÓN D-243: mandar mails con imagen a los clientes se vende aparte (llega apagado). La baja (/mails/baja) queda afuera: los enlaces ya mandados siguen andando.
        'mails_clientes' => ['nombre' => 'Mails a clientes (novedades y ofertas con imagen, a todos o a los facturados en un período)', 'menu' => ['mails_clientes'],
            'rutas' => ['/mails-clientes'], 'por_omision' => false, 'grupo' => 'Ventas y cobranzas'],

        // DECISIÓN D-154: la facturación masiva llega apagada a los clientes y se prende por cliente desde el master.
        // DECISIÓN D-166: sus tres formas de cargar se venden por separado. La grilla de pre-facturas (/facturacion-masiva, aprobar, modificar, eliminar)
        // es de las tres; subir la planilla es de la primera, pegar la lista de la segunda, la foto de la tercera y la grilla de revisión de la lista de las dos últimas.
        'facturacion_masiva' => ['nombre' => 'Subir una planilla Excel con las facturas (pre-facturas)', 'menu' => ['masiva'], 'rutas' => ['/facturacion-masiva', '/facturacion-masiva/subir', '/facturacion-masiva/planilla'],
            'por_omision' => false, 'grupo' => 'Facturación masiva'],
        'masiva_lista' => ['nombre' => 'Pegar la lista de clientes', 'menu' => ['masiva', 'masiva_pegar'],
            'rutas' => ['/facturacion-masiva', '/facturacion-masiva/pegar', '/facturacion-masiva/lista'], 'por_omision' => false, 'grupo' => 'Facturación masiva', 'hereda' => 'facturacion_masiva'],
        'masiva_foto' => ['nombre' => 'Facturar desde una foto (IA)', 'menu' => ['masiva', 'masiva_foto'],
            'rutas' => ['/facturacion-masiva', '/facturacion-masiva/foto', '/facturacion-masiva/lista'], 'por_omision' => false, 'grupo' => 'Facturación masiva', 'hereda' => 'facturacion_masiva'],

        // DECISIÓN D-167: compras se vende por partes. 'compras' es la base (proveedores, cargar compras y gastos, a pagar, centros y conceptos para clasificar, subdiario de IVA compras);
        // las demás partes la necesitan y, si el cliente ya tenía compras, siguen prendidas hasta que se apaguen a mano.
        'compras' => ['nombre' => 'Compras y gastos (proveedores, carga, a pagar, centros de costos, IVA compras)',
            'menu' => ['compras', 'compras_gasto', 'compras_nueva', 'compras_lista', 'compras_apagar', 'compras_iva', 'proveedores', 'compras_centros'],
            'rutas' => ['/compras'], 'por_omision' => false, 'grupo' => 'Compras y gastos'],
        'compras_pagos' => ['nombre' => 'Órdenes de pago y cuenta corriente de proveedores', 'menu' => ['compras_pagos', 'compras_cuenta'],
            'rutas' => ['/compras/pagos', '/compras/proveedores/cuenta'], 'por_omision' => false, 'grupo' => 'Compras y gastos', 'requiere' => 'compras', 'hereda' => 'compras'],
        'compras_analisis' => ['nombre' => 'Análisis de gastos y resultado del mes', 'menu' => ['compras_analisis', 'compras_resultado'],
            'rutas' => ['/compras/analisis', '/compras/resultado'], 'por_omision' => false, 'grupo' => 'Compras y gastos', 'requiere' => 'compras', 'hereda' => 'compras'],
        'compras_presupuesto' => ['nombre' => 'Presupuesto mensual por centro (presupuesto contra real)', 'menu' => ['compras_presupuesto'],
            'rutas' => ['/compras/presupuesto', '/compras/centros/presupuesto', '/compras/centros/copiar'], 'por_omision' => false, 'grupo' => 'Compras y gastos',
            'requiere' => 'compras', 'hereda' => 'compras'],
        'compras_qr' => ['nombre' => 'Cargar la factura desde el QR', 'menu' => ['compras_qr'], 'rutas' => ['/compras/qr'], 'por_omision' => false,
            'grupo' => 'Compras y gastos', 'requiere' => 'compras', 'hereda' => 'compras'],
        'compras_arca' => ['nombre' => 'Mis Comprobantes de ARCA y Libro IVA Digital de compras', 'menu' => ['compras_arca'],
            'rutas' => ['/compras/mis-comprobantes', '/compras/desde-arca', '/compras/iva/libro'], 'por_omision' => false, 'grupo' => 'Compras y gastos',
            'requiere' => 'compras', 'hereda' => 'compras'],
        // DECISIÓN D-172: módulo nuevo, sin heredar de compras (se vende aparte). Funciona sin IA; con la sección «ia» de la config lee cada factura.
        'compras_subir' => ['nombre' => 'Subir facturas de compra (fotos o PDF, lectura con IA)', 'menu' => ['compras_subidas'], 'rutas' => ['/compras/subidas'],
            'por_omision' => false, 'grupo' => 'Compras y gastos', 'requiere' => 'compras'],

        // DECISIÓN D-175: créditos personales (venta en cuotas con financiación propia) se vende aparte; llega apagado a todos los clientes.
        'creditos' => ['nombre' => 'Créditos personales (venta en cuotas, planes, límite de crédito y garantes)',
            'menu' => ['creditos', 'creditos_simulador', 'creditos_limites', 'creditos_planes', 'creditos_config'], 'rutas' => ['/creditos'],
            'por_omision' => false, 'grupo' => 'Créditos personales'],
        // DECISIÓN D-200: conciliar el extracto del banco se vende aparte (llega apagado). Mercado Pago será otra parte del mismo grupo.
        'conciliacion_banco' => ['nombre' => 'Conciliar el extracto del banco (Excel o CSV; el PDF se lee con IA)', 'menu' => ['conciliacion'], 'rutas' => ['/conciliacion'],
            'por_omision' => false, 'grupo' => 'Bancos y conciliación'],
        // DECISIÓN D-219: asignar los cobros de Mercado Pago a los clientes que deben se vende aparte (llega apagado). Sin IA; la IA (entrega 2) pedirá además lecturas.
        'mp_asignar' => ['nombre' => 'Cobros de Mercado Pago a deudores (bandeja, memoria de pagadores y recibo con un toque)', 'menu' => ['mp_asignar'],
            'rutas' => ['/mercadopago/asignar'], 'por_omision' => false, 'grupo' => 'Bancos y conciliación', 'requiere' => 'mercadopago'],

        'agente' => ['nombre' => 'Agente de sincronización con el VFP', 'menu' => ['agente'], 'rutas' => ['/agente', '/api/v1/vfp', '/api/v1/ping'], 'por_omision' => false, 'grupo' => 'Sistema'],
        // DECISIÓN D-76: soporte prendido por omisión en todos los clientes; se apaga por cliente desde el master.
        // DECISIÓN D-197: la lista de precios del proveedor → costos se vende aparte (el Excel con títulos no usa IA; PDF y fotos sí). Apagada por omisión.
        'lista_proveedor' => ['nombre' => 'Lista de precios del proveedor → costos (Excel, PDF o fotos; con IA)', 'menu' => ['articulos_lista_proveedor'],
            'rutas' => ['/articulos/lista-proveedor'], 'por_omision' => false, 'grupo' => 'Inteligencia artificial'],
        // DECISIÓN D-194: IA incluida = el cliente usa la IA con la clave de O&S, pidiéndola al master, que descuenta lecturas. Apagada por omisión.
        'ia' => ['nombre' => 'IA incluida (lecturas con la clave de O&S; el cupo se da en Sistema → IA de los clientes)', 'menu' => ['ia'], 'rutas' => ['/sistema/ia'],
            'por_omision' => false, 'grupo' => 'Inteligencia artificial'],
        // 0.87.0 (D-228): la burbuja está en todas las pantallas; sin «IA incluida» con lecturas se ve como invitación a contratarla.
        'asistente' => ['nombre' => 'Asistente de IA flotante (consultas sobre cómo usar el sistema; con «IA incluida» gasta 1 lectura por pregunta, sin ella se ve como invitación)',
            'menu' => [], 'rutas' => ['/asistente'], 'por_omision' => true, 'grupo' => 'Inteligencia artificial'],
        'soporte' => ['nombre' => 'Tickets de soporte a O&S', 'menu' => ['soporte'], 'rutas' => ['/soporte'], 'por_omision' => true, 'grupo' => 'Sistema'],
    ];

    /** ¿Es una instalación de cliente? (el master no tiene 'instancia.host'). */
    public static function esCliente(): bool
    {
        return (string) Config::get('instancia.host', '') !== '';
    }

    public static function activo(string $modulo): bool
    {
        if (!self::esCliente() || !isset(self::LISTA[$modulo])) {
            return true;
        }
        return self::valor((array) Config::get('modulos', []), $modulo);
    }

    /**
     * Si el módulo está prendido según la sección 'modulos' de una config de cliente (la usan activo() y la pantalla de Instalaciones).
     * @param array<string,mixed> $config
     */
    public static function valor(array $config, string $modulo, int $vueltas = 0): bool
    {
        $d = self::LISTA[$modulo] ?? null;
        if ($d === null || $vueltas > 5) {
            return false;
        }
        if (isset($d['requiere']) && !self::valor($config, $d['requiere'], $vueltas + 1)) {
            return false;
        }
        $v = $config[$modulo] ?? null;
        if ($v === null) {
            return isset($d['hereda']) ? self::valor($config, $d['hereda'], $vueltas + 1) : $d['por_omision'];
        }
        return (bool) $v;
    }

    /**
     * Lo que se tilda en Instalaciones: lo guardado o, si no dice nada, lo heredado / por omisión (sin mirar 'requiere', para que se vea qué partes eligió).
     * @param array<string,mixed> $config @return array<string,bool>
     */
    public static function tildados(array $config): array
    {
        $out = [];
        foreach (self::LISTA as $m => $d) {
            $v = $config[$m] ?? null;
            $out[$m] = $v !== null ? (bool) $v : (isset($d['hereda']) ? (bool) ($config[$d['hereda']] ?? self::LISTA[$d['hereda']]['por_omision']) : $d['por_omision']);
        }
        return $out;
    }

    /** @return array<string,array<string,array<string,mixed>>> módulos por grupo, para la pantalla de Instalaciones */
    public static function porGrupo(): array
    {
        $out = [];
        foreach (self::LISTA as $m => $d) {
            $out[$d['grupo'] ?? 'Otros'][$m] = $d;
        }
        return $out;
    }

    /** Módulo de una opción del menú (el primero que la declara), o null si es del núcleo. */
    public static function deMenu(string $clave): ?string
    {
        return self::modulosDeMenu($clave)[0] ?? null;
    }

    /** @return string[] módulos que declaran la opción del menú (se ve si alguno está prendido) */
    public static function modulosDeMenu(string $clave): array
    {
        $out = [];
        foreach (self::LISTA as $m => $d) {
            if (in_array($clave, $d['menu'], true)) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** ¿La opción del menú pertenece solo a módulos apagados? */
    public static function menuApagado(string $clave): bool
    {
        $mods = self::modulosDeMenu($clave);
        foreach ($mods as $m) {
            if (self::activo($m)) {
                return false;
            }
        }
        return $mods !== [];
    }

    /**
     * Módulo apagado al que pertenece la ruta, o null si se puede entrar. Gana el prefijo más largo (/listados/caja-diaria es de caja);
     * si varios módulos declaran ese mismo prefijo, alcanza con que uno esté prendido.
     */
    public static function apagadoPorRuta(string $path): ?string
    {
        $duenos = [];
        $largo = 0;
        foreach (self::LISTA as $m => $d) {
            foreach ($d['rutas'] as $r) {
                if ($path !== $r && !str_starts_with($path, $r . '/')) {
                    continue;
                }
                if (strlen($r) > $largo) {
                    $duenos = [$m];
                    $largo = strlen($r);
                } elseif (strlen($r) === $largo) {
                    $duenos[] = $m;
                }
            }
        }
        foreach ($duenos as $m) {
            if (self::activo($m)) {
                return null;
            }
        }
        return $duenos[0] ?? null;
    }
}
